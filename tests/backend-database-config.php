<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function expectDatabaseConfig(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectConfigurationRejected(array $settings, string $message): RuntimeException
{
    try {
        PdoConnectionFactory::validateEnvironment($settings);
    } catch (RuntimeException $exception) {
        return $exception;
    }

    throw new RuntimeException($message);
}

$valid = [
    'SAUDE_CONECTADA_DB_HOST' => '127.0.0.1',
    'SAUDE_CONECTADA_DB_PORT' => '3307',
    'SAUDE_CONECTADA_DB_NAME' => 'saude_conectada',
    'SAUDE_CONECTADA_DB_USER' => 'saude_app',
    'SAUDE_CONECTADA_DB_PASSWORD' => 'test-only-secret',
    'SAUDE_CONECTADA_DB_CONNECT_TIMEOUT' => '5',
];

PdoConnectionFactory::validateEnvironment($valid);
$tests = 1;

$missing = $valid;
unset($missing['SAUDE_CONECTADA_DB_PASSWORD']);
$missingError = expectConfigurationRejected(
    $missing,
    'Configuração sem senha deveria ser rejeitada.'
);
expectDatabaseConfig(
    str_contains($missingError->getMessage(), 'SAUDE_CONECTADA_DB_PASSWORD')
        && !str_contains($missingError->getMessage(), 'test-only-secret'),
    'Erro de configuração deve identificar o campo ausente sem expor segredos.'
);
$tests++;

$invalidPort = $valid;
$invalidPort['SAUDE_CONECTADA_DB_PORT'] = '3306; DROP DATABASE';
$portError = expectConfigurationRejected(
    $invalidPort,
    'Porta inválida deveria ser rejeitada.'
);
expectDatabaseConfig(
    str_contains($portError->getMessage(), 'SAUDE_CONECTADA_DB_PORT'),
    'Porta inválida deve ser identificada.'
);
$tests++;

$invalidDatabase = $valid;
$invalidDatabase['SAUDE_CONECTADA_DB_NAME'] = 'db-name; DROP TABLE';
$databaseError = expectConfigurationRejected(
    $invalidDatabase,
    'Nome de database inválido deveria ser rejeitado.'
);
expectDatabaseConfig(
    str_contains($databaseError->getMessage(), 'SAUDE_CONECTADA_DB_NAME'),
    'Nome de database inválido deve ser identificado antes de compor o DSN.'
);
$tests++;

echo 'OK: ' . $tests . " cenários de configuração PDO.\n";
