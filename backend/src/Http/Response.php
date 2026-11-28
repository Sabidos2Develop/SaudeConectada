<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

final class Response
{
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private int $statusCode,
        array $headers,
        private string $body
    ) {
        $this->headers = $headers;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $additionalHeaders
     */
    public static function json(
        array $data,
        int $statusCode = 200,
        array $additionalHeaders = []
    ): self {
        $body = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $headers = ['Content-Type' => 'application/json; charset=utf-8'];
        foreach ($additionalHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        return new self($statusCode, $headers, $body);
    }

    /**
     * @param array<string, string> $additionalHeaders
     */
    public function withHeaders(array $additionalHeaders): self
    {
        $headers = $this->headers;

        foreach ($additionalHeaders as $name => $value) {
            $existingName = null;

            foreach (array_keys($headers) as $headerName) {
                if (strcasecmp($headerName, $name) === 0) {
                    $existingName = $headerName;
                    break;
                }
            }

            if ($existingName !== null && strcasecmp($name, 'Vary') === 0) {
                $values = array_map('trim', explode(',', $headers[$existingName] . ', ' . $value));
                $headers[$existingName] = implode(', ', array_values(array_unique($values)));
                continue;
            }

            if ($existingName !== null) {
                unset($headers[$existingName]);
            }

            $headers[$name] = $value;
        }

        return new self($this->statusCode, $headers, $this->body);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function noContent(int $statusCode, array $headers = []): self
    {
        return new self($statusCode, $headers, '');
    }

    public function statusCode(): int
    {
        return $this->statusCode;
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

    public function body(): string
    {
        return $this->body;
    }

    public function send(): void
    {
        http_response_code($this->statusCode);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $this->body;
    }
}
