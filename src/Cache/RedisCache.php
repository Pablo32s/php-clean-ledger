<?php

declare(strict_types=1);

namespace App\Cache;

use App\Observability\LoggerInterface;
use RuntimeException;
use Throwable;

final class RedisCache implements CacheInterface
{
    private const float DEFAULT_TIMEOUT_SECONDS = 0.2;

    private bool $enabled;
    private string $host = '127.0.0.1';
    private int $port = 6379;
    private ?string $username = null;
    private ?string $password = null;
    private int $database = 0;

    /** @var resource|null */
    private mixed $socket = null;

    public function __construct(
        ?string $redisUrl,
        private readonly LoggerInterface $logger,
        private readonly float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        $trimmed = $redisUrl !== null ? trim($redisUrl) : '';
        if ($trimmed === '') {
            $this->enabled = false;

            return;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
            $this->enabled = false;
            $this->logger->warning('redis.invalid_url', ['reason' => 'Unable to parse REDIS_URL host.']);

            return;
        }

        $this->enabled = true;
        $this->host = $parts['host'];
        $this->port = $parts['port'] ?? 6379;
        $this->username = isset($parts['user']) && $parts['user'] !== '' ? rawurldecode($parts['user']) : null;
        $this->password = isset($parts['pass']) && $parts['pass'] !== '' ? rawurldecode($parts['pass']) : null;

        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            $dbPart = ltrim($parts['path'], '/');
            if (ctype_digit($dbPart)) {
                $this->database = (int) $dbPart;
            }
        }
    }

    public static function fromEnvironment(LoggerInterface $logger): self
    {
        $url = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');
        $resolvedUrl = is_string($url) && trim($url) !== '' ? $url : null;

        return new self($resolvedUrl, $logger);
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function ping(): bool
    {
        if (!$this->enabled) {
            return false;
        }

        try {
            $response = $this->command('PING');

            return $response === 'PONG';
        } catch (Throwable $exception) {
            $this->handleFailure('PING', $exception);

            return false;
        }
    }

    public function get(string $key): ?string
    {
        if (!$this->enabled) {
            return null;
        }

        try {
            $response = $this->command('GET', $key);

            return is_string($response) ? $response : null;
        } catch (Throwable $exception) {
            $this->handleFailure('GET', $exception, ['key' => $key]);

            return null;
        }
    }

    public function setEx(string $key, int $ttlSeconds, string $value): bool
    {
        if (!$this->enabled || $ttlSeconds <= 0) {
            return false;
        }

        try {
            $response = $this->command('SETEX', $key, (string) $ttlSeconds, $value);

            return $response === 'OK';
        } catch (Throwable $exception) {
            $this->handleFailure('SETEX', $exception, ['key' => $key]);

            return false;
        }
    }

    public function del(string ...$keys): bool
    {
        if (!$this->enabled || $keys === []) {
            return false;
        }

        try {
            $response = $this->command('DEL', ...$keys);

            return is_int($response);
        } catch (Throwable $exception) {
            $this->handleFailure('DEL', $exception, ['keys' => $keys]);

            return false;
        }
    }

    /**
     * @return string|int|null
     */
    private function command(string ...$args): string|int|null
    {
        $socket = $this->connect();
        $payload = self::encodeCommand(...$args);

        $written = @fwrite($socket, $payload);
        if ($written === false || $written !== strlen($payload)) {
            throw new RuntimeException('Failed to write RESP command to Redis socket.');
        }

        return $this->readResponse($socket);
    }

    /**
     * @return resource
     */
    private function connect(): mixed
    {
        if (is_resource($this->socket)) {
            return $this->socket;
        }

        $address = sprintf('tcp://%s:%d', $this->host, $this->port);
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            $this->timeoutSeconds,
            STREAM_CLIENT_CONNECT,
        );

        if (!is_resource($socket)) {
            throw new RuntimeException(sprintf('Redis connection failed (%d): %s', $errno, $errstr));
        }

        $seconds = (int) floor($this->timeoutSeconds);
        $microseconds = (int) round(($this->timeoutSeconds - $seconds) * 1_000_000);
        stream_set_timeout($socket, $seconds, $microseconds);

        $this->socket = $socket;

        if ($this->password !== null) {
            if ($this->username !== null) {
                $this->command('AUTH', $this->username, $this->password);
            } else {
                $this->command('AUTH', $this->password);
            }
        }

        if ($this->database > 0) {
            $this->command('SELECT', (string) $this->database);
        }

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private function readResponse(mixed $socket): string|int|null
    {
        $line = @fgets($socket);
        if ($line === false || $line === '') {
            throw new RuntimeException('Empty or timed out response from Redis.');
        }

        $prefix = $line[0];
        $body = rtrim(substr($line, 1), "\r\n");

        return match ($prefix) {
            '+' => $body,
            '-' => throw new RuntimeException('Redis server error: ' . $body),
            ':' => (int) $body,
            '$' => $this->readBulkString($socket, (int) $body),
            default => throw new RuntimeException(sprintf('Unsupported RESP prefix: %s', $prefix)),
        };
    }

    /**
     * @param resource $socket
     */
    private function readBulkString(mixed $socket, int $length): ?string
    {
        if ($length === -1) {
            return null;
        }

        if ($length < 0) {
            throw new RuntimeException(sprintf('Invalid RESP bulk string length: %d', $length));
        }

        $remaining = $length + 2;
        $buffer = '';

        while ($remaining > 0) {
            $chunk = @fread($socket, $remaining);
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Unexpected EOF while reading Redis bulk string.');
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return substr($buffer, 0, $length);
    }

    private static function encodeCommand(string ...$args): string
    {
        $out = sprintf("*%d\r\n", count($args));
        foreach ($args as $arg) {
            $out .= sprintf("$%d\r\n%s\r\n", strlen($arg), $arg);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function handleFailure(string $operation, Throwable $exception, array $context = []): void
    {
        $this->disconnect();
        $this->logger->warning('redis.operation_failed', [
            ...$context,
            'operation' => $operation,
            'host' => $this->host,
            'port' => $this->port,
            'error' => $exception->getMessage(),
        ]);
    }

    private function disconnect(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }

        $this->socket = null;
    }
}
