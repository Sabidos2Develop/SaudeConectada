<?php
declare(strict_types=1);
namespace SaudeConectada\Backend\Security;
use PDO;
use RuntimeException;
use Throwable;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
final class PdoRateLimiter implements RateLimiterInterface
{
    public function __construct(private ?PDO $connection = null, private ?string $secret = null) {}
    public function consume(string $bucket, string $subject, int $maximumAttempts, int $windowSeconds, int $blockSeconds): bool
    {
        if (preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/D', $bucket) !== 1 || $subject === '' || strlen($subject) > 512
            || $maximumAttempts < 1 || $maximumAttempts > 100000 || $windowSeconds < 1 || $windowSeconds > 86400
            || $blockSeconds < 1 || $blockSeconds > 86400) {
            throw new RuntimeException('Parâmetros de rate limiting inválidos.');
        }
        $secret = $this->secret ?? (getenv('SAUDE_CONECTADA_AUTH_RATE_LIMIT_KEY') ?: '');
        if (preg_match('/\A[a-fA-F0-9]{64}\z/D', $secret) !== 1) {
            throw new RuntimeException('SAUDE_CONECTADA_AUTH_RATE_LIMIT_KEY deve conter 32 bytes em hexadecimal.');
        }
        $keyHash = hash_hmac('sha256', "sc-rate-v1\0" . $bucket . "\0" . $subject, hex2bin($secret), true);
        $pdo = $this->connection ?? PdoConnectionFactory::fromEnvironment();
        try {
            $pdo->beginTransaction();
            $insert = $pdo->prepare(
                'INSERT INTO security_rate_limits (bucket_key_hash, window_started_at_utc, attempt_count, blocked_until_utc, updated_at_utc)
                 VALUES (:key_hash, UTC_TIMESTAMP(6), 0, NULL, UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE bucket_key_hash = VALUES(bucket_key_hash)'
            );
            $insert->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
            $insert->execute();
            $select = $pdo->prepare(
                'SELECT attempt_count, blocked_until_utc,
                    (window_started_at_utc <= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ' . $windowSeconds . ' SECOND)) AS window_expired,
                    UTC_TIMESTAMP(6) AS now_utc
                 FROM security_rate_limits WHERE bucket_key_hash = :key_hash FOR UPDATE'
            );
            $select->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
            $select->execute();
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) throw new RuntimeException('Bucket de rate limiting não foi inicializado.');
            $now = new \DateTimeImmutable((string) $row['now_utc'], new \DateTimeZone('UTC'));
            $blocked = $row['blocked_until_utc'] === null ? null : new \DateTimeImmutable((string) $row['blocked_until_utc'], new \DateTimeZone('UTC'));
            if ($blocked !== null && $blocked > $now) {
                $pdo->commit();
                return false;
            }
            if ((int) $row['window_expired'] === 1 || ($blocked !== null && $blocked <= $now)) {
                $update = $pdo->prepare('UPDATE security_rate_limits SET window_started_at_utc=UTC_TIMESTAMP(6), attempt_count=1, blocked_until_utc=NULL, updated_at_utc=UTC_TIMESTAMP(6) WHERE bucket_key_hash=:key_hash');
                $update->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
                $update->execute();
                $allowed = true;
            } elseif ((int) $row['attempt_count'] >= $maximumAttempts) {
                $update = $pdo->prepare('UPDATE security_rate_limits SET blocked_until_utc=DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ' . $blockSeconds . ' SECOND), updated_at_utc=UTC_TIMESTAMP(6) WHERE bucket_key_hash=:key_hash');
                $update->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
                $update->execute();
                $allowed = false;
            } else {
                $update = $pdo->prepare('UPDATE security_rate_limits SET attempt_count=attempt_count+1, updated_at_utc=UTC_TIMESTAMP(6) WHERE bucket_key_hash=:key_hash');
                $update->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
                $update->execute();
                $allowed = true;
            }
            $pdo->commit();
            if (random_int(1,100) === 1) {
                try { $pdo->exec('DELETE FROM security_rate_limits WHERE updated_at_utc < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 2 DAY) LIMIT 500'); }
                catch (Throwable) { /* Best-effort housekeeping. */ }
            }
            return $allowed;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable) {} }
            throw new RuntimeException('O controle de frequência está temporariamente indisponível.', 0, $exception);
        }
    }
}
