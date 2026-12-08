#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Security\JwtService;
use App\Security\Role;

$argv = $_SERVER['argv'] ?? [];
if (!is_array($argv)) {
    fwrite(STDERR, "Unable to read CLI arguments.\n");
    exit(1);
}

$userId = $argv[1] ?? null;
$roleInput = $argv[2] ?? null;
$ttlInput = $argv[3] ?? '3600';

if (!is_string($userId) || trim($userId) === '' || !is_string($roleInput)) {
    fwrite(STDERR, "Usage: php bin/issue-token.php <user_id> <user|admin> [ttl_seconds]\n");
    exit(1);
}

$role = Role::tryFrom(strtolower(trim($roleInput)));
if ($role === null) {
    fwrite(STDERR, "Invalid role. Allowed values: user, admin.\n");
    exit(1);
}

if (!is_string($ttlInput) || !ctype_digit($ttlInput) || (int) $ttlInput <= 0) {
    fwrite(STDERR, "TTL must be a positive integer (seconds).\n");
    exit(1);
}

$token = JwtService::fromEnvironment()->issue(trim($userId), $role, (int) $ttlInput);
fwrite(STDOUT, $token . PHP_EOL);
