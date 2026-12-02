<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Security\DeviceCredentialAuthenticatorInterface;
use SaudeConectada\Backend\Http\CorsPolicy;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use SaudeConectada\Backend\Persistence\Telemetry\IdempotentTelemetryRepositoryInterface;
use SaudeConectada\Backend\Security\RateLimiterInterface;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function expectCors(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class CorsTestAccessContext implements AlertAccessContextInterface
{
    public function authenticatedActorId(): ?string { return 'cors-test-user'; }
    public function canAccessPatient(string $patientId): bool { return $patientId === 'pat-9921'; }
    public function canReviewAlerts(string $patientId): bool { return false; }
}

final class CorsTestDeviceAuthenticator implements DeviceCredentialAuthenticatorInterface
{
    public function authorize(Request $request, string $deviceId, string $patientId): bool
    {
        return $request->header('Authorization') === 'Bearer ' . str_repeat('b', 64)
            && $deviceId === 'smartband-01' && $patientId === 'pat-9921';
    }
}

final class CorsTestRateLimiter implements RateLimiterInterface
{
    public function consume(string $bucket, string $subject, int $maximumAttempts, int $windowSeconds, int $blockSeconds): bool { return true; }
}

final class CorsTestTelemetryRepository implements IdempotentTelemetryRepositoryInterface
{
    private int $nextId = 1;

    public function persist(array $record): string
    {
        return (string) $this->nextId++;
    }

    public function persistIdempotently(array $record, string $idempotencyKey, string $requestHash, int $ttlSeconds): array
    {
        return ['record_id' => $this->persist($record), 'received_at' => str_replace(' ', 'T', $record['received_at_utc']) . 'Z', 'replayed' => false];
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, ?string $deviceId, int $limit, int $offset): array
    {
        return ['records' => [], 'total' => 0];
    }
}

$allowedOrigin = 'http://127.0.0.1:5500';
$repository = new CorsTestTelemetryRepository();
$deviceAuthenticator = new CorsTestDeviceAuthenticator();
$accessContext = new CorsTestAccessContext();
$rateLimiter = new CorsTestRateLimiter();
$application = new Application(new CorsPolicy([$allowedOrigin]), $repository, alertAccessContext: $accessContext, deviceAuthenticator: $deviceAuthenticator, rateLimiter: $rateLimiter);
$payload = [
    'schema_version' => '1.0',
    'device_id' => 'smartband-01',
    'patient_id' => 'pat-9921',
    'metric' => 'spo2',
    'value' => 98,
    'unit' => '%',
    'timestamp' => '2026-11-17T17:48:29.753Z',
];
$body = json_encode($payload, JSON_THROW_ON_ERROR);
$tests = 0;

// Browser preflight for the JSON POST.
$preflight = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'content-type, accept, authorization, idempotency-key',
    ]
));
expectCors($preflight->statusCode() === 204, 'Preflight permitido deve retornar HTTP 204.');
expectCors($preflight->body() === '', 'Resposta preflight não deve ter corpo.');
expectCors($preflight->header('Access-Control-Allow-Origin') === $allowedOrigin, 'Preflight deve autorizar a origem exata.');
expectCors($preflight->header('Access-Control-Allow-Methods') === 'GET, POST', 'Preflight deve informar GET e POST.');
expectCors($preflight->header('Access-Control-Allow-Headers') === 'Content-Type, Accept, Authorization, Idempotency-Key, X-CSRF-Token', 'Preflight deve informar os cabeçalhos permitidos.');
expectCors($preflight->header('Access-Control-Allow-Credentials') === 'true', 'CORS deve habilitar credenciais somente para origem permitida.');
expectCors($preflight->header('Access-Control-Max-Age') === '600', 'Preflight deve definir cache de curta duração.');
$tests++;

// Browser preflight for the GET history route.
$getPreflight = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'GET',
        'Access-Control-Request-Headers' => 'accept',
    ]
));
expectCors($getPreflight->statusCode() === 204, 'Preflight GET permitido deve retornar HTTP 204.');
expectCors($getPreflight->header('Access-Control-Allow-Methods') === 'GET, POST', 'Preflight deve declarar GET e POST.');
$tests++;

// Allowed browser GET receives CORS headers on the actual history response.
$allowedGet = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z',
    '',
    [
        'Origin' => $allowedOrigin,
        'Accept' => 'application/json',
    ]
));
expectCors($allowedGet->statusCode() === 200, 'GET válido de origem autorizada deve retornar HTTP 200.');
expectCors($allowedGet->header('Access-Control-Allow-Origin') === $allowedOrigin, 'Resposta GET deve autorizar a origem exata.');
expectCors($allowedGet->header('Vary') === 'Origin', 'Resposta GET deve variar pelo cabeçalho Origin.');
expectCors($allowedGet->header('Access-Control-Allow-Credentials') === 'true', 'Resposta CORS deve permitir credenciais para origem autorizada.');
$tests++;

// Allowed browser POST receives CORS headers on the actual API response.
$allowedPost = $application->handle(new Request(
    'POST',
    '/api/v1/telemetry',
    $body,
    [
        'Origin' => $allowedOrigin,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'Authorization' => 'Bearer ' . str_repeat('b', 64),
        'Idempotency-Key' => 'cors-browser-post-0001',
    ]
));
expectCors($allowedPost->statusCode() === 201, 'POST válido de origem autorizada deve retornar HTTP 201.');
expectCors($allowedPost->header('Access-Control-Allow-Origin') === $allowedOrigin, 'Resposta real deve autorizar a origem exata.');
expectCors($allowedPost->header('Vary') === 'Origin', 'Resposta real deve variar pelo cabeçalho Origin.');
$tests++;

// Allowed origins also receive CORS headers on validation errors.
$invalidPayload = $payload;
unset($invalidPayload['patient_id']);
$validationError = $application->handle(new Request(
    'POST',
    '/api/v1/telemetry',
    json_encode($invalidPayload, JSON_THROW_ON_ERROR),
    [
        'Origin' => $allowedOrigin,
        'Content-Type' => 'application/json',
    ]
));
expectCors($validationError->statusCode() === 422, 'Payload inválido deve continuar retornando HTTP 422.');
expectCors(
    $validationError->header('Access-Control-Allow-Origin') === $allowedOrigin,
    'Resposta 422 deve conter o cabeçalho CORS para origem permitida.'
);
$tests++;

// A preflight without Access-Control-Request-Method is rejected as malformed.
$missingRequestedMethod = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    ['Origin' => $allowedOrigin]
));
$missingRequestedMethodBody = json_decode($missingRequestedMethod->body(), true, 512, JSON_THROW_ON_ERROR);
expectCors($missingRequestedMethod->statusCode() === 400, 'Preflight sem método solicitado deve retornar HTTP 400.');
expectCors(
    ($missingRequestedMethodBody['error']['code'] ?? null) === 'invalid_cors_preflight',
    'Preflight sem método solicitado deve apresentar código de erro padronizado.'
);
$tests++;

// Disallowed origins are rejected and are never reflected in Access-Control-Allow-Origin.
$blockedOrigin = 'https://attacker.example';
$blockedPost = $application->handle(new Request(
    'POST',
    '/api/v1/telemetry',
    $body,
    [
        'Origin' => $blockedOrigin,
        'Content-Type' => 'application/json',
    ]
));
$blockedBody = json_decode($blockedPost->body(), true, 512, JSON_THROW_ON_ERROR);
expectCors($blockedPost->statusCode() === 403, 'Origem não autorizada deve retornar HTTP 403.');
expectCors($blockedPost->header('Access-Control-Allow-Origin') === null, 'Origem não autorizada não deve ser refletida.');
expectCors(($blockedBody['error']['code'] ?? null) === 'cors_origin_not_allowed', 'Erro de origem deve ser padronizado.');
$tests++;

// Unknown requested methods and headers are rejected during preflight.
$wrongMethod = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'DELETE',
    ]
));
expectCors($wrongMethod->statusCode() === 405, 'Método não permitido no preflight deve retornar HTTP 405.');
expectCors($wrongMethod->header('Allow') === 'GET, POST, OPTIONS', 'Preflight deve informar os métodos aceitos.');
$tests++;

$wrongHeader = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'content-type, x-unapproved-token',
    ]
));
$wrongHeaderBody = json_decode($wrongHeader->body(), true, 512, JSON_THROW_ON_ERROR);
expectCors($wrongHeader->statusCode() === 403, 'Cabeçalho não permitido deve retornar HTTP 403.');
expectCors(($wrongHeaderBody['error']['code'] ?? null) === 'cors_header_not_allowed', 'Erro de cabeçalho CORS deve ser padronizado.');
$tests++;

// A malformed preflight without Origin is rejected explicitly.
$missingOrigin = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    ['Access-Control-Request-Method' => 'POST']
));
expectCors($missingOrigin->statusCode() === 400, 'Preflight sem Origin deve retornar HTTP 400.');
$tests++;

// Non-browser clients without Origin keep the endpoint behavior.
$curlLikePost = $application->handle(new Request(
    'POST',
    '/api/v1/telemetry',
    $body,
    ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . str_repeat('b', 64), 'Idempotency-Key' => 'cors-curl-post-0001']
));
expectCors($curlLikePost->statusCode() === 201, 'POST sem Origin deve continuar funcionando.');
expectCors($curlLikePost->header('Access-Control-Allow-Origin') === null, 'Resposta sem Origin não deve incluir autorização CORS.');
$tests++;

// Environment configuration replaces the local development allowlist.
$previousOrigins = getenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS');
putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS=https://frontend.example.org');
$environmentApplication = new Application(CorsPolicy::fromEnvironment(), $repository, alertAccessContext: $accessContext, deviceAuthenticator: $deviceAuthenticator, rateLimiter: $rateLimiter);
$environmentResponse = $environmentApplication->handle(new Request(
    'POST',
    '/api/v1/telemetry',
    $body,
    [
        'Origin' => 'https://frontend.example.org',
        'Content-Type' => 'application/json',
        'Authorization' => 'Bearer ' . str_repeat('b', 64),
        'Idempotency-Key' => 'cors-environment-post-0001',
    ]
));
expectCors($environmentResponse->statusCode() === 201, 'Origem configurada por ambiente deve ser aceita.');
expectCors(
    $environmentResponse->header('Access-Control-Allow-Origin') === 'https://frontend.example.org',
    'Allowlist configurada por ambiente deve ser aplicada.'
);
if ($previousOrigins === false) {
    putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS');
} else {
    putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS=' . $previousOrigins);
}
$tests++;

// Wildcards are not accepted as allowlist origins.
$wildcardRejected = false;
try {
    new CorsPolicy(['https://*.example.org']);
} catch (InvalidArgumentException) {
    $wildcardRejected = true;
}
expectCors($wildcardRejected, 'Curingas não devem ser aceitos na allowlist.');
$tests++;

// The CORS policy does not alter unrelated routes.
$health = $application->handle(new Request(
    'GET',
    '/health',
    '',
    ['Origin' => $blockedOrigin]
));
expectCors($health->statusCode() === 200, 'CORS do endpoint de telemetria não deve alterar /health.');
$tests++;


// Patient CORS is explicit and grants PUT only to the patient collection endpoint.
$patientPreflight = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/patients',
    '',
    [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'PUT',
        'Access-Control-Request-Headers' => 'content-type',
    ]
));
expectCors($patientPreflight->statusCode() === 204, 'Preflight PUT de pacientes deve ser aceito para origem autorizada.');
expectCors(
    $patientPreflight->header('Access-Control-Allow-Methods') === 'GET, POST, PUT',
    'CORS de pacientes deve expor somente GET, POST e PUT.'
);
$tests++;

$telemetryPutPreflight = $application->handle(new Request(
    'OPTIONS',
    '/api/v1/telemetry',
    '',
    [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'PUT',
    ]
));
expectCors($telemetryPutPreflight->statusCode() === 405, 'PUT não deve ser liberado para telemetria.');
expectCors(
    $telemetryPutPreflight->header('Allow') === 'GET, POST, OPTIONS',
    'CORS de telemetria deve preservar os métodos anteriores.'
);
$tests++;

// Read-only routes consumed by the web application must be reachable from the browser:
// without the CORS header the browser reports a network error even for a 200/401 response.
foreach (['/api/v1/alert-rules', '/api/v1/audit-events'] as $browserRoute) {
    $browserGet = $application->handle(new Request('GET', $browserRoute, '', ['Origin' => $allowedOrigin]));
    expectCors(
        $browserGet->header('Access-Control-Allow-Origin') === $allowedOrigin,
        'Resposta de ' . $browserRoute . ' deve autorizar a origem do Front-end.'
    );
    $browserPreflight = $application->handle(new Request('OPTIONS', $browserRoute, '', [
        'Origin' => $allowedOrigin,
        'Access-Control-Request-Method' => 'GET',
    ]));
    expectCors($browserPreflight->statusCode() === 204, 'Preflight GET de ' . $browserRoute . ' deve retornar HTTP 204.');
    expectCors($browserPreflight->header('Access-Control-Allow-Methods') === 'GET', $browserRoute . ' deve liberar somente GET.');
    $tests++;
}

echo 'OK: ' . $tests . " cenários de CORS e preflight.\n";
