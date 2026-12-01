<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Security\PdoDeviceCredentialAuthenticator;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function securityDbExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function securityDbTableExists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $statement->execute(['table_name' => $table]);
    return (int) $statement->fetchColumn() === 1;
}

function securityDbRejects(callable $operation, string $message): void
{
    $rejected = false;
    try {
        $operation();
    } catch (PDOException) {
        $rejected = true;
    }
    securityDbExpect($rejected, $message);
}

$tables = [
    'users',
    'user_sessions',
    'user_patient_access',
    'devices',
    'device_credentials',
    'device_patient_assignments',
    'telemetry_idempotency_keys',
    'security_audit_events',
    'security_rate_limits',
];

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    securityDbExpect(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x.');

    if (in_array('--expect-security-rolled-back', $argv, true)) {
        foreach ($tables as $table) {
            securityDbExpect(!securityDbTableExists($pdo, $table), 'Rollback 0004 deveria remover ' . $table . '.');
        }
        foreach (['telemetry_records', 'alerts', 'patients'] as $table) {
            securityDbExpect(securityDbTableExists($pdo, $table), 'Rollback 0004 não pode remover tabela anterior: ' . $table . '.');
        }
        $versionRow = $pdo->query(
            "SELECT COUNT(*) FROM schema_migrations WHERE version = '0004_create_security_identity'"
        )->fetchColumn();
        securityDbExpect((int) $versionRow === 0, 'Rollback 0004 deve remover somente seu registro no ledger.');
        echo "OK: rollback 0004 removeu apenas a fundação de segurança e preservou telemetria, alertas e pacientes (MariaDB {$version}).\n";
        exit(0);
    }

    foreach ($tables as $table) {
        securityDbExpect(securityDbTableExists($pdo, $table), 'Tabela de segurança ausente: ' . $table . '.');
    }

    $suffix = bin2hex(random_bytes(6));
    $now = '2026-11-30 12:00:00.123456';
    $userId = 'qa-security-user-' . $suffix;
    $grantorId = 'qa-security-admin-' . $suffix;
    $patientId = 'qa-security-patient-' . $suffix;
    $deviceId = 'qa-security-device-' . $suffix;
    $telemetryIds = [];

    try {
        $insertUser = $pdo->prepare(
            'INSERT INTO users (user_id, login_identifier, display_name, password_hash, role, status, created_at_utc, updated_at_utc)
             VALUES (:user_id, :login, :display_name, :password_hash, :role, :status, :created_at, :updated_at)'
        );
        foreach ([
            [$userId, 'qa-user-' . $suffix, 'QA User', password_hash('synthetic-only-password', PASSWORD_DEFAULT), 'health_professional'],
            [$grantorId, 'qa-admin-' . $suffix, 'QA Admin', password_hash('synthetic-only-password', PASSWORD_DEFAULT), 'administrator'],
        ] as [$id, $login, $name, $passwordHash, $role]) {
            $insertUser->execute([
                'user_id' => $id, 'login' => $login, 'display_name' => $name,
                'password_hash' => $passwordHash, 'role' => $role, 'status' => 'active',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        securityDbRejects(
            static function () use ($pdo, $suffix, $now, $grantorId): void {
                $statement = $pdo->prepare(
                    'INSERT INTO users (user_id, login_identifier, display_name, password_hash, role, status, created_at_utc, updated_at_utc)
                     VALUES (:id, :login, :name, :hash, :role, :status, :created, :updated)'
                );
                $statement->execute([
                    'id' => 'qa-invalid-role-' . $suffix, 'login' => 'qa-invalid-' . $suffix,
                    'name' => 'Invalid Role', 'hash' => password_hash('synthetic-only-password', PASSWORD_DEFAULT),
                    'role' => 'superuser', 'status' => 'active', 'created' => $now, 'updated' => $now,
                ]);
            },
            'Constraint de users deve recusar papel não aprovado.'
        );

        $tokenHash = hash('sha256', 'synthetic-user-session-' . $suffix, true);
        $session = $pdo->prepare(
            'INSERT INTO user_sessions (session_token_hash, user_id, created_at_utc, last_activity_at_utc, idle_expires_at_utc, absolute_expires_at_utc)
             VALUES (:token_hash, :user_id, :created, :last_activity, :idle_expires, :absolute_expires)'
        );
        $session->execute([
            'token_hash' => $tokenHash, 'user_id' => $userId, 'created' => $now,
            'last_activity' => $now, 'idle_expires' => '2026-11-30 12:30:00.000000',
            'absolute_expires' => '2026-12-01 00:00:00.000000',
        ]);
        securityDbRejects(
            static fn () => $session->execute([
                'token_hash' => $tokenHash, 'user_id' => $userId, 'created' => $now,
                'last_activity' => $now, 'idle_expires' => '2026-11-30 12:30:00.000000',
                'absolute_expires' => '2026-11-30 24:00:00.000000',
            ]),
            'Hash de sessão duplicado deve ser recusado.'
        );

        $patient = $pdo->prepare(
            'INSERT INTO patients (patient_id, display_name, status, created_at, updated_at)
             VALUES (:patient_id, :name, :status, :created, :updated)'
        );
        $patient->execute([
            'patient_id' => $patientId, 'name' => 'Paciente Sintético QA',
            'status' => 'active', 'created' => $now, 'updated' => $now,
        ]);

        $grant = $pdo->prepare(
            'INSERT INTO user_patient_access
             (user_id, patient_id, can_read, can_review_alerts, can_manage_patient, is_active, granted_by_user_id, created_at_utc, updated_at_utc)
             VALUES (:user_id, :patient_id, 1, 1, 0, 1, :grantor, :created, :updated)'
        );
        $grant->execute([
            'user_id' => $userId, 'patient_id' => $patientId, 'grantor' => $grantorId,
            'created' => $now, 'updated' => $now,
        ]);
        securityDbRejects(
            static function () use ($pdo, $userId, $patientId, $grantorId, $now): void {
                $statement = $pdo->prepare(
                    'INSERT INTO user_patient_access
                     (user_id, patient_id, can_read, can_review_alerts, can_manage_patient, is_active, granted_by_user_id, created_at_utc, updated_at_utc)
                     VALUES (:user_id, :patient_id, 0, 1, 0, 1, :grantor, :created, :updated)'
                );
                $statement->execute([
                    'user_id' => $userId, 'patient_id' => $patientId, 'grantor' => $grantorId,
                    'created' => $now, 'updated' => $now,
                ]);
            },
            'Grant não pode conceder revisão sem leitura nem duplicar usuário/paciente.'
        );

        $device = $pdo->prepare(
            'INSERT INTO devices (device_id, display_name, status, created_at_utc, updated_at_utc)
             VALUES (:device_id, :display_name, :status, :created, :updated)'
        );
        $device->execute([
            'device_id' => $deviceId, 'display_name' => 'SmartBand QA Sintética',
            'status' => 'active', 'created' => $now, 'updated' => $now,
        ]);

        $deviceToken = bin2hex(random_bytes(32));
        $deviceTokenHash = hash('sha256', $deviceToken, true);
        $credential = $pdo->prepare(
            'INSERT INTO device_credentials (device_id, token_hash, label, created_by_user_id, created_at_utc)
             VALUES (:device_id, :token_hash, :label, :created_by, :created)'
        );
        $credential->execute([
            'device_id' => $deviceId, 'token_hash' => $deviceTokenHash,
            'label' => 'QA credential', 'created_by' => $grantorId, 'created' => $now,
        ]);
        securityDbRejects(
            static fn () => $credential->execute([
                'device_id' => $deviceId, 'token_hash' => $deviceTokenHash,
                'label' => 'Duplicate credential', 'created_by' => $grantorId, 'created' => $now,
            ]),
            'Hash de credencial do dispositivo deve ser único.'
        );

        $assignment = $pdo->prepare(
            'INSERT INTO device_patient_assignments (device_id, patient_id, assigned_by_user_id, started_at_utc)
             VALUES (:device_id, :patient_id, :assigned_by, :started)'
        );
        $assignment->execute([
            'device_id' => $deviceId, 'patient_id' => $patientId,
            'assigned_by' => $grantorId, 'started' => $now,
        ]);
        $deviceAuthenticator = new PdoDeviceCredentialAuthenticator($pdo);
        $authorizedDeviceRequest = new Request('POST', '/api/v1/telemetry', '', [
            'Authorization' => 'Bearer ' . $deviceToken,
        ]);
        securityDbExpect(
            $deviceAuthenticator->authorize($authorizedDeviceRequest, $deviceId, $patientId),
            'Credencial ativa deve autorizar o dispositivo e o paciente da associação ativa.'
        );
        securityDbExpect(
            !$deviceAuthenticator->authorize($authorizedDeviceRequest, $deviceId, $patientId . '-other'),
            'Credencial não pode ser usada para outro patient_id.'
        );
        securityDbExpect(
            !$deviceAuthenticator->authorize($authorizedDeviceRequest, $deviceId . '-spoofed', $patientId),
            'Bearer não pode autenticar um device_id falsificado.'
        );

        $pdo->prepare(
            'UPDATE device_credentials SET expires_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND)
             WHERE device_id = :device_id'
        )->execute(['device_id' => $deviceId]);
        securityDbExpect(
            !$deviceAuthenticator->authorize($authorizedDeviceRequest, $deviceId, $patientId),
            'Credencial expirada deve ser recusada.'
        );
        $pdo->prepare(
            'UPDATE device_credentials SET expires_at_utc = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 DAY)
             WHERE device_id = :device_id'
        )->execute(['device_id' => $deviceId]);

        securityDbRejects(
            static fn () => $assignment->execute([
                'device_id' => $deviceId, 'patient_id' => $patientId,
                'assigned_by' => $grantorId, 'started' => $now,
            ]),
            'Dispositivo não pode ter duas associações ativas simultâneas.'
        );
        $pdo->prepare(
            'UPDATE device_patient_assignments SET ended_at_utc = :ended
             WHERE device_id = :device_id AND ended_at_utc IS NULL'
        )->execute(['ended' => '2026-11-30 13:00:00.000000', 'device_id' => $deviceId]);
        securityDbExpect(
            !$deviceAuthenticator->authorize($authorizedDeviceRequest, $deviceId, $patientId),
            'Dispositivo sem associação ativa deve ser recusado.'
        );
        $assignment->execute([
            'device_id' => $deviceId, 'patient_id' => $patientId,
            'assigned_by' => $grantorId, 'started' => '2026-11-30 13:00:00.000000',
        ]);
        securityDbExpect(
            $deviceAuthenticator->authorize($authorizedDeviceRequest, $deviceId, $patientId),
            'Nova associação ativa deve autorizar novamente o mesmo dispositivo/paciente.'
        );
        $assignmentCount = $pdo->prepare(
            'SELECT COUNT(*) FROM device_patient_assignments WHERE device_id = :device_id'
        );
        $assignmentCount->execute(['device_id' => $deviceId]);
        securityDbExpect((int) $assignmentCount->fetchColumn() === 2, 'Reassociação deve preservar o vínculo anterior como histórico.');

        $idempotencyKeyHash = hash('sha256', 'synthetic-idempotency-key-' . $suffix, true);
        $idempotency = $pdo->prepare(
            'INSERT INTO telemetry_idempotency_keys
             (device_id, idempotency_key_hash, request_hash, created_at_utc, expires_at_utc)
             VALUES (:device_id, :key_hash, :request_hash, :created, :expires)'
        );
        $idempotency->execute([
            'device_id' => $deviceId, 'key_hash' => $idempotencyKeyHash,
            'request_hash' => hash('sha256', '{"synthetic":true}', true),
            'created' => $now, 'expires' => '2026-12-01 12:00:00.000000',
        ]);
        securityDbRejects(
            static fn () => $idempotency->execute([
                'device_id' => $deviceId, 'key_hash' => $idempotencyKeyHash,
                'request_hash' => hash('sha256', '{"synthetic":true}', true),
                'created' => $now, 'expires' => '2026-12-01 12:00:00.000000',
            ]),
            'Chave de idempotência não pode ser repetida para o mesmo dispositivo.'
        );

        $audit = $pdo->prepare(
            'INSERT INTO security_audit_events
             (actor_type, actor_id, action, target_type, target_id, outcome, created_at_utc)
             VALUES (:actor_type, :actor_id, :action, :target_type, :target_id, :outcome, :created)'
        );
        $audit->execute([
            'actor_type' => 'user', 'actor_id' => $grantorId, 'action' => 'device.credential.created',
            'target_type' => 'device', 'target_id' => $deviceId, 'outcome' => 'success', 'created' => $now,
        ]);
        $auditCount = $pdo->prepare(
            'SELECT COUNT(*) FROM security_audit_events WHERE target_id = :target_id'
        );
        $auditCount->execute(['target_id' => $deviceId]);
        securityDbExpect((int) $auditCount->fetchColumn() === 1, 'Evento de auditoria deve ser persistido.');

        // Historical telemetry and alerts must remain independent of the new identity model.
        $historicalForeignKeys = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN ('telemetry_records', 'alerts')
               AND REFERENCED_TABLE_NAME IN ('users', 'devices', 'patients')"
        )->fetchColumn();
        securityDbExpect(
            $historicalForeignKeys === 0,
            'Migrations de segurança não podem acoplar telemetrias/alertas históricos a identidades ou cadastros.'
        );

        // Grants intentionally have no FK to patients, while new device assignment does.
        $grantForeignKeys = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_patient_access'
               AND COLUMN_NAME = 'patient_id' AND REFERENCED_TABLE_NAME IS NOT NULL"
        )->fetchColumn();
        securityDbExpect($grantForeignKeys === 0, 'Grant por patient_id deve continuar possível para identificadores históricos sem perfil.');

        echo "OK: security identity schema, constraints, revocation-ready credential storage, patient grants, device assignment history and idempotency on MariaDB {$version}.\n";
    } finally {
        // Remove only synthetic records created by this test, in FK-safe order.
        $pdo->prepare('DELETE FROM security_audit_events WHERE target_id = :target_id OR actor_id = :actor_id')->execute(['target_id' => $deviceId, 'actor_id' => $deviceId]);
        $pdo->prepare('DELETE FROM telemetry_idempotency_keys WHERE device_id = :id')->execute(['id' => $deviceId]);
        $pdo->prepare('DELETE FROM device_patient_assignments WHERE device_id = :id')->execute(['id' => $deviceId]);
        $pdo->prepare('DELETE FROM device_credentials WHERE device_id = :id')->execute(['id' => $deviceId]);
        $pdo->prepare('DELETE FROM devices WHERE device_id = :id')->execute(['id' => $deviceId]);
        $pdo->prepare('DELETE FROM user_patient_access WHERE user_id = :id')->execute(['id' => $userId]);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = :id')->execute(['id' => $userId]);
        $pdo->prepare('DELETE FROM patients WHERE patient_id = :id')->execute(['id' => $patientId]);
        $pdo->prepare('DELETE FROM users WHERE user_id IN (:user_id, :grantor_id)')
            ->execute(['user_id' => $userId, 'grantor_id' => $grantorId]);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERRO: teste de segurança MariaDB falhou (' . $exception::class . '): ' . $exception->getMessage() . "\n");
    exit(1);
}
