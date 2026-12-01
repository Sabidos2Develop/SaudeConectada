<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function expectHistoryIntegration(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = PdoConnectionFactory::fromEnvironment();
$token = bin2hex(random_bytes(5));
$deviceId = 'qa-history-' . $token;
$patientId = 'qa-patient-' . $token;
$otherPatientId = 'qa-other-' . $token;
$emptyPatientId = 'qa-no-record-' . $token;
$userId = 'qa-history-user-' . $token;
$grantorId = 'qa-history-admin-' . $token;
$sessionToken = bin2hex(random_bytes(32));
$repository = new PdoTelemetryRepository(
    static fn (): PDO => PdoConnectionFactory::fromEnvironment()
);
$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$receivedAt = $nowUtc->format('Y-m-d H:i:s.u');
$measuredAt = '2026-11-17 17:48:29.753000';
$insertedIds = [];

try {
    foreach ([
        [$userId, 'QA History User', 'health_professional'],
        [$grantorId, 'QA History Admin', 'administrator'],
    ] as [$id, $name, $role]) {
        $pdo->prepare(
            'INSERT INTO users (user_id, login_identifier, display_name, password_hash, role, status, created_at_utc, updated_at_utc)
             VALUES (:user_id, :login_identifier, :display_name, :password_hash, :role, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([
            'user_id' => $id,
            'login_identifier' => $id,
            'display_name' => $name,
            'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            'role' => $role,
        ]);
    }
    $session = $pdo->prepare(
        'INSERT INTO user_sessions
            (session_token_hash, user_id, created_at_utc, last_activity_at_utc, idle_expires_at_utc, absolute_expires_at_utc)
         VALUES (:token_hash, :user_id, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6),
            DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 30 MINUTE), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 12 HOUR))'
    );
    $session->bindValue(':token_hash', hash('sha256', $sessionToken, true), PDO::PARAM_LOB);
    $session->bindValue(':user_id', $userId, PDO::PARAM_STR);
    $session->execute();
    $grant = $pdo->prepare(
        'INSERT INTO user_patient_access
            (user_id, patient_id, can_read, can_review_alerts, can_manage_patient, is_active,
             granted_by_user_id, created_at_utc, updated_at_utc)
         VALUES (:user_id, :patient_id, 1, 0, 0, 1, :grantor, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    foreach ([$patientId, $emptyPatientId] as $grantedPatientId) {
        $grant->execute(['user_id' => $userId, 'patient_id' => $grantedPatientId, 'grantor' => $grantorId]);
    }

    $fixtures = [
        [
            'metric' => 'spo2',
            'value_json' => '98',
            'unit' => '%',
            'patient_id' => $patientId,
            'measured_at_utc' => $measuredAt,
        ],
        [
            'metric' => 'blood_pressure',
            'value_json' => '{"systolic":120,"diastolic":80}',
            'unit' => 'mmHg',
            'patient_id' => $patientId,
            'device_id' => 'qa-history-device-other-' . $token,
            'measured_at_utc' => $measuredAt,
        ],
        [
            'metric' => 'panic_button',
            'value_json' => 'true',
            'unit' => null,
            'patient_id' => $patientId,
            'measured_at_utc' => $measuredAt,
        ],
        [
            'metric' => 'spo2',
            'value_json' => '71',
            'unit' => '%',
            'patient_id' => $otherPatientId,
            'measured_at_utc' => $measuredAt,
        ],
        [
            'metric' => 'spo2',
            'value_json' => '90',
            'unit' => '%',
            'patient_id' => $patientId,
            'measured_at_utc' => '2026-12-01 00:00:00.000000',
        ],
    ];

    foreach ($fixtures as $fixture) {
        $insertedIds[] = $repository->persist([
            'schema_version' => '1.0',
            'device_id' => $fixture['device_id'] ?? $deviceId,
            'patient_id' => $fixture['patient_id'],
            'metric' => $fixture['metric'],
            'value_json' => $fixture['value_json'],
            'unit' => $fixture['unit'],
            'measured_at_utc' => $fixture['measured_at_utc'],
            'received_at_utc' => $receivedAt,
        ]);
    }

    $application = new Application(telemetryRepository: $repository);
    $baseParameters = [
        'patient_id' => $patientId,
        'from' => '2026-11-01T00:00:00Z',
        'to' => '2026-12-01T00:00:00Z',
    ];
    $makeRequest = static fn (array $parameters): Request => new Request(
        'GET',
        '/api/v1/telemetry?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
        '',
        ['Cookie' => 'SC_SESSION=' . $sessionToken]
    );

    $firstPage = $application->handle($makeRequest($baseParameters + ['per_page' => 2]));
    $firstBody = json_decode($firstPage->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration($firstPage->statusCode() === 200, 'Consulta real deve retornar HTTP 200.');
    expectHistoryIntegration(
        array_column($firstBody['data'], 'id') === [$insertedIds[2], $insertedIds[1]],
        'Ordenação real deve desempatar timestamp por id DESC e manter IDs como strings.'
    );
    expectHistoryIntegration(
        $firstBody['pagination'] === ['page' => 1, 'per_page' => 2, 'total' => 3, 'total_pages' => 2],
        'COUNT e SELECT devem usar os mesmos filtros e o limite to deve ser exclusivo.'
    );
    expectHistoryIntegration($firstBody['data'][0]['value'] === true, 'Evento recuperado deve preservar booleano.');
    expectHistoryIntegration(
        $firstBody['data'][1]['value'] === ['systolic' => 120, 'diastolic' => 80],
        'Pressão arterial recuperada deve permanecer objeto composto.'
    );
    expectHistoryIntegration(
        $firstBody['data'][1]['measured_at'] === '2026-11-17T17:48:29.753000Z',
        'Timestamp medido deve ser serializado em UTC com seis casas.'
    );
    expectHistoryIntegration(
        $firstBody['data'][1]['received_at'] === $nowUtc->format('Y-m-d\TH:i:s.u\Z'),
        'Timestamp de recebimento deve ser recuperado separadamente.'
    );

    $secondPageParameters = $baseParameters + ['page' => 2, 'per_page' => 2];
    $secondPage = $application->handle($makeRequest($secondPageParameters));
    $secondBody = json_decode($secondPage->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration(
        array_column($secondBody['data'], 'id') === [$insertedIds[0]],
        'Página seguinte deve recuperar o próximo registro sem repetir a página anterior.'
    );

    $deviceParameters = $baseParameters + ['device_id' => $deviceId];
    $deviceResponse = $application->handle($makeRequest($deviceParameters));
    $deviceBody = json_decode($deviceResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration($deviceResponse->statusCode() === 200, 'Filtro real por device_id deve retornar HTTP 200.');
    expectHistoryIntegration(
        array_column($deviceBody['data'], 'id') === [$insertedIds[2], $insertedIds[0]],
        'SELECT deve retornar somente registros do paciente e dispositivo filtrados, excluindo outro dispositivo, outro paciente e registros fora do período.'
    );
    expectHistoryIntegration(
        $deviceBody['pagination']['total'] === 2,
        'COUNT real deve considerar device_id junto aos demais filtros.'
    );

    $metricParameters = $baseParameters + ['metric' => 'spo2'];
    $metricResponse = $application->handle($makeRequest($metricParameters));
    $metricBody = json_decode($metricResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration(
        array_column($metricBody['data'], 'id') === [$insertedIds[0]],
        'Filtro por métrica deve retornar somente os registros da métrica solicitada.'
    );
    expectHistoryIntegration($metricBody['data'][0]['value'] === 98, 'Métrica numérica deve preservar tipo number.');

    $explainPatient = $pdo->prepare(
        'EXPLAIN SELECT id FROM telemetry_records
         WHERE patient_id = :patient_id
           AND measured_at_utc >= :from_utc
           AND measured_at_utc < :to_utc
         ORDER BY measured_at_utc DESC, id DESC
         LIMIT 20'
    );
    $explainPatient->execute([
        ':patient_id' => $patientId,
        ':from_utc' => '2026-11-01 00:00:00.000000',
        ':to_utc' => '2026-12-01 00:00:00.000000',
    ]);
    $patientPlan = $explainPatient->fetch(PDO::FETCH_ASSOC);
    $patientPossibleKeys = array_map(
        'trim',
        explode(',', (string) ($patientPlan['possible_keys'] ?? ''))
    );
    expectHistoryIntegration(
        in_array('idx_telemetry_patient_time_id', $patientPossibleKeys, true),
        'EXPLAIN deve identificar o índice de paciente/período/id para a consulta sem métrica.'
    );

    $explainMetric = $pdo->prepare(
        'EXPLAIN SELECT id FROM telemetry_records
         WHERE patient_id = :patient_id
           AND metric = :metric
           AND measured_at_utc >= :from_utc
           AND measured_at_utc < :to_utc
         ORDER BY measured_at_utc DESC, id DESC
         LIMIT 20'
    );
    $explainMetric->execute([
        ':patient_id' => $patientId,
        ':metric' => 'spo2',
        ':from_utc' => '2026-11-01 00:00:00.000000',
        ':to_utc' => '2026-12-01 00:00:00.000000',
    ]);
    $metricPlan = $explainMetric->fetch(PDO::FETCH_ASSOC);
    $metricPossibleKeys = array_map(
        'trim',
        explode(',', (string) ($metricPlan['possible_keys'] ?? ''))
    );
    expectHistoryIntegration(
        in_array('idx_telemetry_patient_metric_time_id', $metricPossibleKeys, true),
        'EXPLAIN deve identificar o índice de paciente/métrica/período/id para a consulta filtrada por métrica.'
    );

    $injectionParameters = $baseParameters;
    $injectionParameters['patient_id'] = "' OR 1=1 --";
    $injectionResponse = $application->handle($makeRequest($injectionParameters));
    $injectionBody = json_decode($injectionResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration($injectionResponse->statusCode() === 403, 'Identificador arbitrário/SQL-like sem concessão deve ser negado antes da consulta.');

    $otherPatientParameters = $baseParameters;
    $otherPatientParameters['patient_id'] = $otherPatientId;
    $otherPatientResponse = $application->handle($makeRequest($otherPatientParameters));
    $otherPatientBody = json_decode($otherPatientResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration(
        $otherPatientResponse->statusCode() === 403,
        'A consulta de outro paciente sem concessão deve retornar HTTP 403 sem revelar registros.'
    );

    $emptyParameters = $baseParameters;
    $emptyParameters['patient_id'] = $emptyPatientId;
    $emptyResponse = $application->handle($makeRequest($emptyParameters));
    $emptyBody = json_decode($emptyResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistoryIntegration($emptyResponse->statusCode() === 200, 'Histórico vazio deve retornar HTTP 200.');
    expectHistoryIntegration(
        $emptyBody['data'] === []
            && $emptyBody['pagination']['total'] === 0
            && $emptyBody['pagination']['total_pages'] === 0,
        'Histórico vazio deve apresentar data e paginação vazias.'
    );

    echo "OK: HTTP GET -> Application -> PDO -> MariaDB; filtros, paginação, BIGINT, tipos JSON, intervalo e SQL parametrizado validados.\n";
} finally {
    $cleanup = $pdo->prepare(
        'DELETE FROM telemetry_records
         WHERE device_id IN (:device_id, :other_device_id)'
    );
    $cleanup->execute([
        ':device_id' => $deviceId,
        ':other_device_id' => 'qa-history-device-other-' . $token,
    ]);
    $pdo->prepare('DELETE FROM user_patient_access WHERE user_id = :user_id')->execute(['user_id' => $userId]);
    $pdo->prepare('DELETE FROM user_sessions WHERE user_id = :user_id')->execute(['user_id' => $userId]);
    $pdo->prepare('DELETE FROM users WHERE user_id IN (:user_id, :grantor_id)')->execute([
        'user_id' => $userId,
        'grantor_id' => $grantorId,
    ]);
}
