<?php
declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Security\PdoRateLimiter;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function rateDbExpect(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
$pdo = PdoConnectionFactory::fromEnvironment();
$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
rateDbExpect(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x.');
$tableExists = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='security_rate_limits'")->fetchColumn() === 1;
if (in_array('--expect-rate-limits-rolled-back', $argv, true)) {
    rateDbExpect(!$tableExists, 'Rollback da migration 0005 deveria remover security_rate_limits.');
    $ledger = $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='0005_create_security_rate_limits'")->fetchColumn();
    rateDbExpect((int) $ledger === 0, 'Rollback 0005 deve remover o registro do ledger.');
    echo "OK: rollback 0005 removeu a tabela de rate limit (MariaDB {$version}).\n";
    exit(0);
}
rateDbExpect($tableExists, 'Tabela security_rate_limits ausente.');
$secret = getenv('SAUDE_CONECTADA_AUTH_RATE_LIMIT_KEY') ?: '';
rateDbExpect(preg_match('/\A[a-fA-F0-9]{64}\z/D', $secret) === 1, 'Chave de teste rate limit deve ter 64 caracteres hex.');
$bucket = 'issue25.integration';
$subject = 'synthetic-rate-limit-' . bin2hex(random_bytes(12));
$hash = hash_hmac('sha256', "sc-rate-v1\0" . $bucket . "\0" . $subject, hex2bin($secret), true);
$limiter = new PdoRateLimiter($pdo);
try {
    rateDbExpect($limiter->consume($bucket, $subject, 2, 2, 2), 'Primeira tentativa deve ser permitida.');
    rateDbExpect($limiter->consume($bucket, $subject, 2, 2, 2), 'Segunda tentativa deve ser permitida.');
    rateDbExpect(!$limiter->consume($bucket, $subject, 2, 2, 2), 'Terceira tentativa deve ser bloqueada.');
    rateDbExpect(!$limiter->consume($bucket, $subject, 2, 2, 2), 'Bucket deve permanecer bloqueado.');
    $query = $pdo->prepare('SELECT bucket_key_hash, attempt_count, blocked_until_utc FROM security_rate_limits WHERE bucket_key_hash=:hash');
    $query->bindValue(':hash', $hash, PDO::PARAM_LOB);
    $query->execute();
    $row = $query->fetch(PDO::FETCH_ASSOC);
    rateDbExpect(is_array($row) && strlen((string) $row['bucket_key_hash']) === 32, 'Bucket deve ser persistido somente como HMAC binário.');
    rateDbExpect((int) $row['attempt_count'] === 2 && $row['blocked_until_utc'] !== null, 'Contador e bloqueio devem estar persistidos.');
    $columns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='security_rate_limits'")->fetchAll(PDO::FETCH_COLUMN);
    rateDbExpect(!in_array('subject', $columns, true) && !in_array('ip_address', $columns, true) && !in_array('login_identifier', $columns, true), 'A tabela não pode guardar identificadores em texto puro.');
    sleep(3);
    rateDbExpect($limiter->consume($bucket, $subject, 2, 2, 2), 'Bucket deve liberar após expiração da janela.');
    echo "OK: rate limit atômico, bloqueio, expiração e HMAC (MariaDB {$version}).\n";
} finally {
    $delete = $pdo->prepare('DELETE FROM security_rate_limits WHERE bucket_key_hash=:hash');
    $delete->bindValue(':hash', $hash, PDO::PARAM_LOB);
    $delete->execute();
}
