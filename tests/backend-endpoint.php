<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Security\DeviceCredentialAuthenticatorInterface;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Telemetry\PersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryPersistenceException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function expectEndpoint(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class EndpointTestDeviceAuthenticator implements DeviceCredentialAuthenticatorInterface
{
    public function authorize(Request $request, string $deviceId, string $patientId): bool
    {
        return $request->header('Authorization') === 'Bearer ' . str_repeat('a', 64)
            && $deviceId === 'smartband-01'
            && $patientId === 'pat-9921';
    }
}

final class InMemoryTelemetryRepository implements TelemetryRepositoryInterface
{
    /** @var list<array<string, mixed>> */
    public array $records = [];

    public function persist(array $record): string
    {
        $this->records[] = $record;

        return (string) count($this->records);
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

final class UnavailableTelemetryRepository implements TelemetryRepositoryInterface
{
    public function persist(array $record): string
    {
        throw new PersistenceUnavailableException('safe test failure');
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

final class FailedTelemetryRepository implements TelemetryRepositoryInterface
{
    public function persist(array $record): string
    {
        throw new TelemetryPersistenceException('safe test failure');
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

$repository = new InMemoryTelemetryRepository();
$testDeviceAuthenticator = new EndpointTestDeviceAuthenticator();
$application = new Application(telemetryRepository: $repository, deviceAuthenticator: $testDeviceAuthenticator);
$validPayloads = [
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'spo2',
        'value' => 98,
        'unit' => '%',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'heart_rate',
        'value' => 85,
        'unit' => 'bpm',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'temperature',
        'value' => 36.5,
        'unit' => '°C',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'blood_pressure',
        'value' => [
            'systolic' => 120,
            'diastolic' => 80,
        ],
        'unit' => 'mmHg',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'fall_sensor',
        'value' => true,
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'panic_button',
        'value' => false,
        'timestamp' => '2026-11-17T14:48:29.753-03:00',
    ],
];
$jsonHeaders = [
    'Content-Type' => 'application/json; charset=utf-8',
    'Authorization' => 'Bearer ' . str_repeat('a', 64),
];
$tests = 0;

// Every SC-TELEMETRY metric is persisted only after validation and commit.
foreach ($validPayloads as $index => $payload) {
    $response = $application->handle(
        new Request(
            'POST',
            '/api/v1/telemetry',
            json_encode($payload, JSON_THROW_ON_ERROR),
            $jsonHeaders
        )
    );
    $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);

    expectEndpoint($response->statusCode() === 201, 'Métrica válida deve retornar HTTP 201: ' . $payload['metric']);
    expectEndpoint(($body['status'] ?? null) === 'created', 'Resposta deve indicar criação persistida.');
    expectEndpoint(($body['persisted'] ?? null) === true, 'Resposta só pode afirmar persistência após commit.');
    expectEndpoint(($body['record_id'] ?? null) === (string) ($index + 1), 'Resposta deve incluir o identificador persistido.');

    if ($index === 0) {
        expectEndpoint(
            $response->header('Content-Type') === 'application/json; charset=utf-8',
            'Resposta deve ser JSON UTF-8.'
        );
        expectEndpoint(
            is_string($body['received_at'] ?? null)
                && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $body['received_at']) === 1,
            'Resposta deve incluir received_at UTC com microssegundos.'
        );
    }

    $stored = $repository->records[$index];
    expectEndpoint(
        $stored['measured_at_utc'] === '2026-11-17 17:48:29.753000',
        'Timestamp da medição deve ser normalizado para UTC e preservar microssegundos.'
    );
    expectEndpoint(
        $stored['received_at_utc'] === str_replace(['T', 'Z'], [' ', ''], $body['received_at']),
        'Timestamp de recebimento persistido deve ser o mesmo informado na resposta.'
    );

    $decodedValue = json_decode($stored['value_json'], false, 512, JSON_THROW_ON_ERROR);
    expectEndpoint(
        get_debug_type($decodedValue) === match ($payload['metric']) {
            'spo2', 'heart_rate' => 'int',
            'temperature' => 'float',
            'blood_pressure' => 'stdClass',
            'fall_sensor', 'panic_button' => 'bool',
        },
        'value_json deve preservar o tipo JSON da métrica ' . $payload['metric']
    );
    if (in_array($payload['metric'], ['fall_sensor', 'panic_button'], true)) {
        expectEndpoint($stored['unit'] === null, 'Eventos não devem persistir unidade.');
    }

    $tests++;
}

// Missing or unsupported Content-Type is rejected before processing the body.
$validJson = json_encode($validPayloads[0], JSON_THROW_ON_ERROR);
$missingContentTypeResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson)
);
expectEndpoint($missingContentTypeResponse->statusCode() === 415, 'Content-Type ausente deve retornar HTTP 415.');
$tests++;

$unsupportedContentTypeResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, ['Content-Type' => 'text/plain'])
);
expectEndpoint($unsupportedContentTypeResponse->statusCode() === 415, 'Content-Type não suportado deve retornar HTTP 415.');
$tests++;

// Malformed JSON and non-object JSON roots are transport/envelope errors.
$malformedJsonResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', '{"schema_version":', $jsonHeaders)
);
$malformedJsonBody = json_decode($malformedJsonResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($malformedJsonResponse->statusCode() === 400, 'JSON malformado deve retornar HTTP 400.');
expectEndpoint(($malformedJsonBody['error']['code'] ?? null) === 'invalid_json', 'JSON malformado deve ter código invalid_json.');
$tests++;

$arrayRootResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', '[]', $jsonHeaders)
);
$arrayRootBody = json_decode($arrayRootResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($arrayRootResponse->statusCode() === 400, 'Raiz JSON que não seja objeto deve retornar HTTP 400.');
expectEndpoint(($arrayRootBody['error']['code'] ?? null) === 'invalid_payload', 'Raiz JSON inválida deve ter código invalid_payload.');
$tests++;

// Invalid telemetry is never passed to the repository.
$countBeforeInvalid = count($repository->records);
$invalidPayload = $validPayloads[0];
unset($invalidPayload['patient_id']);
$invalidResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', json_encode($invalidPayload, JSON_THROW_ON_ERROR), $jsonHeaders)
);
$invalidBody = json_decode($invalidResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($invalidResponse->statusCode() === 422, 'Mensagem incompatível com o contrato deve retornar HTTP 422.');
expectEndpoint(($invalidBody['error']['code'] ?? null) === 'telemetry_validation_failed', 'Erro de validação deve ser padronizado.');
expectEndpoint(
    is_array($invalidBody['error']['details'] ?? null)
        && ($invalidBody['error']['details'][0]['field'] ?? null) === 'patient_id',
    'Resposta de validação deve apresentar detalhes estruturados.'
);
expectEndpoint(
    count($repository->records) === $countBeforeInvalid,
    'Payload inválido não pode chegar ao repositório.'
);
$tests++;

// Device identity is independent from the JSON device_id and is required before persistence.
$countBeforeUnauthenticated = count($repository->records);
$unauthenticatedResponse = $application->handle(new Request(
    'POST', '/api/v1/telemetry', $validJson, ['Content-Type' => 'application/json']
));
$unauthenticatedBody = json_decode($unauthenticatedResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($unauthenticatedResponse->statusCode() === 401, 'POST de telemetria sem Bearer válido deve retornar HTTP 401.');
expectEndpoint(($unauthenticatedBody['error']['code'] ?? null) === 'device_authentication_required', 'A negação do dispositivo deve ter código padronizado.');
expectEndpoint(count($repository->records) === $countBeforeUnauthenticated, 'Dispositivo sem credencial não pode persistir telemetria.');
$tests++;

// Database outages and write failures must never be reported as successful persistence.
$unavailableApp = new Application(telemetryRepository: new UnavailableTelemetryRepository(), deviceAuthenticator: $testDeviceAuthenticator);
$unavailableResponse = $unavailableApp->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, $jsonHeaders)
);
$unavailableBody = json_decode($unavailableResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($unavailableResponse->statusCode() === 503, 'Banco indisponível deve retornar HTTP 503.');
expectEndpoint(($unavailableBody['error']['code'] ?? null) === 'persistence_unavailable', 'Falha de conexão deve ter código seguro.');
expectEndpoint(!str_contains($unavailableResponse->body(), 'safe test failure'), 'Resposta não deve expor detalhes internos.');
$tests++;

$failedApp = new Application(telemetryRepository: new FailedTelemetryRepository(), deviceAuthenticator: $testDeviceAuthenticator);
$failedResponse = $failedApp->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, $jsonHeaders)
);
$failedBody = json_decode($failedResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($failedResponse->statusCode() === 500, 'Falha de gravação/commit deve retornar HTTP 500.');
expectEndpoint(($failedBody['error']['code'] ?? null) === 'persistence_failed', 'Falha de gravação deve ter código próprio.');
expectEndpoint(($failedBody['persisted'] ?? false) === false, 'Falha nunca deve afirmar persistência.');
expectEndpoint(!str_contains($failedResponse->body(), 'safe test failure'), 'Resposta não deve expor detalhes internos.');
$tests++;

// A known path with another method returns 405 and declares its allowed method.
$wrongMethodResponse = $application->handle(
    new Request('PUT', '/api/v1/telemetry')
);
$wrongMethodBody = json_decode($wrongMethodResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($wrongMethodResponse->statusCode() === 405, 'Método não permitido deve retornar HTTP 405.');
expectEndpoint(($wrongMethodBody['error']['code'] ?? null) === 'method_not_allowed', 'Erro de método deve ser padronizado.');
expectEndpoint($wrongMethodResponse->header('Allow') === 'GET, POST', 'Resposta 405 deve informar GET e POST permitidos.');
$tests++;

// Unknown paths remain 404.
$notFoundResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry-inexistente', $validJson, $jsonHeaders)
);
expectEndpoint($notFoundResponse->statusCode() === 404, 'Caminho inexistente deve retornar HTTP 404.');
$tests++;

echo 'OK: ' . $tests . " cenários do endpoint de telemetria.\n";
