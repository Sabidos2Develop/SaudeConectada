<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

function usage(): never
{
    fwrite(STDERR, "Uso: SAUDE_CONECTADA_PROVISION_PASSWORD=<senha> php backend/bin/provision-user.php --user-id=<id> --login=<login> --name=<nome> --role=<administrator|health_professional|viewer>\n");
    exit(2);
}

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) {
        usage();
    }

    [$key, $value] = explode('=', substr($argument, 2), 2);
    if ($key === '' || array_key_exists($key, $options)) {
        usage();
    }
    $options[$key] = $value;
}

if (
    array_diff(array_keys($options), ['user-id', 'login', 'name', 'role']) !== []
    || count($options) !== 4
) {
    usage();
}

$userId = $options['user-id'];
$login = trim($options['login']);
$name = trim($options['name']);
$role = $options['role'];
$password = getenv('SAUDE_CONECTADA_PROVISION_PASSWORD');

if (
    preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $userId) !== 1
    || $login === ''
    || strlen($login) > 190
    || $name === ''
    || strlen($name) > 255
    || !in_array($role, ['administrator', 'health_professional', 'viewer'], true)
    || !is_string($password)
    || strlen($password) < 12
    || strlen($password) > 1024
) {
    fwrite(STDERR, "Dados inválidos. A senha deve conter entre 12 e 1024 bytes e ser fornecida pelo ambiente.\n");
    exit(2);
}

putenv('SAUDE_CONECTADA_PROVISION_PASSWORD');
unset($passwordFromEnvironment);
$algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
$passwordHash = password_hash($password, $algorithm);
$password = null;

if (!is_string($passwordHash)) {
    fwrite(STDERR, "Não foi possível gerar o hash da senha.\n");
    exit(1);
}

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    $pdo->beginTransaction();

    $insert = $pdo->prepare(
        'INSERT INTO users (
            user_id, login_identifier, display_name, password_hash, role, status,
            created_at_utc, updated_at_utc
         ) VALUES (
            :user_id, :login_identifier, :display_name, :password_hash, :role, \'active\',
            UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );
    $insert->execute([
        'user_id' => $userId,
        'login_identifier' => $login,
        'display_name' => $name,
        'password_hash' => $passwordHash,
        'role' => $role,
    ]);

    $audit = $pdo->prepare(
        "INSERT INTO security_audit_events (
            actor_type, actor_id, action, target_type, target_id, outcome, metadata_json, created_at_utc
         ) VALUES (
            'system', NULL, 'user_provisioned', 'user', :target_id, 'success', :metadata_json, UTC_TIMESTAMP(6)
         )"
    );
    $audit->execute([
        'target_id' => $userId,
        'metadata_json' => json_encode(['role' => $role], JSON_THROW_ON_ERROR),
    ]);

    $pdo->commit();
    fwrite(STDOUT, "Usuário provisionado com sucesso: {$userId} ({$role}).\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Saude Conectada] Falha no provisionamento de usuário: ' . $exception::class);
    fwrite(STDERR, "Não foi possível provisionar o usuário. Verifique duplicidade, migration 0004 e conexão com o MariaDB.\n");
    exit(1);
}
