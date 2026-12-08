<?php

declare(strict_types=1);

namespace App\Database;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final readonly class PdoFactory
{
    public static function fromEnvironment(): PDO
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
        if (!is_string($url) || trim($url) === '') {
            throw new RuntimeException('DATABASE_URL environment variable is not configured.');
        }

        return self::fromDatabaseUrl($url);
    }

    public static function fromDatabaseUrl(string $databaseUrl): PDO
    {
        $trimmed = trim($databaseUrl);
        if ($trimmed === '') {
            throw new InvalidArgumentException('DATABASE_URL must not be empty.');
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if (str_starts_with($trimmed, 'pgsql:')) {
            return new PDO($trimmed, null, null, $options);
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid DATABASE_URL format.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'postgres' && $scheme !== 'postgresql') {
            throw new InvalidArgumentException(sprintf('Unsupported DATABASE_URL scheme: %s', $scheme));
        }

        $host = $parts['host'] ?? null;
        $path = isset($parts['path']) ? ltrim($parts['path'], '/') : '';
        if (!is_string($host) || $host === '' || $path === '') {
            throw new InvalidArgumentException('DATABASE_URL must include host and database name.');
        }

        $port = $parts['port'] ?? 5432;
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : null;
        $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : null;

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $path);

        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $queryParams);
            if (isset($queryParams['sslmode']) && is_string($queryParams['sslmode']) && $queryParams['sslmode'] !== '') {
                $dsn .= sprintf(';sslmode=%s', $queryParams['sslmode']);
            }
        }

        return new PDO($dsn, $user, $pass, $options);
    }
}
