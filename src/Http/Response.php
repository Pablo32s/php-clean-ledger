<?php

declare(strict_types=1);

namespace App\Http;

final readonly class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
    ) {}

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        $encoded = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        $response = new self(
            status: $status,
            headers: $headers,
            body: $encoded,
        );

        if ($response->header('Content-Type') === null) {
            $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        return $response;
    }

    public function withHeader(string $name, string $value): self
    {
        $target = strtolower(trim($name));
        $headers = [];

        foreach ($this->headers as $existingName => $existingValue) {
            if (strtolower($existingName) !== $target) {
                $headers[$existingName] = $existingValue;
            }
        }

        $headers[trim($name)] = trim($value);

        return new self(
            status: $this->status,
            headers: $headers,
            body: $this->body,
        );
    }

    public function header(string $name): ?string
    {
        $target = strtolower(trim($name));

        foreach ($this->headers as $existingName => $existingValue) {
            if (strtolower($existingName) === $target) {
                return $existingValue;
            }
        }

        return null;
    }

    public function emit(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header(sprintf('%s: %s', $name, $value));
        }

        echo $this->body;
    }
}
