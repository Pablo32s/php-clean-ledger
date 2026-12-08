<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Cache\RedisCache;
use App\Database\LedgerRepository;
use App\Database\LedgerRepositoryInterface;
use App\Database\PdoFactory;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Router;
use App\Http\Routes;
use App\Observability\JsonLogger;
use App\Security\JwtService;

$logger = new JsonLogger();

$repository = null;
$getRepository = static function () use (&$repository): LedgerRepositoryInterface {
    if (!$repository instanceof LedgerRepositoryInterface) {
        $repository = new LedgerRepository(PdoFactory::fromEnvironment());
    }

    return $repository;
};

$cache = RedisCache::fromEnvironment($logger);

$router = new Router();
Routes::register($router, $getRepository, JwtService::fromEnvironment(), $cache);

$kernel = new Kernel($router, $logger);
$response = $kernel->handle(Request::fromGlobals());
$response->emit();
