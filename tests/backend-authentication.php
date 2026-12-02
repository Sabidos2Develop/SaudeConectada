<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Security\UserSessionService;
use SaudeConectada\Backend\Security\RateLimiterInterface;
use SaudeConectada\Backend\Http\CorsPolicy;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

final class AuthenticationTestRateLimiter implements RateLimiterInterface
{
    public bool $allowed = false;
    public bool $enforceMaximumAttempts = false;
    public array $blockedBuckets = [];
    public array $attemptCounts = [];
    public array $calls = [];

    public function consume(string $bucket, string $subject, int $maximumAttempts, int $windowSeconds, int $blockSeconds): bool
    {
        $this->calls[] = [$bucket, $subject, $maximumAttempts, $windowSeconds, $blockSeconds];
        $this->attemptCounts[$bucket] = ($this->attemptCounts[$bucket] ?? 0) + 1;

        if (!$this->allowed || in_array($bucket, $this->blockedBuckets, true)) {
            return false;
        }

        return !$this->enforceMaximumAttempts
            || $this->attemptCounts[$bucket] <= $maximumAttempts;
    }
}

function authExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// The suite asserts the default login limits; a developer's local override must not leak in.
putenv('SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS');

$rateLimiter = new AuthenticationTestRateLimiter();
$app = new Application(rateLimiter: $rateLimiter);
$tests = 0;

$previousEnvironment = getenv('SAUDE_CONECTADA_APP_ENV');
putenv('SAUDE_CONECTADA_APP_ENV=production');
$productionCookie = (new UserSessionService())->sessionCookieHeader(str_repeat('a', 64));
authExpect(
    str_starts_with($productionCookie, '__Host-SC_SESSION=')
    && str_contains($productionCookie, 'Secure')
    && str_contains($productionCookie, 'HttpOnly')
    && str_contains($productionCookie, 'Path=/'),
    'Cookie fora de development/test deve usar prefixo __Host-, Secure, HttpOnly e Path=/.'
);
if ($previousEnvironment === false) {
    putenv('SAUDE_CONECTADA_APP_ENV');
} else {
    putenv('SAUDE_CONECTADA_APP_ENV=' . $previousEnvironment);
}
$tests++;

$blockedLogin = $app->handle(new Request('POST', '/api/v1/auth/login', json_encode(['login_identifier' => 'operator@example.org', 'password' => 'synthetic-password'], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json'], false, false, '198.51.100.25'));
authExpect($blockedLogin->statusCode() === 429 && $blockedLogin->header('Retry-After') === '900', 'Login deve bloquear excesso de tentativas com Retry-After.');
authExpect(($rateLimiter->calls[0][0] ?? null) === 'auth.login_identifier', 'Login deve limitar identificador normalizado.');
authExpect(($rateLimiter->calls[1][0] ?? null) === 'auth.login_ip', 'Login deve consumir também o bucket por IP quando o identificador já está bloqueado.');
$tests++;

// Repeated attempts against an already blocked identifier must still consume
// the IP bucket; the 31st attempt must be rejected by the IP threshold too.
$rateLimiter->allowed = true;
$rateLimiter->blockedBuckets = ['auth.login_identifier'];
$rateLimiter->enforceMaximumAttempts = true;
$rateLimiter->calls = [];
$rateLimiter->attemptCounts = [];
$ipLimitedResponse = null;
for ($attempt = 1; $attempt <= 31; $attempt++) {
    $ipLimitedResponse = $app->handle(new Request(
        'POST',
        '/api/v1/auth/login',
        json_encode(['login_identifier' => 'blocked@example.org', 'password' => 'synthetic-password'], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json'],
        false,
        false,
        '198.51.100.26'
    ));
}
$ipLimitedBody = json_decode($ipLimitedResponse->body(), true, 32, JSON_THROW_ON_ERROR);
authExpect(($rateLimiter->attemptCounts['auth.login_ip'] ?? 0) === 31, 'Tentativas com identificador bloqueado devem ser contabilizadas no bucket por IP.');
authExpect(
    $ipLimitedResponse->statusCode() === 429
    && str_contains((string) ($ipLimitedBody['error']['message'] ?? ''), 'deste endereço')
    && $ipLimitedResponse->header('Retry-After') === '900',
    'O bucket por IP deve bloquear após 30 tentativas mesmo quando o identificador já está bloqueado.'
);
$tests++;

$meAnonymous = $app->handle(new Request('GET', '/api/v1/auth/me'));
authExpect($meAnonymous->statusCode() === 401, 'GET /auth/me deve exigir sessão.');
authExpect($meAnonymous->header('Cache-Control') === 'no-store', 'Resposta de identidade não deve ser armazenada em cache.');
$tests++;

$wrongMediaType = $app->handle(new Request(
    'POST',
    '/api/v1/auth/login',
    'login_identifier=user&password=secret',
    ['Content-Type' => 'application/x-www-form-urlencoded']
));
authExpect($wrongMediaType->statusCode() === 415, 'Login deve aceitar somente JSON.');
$tests++;

$malformed = $app->handle(new Request(
    'POST',
    '/api/v1/auth/login',
    '{"login_identifier":',
    ['Content-Type' => 'application/json']
));
authExpect($malformed->statusCode() === 400, 'JSON malformado deve ser rejeitado antes da autenticação.');
$tests++;

$unknownFields = $app->handle(new Request(
    'POST',
    '/api/v1/auth/login',
    json_encode([
        'login_identifier' => 'operator',
        'password' => 'a-long-test-password',
        'role' => 'administrator',
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
authExpect($unknownFields->statusCode() === 400, 'O cliente não pode enviar papel ou campos adicionais no login.');
$tests++;

$anonymousLogout = $app->handle(new Request('POST', '/api/v1/auth/logout'));
authExpect($anonymousLogout->statusCode() === 204, 'Logout sem sessão deve ser idempotente.');
authExpect(
    str_contains((string) $anonymousLogout->header('Set-Cookie'), 'HttpOnly')
    && str_contains((string) $anonymousLogout->header('Set-Cookie'), 'SameSite=Lax')
    && str_contains((string) $anonymousLogout->header('Set-Cookie'), 'Max-Age=0'),
    'Logout anônimo deve limpar cookie HttpOnly com atributos consistentes.'
);
$tests++;

$preflight = $app->handle(new Request('OPTIONS', '/api/v1/auth/logout', '', [
    'Origin' => 'http://127.0.0.1:5500',
    'Access-Control-Request-Method' => 'POST',
    'Access-Control-Request-Headers' => 'content-type, authorization, x-csrf-token',
]));
authExpect($preflight->statusCode() === 204, 'Preflight do logout deve aceitar Content-Type e X-CSRF-Token.');
authExpect(
    $preflight->header('Access-Control-Allow-Credentials') === 'true',
    'CORS de autenticação deve permitir cookies somente para origem allowlisted.'
);
authExpect(
    $preflight->header('Access-Control-Allow-Headers') === 'Content-Type, Accept, Authorization, Idempotency-Key, X-CSRF-Token',
    'Preflight deve declarar explicitamente o header CSRF.'
);
$tests++;

$devicePreflight = $app->handle(new Request('OPTIONS', '/api/v1/telemetry', '', [
    'Origin' => 'http://127.0.0.1:5500',
    'Access-Control-Request-Method' => 'POST',
    'Access-Control-Request-Headers' => 'authorization, content-type, idempotency-key',
]));
authExpect($devicePreflight->statusCode() === 204, 'Preflight de telemetria deve aceitar Authorization e Idempotency-Key.');
$tests++;

$blockedOrigin = $app->handle(new Request('OPTIONS', '/api/v1/auth/login', '', [
    'Origin' => 'https://attacker.example',
    'Access-Control-Request-Method' => 'POST',
    'Access-Control-Request-Headers' => 'content-type',
]));
authExpect($blockedOrigin->statusCode() === 403, 'CORS não deve refletir origem externa não allowlisted.');
$tests++;

$previousEnvironment = getenv('SAUDE_CONECTADA_APP_ENV');
putenv('SAUDE_CONECTADA_APP_ENV=production');
$insecureProduction = $app->handle(new Request('GET', '/health', '', [], false, false));
authExpect($insecureProduction->statusCode() === 426, 'Production deve rejeitar requisição sem HTTPS.');
$secureProduction = $app->handle(new Request('GET', '/health', '', [], false, true));
authExpect($secureProduction->statusCode() === 200, 'Production deve aceitar requisição marcada como HTTPS.');
if ($previousEnvironment === false) { putenv('SAUDE_CONECTADA_APP_ENV'); } else { putenv('SAUDE_CONECTADA_APP_ENV=' . $previousEnvironment); }
$tests++;

$previousAppEnv = getenv('SAUDE_CONECTADA_APP_ENV');
$previousOrigins = getenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS');
putenv('SAUDE_CONECTADA_APP_ENV=production');
putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS');
$missingOriginsRejected = false;
try { CorsPolicy::fromEnvironment(); } catch (RuntimeException) { $missingOriginsRejected = true; }
authExpect($missingOriginsRejected, 'Produção deve exigir allowlist CORS explícita.');
putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS=http://frontend.example.org');
$httpOriginRejected = false;
try { CorsPolicy::fromEnvironment(); } catch (InvalidArgumentException) { $httpOriginRejected = true; }
authExpect($httpOriginRejected, 'Produção deve rejeitar origem CORS HTTP.');
putenv('SAUDE_CONECTADA_APP_ENV=' . ($previousAppEnv === false ? '' : $previousAppEnv));
if ($previousAppEnv === false) putenv('SAUDE_CONECTADA_APP_ENV');
if ($previousOrigins === false) putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS'); else putenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS=' . $previousOrigins);
$tests++;

$tooLarge = $app->handle(new Request('POST', '/api/v1/auth/login', str_repeat('x', 1048577), ['Content-Type' => 'application/json']));
authExpect($tooLarge->statusCode() === 413, 'Corpo maior que 1 MiB deve retornar HTTP 413 antes do processamento.');
$tests++;

// The development-only login limit override must never apply outside development/test.
$loginLimits = static function (?string $environment, ?string $override): array {
    $previous = [getenv('SAUDE_CONECTADA_APP_ENV'), getenv('SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS')];
    putenv($environment === null ? 'SAUDE_CONECTADA_APP_ENV' : 'SAUDE_CONECTADA_APP_ENV=' . $environment);
    putenv($override === null ? 'SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS' : 'SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS=' . $override);
    try {
        $limiter = new AuthenticationTestRateLimiter(); // allowed=false: the request stops at the limiter.
        // Explicit CORS policy and secure transport keep the production case focused on the limiter.
        (new Application(new \SaudeConectada\Backend\Http\CorsPolicy([]), rateLimiter: $limiter))->handle(new Request(
            'POST',
            '/api/v1/auth/login',
            json_encode(['login_identifier' => 'limits@example.org', 'password' => 'irrelevant'], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json'],
            secureTransport: true,
            remoteAddress: '127.0.0.1'
        ));
        return array_map(static fn (array $call): int => $call[2], $limiter->calls);
    } finally {
        putenv($previous[0] === false ? 'SAUDE_CONECTADA_APP_ENV' : 'SAUDE_CONECTADA_APP_ENV=' . $previous[0]);
        putenv($previous[1] === false ? 'SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS' : 'SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS=' . $previous[1]);
    }
};
authExpect($loginLimits('development', null) === [5, 30], 'Sem override, o limite de login deve ser 5 por identificador e 30 por IP.');
authExpect($loginLimits('development', '60') === [60, 360], 'Em development, o override deve elevar os dois limites na mesma proporção.');
authExpect($loginLimits('test', '5') === [5, 30], 'O limite por IP nunca fica abaixo de 30.');
authExpect($loginLimits('production', '60') === [5, 30], 'Em production, o override deve ser ignorado.');
authExpect($loginLimits(null, '60') === [5, 30], 'Sem ambiente definido, o override deve ser ignorado.');
foreach (['4', '201', '0', '-1', 'abc', '60.5', '1e2'] as $invalidOverride) {
    authExpect($loginLimits('development', $invalidOverride) === [5, 30], 'Override inválido deve manter o padrão: ' . $invalidOverride . '.');
}
$tests++;

echo 'OK: ' . $tests . " grupos de cenários de autenticação, cookie, CSRF, CORS, HTTPS e limites HTTP.\n";
