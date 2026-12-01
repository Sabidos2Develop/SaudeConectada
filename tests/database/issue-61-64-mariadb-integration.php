<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Persistence\Devices\DeviceAssignmentConflictException;
use SaudeConectada\Backend\Persistence\Devices\PdoDeviceRepository;
use SaudeConectada\Backend\Persistence\Reporting\PdoDashboardRepository;
use SaudeConectada\Backend\Persistence\Reporting\PdoIndicatorsRepository;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function issue6164Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function issue6164TableColumn(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column'
    );
    $statement->execute(['table' => $table, 'column' => $column]);
    return (int) $statement->fetchColumn() === 1;
}

function issue6164Index(PDO $pdo, string $table, string $index): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = :table AND index_name = :index'
    );
    $statement->execute(['table' => $table, 'index' => $index]);
    return (int) $statement->fetchColumn() > 0;
}

function issue6164ExpectAuditMetadataOmitsPatientId(PDO $pdo, string $action, string $deviceId, string $assignmentId): void
{
    $statement = $pdo->prepare(
        'SELECT metadata_json FROM security_audit_events
         WHERE action = :action AND target_id = :device_id'
    );
    $statement->execute(['action' => $action, 'device_id' => $deviceId]);
    $found = false;
    while (($json = $statement->fetchColumn()) !== false) {
        $metadata = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($metadata) || (string) ($metadata['assignment_id'] ?? '') !== $assignmentId) {
            continue;
        }
        $found = true;
        issue6164Expect(!array_key_exists('patient_id', $metadata), 'Metadados de auditoria não podem persistir patient_id para ' . $action . '.');
        break;
    }
    issue6164Expect($found, 'Evento de auditoria não encontrado para validar metadados: ' . $action . '.');
}

$pdo = PdoConnectionFactory::fromEnvironment();
$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
issue6164Expect(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x; recebido: ' . $version);

if (in_array('--expect-0006-rolled-back', $argv, true)) {
    issue6164Expect(!issue6164TableColumn($pdo, 'devices', 'communication_interval_seconds'), 'Rollback 0006 deveria remover communication_interval_seconds.');
    issue6164Expect(!issue6164TableColumn($pdo, 'device_patient_assignments', 'active_patient_id'), 'Rollback 0006 deveria remover active_patient_id.');
    issue6164Expect(!issue6164Index($pdo, 'device_patient_assignments', 'uq_device_patient_assignments_active_patient'), 'Rollback 0006 deveria remover o índice 1:1 por paciente.');
    issue6164Expect(!issue6164Index($pdo, 'telemetry_records', 'idx_telemetry_device_patient_received'), 'Rollback 0006 deveria remover o índice de consulta.');
    $ledger = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = :version');
    $ledger->execute(['version' => '0006_incremento_4_devices_analytics']);
    issue6164Expect((int) $ledger->fetchColumn() === 0, 'Rollback 0006 deve retirar sua versão do ledger.');
    echo "OK: rollback 0006 removeu somente os artefatos de dispositivos/indicadores (MariaDB {$version}).\n";
    exit(0);
}

issue6164Expect(issue6164TableColumn($pdo, 'devices', 'communication_interval_seconds'), 'Migration 0006 deve adicionar communication_interval_seconds.');
issue6164Expect(issue6164TableColumn($pdo, 'device_patient_assignments', 'active_patient_id'), 'Migration 0006 deve adicionar active_patient_id.');
issue6164Expect(issue6164Index($pdo, 'device_patient_assignments', 'uq_device_patient_assignments_active_patient'), 'Índice único de paciente ativo ausente.');
issue6164Expect(issue6164Index($pdo, 'telemetry_records', 'idx_telemetry_device_patient_received'), 'Índice de consulta de comunicação ausente.');

$suffix = bin2hex(random_bytes(6));
$grantorId = 'qa-6164-admin-' . $suffix;
$patientOne = 'qa-6164-patient-a-' . $suffix;
$patientTwo = 'qa-6164-patient-b-' . $suffix;
$deviceOne = 'qa-6164-device-a-' . $suffix;
$deviceTwo = 'qa-6164-device-b-' . $suffix;
$deviceThree = 'qa-6164-device-c-' . $suffix;
$createdTelemetryIds = [];
$createdAlertIds = [];
$assignmentRepository = new PdoDeviceRepository(static fn (): PDO => $pdo);
$dashboardRepository = new PdoDashboardRepository(static fn (): PDO => $pdo);
$indicatorsRepository = new PdoIndicatorsRepository(static fn (): PDO => $pdo);

try {
    $user = $pdo->prepare(
        'INSERT INTO users (
            user_id, login_identifier, display_name, password_hash, role, status,
            created_at_utc, updated_at_utc
         ) VALUES (
            :user_id, :login, :display_name, :password_hash, \'administrator\', \'active\',
            UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );
    $user->execute([
        'user_id' => $grantorId,
        'login' => 'qa-6164-' . $suffix . '@example.test',
        'display_name' => 'Administrador Sintético QA',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);

    $patient = $pdo->prepare(
        'INSERT INTO patients (patient_id, display_name, status, created_at, updated_at)
         VALUES (:patient_id, :display_name, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $patient->execute(['patient_id' => $patientOne, 'display_name' => 'Paciente Sintético A']);
    $patient->execute(['patient_id' => $patientTwo, 'display_name' => 'Paciente Sintético B']);

    $device = $pdo->prepare(
        'INSERT INTO devices (
            device_id, display_name, status, communication_interval_seconds,
            created_at_utc, updated_at_utc
         ) VALUES (
            :device_id, :display_name, \'active\', 10,
            UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );
    $device->execute(['device_id' => $deviceOne, 'display_name' => 'SmartBand Sintética A']);
    $device->execute(['device_id' => $deviceTwo, 'display_name' => 'SmartBand Sintética B']);
    $device->execute(['device_id' => $deviceThree, 'display_name' => 'SmartBand Sintética C']);

    $invalidIntervalRejected = false;
    try {
        $pdo->prepare('UPDATE devices SET communication_interval_seconds = 7 WHERE device_id = :device_id')
            ->execute(['device_id' => $deviceThree]);
    } catch (PDOException) {
        $invalidIntervalRejected = true;
    }
    issue6164Expect($invalidIntervalRejected, 'Constraint MariaDB deve permitir somente 5, 10 ou 30 segundos.');

    // Verify administrative metadata updates are committed and returned consistently.
    $updatedDevice = $assignmentRepository->updateDevice($deviceOne, [
        'display_name' => 'SmartBand Sintética A Atualizada',
        'communication_interval_seconds' => 30,
    ], $grantorId);
    issue6164Expect($updatedDevice['display_name'] === 'SmartBand Sintética A Atualizada', 'Atualização deve devolver display_name persistido.');
    issue6164Expect($updatedDevice['communication_interval_seconds'] === 30, 'Atualização deve devolver intervalo persistido.');

    // Inactive devices cannot be assigned; re-enable before the normal flow.
    $assignmentRepository->updateDevice($deviceOne, ['status' => 'inactive'], $grantorId);
    $inactiveAssignmentRejected = false;
    try {
        $assignmentRepository->assignDevice($deviceOne, $patientOne, $grantorId, false);
    } catch (DeviceAssignmentConflictException) {
        $inactiveAssignmentRejected = true;
    }
    issue6164Expect($inactiveAssignmentRejected, 'Dispositivo inativo não pode receber associação.');
    $assignmentRepository->updateDevice($deviceOne, ['status' => 'active'], $grantorId);

    // Start with two valid active assignments, one per patient/device.
    $first = $assignmentRepository->assignDevice($deviceOne, $patientOne, $grantorId, false);
    $second = $assignmentRepository->assignDevice($deviceTwo, $patientTwo, $grantorId, false);
    issue6164Expect($first['patient_id'] === $patientOne && $second['patient_id'] === $patientTwo, 'Associações iniciais devem ser gravadas corretamente.');
    issue6164ExpectAuditMetadataOmitsPatientId($pdo, 'device.assignment_created', $deviceOne, $first['assignment_id']);

    // Patient 2 already has a device: replacement must be explicit and preserve both old links.
    $conflict = false;
    try {
        $assignmentRepository->assignDevice($deviceOne, $patientTwo, $grantorId, false);
    } catch (DeviceAssignmentConflictException) {
        $conflict = true;
    }
    issue6164Expect($conflict, 'Associação a paciente já ocupado deve ser rejeitada sem replace_existing.');

    $replacement = $assignmentRepository->assignDevice($deviceOne, $patientTwo, $grantorId, true);
    issue6164Expect($replacement['replaced_assignments'] === 2, 'Reassociação deve encerrar os vínculos conflitantes do dispositivo e paciente.');
    $historyCount = $pdo->prepare(
        'SELECT COUNT(*) FROM device_patient_assignments WHERE device_id IN (:device_one, :device_two)'
    );
    $historyCount->execute(['device_one' => $deviceOne, 'device_two' => $deviceTwo]);
    issue6164Expect((int) $historyCount->fetchColumn() === 3, 'Reassociação deve preservar cada associação encerrada e adicionar nova linha.');

    $activeCounts = $pdo->prepare(
        'SELECT patient_id, COUNT(*) AS total
         FROM device_patient_assignments
         WHERE ended_at_utc IS NULL AND patient_id IN (:patient_one, :patient_two)
         GROUP BY patient_id'
    );
    $activeCounts->execute(['patient_one' => $patientOne, 'patient_two' => $patientTwo]);
    $activeMap = [];
    foreach ($activeCounts->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $activeMap[(string) $row['patient_id']] = (int) $row['total'];
    }
    issue6164Expect(($activeMap[$patientOne] ?? 0) === 0 && ($activeMap[$patientTwo] ?? 0) === 1, 'A regra 1:1 deve permitir no máximo uma associação ativa por paciente.');

    $ended = $assignmentRepository->endAssignment($deviceOne, $grantorId);
    issue6164Expect(is_array($ended) && $ended['ended_at_utc'] !== null, 'Encerramento deve registrar ended_at_utc.');
    issue6164ExpectAuditMetadataOmitsPatientId($pdo, 'device.assignment_ended', $deviceOne, $ended['assignment_id']);
    $endAgain = $assignmentRepository->endAssignment($deviceOne, $grantorId);
    issue6164Expect($endAgain === null, 'Encerramento repetido não deve criar eventos sem associação ativa.');

    // Reactivate the association for communication-state and reporting checks.
    $current = $assignmentRepository->assignDevice($deviceOne, $patientOne, $grantorId, false);
    issue6164Expect($current['started_at_utc'] !== null, 'A nova associação deve devolver o instante inicial persistido.');

    $telemetry = $pdo->prepare(
        'INSERT INTO telemetry_records (
            schema_version, device_id, patient_id, metric, value_json, unit,
            measured_at_utc, received_at_utc
         ) VALUES (
            \'1.0\', :device_id, :patient_id, \'spo2\', \'98\', \'%\',
            UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );
    $telemetry->execute(['device_id' => $deviceOne, 'patient_id' => $patientOne]);
    $createdTelemetryIds[] = (string) $pdo->lastInsertId();

    $deviceResult = $assignmentRepository->findDevice($deviceOne);
    issue6164Expect(is_array($deviceResult), 'Dispositivo deve continuar consultável.');
    issue6164Expect($deviceResult['assignment']['communication_state'] === 'updated', 'Telemetria recebida após a associação atual deve produzir estado updated.');
    issue6164Expect($deviceResult['assignment']['patient_id'] === $patientOne, 'Detalhe deve mostrar somente o vínculo vigente.');

    // Second scoped device has no telemetry in its current assignment.
    $assignmentRepository->assignDevice($deviceTwo, $patientTwo, $grantorId, false);
    $deviceTwoResult = $assignmentRepository->findDevice($deviceTwo);
    issue6164Expect($deviceTwoResult['assignment']['communication_state'] === 'awaiting_first_reading', 'Associação sem leitura deve aguardar a primeira leitura.');

    // The database constraint must reject a direct insert that bypasses the repository/controller.
    $directConstraintRejected = false;
    try {
        $pdo->prepare(
            'INSERT INTO device_patient_assignments (
                device_id, patient_id, assigned_by_user_id, started_at_utc
             ) VALUES (:device_id, :patient_id, :actor_id, UTC_TIMESTAMP(6))'
        )->execute([
            'device_id' => $deviceThree,
            'patient_id' => $patientOne,
            'actor_id' => $grantorId,
        ]);
    } catch (PDOException) {
        $directConstraintRejected = true;
    }
    issue6164Expect($directConstraintRejected, 'Constraint única deve impedir associação ativa duplicada por paciente mesmo em INSERT direto.');

    // Add synthetic alerts, one for each patient. Only patientOne belongs to the reporting scope.
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $createdAt = $now->modify('-1 day');
    $ackAt = $createdAt->modify('+30 seconds');
    $resolvedAt = $createdAt->modify('+120 seconds');
    $alertInsert = $pdo->prepare(
        'INSERT INTO alerts (
            schema_version, source, patient_id, device_id, category, priority, status,
            summary, rule_id, rule_version, rule_sha256, engine_version,
            rule_snapshot_json, condition_json, active_dedup_key,
            window_from_utc, window_to_utc, first_observed_at_utc, last_observed_at_utc,
            matched_occurrences, created_at_utc, updated_at_utc, closed_at_utc
         ) VALUES (
            \'1.0\', \'deterministic_rule_engine\', :patient_id, :device_id,
            \'measurement_condition\', :priority, :status, :summary,
            :rule_id, \'1.0.0\', :rule_sha, \'1.0.0\',
            \'{}\', \'{}\', NULL, :window_from, :window_to, :first_observed,
            :last_observed, 1, :created_at, :updated_at, :closed_at
         )'
    );
    $ruleSha = str_repeat('a', 64);
    $alerts = [
        [$patientOne, $deviceOne, 'review', 'resolved', 'Alerta sintético resolvido', 'TEST_6164_RESOLVED'],
        [$patientOne, $deviceOne, 'priority', 'awaiting_human_review', 'Alerta sintético pendente', 'TEST_6164_PENDING'],
        [$patientTwo, $deviceTwo, 'informational', 'awaiting_human_review', 'Alerta fora do escopo', 'TEST_6164_OUTSIDE'],
    ];
    foreach ($alerts as [$patientId, $deviceId, $priority, $status, $summary, $ruleId]) {
        $alertInsert->execute([
            'patient_id' => $patientId,
            'device_id' => $deviceId,
            'priority' => $priority,
            'status' => $status,
            'summary' => $summary,
            'rule_id' => $ruleId . '_' . strtoupper($suffix),
            'rule_sha' => $ruleSha,
            'window_from' => $createdAt->format('Y-m-d H:i:s.u'),
            'window_to' => $createdAt->modify('+10 seconds')->format('Y-m-d H:i:s.u'),
            'first_observed' => $createdAt->format('Y-m-d H:i:s.u'),
            'last_observed' => $createdAt->format('Y-m-d H:i:s.u'),
            'created_at' => $createdAt->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
            'closed_at' => $status === 'resolved' ? $resolvedAt->format('Y-m-d H:i:s.u') : null,
        ]);
        $createdAlertIds[] = (string) $pdo->lastInsertId();
    }

    $historyInsert = $pdo->prepare(
        'INSERT INTO alert_history (
            alert_id, event_type, previous_status, new_status, actor_type, actor_id,
            justification, notes, created_at_utc
         ) VALUES (
            CAST(:alert_id AS UNSIGNED), :event_type, :previous_status, :new_status,
            \'user\', :actor_id, :justification, NULL, :created_at
         )'
    );
    $historyInsert->execute([
        'alert_id' => $createdAlertIds[0],
        'event_type' => 'reviewed',
        'previous_status' => 'awaiting_human_review',
        'new_status' => 'acknowledged',
        'actor_id' => $grantorId,
        'justification' => 'Reconhecimento sintético de QA.',
        'created_at' => $ackAt->format('Y-m-d H:i:s.u'),
    ]);
    $historyInsert->execute([
        'alert_id' => $createdAlertIds[0],
        'event_type' => 'reviewed',
        'previous_status' => 'confirmed',
        'new_status' => 'resolved',
        'actor_id' => $grantorId,
        'justification' => 'Resolução sintética de QA.',
        'created_at' => $resolvedAt->format('Y-m-d H:i:s.u'),
    ]);

    $from = $now->modify('-7 days')->format('Y-m-d H:i:s.u');
    $to = $now->modify('+1 second')->format('Y-m-d H:i:s.u');
    $dashboard = $dashboardRepository->summary([$patientOne], $from, $to);
    issue6164Expect($dashboard['patients']['with_read_grant'] === 1, 'Dashboard deve receber somente um paciente com grant.');
    issue6164Expect($dashboard['alerts']['created_in_period'] === 2, 'Dashboard não pode agregar alertas fora do paciente autorizado.');
    issue6164Expect($dashboard['alerts']['pending_current'] === 1, 'Pendências atuais devem incluir awaiting_human_review e excluir estados terminais.');
    issue6164Expect($dashboard['alerts']['pending_created_in_period'] === 1, 'Pendências criadas no período devem ser separadas da fila atual.');
    issue6164Expect($dashboard['devices']['currently_assigned'] === 1, 'Dashboard deve contar somente dispositivo associado ao paciente com grant.');
    issue6164Expect($dashboard['devices']['communication_state']['updated'] === 1, 'Dashboard deve derivar estado atualizado a partir do recebimento na associação atual.');

    $indicators = $indicatorsRepository->indicators([$patientOne], $from, $to, 'day', null, null);
    issue6164Expect(count($indicators['telemetry_by_period']) === 1, 'Indicadores devem agregar somente telemetria do paciente autorizado.');
    issue6164Expect($indicators['telemetry_by_period'][0]['metric'] === 'spo2', 'Agregação deve preservar a métrica.');
    issue6164Expect(count($indicators['alerts_by_period']) === 2, 'Indicadores não devem incluir alertas de pacientes fora do escopo.');
    issue6164Expect($indicators['alert_timings']['time_to_acknowledgement']['sample_count'] === 1, 'Média de reconhecimento deve contar primeira transição humana.');
    issue6164Expect($indicators['alert_timings']['time_to_resolution']['sample_count'] === 1, 'Média de resolução deve contar somente transição humana para resolved.');
    issue6164Expect($indicators['alert_timings']['time_to_acknowledgement']['average_seconds'] === 30.0, 'Tempo de reconhecimento deve ser calculado em segundos a partir da criação.');
    issue6164Expect($indicators['alert_timings']['time_to_resolution']['average_seconds'] === 120.0, 'Tempo de resolução deve ser calculado em segundos a partir da criação.');

    // Explicitly exercise the no-update state without sleeping in CI.
    $pdo->prepare(
        'UPDATE device_patient_assignments SET started_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 SECOND)
         WHERE device_id = :device_id AND ended_at_utc IS NULL'
    )->execute(['device_id' => $deviceOne]);
    $pdo->prepare(
        'UPDATE devices SET communication_interval_seconds = 5 WHERE device_id = :device_id'
    )->execute(['device_id' => $deviceOne]);
    $pdo->prepare(
        'UPDATE telemetry_records SET received_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 10 SECOND)
         WHERE id IN (' . implode(',', array_map('intval', $createdTelemetryIds)) . ')'
    )->execute();
    $noUpdate = $assignmentRepository->findDevice($deviceOne);
    issue6164Expect($noUpdate['assignment']['communication_state'] === 'no_update', 'Leitura além do intervalo configurado deve gerar no_update.');

    $empty = $dashboardRepository->summary([], $from, $to);
    issue6164Expect($empty['patients']['with_read_grant'] === 0 && $empty['alerts']['created_in_period'] === 0 && $empty['alerts']['pending_current'] === 0, 'Escopo vazio deve retornar zeros sem revelar dados globais.');

    echo "OK: MariaDB 11.4 active 1:1 assignments, reassignment history, communication state, scoped dashboard and indicators.\n";
} finally {
    if ($createdAlertIds !== []) {
        $placeholders = implode(',', array_fill(0, count($createdAlertIds), '?'));
        $pdo->prepare('DELETE FROM alert_history WHERE alert_id IN (' . $placeholders . ')')->execute($createdAlertIds);
        $pdo->prepare('DELETE FROM alert_evidence WHERE alert_id IN (' . $placeholders . ')')->execute($createdAlertIds);
        $pdo->prepare('DELETE FROM alerts WHERE id IN (' . $placeholders . ')')->execute($createdAlertIds);
    }
    if ($createdTelemetryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($createdTelemetryIds), '?'));
        $pdo->prepare('DELETE FROM telemetry_records WHERE id IN (' . $placeholders . ')')->execute($createdTelemetryIds);
    }
    $pdo->prepare('DELETE FROM security_audit_events WHERE actor_id = :actor OR target_id IN (:one, :two)')->execute([
        'actor' => $grantorId,
        'one' => $deviceOne,
        'two' => $deviceTwo,
    ]);
    $pdo->prepare('DELETE FROM device_patient_assignments WHERE device_id IN (:one, :two, :three)')->execute([
        'one' => $deviceOne,
        'two' => $deviceTwo,
        'three' => $deviceThree,
    ]);
    $pdo->prepare('DELETE FROM devices WHERE device_id IN (:one, :two, :three)')->execute([
        'one' => $deviceOne,
        'two' => $deviceTwo,
        'three' => $deviceThree,
    ]);
    $pdo->prepare('DELETE FROM patients WHERE patient_id IN (:one, :two)')->execute([
        'one' => $patientOne,
        'two' => $patientTwo,
    ]);
    $pdo->prepare('DELETE FROM users WHERE user_id = :user_id')->execute(['user_id' => $grantorId]);
}
