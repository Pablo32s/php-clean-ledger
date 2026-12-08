<?php

declare(strict_types=1);

namespace App\Observability;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final readonly class JsonLogger implements LoggerInterface
{
    /** @var resource */
    private mixed $stream;

    /**
     * @param resource|null $stream Writable stream resource; defaults to php://stderr.
     */
    public function __construct(mixed $stream = null)
    {
        if ($stream === null) {
            $stderr = fopen('php://stderr', 'wb');
            if ($stderr === false) {
                throw new RuntimeException('Unable to open php://stderr for logging.');
            }
            $this->stream = $stderr;

            return;
        }

        if (!is_resource($stream)) {
            throw new InvalidArgumentException('Logger stream must be a valid resource.');
        }

        $this->stream = $stream;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $record = [
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
            'level' => strtolower($level),
            'message' => $message,
            'context' => $context,
        ];

        $encoded = json_encode(
            $record,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        if ($encoded === false) {
            $encoded = '{"level":"error","message":"logger.encoding_failed"}';
        }

        fwrite($this->stream, $encoded . PHP_EOL);
    }
}
