<?php

declare(strict_types=1);

namespace App\Cache;

interface CacheInterface
{
    public function isEnabled(): bool;

    public function ping(): bool;

    public function get(string $key): ?string;

    public function setEx(string $key, int $ttlSeconds, string $value): bool;

    public function del(string ...$keys): bool;
}
