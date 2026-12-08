<?php

declare(strict_types=1);

namespace App\Http;

use App\Cache\CacheInterface;
use App\Database\LedgerRepositoryInterface;
use App\Domain\Exception\AccountNotFoundException;
use App\Domain\Exception\DomainValidationException;
use App\Domain\LedgerEntry;
use App\Domain\Transfer;
use App\Security\AuthContext;
use App\Security\Exception\ForbiddenException;
use App\Security\Exception\UnauthorizedException;
use App\Security\JwtService;
use App\Security\Role;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

final readonly class Routes
{
    private const int ACCOUNT_CACHE_TTL_SECONDS = 60;

    /**
     * @param callable(): LedgerRepositoryInterface $getRepository
     */
    public static function register(
        Router $router,
        callable $getRepository,
        JwtService $jwtService,
        CacheInterface $cache,
    ): void {
        $router->get('/health', static fn (Request $request): Response => Response::json([
            'status' => 'ok',
            'service' => 'php-clean-ledger',
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
        ]));

        $router->get('/ready', static function (Request $request) use ($getRepository, $cache): Response {
            try {
                $postgresReady = $getRepository()->ping();
            } catch (Throwable) {
                $postgresReady = false;
            }

            $redisStatus = 'disabled';
            if ($cache->isEnabled()) {
                $redisStatus = $cache->ping() ? 'ok' : 'degraded';
            }

            return Response::json([
                'status' => $postgresReady ? 'ready' : 'not_ready',
                'checks' => [
                    'postgres' => $postgresReady ? 'ok' : 'error',
                    'redis' => $redisStatus,
                ],
            ], $postgresReady ? 200 : 503);
        });

        $router->get('/accounts/{id}', static function (Request $request) use ($getRepository, $jwtService, $cache): Response {
            $auth = self::authenticate($request, $jwtService);

            $accountId = $request->param('id') ?? '';
            $cacheKey = self::accountCacheKey($accountId);

            $cachedJson = $cache->get($cacheKey);
            if ($cachedJson !== null) {
                $cachedPayload = json_decode($cachedJson, true);
                if (
                    is_array($cachedPayload)
                    && is_array($cachedPayload['account'] ?? null)
                    && is_string($cachedPayload['account']['owner_id'] ?? null)
                ) {
                    if (!$auth->canAccessOwner($cachedPayload['account']['owner_id'])) {
                        throw new ForbiddenException('Access to account is forbidden.');
                    }

                    /** @var array<string, mixed> $cachedPayload */
                    return Response::json($cachedPayload, 200, ['X-Cache' => 'HIT']);
                }
            }

            $result = $getRepository()->findAccountWithEntries($accountId);
            if ($result === null) {
                throw new AccountNotFoundException(sprintf('Account not found: %s', $accountId));
            }

            if (!$auth->canAccessOwner($result['account']->ownerId)) {
                throw new ForbiddenException('Access to account is forbidden.');
            }

            $responsePayload = [
                'account' => $result['account']->toArray(),
                'entries' => array_map(
                    static fn (LedgerEntry $entry): array => $entry->toArray(),
                    $result['entries'],
                ),
            ];

            $cache->setEx(
                $cacheKey,
                self::ACCOUNT_CACHE_TTL_SECONDS,
                json_encode($responsePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );

            return Response::json($responsePayload, 200, ['X-Cache' => 'MISS']);
        });

        $router->post('/transfers', static function (Request $request) use ($getRepository, $jwtService, $cache): Response {
            $auth = self::authenticate($request, $jwtService);

            $payload = json_decode($request->body, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
                return Response::json([
                    'error' => [
                        'code' => 'invalid_json',
                        'message' => 'Request body must be a valid JSON object.',
                        'request_id' => $request->requestId,
                    ],
                ], 400);
            }

            $fromAccountId = $payload['from_account_id'] ?? null;
            $toAccountId = $payload['to_account_id'] ?? null;
            $amountCents = $payload['amount_cents'] ?? null;
            $expectedFromVersion = $payload['expected_from_version'] ?? null;
            $reference = $payload['reference'] ?? null;

            if (!is_string($fromAccountId) || trim($fromAccountId) === '') {
                throw new DomainValidationException('Field from_account_id must be a non-empty string.');
            }

            if (!is_string($toAccountId) || trim($toAccountId) === '') {
                throw new DomainValidationException('Field to_account_id must be a non-empty string.');
            }

            if (!is_int($amountCents) || $amountCents <= 0) {
                throw new DomainValidationException('Field amount_cents must be a positive integer.');
            }

            if (!is_int($expectedFromVersion) || $expectedFromVersion < 1) {
                throw new DomainValidationException('Field expected_from_version must be an integer >= 1.');
            }

            if (!is_string($reference) || trim($reference) === '') {
                throw new DomainValidationException('Field reference must be a non-empty string.');
            }

            if (trim($fromAccountId) === trim($toAccountId)) {
                throw new DomainValidationException('Source and destination accounts must be different.');
            }

            $repo = $getRepository();
            $fromAccount = $repo->findAccount($fromAccountId);
            if ($fromAccount === null) {
                throw new AccountNotFoundException(sprintf('Source account not found: %s', $fromAccountId));
            }

            if (!$auth->canAccessOwner($fromAccount->ownerId)) {
                throw new ForbiddenException('Transfer from an account owned by another user is forbidden.');
            }

            $toAccount = $repo->findAccount($toAccountId);
            if ($toAccount === null) {
                throw new AccountNotFoundException(sprintf('Destination account not found: %s', $toAccountId));
            }

            $transfer = Transfer::betweenAccounts(
                from: $fromAccount,
                to: $toAccount,
                amountCents: $amountCents,
                reference: $reference,
            );

            $transactionId = $repo->executeTransfer($transfer, $expectedFromVersion, $auth);

            $cache->del(
                self::accountCacheKey($transfer->fromAccountId),
                self::accountCacheKey($transfer->toAccountId),
            );

            return Response::json([
                'transaction_id' => $transactionId,
                'from_account_id' => $transfer->fromAccountId,
                'to_account_id' => $transfer->toAccountId,
                'currency' => $transfer->currency->value,
                'amount_cents' => $transfer->amountCents,
                'reference' => $transfer->reference,
            ], 201);
        });

        $router->get('/audit-logs', static function (Request $request) use ($getRepository, $jwtService): Response {
            $auth = self::authenticate($request, $jwtService);
            if ($auth->role !== Role::ADMIN) {
                throw new ForbiddenException('Admin role is required to view audit logs.');
            }

            return Response::json([
                'audit_logs' => $getRepository()->findAuditLogs(50),
            ]);
        });
    }

    private static function accountCacheKey(string $accountId): string
    {
        return 'account:' . trim($accountId);
    }

    private static function authenticate(Request $request, JwtService $jwtService): AuthContext
    {
        $authorization = $request->header('Authorization');
        if ($authorization === null || preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches) !== 1) {
            throw new UnauthorizedException('Missing or invalid Authorization header.');
        }

        return $jwtService->verify($matches[1]);
    }
}
