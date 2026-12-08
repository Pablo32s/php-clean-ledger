<?php

declare(strict_types=1);

namespace Tests\Cache;

use App\Cache\RedisCache;
use App\Observability\JsonLogger;
use PHPUnit\Framework\TestCase;

final class RedisCacheTest extends TestCase
{
    public function testDegradesGracefullyWhenRedisIsUnreachable(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);

        $cache = new RedisCache('redis://127.0.0.1:1', new JsonLogger($stream), 0.1);

        self::assertTrue($cache->isEnabled());
        self::assertFalse($cache->ping());
        self::assertNull($cache->get('account:nonexistent'));
        self::assertFalse($cache->setEx('account:nonexistent', 60, '{}'));
        self::assertFalse($cache->del('account:nonexistent'));

        rewind($stream);
        $rawLogs = stream_get_contents($stream);
        self::assertIsString($rawLogs);
        self::assertStringContainsString('"level":"warning"', $rawLogs);
        self::assertStringContainsString('"message":"redis.operation_failed"', $rawLogs);
    }

    public function testDisabledRedisReturnsSafeDefaultsWithoutLoggingErrors(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);

        $cache = new RedisCache(null, new JsonLogger($stream));

        self::assertFalse($cache->isEnabled());
        self::assertFalse($cache->ping());
        self::assertNull($cache->get('any'));
        self::assertFalse($cache->setEx('any', 60, 'value'));
        self::assertFalse($cache->del('any'));

        rewind($stream);
        self::assertSame('', stream_get_contents($stream));
    }

    public function testLiveRedisPingSetExGetAndDel(): void
    {
        $redisUrl = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');
        if (!is_string($redisUrl) || trim($redisUrl) === '') {
            self::markTestSkipped('REDIS_URL is not set; skipping Redis 7 integration test.');
        }

        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);

        $cache = new RedisCache($redisUrl, new JsonLogger($stream));
        $key = 'test:php-clean-ledger:' . bin2hex(random_bytes(8));

        self::assertTrue($cache->isEnabled());
        self::assertTrue($cache->ping());
        self::assertTrue($cache->setEx($key, 30, '{"ok":true}'));
        self::assertSame('{"ok":true}', $cache->get($key));
        self::assertTrue($cache->del($key));
        self::assertNull($cache->get($key));
    }
}
