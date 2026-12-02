<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

use InvalidArgumentException;
use RuntimeException;

final class CorsPolicy
{
    /**
     * CORS methods are scoped per route. Credentialed browser requests are
     * restricted to the exact allowlist; no wildcard origins are accepted.
     *
     * @var array<string,list<string>>
     */
    private const ROUTE_METHODS_BY_PATH = [
        '/api/v1/telemetry' => ['GET', 'POST'],
        '/api/v1/auth/login' => ['POST'],
        '/api/v1/auth/me' => ['GET'],
        '/api/v1/auth/logout' => ['POST'],
        '/api/v1/alerts' => ['GET', 'POST'],
        '/api/v1/alerts/detail' => ['GET', 'POST'],
        '/api/v1/alerts/review' => ['GET', 'POST'],
        '/api/v1/patients' => ['GET', 'POST', 'PUT'],
        '/api/v1/patients/detail' => ['GET'],
        '/api/v1/devices' => ['GET', 'PUT'],
        '/api/v1/devices/detail' => ['GET'],
        '/api/v1/devices/assignments' => ['POST'],
        '/api/v1/devices/assignments/end' => ['POST'],
        '/api/v1/dashboard/summary' => ['GET'],
        '/api/v1/indicators' => ['GET'],
        '/api/v1/alert-rules' => ['GET'],
        '/api/v1/audit-events' => ['GET'],
    ];

    /** @var list<string> */
    private const DEFAULT_ALLOWED_ORIGINS = [
        'http://127.0.0.1:5500',
        'http://localhost:5500',
        'http://127.0.0.1:5173',
        'http://localhost:5173',
    ];

    /** @var list<string> */
    private const ALLOWED_HEADERS = ['accept', 'authorization', 'content-type', 'idempotency-key', 'x-csrf-token'];

    /** @var list<string> */
    private array $allowedOrigins;
    private bool $requireHttpsOrigins;

    /**
     * @param list<string> $allowedOrigins Exact origins only; wildcards are not supported.
     */
    public function __construct(array $allowedOrigins, bool $requireHttpsOrigins = false)
    {
        $validatedOrigins = [];

        foreach ($allowedOrigins as $origin) {
            if (!$this->isValidOrigin($origin) || ($requireHttpsOrigins && !str_starts_with(strtolower($origin), 'https://'))) {
                throw new InvalidArgumentException('A lista de permissões CORS contém uma origem inválida.');
            }

            $validatedOrigins[] = $origin;
        }

        $this->allowedOrigins = array_values(array_unique($validatedOrigins));
        $this->requireHttpsOrigins = $requireHttpsOrigins;
    }

    public static function fromEnvironment(): self
    {
        $configuredOrigins = getenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS');
        $production = strtolower(trim((string) (getenv('SAUDE_CONECTADA_APP_ENV') ?: ''))) === 'production';

        if ($configuredOrigins === false || trim($configuredOrigins) === '') {
            if ($production) {
                throw new RuntimeException('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS é obrigatória em produção.');
            }
            return new self(self::DEFAULT_ALLOWED_ORIGINS);
        }

        $origins = array_values(array_filter(
            array_map('trim', explode(',', $configuredOrigins)),
            static fn (string $origin): bool => $origin !== ''
        ));

        if ($production && $origins === []) {
            throw new RuntimeException('A allowlist CORS de produção não pode estar vazia.');
        }
        return new self($origins, $production);
    }

    /**
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response
    {
        if (!array_key_exists($request->path(), self::ROUTE_METHODS_BY_PATH)) {
            return $next($request);
        }

        if ($request->method() === 'OPTIONS') {
            return $this->handlePreflight($request);
        }

        $origin = $request->header('Origin');
        if ($origin === null) {
            return $next($request);
        }

        if (!$this->isAllowedOrigin($origin)) {
            return $this->originNotAllowed();
        }

        return $next($request)->withHeaders([
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Credentials' => 'true',
            'Vary' => 'Origin',
        ]);
    }

    private function handlePreflight(Request $request): Response
    {
        $origin = $request->header('Origin');

        if ($origin === null || $origin === '') {
            return Response::json([
                'error' => [
                    'code' => 'cors_origin_required',
                    'message' => 'A origem é obrigatória para uma requisição CORS preflight.',
                ],
            ], 400);
        }

        if (!$this->isAllowedOrigin($origin)) {
            return $this->originNotAllowed();
        }

        $allowedMethods = self::ROUTE_METHODS_BY_PATH[$request->path()];
        $routeMethods = array_merge($allowedMethods, ['OPTIONS']);
        $requestedMethod = $request->header('Access-Control-Request-Method');

        if ($requestedMethod === null || trim($requestedMethod) === '') {
            return Response::json([
                'error' => [
                    'code' => 'invalid_cors_preflight',
                    'message' => 'O método solicitado é obrigatório no preflight.',
                ],
            ], 400);
        }

        if (!in_array(strtoupper(trim($requestedMethod)), $allowedMethods, true)) {
            return Response::json([
                'error' => [
                    'code' => 'cors_method_not_allowed',
                    'message' => 'O método solicitado não é permitido para a rota solicitada.',
                ],
            ], 405, [
                'Allow' => implode(', ', $routeMethods),
            ]);
        }

        $requestedHeaders = $request->header('Access-Control-Request-Headers') ?? '';
        foreach (array_filter(array_map('trim', explode(',', strtolower($requestedHeaders)))) as $header) {
            if (!in_array($header, self::ALLOWED_HEADERS, true)) {
                return Response::json([
                    'error' => [
                        'code' => 'cors_header_not_allowed',
                        'message' => 'Um dos cabeçalhos solicitados não é permitido.',
                    ],
                ], 403);
            }
        }

        return Response::noContent(204, [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Allow-Methods' => implode(', ', $allowedMethods),
            'Access-Control-Allow-Headers' => 'Content-Type, Accept, Authorization, Idempotency-Key, X-CSRF-Token',
            'Access-Control-Max-Age' => '600',
            'Allow' => implode(', ', $routeMethods),
            'Vary' => 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
        ]);
    }

    private function originNotAllowed(): Response
    {
        return Response::json([
            'error' => [
                'code' => 'cors_origin_not_allowed',
                'message' => 'A origem da requisição não está autorizada.',
            ],
        ], 403);
    }

    private function isAllowedOrigin(string $origin): bool
    {
        return $this->isValidOrigin($origin)
            && in_array($origin, $this->allowedOrigins, true);
    }

    private function isValidOrigin(string $origin): bool
    {
        $parts = parse_url($origin);
        if (!is_array($parts)) {
            return false;
        }

        return !str_contains($origin, '*')
            && isset($parts['scheme'], $parts['host'])
            && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && $parts['host'] !== ''
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['path'])
            && !isset($parts['query'])
            && !isset($parts['fragment']);
    }
}
