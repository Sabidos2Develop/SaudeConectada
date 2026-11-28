<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

final class Request
{
    private string $method;
    private string $path;
    private string $body;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $path,
        string $body = '',
        array $headers = []
    ) {
        $this->method = strtoupper($method);
        $this->path = self::normalisePath($path);
        $this->body = $body;
        $this->headers = $headers;
    }

    public static function fromGlobals(): self
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($requestUri, PHP_URL_PATH);
        $body = file_get_contents('php://input');

        $headers = [];
        if (function_exists('getallheaders')) {
            $globalHeaders = getallheaders();
            if (is_array($globalHeaders)) {
                foreach ($globalHeaders as $name => $value) {
                    if (is_string($name) && is_string($value)) {
                        $headers[$name] = $value;
                    }
                }
            }
        }

        // CONTENT_TYPE may be absent from getallheaders() in some SAPIs.
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];
        }

        if (isset($_SERVER['HTTP_ACCEPT']) && is_string($_SERVER['HTTP_ACCEPT'])) {
            $headers['Accept'] = $_SERVER['HTTP_ACCEPT'];
        }

        return new self(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            is_string($path) && $path !== '' ? $path : '/',
            $body === false ? '' : $body,
            $headers
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    private static function normalisePath(string $path): string
    {
        $normalised = parse_url($path, PHP_URL_PATH);

        if (!is_string($normalised) || $normalised === '') {
            return '/';
        }

        $normalised = '/' . ltrim($normalised, '/');
        $normalised = rtrim($normalised, '/');

        return $normalised === '' ? '/' : $normalised;
    }
}
