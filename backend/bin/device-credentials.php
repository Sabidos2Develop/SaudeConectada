<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

function deviceUsage(): void
{
    fwrite(STDERR, "Uso:\n");
    fwrite(STDERR, "  php backend/bin/device-credentials.php provision --device-id=<id> --name=<nome> --label=<rótulo> [--expires-days=90]\n");
    fwrite(STDERR, "  php backend/bin/device-credentials.php revoke --credential-id=<id>\n");
    fwrite(STDERR, "Rotação: provisione a nova credencial, atualize o segredo no dispositivo, valide o envio e revogue a credencial antiga.\n");
    exit(2);
}

/** @return array<string,string> */
function deviceOptions(array $arguments): array
{
    $options = [];
    foreach ($arguments as $argument) {
        if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) {
            deviceUsage();
        }
        [$key, $value] = explode('=', substr($argument, 2), 2);
        if ($key === '' || $value === '' || array_key_exists($key, $options)) {
            deviceUsage();
        }
        $options[$key] = $value;
    }
    return $options;
}

$operation = $argv[1] ?? '';
$options = deviceOptions(array_slice($argv, 2));

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    if ($operation === 'provision') {
        if (
            array_diff(array_keys($options), ['device-id', 'name', 'label', 'expires-days']) !== []
            || !isset($options['device-id'], $options['name'], $options['label'])
        ) {
            deviceUsage();
        }

        $deviceId = $options['device-id'];
        $name = trim($options['name']);
        $label = trim($options['label']);
        $expiresDays = isset($options['expires-days']) ? filter_var($options['expires-days'], FILTER_VALIDATE_INT) : 90;
        if (
            preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $deviceId) !== 1
            || $name === '' || strlen($name) > 255
            || $label === '' || strlen($label) > 100
            || !is_int($expiresDays) || $expiresDays < 1 || $expiresDays > 365
        ) {
            fwrite(STDERR, "Dados inválidos. expires-days deve estar entre 1 e 365.\n");
            exit(2);
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+' . $expiresDays . ' days')
            ->format('Y-m-d H:i:s.u');
        $pdo->beginTransaction();
        $device = $pdo->prepare(
            'INSERT INTO devices (device_id, display_name, status, created_at_utc, updated_at_utc)
             VALUES (:device_id, :display_name, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE
                display_name = VALUES(display_name),
                updated_at_utc = UTC_TIMESTAMP(6)'
        );
        $device->execute(['device_id' => $deviceId, 'display_name' => $name]);

        $status = $pdo->prepare('SELECT status FROM devices WHERE device_id = :device_id FOR UPDATE');
        $status->execute(['device_id' => $deviceId]);
        if ($status->fetchColumn() !== 'active') {
            throw new RuntimeException('O dispositivo está inativo; reative-o por procedimento administrativo antes de provisionar.');
        }

        $credential = $pdo->prepare(
            'INSERT INTO device_credentials
                (device_id, token_hash, label, created_at_utc, expires_at_utc)
             VALUES
                (:device_id, :token_hash, :label, UTC_TIMESTAMP(6), :expires_at)'
        );
        $credential->bindValue(':device_id', $deviceId, PDO::PARAM_STR);
        $credential->bindValue(':token_hash', hash('sha256', $token, true), PDO::PARAM_LOB);
        $credential->bindValue(':label', $label, PDO::PARAM_STR);
        $credential->bindValue(':expires_at', $expiresAt, PDO::PARAM_STR);
        $credential->execute();
        $credentialId = (string) $pdo->lastInsertId();

        $audit = $pdo->prepare(
            'INSERT INTO security_audit_events
                (actor_type, action, target_type, target_id, outcome, metadata_json, created_at_utc)
             VALUES
                (\'system\', \'device.credential.provisioned\', \'device\', :target_id,
                 \'success\', :metadata_json, UTC_TIMESTAMP(6))'
        );
        $audit->execute([
            'target_id' => $deviceId,
            'metadata_json' => json_encode(['credential_id' => $credentialId, 'expires_days' => $expiresDays], JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();

        fwrite(STDOUT, "Credencial criada para {$deviceId}. Copie o segredo agora; ele não será exibido novamente.\n");
        fwrite(STDOUT, "credential_id={$credentialId}\n");
        fwrite(STDOUT, "device_token={$token}\n");
        exit(0);
    }

    if ($operation === 'revoke') {
        if (array_diff(array_keys($options), ['credential-id']) !== [] || !isset($options['credential-id'])
            || preg_match('/\A[1-9][0-9]{0,19}\z/D', $options['credential-id']) !== 1) {
            deviceUsage();
        }

        $pdo->beginTransaction();
        $lookup = $pdo->prepare(
            'SELECT device_id, revoked_at_utc FROM device_credentials
             WHERE credential_id = :credential_id FOR UPDATE'
        );
        $lookup->execute(['credential_id' => $options['credential-id']]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('Credencial não encontrada.');
        }
        if ($row['revoked_at_utc'] === null) {
            $revoke = $pdo->prepare(
                'UPDATE device_credentials
                 SET revoked_at_utc = UTC_TIMESTAMP(6)
                 WHERE credential_id = :credential_id AND revoked_at_utc IS NULL'
            );
            $revoke->execute(['credential_id' => $options['credential-id']]);
            $audit = $pdo->prepare(
                'INSERT INTO security_audit_events
                    (actor_type, action, target_type, target_id, outcome, metadata_json, created_at_utc)
                 VALUES
                    (\'system\', \'device.credential.revoked\', \'device\', :target_id,
                     \'success\', :metadata_json, UTC_TIMESTAMP(6))'
            );
            $audit->execute([
                'target_id' => (string) $row['device_id'],
                'metadata_json' => json_encode(['credential_id' => $options['credential-id']], JSON_THROW_ON_ERROR),
            ]);
        }
        $pdo->commit();
        fwrite(STDOUT, "Credencial {$options['credential-id']} revogada (ou já estava revogada).\n");
        exit(0);
    }

    deviceUsage();
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Saude Conectada] Falha no ciclo de credencial de dispositivo (' . $exception::class . ').');
    fwrite(STDERR, "Operação não concluída. Verifique migration 0004, parâmetros e conexão com MariaDB.\n");
    exit(1);
}
