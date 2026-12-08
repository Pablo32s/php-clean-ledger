<?php

declare(strict_types=1);

namespace App\Http;

final readonly class Request
{
    private const string REQUEST_ID_PATTERN = '/^[A-Za-z0-9._-]{1,128}$/';

    public string $method;
    public string $path;

    /** @var array<string, string> */
    public array $headers;

    public string $body;
    public string $requestId;

    /** @var array<string, string> */
    public array $routeParams;

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $routeParams
     */
    public function __construct(
        string $method,
        string $path,
        array $headers = [],
        string $body = '',
        ?string $requestId = null,
        array $routeParams = [],
    ) {
        $this->method = strtoupper(trim($method));
        $this->path = self::normalizePath($path);

        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[strtolower(trim($name))] = trim($value);
        }
        $this->headers = $normalizedHeaders;
        $this->body = $body;
        $this->requestId = self::resolveRequestId($requestId ?? ($this->headers['x-request-id'] ?? null));
        $this->routeParams = $routeParams;
    }

    public static function fromGlobals(): self
    {
        $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $headers = self::extractHeadersFromServer($_SERVER);
        $rawBody = file_get_contents('php://input');
        $body = is_string($rawBody) ? $rawBody : '';

        return new self(
            method: $method,
            path: $uri,
            headers: $headers,
            body: $body,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower(trim($name))] ?? null;
    }

    public function param(string $name): ?string
    {
        return $this->routeParams[$name] ?? null;
    }

    /**
     * @param array<string, string> $routeParams
     */
    public function withRouteParams(array $routeParams): self
    {
        return new self(
            method: $this->method,
            path: $this->path,
            headers: $this->headers,
            body: $this->body,
            requestId: $this->requestId,
            routeParams: $routeParams,
        );
    }

    private static function normalizePath(string $uri): string
    {
        $parsed = parse_url($uri, PHP_URL_PATH);
        $path = is_string($parsed) ? $parsed : '/';
        $path = '/' . ltrim($path, '/');

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return $path === '' ? '/' : $path;
    }

    private static function resolveRequestId(?string $candidate): string
    {
        if ($candidate !== null && preg_match(self::REQUEST_ID_PATTERN, $candidate) === 1) {
            return $candidate;
        }

        return self::generateRequestId();
    }

    private static function generateRequestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function extractHeadersFromServer(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $headerName = str_replace('_', '-', strtolower(substr($key, 5)));
                $headers[$headerName] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        return $headers;
    }
}
