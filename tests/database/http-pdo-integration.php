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
$patientId = 'qa-http-pdo-' . bin2hex(random_bytes(6));
$payload = [
    'schema_version' => '1.0',
    'device_id' => 'qa-http-smartband',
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
    ]
);

$recordId = null;

try {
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
    if (is_string($recordId)) {
        $delete = $pdo->prepare('DELETE FROM telemetry_records WHERE id = :id');
        $delete->execute(['id' => $recordId]);
    }
}
