<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

use LogicException;

final class Router
{
    /** @var array<string, callable(Request): Response> */
    private array $routes = [];

    /** @param callable(Request): Response $handler */
    public function add(string $method, string $path, callable $handler): void
    {
        $key = strtoupper($method) . ' ' . self::normalisePath($path);
        $this->routes[$key] = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $key = $request->method() . ' ' . $request->path();
        $handler = $this->routes[$key] ?? null;

        if ($handler === null) {
            $allowedMethods = $this->allowedMethodsForPath($request->path());

            if ($allowedMethods !== []) {
                return Response::json([
                    'error' => [
                        'code' => 'method_not_allowed',
                        'message' => 'O método HTTP não é permitido para esta rota.',
                    ],
                ], 405, [
                    'Allow' => implode(', ', $allowedMethods),
                ]);
            }

            return Response::json([
                'error' => [
                    'code' => 'route_not_found',
                    'message' => 'A rota solicitada não foi encontrada.',
                ],
            ], 404);
        }

        $response = $handler($request);

        if (!$response instanceof Response) {
            throw new LogicException('Os handlers devem retornar uma instância de Response.');
        }

        return $response;
    }

    /** @return list<string> */
    private function allowedMethodsForPath(string $path): array
    {
        $methods = [];

        foreach (array_keys($this->routes) as $routeKey) {
            [$method, $routePath] = explode(' ', $routeKey, 2);

            if ($routePath === $path) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    private static function normalisePath(string $path): string
    {
        $normalised = '/' . ltrim($path, '/');
        $normalised = rtrim($normalised, '/');

        return $normalised === '' ? '/' : $normalised;
    }
}
