<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

final class Request
{
    public const MAX_REQUEST_BODY_BYTES = 1048576;
    private string $method;
    private string $path;
    private string $body;
    private bool $bodyTooLarge;
    private bool $secureTransport;
    private ?string $remoteAddress;
    private bool $queryStringValid;
    /** @var array<string, list<string>> */
    private array $queryParameters;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $path,
        string $body = '',
        array $headers = [],
        bool $bodyTooLarge = false,
        ?bool $secureTransport = null,
        ?string $remoteAddress = null
    ) {
        $query = parse_url($path, PHP_URL_QUERY);
        $queryStringValid = true;
        $this->queryParameters = self::parseQueryString(
            is_string($query) ? $query : null,
            $queryStringValid
        );
        $this->queryStringValid = $queryStringValid;
        $this->method = strtoupper($method);
        $this->path = self::normalisePath($path);
        $this->body = $body;
        $this->bodyTooLarge = $bodyTooLarge || strlen($body) > self::MAX_REQUEST_BODY_BYTES;
        $this->secureTransport = $secureTransport ?? (
            (isset($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) === 'on')
            || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443')
        );
        $this->headers = $headers;
        $this->remoteAddress = $remoteAddress !== null && filter_var($remoteAddress, FILTER_VALIDATE_IP) !== false ? $remoteAddress : null;
    }

    public static function fromGlobals(): self
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        $declaredTooLarge = is_string($contentLength)
            && ctype_digit($contentLength)
            && (float) $contentLength > self::MAX_REQUEST_BODY_BYTES;
        $body = $declaredTooLarge
            ? ''
            : file_get_contents('php://input', false, null, 0, self::MAX_REQUEST_BODY_BYTES + 1);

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

        // Some SAPIs expose cookies only through HTTP_COOKIE.
        if (isset($_SERVER['HTTP_COOKIE']) && is_string($_SERVER['HTTP_COOKIE'])) {
            $headers['Cookie'] = $_SERVER['HTTP_COOKIE'];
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
            is_string($requestUri) && $requestUri !== '' ? $requestUri : '/',
            $body === false ? '' : $body,
            $headers,
            $declaredTooLarge,
            null,
            isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null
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

    public function bodyIsTooLarge(): bool
    {
        return $this->bodyTooLarge;
    }

    public function isSecureTransport(): bool
    {
        return $this->secureTransport;
    }

    /** Direct peer address from the web server; never trusts X-Forwarded-For. */
    public function remoteAddress(): ?string
    {
        return $this->remoteAddress;
    }

    /**
     * Query values are retained as lists so callers can reject duplicate keys
     * instead of silently accepting the first or last supplied value.
     *
     * @return array<string, list<string>>
     */
    public function queryParameters(): array
    {
        return $this->queryParameters;
    }

    public function queryStringIsValid(): bool
    {
        return $this->queryStringValid;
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

    /**
     * @param-out bool $valid
     * @return array<string, list<string>>
     */
    private static function parseQueryString(?string $query, bool &$valid): array
    {
        $valid = true;
        $parameters = [];

        if ($query === null || $query === '') {
            return $parameters;
        }

        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }

            $pair = explode('=', $part, 2);
            $rawName = $pair[0];
            $rawValue = $pair[1] ?? '';

            if (
                preg_match('/%(?![A-Fa-f0-9]{2})/', $rawName) === 1
                || preg_match('/%(?![A-Fa-f0-9]{2})/', $rawValue) === 1
            ) {
                $valid = false;
                return [];
            }

            $name = rawurldecode(str_replace('+', ' ', $rawName));
            $value = rawurldecode(str_replace('+', ' ', $rawValue));

            if (
                preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/D', $name) !== 1
                || preg_match('//u', $value) !== 1
                // SC-TELEMETRY v1.0 accepts opaque patient identifiers,
                // including whitespace/control characters; controllers validate
                // their own parameter contracts and must preserve this value.
                || ($name !== 'patient_id' && preg_match('/[\x00-\x1F\x7F]/u', $value) === 1)
            ) {
                $valid = false;
                return [];
            }

            $parameters[$name] ??= [];
            $parameters[$name][] = $value;
        }

        return $parameters;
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
