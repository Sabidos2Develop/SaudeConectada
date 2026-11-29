<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

use InvalidArgumentException;

final class CorsPolicy
{
    private const CORS_PATHS = [
        '/api/v1/telemetry',
        '/api/v1/alerts',
        '/api/v1/alerts/detail',
        '/api/v1/alerts/review',
    ];

    /** @var list<string> */
    private const DEFAULT_ALLOWED_ORIGINS = [
        'http://127.0.0.1:5500',
        'http://localhost:5500',
    ];

    /** @var list<string> */
    private const ALLOWED_METHODS = ['GET', 'POST'];

    /** @var list<string> */
    private const ROUTE_METHODS = ['GET', 'POST', 'OPTIONS'];

    /** @var list<string> */
    private const ALLOWED_HEADERS = ['accept', 'content-type'];

    /** @var list<string> */
    private array $allowedOrigins;

    /**
     * @param list<string> $allowedOrigins Exact origins only; wildcards are not supported.
     */
    public function __construct(array $allowedOrigins)
    {
        $validatedOrigins = [];

        foreach ($allowedOrigins as $origin) {
            if (!$this->isValidOrigin($origin)) {
                throw new InvalidArgumentException('A lista de permissões CORS contém uma origem inválida.');
            }

            $validatedOrigins[] = $origin;
        }

        $this->allowedOrigins = array_values(array_unique($validatedOrigins));
    }

    public static function fromEnvironment(): self
    {
        $configuredOrigins = getenv('SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS');

        if ($configuredOrigins === false || trim($configuredOrigins) === '') {
            return new self(self::DEFAULT_ALLOWED_ORIGINS);
        }

        $origins = array_values(array_filter(
            array_map('trim', explode(',', $configuredOrigins)),
            static fn (string $origin): bool => $origin !== ''
        ));

        return new self($origins);
    }

    /**
     * Apply CORS only to the telemetry endpoint. The callback keeps routing
     * independent from browser-origin policy.
     *
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response
    {
        if (!in_array($request->path(), self::CORS_PATHS, true)) {
            return $next($request);
        }

        if ($request->method() === 'OPTIONS') {
            return $this->handlePreflight($request);
        }

        $origin = $request->header('Origin');

        // Non-browser clients such as cURL do not send Origin and keep the
        // existing HTTP behavior.
        if ($origin === null) {
            return $next($request);
        }

        if (!$this->isAllowedOrigin($origin)) {
            return $this->originNotAllowed();
        }

        $response = $next($request);

        return $response->withHeaders([
            'Access-Control-Allow-Origin' => $origin,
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

        $requestedMethod = $request->header('Access-Control-Request-Method');

        if ($requestedMethod === null || trim($requestedMethod) === '') {
            return Response::json([
                'error' => [
                    'code' => 'invalid_cors_preflight',
                    'message' => 'O método solicitado é obrigatório no preflight.',
                ],
            ], 400);
        }

        if (!in_array(strtoupper(trim($requestedMethod)), self::ALLOWED_METHODS, true)) {
            return Response::json([
                'error' => [
                    'code' => 'cors_method_not_allowed',
                    'message' => 'O método solicitado não é permitido para a rota solicitada.',
                ],
            ], 405, [
                'Allow' => implode(', ', self::ROUTE_METHODS),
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
            'Access-Control-Allow-Methods' => implode(', ', self::ALLOWED_METHODS),
            'Access-Control-Allow-Headers' => 'Content-Type, Accept',
            'Access-Control-Max-Age' => '600',
            'Allow' => implode(', ', self::ROUTE_METHODS),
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

    /**
     * Check both syntactic validity and exact membership in the allowlist.
     */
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
