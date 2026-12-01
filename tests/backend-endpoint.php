<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Security\DeviceCredentialAuthenticatorInterface;
use SaudeConectada\Backend\Security\RateLimiterInterface;
use SaudeConectada\Backend\Persistence\Telemetry\IdempotentTelemetryRepositoryInterface;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryIdempotencyConflictException;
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

final class EndpointTestRateLimiter implements RateLimiterInterface
{
    public bool $allowed = true;
    public function consume(string $bucket, string $subject, int $maximumAttempts, int $windowSeconds, int $blockSeconds): bool { return $this->allowed; }
}

final class InMemoryTelemetryRepository implements IdempotentTelemetryRepositoryInterface
{
    /** @var list<array<string, mixed>> */
    public array $records = [];
    private array $idempotency = [];

    public function persistIdempotently(array $record, string $idempotencyKey, string $requestHash, int $ttlSeconds): array
    {
        $index = $record['device_id'] . ':' . $idempotencyKey;
        if (isset($this->idempotency[$index])) {
            $existing = $this->idempotency[$index];
            if (!hash_equals($existing['hash'], $requestHash)) throw new TelemetryIdempotencyConflictException('conflict');
            return ['record_id' => $existing['record_id'], 'received_at' => $existing['received_at'], 'replayed' => true];
        }
        $id = $this->persist($record);
        $receivedAt = str_replace(' ', 'T', $record['received_at_utc']) . 'Z';
        $this->idempotency[$index] = ['hash' => $requestHash, 'record_id' => $id, 'received_at' => $receivedAt];
        return ['record_id' => $id, 'received_at' => $receivedAt, 'replayed' => false];
    }

    public function persist(array $record): string
    {
        $this->records[] = $record;

        return (string) count($this->records);
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, ?string $deviceId, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

final class UnavailableTelemetryRepository implements IdempotentTelemetryRepositoryInterface
{
    public function persistIdempotently(array $record, string $idempotencyKey, string $requestHash, int $ttlSeconds): array
    {
        return ['record_id' => $this->persist($record), 'received_at' => str_replace(' ', 'T', $record['received_at_utc']) . 'Z', 'replayed' => false];
    }

    public function persist(array $record): string
    {
        throw new PersistenceUnavailableException('safe test failure');
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, ?string $deviceId, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

final class FailedTelemetryRepository implements IdempotentTelemetryRepositoryInterface
{
    public function persistIdempotently(array $record, string $idempotencyKey, string $requestHash, int $ttlSeconds): array
    {
        return ['record_id' => $this->persist($record), 'received_at' => str_replace(' ', 'T', $record['received_at_utc']) . 'Z', 'replayed' => false];
    }

    public function persist(array $record): string
    {
        throw new TelemetryPersistenceException('safe test failure');
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, ?string $deviceId, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

$repository = new InMemoryTelemetryRepository();
$testDeviceAuthenticator = new EndpointTestDeviceAuthenticator();
$testRateLimiter = new EndpointTestRateLimiter();
$application = new Application(telemetryRepository: $repository, deviceAuthenticator: $testDeviceAuthenticator, rateLimiter: $testRateLimiter);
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
            array_merge($jsonHeaders, ['Idempotency-Key' => 'endpoint-metric-' . str_pad((string) $index, 8, '0', STR_PAD_LEFT)])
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
    'POST', '/api/v1/telemetry', $validJson, ['Content-Type' => 'application/json', 'Idempotency-Key' => 'endpoint-unauthenticated-0001']
));
$unauthenticatedBody = json_decode($unauthenticatedResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($unauthenticatedResponse->statusCode() === 401, 'POST de telemetria sem Bearer válido deve retornar HTTP 401.');
expectEndpoint(($unauthenticatedBody['error']['code'] ?? null) === 'device_authentication_required', 'A negação do dispositivo deve ter código padronizado.');
expectEndpoint(count($repository->records) === $countBeforeUnauthenticated, 'Dispositivo sem credencial não pode persistir telemetria.');
$tests++;

// Retrying the same event returns the original record; reusing the key for changed content conflicts.
$firstKey = 'endpoint-metric-00000000';
$beforeRetry = count($repository->records);
$retry = $application->handle(new Request('POST', '/api/v1/telemetry', $validJson, array_merge($jsonHeaders, ['Idempotency-Key' => $firstKey])));
$retryBody = json_decode($retry->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($retry->statusCode() === 200 && ($retryBody['replayed'] ?? false) === true, 'Retry idempotente deve retornar HTTP 200 e replayed=true.');
expectEndpoint(($retryBody['record_id'] ?? null) === '1' && count($repository->records) === $beforeRetry, 'Retry não deve criar outro registro.');

$changed = $validPayloads[0];
$changed['value'] = 91;
$conflict = $application->handle(new Request('POST', '/api/v1/telemetry', json_encode($changed, JSON_THROW_ON_ERROR), array_merge($jsonHeaders, ['Idempotency-Key' => $firstKey])));
expectEndpoint($conflict->statusCode() === 409, 'Mesma chave e conteúdo diferente devem retornar HTTP 409.');
$missingKey = $application->handle(new Request('POST', '/api/v1/telemetry', $validJson, $jsonHeaders));
expectEndpoint($missingKey->statusCode() === 400, 'Idempotency-Key é obrigatório.');
$testRateLimiter->allowed = false;
$limited = $application->handle(new Request('POST', '/api/v1/telemetry', $validJson, array_merge($jsonHeaders, ['Idempotency-Key' => 'endpoint-rate-limit-0001'])));
expectEndpoint($limited->statusCode() === 429 && $limited->header('Retry-After') === '60', 'Rate limit de dispositivo deve retornar 429 e Retry-After.');
$testRateLimiter->allowed = true;
$future = $validPayloads[0];
$future['timestamp'] = gmdate('Y-m-d\\TH:i:s\\Z', time() + 600);
$futureResponse = $application->handle(new Request('POST', '/api/v1/telemetry', json_encode($future, JSON_THROW_ON_ERROR), array_merge($jsonHeaders, ['Idempotency-Key' => 'endpoint-future-clock-0001'])));
$futureBody = json_decode($futureResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($futureResponse->statusCode() === 422 && ($futureBody['error']['reason'] ?? null) === 'timestamp_too_far_in_future', 'Timestamp futuro além de cinco minutos deve ser recusado.');

// Database outages and write failures must never be reported as successful persistence.
$unavailableApp = new Application(telemetryRepository: new UnavailableTelemetryRepository(), deviceAuthenticator: $testDeviceAuthenticator, rateLimiter: $testRateLimiter);
$unavailableResponse = $unavailableApp->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, array_merge($jsonHeaders, ['Idempotency-Key' => 'endpoint-unavailable-0001']))
);
$unavailableBody = json_decode($unavailableResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($unavailableResponse->statusCode() === 503, 'Banco indisponível deve retornar HTTP 503.');
expectEndpoint(($unavailableBody['error']['code'] ?? null) === 'persistence_unavailable', 'Falha de conexão deve ter código seguro.');
expectEndpoint(!str_contains($unavailableResponse->body(), 'safe test failure'), 'Resposta não deve expor detalhes internos.');
$tests++;

$failedApp = new Application(telemetryRepository: new FailedTelemetryRepository(), deviceAuthenticator: $testDeviceAuthenticator, rateLimiter: $testRateLimiter);
$failedResponse = $failedApp->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, array_merge($jsonHeaders, ['Idempotency-Key' => 'endpoint-failed-0001']))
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
