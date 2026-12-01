<?php

declare(strict_types=1);

// Focused Issue #61 cardinality regression test. Uses only synthetic records.
use SaudeConectada\Backend\Database\PdoConnectionFactory;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function issue61Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    issue61Expect(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x.');

    $suffix = bin2hex(random_bytes(6));
    $patientId = 'qa-issue61-patient-' . $suffix;
    $deviceA = 'qa-issue61-device-a-' . $suffix;
    $deviceB = 'qa-issue61-device-b-' . $suffix;
    $userId = 'qa-issue61-user-' . $suffix;
    $now = '2026-12-01 12:00:00.000000';

    try {
        $pdo->prepare(
            'INSERT INTO users (user_id, login_identifier, display_name, password_hash, role, status, created_at_utc, updated_at_utc)
             VALUES (:id, :login, :name, :hash, \'administrator\', \'active\', :created, :updated)'
        )->execute([
            'id' => $userId, 'login' => 'qa-issue61-' . $suffix, 'name' => 'Issue 61 QA',
            'hash' => password_hash('synthetic-only-password', PASSWORD_DEFAULT),
            'created' => $now, 'updated' => $now,
        ]);
        $pdo->prepare(
            'INSERT INTO patients (patient_id, display_name, status, created_at, updated_at)
             VALUES (:id, \'Paciente QA Issue 61\', \'active\', :created, :updated)'
        )->execute(['id' => $patientId, 'created' => $now, 'updated' => $now]);
        $device = $pdo->prepare(
            'INSERT INTO devices (device_id, display_name, status, created_at_utc, updated_at_utc)
             VALUES (:id, :name, \'active\', :created, :updated)'
        );
        foreach ([[$deviceA, 'SmartBand A'], [$deviceB, 'SmartBand B']] as [$id, $name]) {
            $device->execute(['id' => $id, 'name' => $name, 'created' => $now, 'updated' => $now]);
        }
        $assignment = $pdo->prepare(
            'INSERT INTO device_patient_assignments (device_id, patient_id, assigned_by_user_id, started_at_utc)
             VALUES (:device, :patient, :actor, :started)'
        );
        $assignment->execute(['device' => $deviceA, 'patient' => $patientId, 'actor' => $userId, 'started' => $now]);

        $duplicateRejected = false;
        try {
            $assignment->execute(['device' => $deviceB, 'patient' => $patientId, 'actor' => $userId, 'started' => $now]);
        } catch (PDOException) {
            $duplicateRejected = true;
        }
        issue61Expect($duplicateRejected, 'Dois dispositivos não podem estar ativos para o mesmo paciente.');

        $pdo->prepare(
            'UPDATE device_patient_assignments SET ended_at_utc = :ended
             WHERE device_id = :device AND ended_at_utc IS NULL'
        )->execute(['ended' => '2026-12-01 12:05:00.000000', 'device' => $deviceA]);
        $assignment->execute([
            'device' => $deviceB, 'patient' => $patientId, 'actor' => $userId,
            'started' => '2026-12-01 12:05:00.000000',
        ]);
        $count = $pdo->prepare('SELECT COUNT(*) FROM device_patient_assignments WHERE patient_id = :patient');
        $count->execute(['patient' => $patientId]);
        issue61Expect((int) $count->fetchColumn() === 2, 'Reassociação deve preservar os dois registros históricos.');
        echo "OK: cardinalidade 1:1 ativa e reassociação com histórico (MariaDB {$version}).\n";
    } finally {
        $pdo->prepare('DELETE FROM device_patient_assignments WHERE device_id IN (:a, :b)')->execute(['a' => $deviceA, 'b' => $deviceB]);
        $pdo->prepare('DELETE FROM devices WHERE device_id IN (:a, :b)')->execute(['a' => $deviceA, 'b' => $deviceB]);
        $pdo->prepare('DELETE FROM patients WHERE patient_id = :id')->execute(['id' => $patientId]);
        $pdo->prepare('DELETE FROM users WHERE user_id = :id')->execute(['id' => $userId]);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERRO: Issue #61 cardinalidade falhou (' . $exception::class . '): ' . $exception->getMessage() . "\n");
    exit(1);
}
