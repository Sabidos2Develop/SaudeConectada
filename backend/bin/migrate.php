<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\MigrationRunner;
use SaudeConectada\Backend\Database\PdoConnectionFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

$command = $argv[1] ?? '';
$confirmed = in_array('--confirm', $argv, true);

if (!in_array($command, ['up', 'rollback', 'status'], true)) {
    fwrite(STDERR, "Uso: php backend/bin/migrate.php <up|rollback [--confirm]|status>\n");
    exit(2);
}

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    $runner = new MigrationRunner($pdo, dirname(__DIR__) . '/database/migrations');
    exit($runner->execute($command, $confirmed));
} catch (Throwable $exception) {
    $previous = $exception->getPrevious();
    if ($previous instanceof PDOException) {
        fwrite(STDERR, 'ERRO: operação de banco não concluída (PDO). Verifique a conexão e a estrutura do banco. Nenhum detalhe de credencial foi exibido.' . "\n");
    } else {
        fwrite(STDERR, 'ERRO: ' . $exception->getMessage() . "\n");
    }
    exit(1);
}
