<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function expectHttpPdoIntegration(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = PdoConnectionFactory::fromEnvironment();
$suffix = bin2hex(random_bytes(6));
$patientId = 'qa-http-pdo-' . $suffix;
$deviceId = 'qa-http-smartband-' . $suffix;
$grantorId = 'qa-http-admin-' . $suffix;
$deviceToken = bin2hex(random_bytes(32));
$payload = [
    'schema_version' => '1.0',
    'device_id' => $deviceId,
    'patient_id' => $patientId,
    'metric' => 'spo2',
    'value' => 97.5,
    'unit' => '%',
    'timestamp' => '2026-11-29T15:00:00.123456-03:00',
];

$repository = new PdoTelemetryRepository(static fn (): \PDO => $pdo);
$application = new Application(telemetryRepository: $repository);
$request = new Request(
    'POST',
    '/api/v1/telemetry',
    json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'Authorization' => 'Bearer ' . $deviceToken,
        'Idempotency-Key' => 'qa-http-pdo-' . $suffix,
    ]
);

$recordId = null;

try {
    $pdo->prepare(
        'INSERT INTO patients (patient_id, display_name, status, created_at, updated_at)
         VALUES (:patient_id, :display_name, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    )->execute(['patient_id' => $patientId, 'display_name' => 'QA patient ' . $suffix]);
    $pdo->prepare(
        'INSERT INTO users (user_id, login_identifier, display_name, password_hash, role, status, created_at_utc, updated_at_utc)
         VALUES (:user_id, :login_identifier, :display_name, :password_hash, \'administrator\', \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    )->execute([
        'user_id' => $grantorId,
        'login_identifier' => $grantorId,
        'display_name' => 'QA Device Grantor',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $pdo->prepare(
        'INSERT INTO devices (device_id, display_name, status, created_at_utc, updated_at_utc)
         VALUES (:device_id, :display_name, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    )->execute(['device_id' => $deviceId, 'display_name' => 'QA SmartBand']);
    $credential = $pdo->prepare(
        'INSERT INTO device_credentials (device_id, token_hash, label, created_at_utc, expires_at_utc)
         VALUES (:device_id, :token_hash, \'qa-http\', UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 DAY))'
    );
    $credential->bindValue(':device_id', $deviceId, PDO::PARAM_STR);
    $credential->bindValue(':token_hash', hash('sha256', $deviceToken, true), PDO::PARAM_LOB);
    $credential->execute();
    $pdo->prepare(
        'INSERT INTO device_patient_assignments (device_id, patient_id, assigned_by_user_id, started_at_utc)
         VALUES (:device_id, :patient_id, :grantor_id, UTC_TIMESTAMP(6))'
    )->execute(['device_id' => $deviceId, 'patient_id' => $patientId, 'grantor_id' => $grantorId]);

    $response = $application->handle($request);
    $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);

    expectHttpPdoIntegration($response->statusCode() === 201, 'Aplicação com PDO real deve responder HTTP 201.');
    expectHttpPdoIntegration(($body['persisted'] ?? false) === true, 'Resposta deve confirmar persistência após commit.');
    expectHttpPdoIntegration(
        is_string($body['record_id'] ?? null) && preg_match('/\A[1-9][0-9]*\z/', $body['record_id']) === 1,
        'Resposta deve conter record_id decimal retornado pelo MariaDB.'
    );
    expectHttpPdoIntegration(
        is_string($body['received_at'] ?? null)
            && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $body['received_at']) === 1,
        'Resposta deve conter received_at em UTC com microssegundos.'
    );

    $recordId = $body['record_id'];

    expectHttpPdoIntegration(($body['replayed'] ?? true) === false, 'Primeiro envio não pode ser replay.');
    $retryResponse = $application->handle($request);
    $retryBody = json_decode($retryResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHttpPdoIntegration($retryResponse->statusCode() === 200, 'Retry do mesmo evento deve retornar HTTP 200.');
    expectHttpPdoIntegration(($retryBody['replayed'] ?? false) === true, 'Retry deve indicar replayed=true.');
    expectHttpPdoIntegration(($retryBody['record_id'] ?? null) === $recordId, 'Retry deve devolver o record_id original.');
    expectHttpPdoIntegration(($retryBody['received_at'] ?? null) === ($body['received_at'] ?? null), 'Retry deve devolver received_at original.');

    $changedPayload = $payload;
    $changedPayload['value'] = 96.5;
    $conflictRequest = new Request(
        'POST',
        '/api/v1/telemetry',
        json_encode($changedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $deviceToken,
            'Idempotency-Key' => 'qa-http-pdo-' . $suffix,
        ]
    );
    $conflictResponse = $application->handle($conflictRequest);
    $conflictBody = json_decode($conflictResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHttpPdoIntegration($conflictResponse->statusCode() === 409, 'Mesma chave com payload diferente deve retornar HTTP 409.');
    expectHttpPdoIntegration(($conflictBody['error']['code'] ?? null) === 'idempotency_key_conflict', 'Conflito deve usar código estável.');

    $count = $pdo->prepare('SELECT COUNT(*) FROM telemetry_records WHERE device_id = :device_id');
    $count->execute(['device_id' => $deviceId]);
    expectHttpPdoIntegration((int) $count->fetchColumn() === 1, 'Retries não podem criar medições duplicadas.');

    $query = $pdo->prepare(
        'SELECT id, schema_version, device_id, patient_id, metric,
                value_json, unit, measured_at_utc, received_at_utc
         FROM telemetry_records
         WHERE id = :id'
    );
    $query->execute(['id' => $recordId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    expectHttpPdoIntegration(is_array($row), 'A linha indicada por record_id deve existir no MariaDB.');
    expectHttpPdoIntegration((string) $row['id'] === $recordId, 'ID retornado deve corresponder ao registro consultado.');
    expectHttpPdoIntegration($row['schema_version'] === '1.0', 'Schema version persistida deve ser preservada.');
    expectHttpPdoIntegration($row['device_id'] === $payload['device_id'], 'device_id persistido deve corresponder à requisição.');
    expectHttpPdoIntegration($row['patient_id'] === $patientId, 'patient_id persistido deve corresponder à requisição.');
    expectHttpPdoIntegration($row['metric'] === 'spo2' && $row['unit'] === '%', 'Métrica e unidade devem ser persistidas.');
    expectHttpPdoIntegration(
        (float) json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR) === 97.5,
        'Valor JSON persistido deve preservar o decimal enviado.'
    );
    expectHttpPdoIntegration(
        $row['measured_at_utc'] === '2026-11-29 18:00:00.123456',
        'Timestamp com offset -03:00 deve ser convertido para UTC e preservar microssegundos.'
    );
    expectHttpPdoIntegration(
        $row['received_at_utc'] === str_replace(['T', 'Z'], [' ', ''], $body['received_at'])
            && $row['received_at_utc'] !== $row['measured_at_utc'],
        'Horário de recebimento deve corresponder à resposta e permanecer separado do horário da medição.'
    );

    echo "OK: HTTP 201 -> Application -> PDO -> MariaDB; record_id {$recordId} localizado e conferido.\n";
} finally {
    $pdo->prepare('DELETE FROM telemetry_idempotency_keys WHERE device_id = :device_id')->execute(['device_id' => $deviceId]);
    if (is_string($recordId)) {
        $delete = $pdo->prepare('DELETE FROM telemetry_records WHERE id = :id');
        $delete->execute(['id' => $recordId]);
    }
    $pdo->prepare('DELETE FROM device_patient_assignments WHERE device_id = :device_id')->execute(['device_id' => $deviceId]);
    $pdo->prepare('DELETE FROM device_credentials WHERE device_id = :device_id')->execute(['device_id' => $deviceId]);
    $pdo->prepare('DELETE FROM security_audit_events WHERE target_id = :target_device_id OR actor_id = :actor_device_id')->execute(['target_device_id' => $deviceId, 'actor_device_id' => $deviceId]);
    $pdo->prepare('DELETE FROM devices WHERE device_id = :device_id')->execute(['device_id' => $deviceId]);
    $pdo->prepare('DELETE FROM patients WHERE patient_id = :patient_id')->execute(['patient_id' => $patientId]);
    $pdo->prepare('DELETE FROM users WHERE user_id = :user_id')->execute(['user_id' => $grantorId]);
}
