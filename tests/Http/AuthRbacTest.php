<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Cache\CacheInterface;
use App\Database\LedgerRepositoryInterface;
use App\Domain\Account;
use App\Domain\Currency;
use App\Domain\LedgerEntry;
use App\Domain\Transfer;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Router;
use App\Http\Routes;
use App\Observability\JsonLogger;
use App\Security\AuthContext;
use App\Security\JwtService;
use App\Security\Role;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class AuthRbacTest extends TestCase
{
    private const string OWNER_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const string OWNER_B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const string ADMIN_ID = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const string ACCOUNT_A = '11111111-1111-4111-8111-111111111111';
    private const string ACCOUNT_B = '22222222-2222-4222-8222-222222222222';

    private JwtService $jwt;
    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->jwt = new JwtService('rbac-http-test-secret');

        $accountA = new Account(
            id: self::ACCOUNT_A,
            ownerId: self::OWNER_A,
            name: 'Owner A ARS',
            currency: Currency::ARS,
            balanceCents: 100000,
            version: 1,
            createdAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );

        $accountB = new Account(
            id: self::ACCOUNT_B,
            ownerId: self::OWNER_B,
            name: 'Owner B ARS',
            currency: Currency::ARS,
            balanceCents: 50000,
            version: 1,
            createdAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );

        $repository = new class ([$accountA->id => $accountA, $accountB->id => $accountB]) implements LedgerRepositoryInterface {
            /**
             * @param array<string, Account> $accounts
             */
            public function __construct(private array $accounts) {}

            public function ping(): bool
            {
                return true;
            }

            public function findAccount(string $accountId): ?Account
            {
                return $this->accounts[$accountId] ?? null;
            }

            /**
             * @return array{account: Account, entries: list<LedgerEntry>}|null
             */
            public function findAccountWithEntries(string $accountId, int $limit = 50): ?array
            {
                $account = $this->findAccount($accountId);
                if ($account === null) {
                    return null;
                }

                return [
                    'account' => $account,
                    'entries' => [],
                ];
            }

            public function executeTransfer(Transfer $transfer, int $expectedFromVersion, AuthContext $actor): string
            {
                return $transfer->transactionId;
            }

            /**
             * @return list<array{
             *     id: int,
             *     actor_id: string,
             *     actor_role: string,
             *     action: string,
             *     resource_id: string,
             *     payload: array<string, mixed>,
             *     created_at: string
             * }>
             */
            public function findAuditLogs(int $limit = 50): array
            {
                return [
                    [
                        'id' => 1,
                        'actor_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                        'actor_role' => 'user',
                        'action' => 'transfer.completed',
                        'resource_id' => '99999999-9999-4999-8999-999999999999',
                        'payload' => ['amount_cents' => 5000],
                        'created_at' => '2026-01-01T00:00:00+00:00',
                    ],
                ];
            }
        };

        $memoryCache = new class implements CacheInterface {
            /** @var array<string, string> */
            private array $store = [];

            public function isEnabled(): bool
            {
                return true;
            }

            public function ping(): bool
            {
                return true;
            }

            public function get(string $key): ?string
            {
                return $this->store[$key] ?? null;
            }

            public function setEx(string $key, int $ttlSeconds, string $value): bool
            {
                $this->store[$key] = $value;

                return true;
            }

            public function del(string ...$keys): bool
            {
                foreach ($keys as $key) {
                    unset($this->store[$key]);
                }

                return true;
            }
        };

        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);

        $router = new Router();
        Routes::register($router, static fn (): LedgerRepositoryInterface => $repository, $this->jwt, $memoryCache);
        $this->kernel = new Kernel($router, new JsonLogger($stream));
    }

    public function testHealthAndReadyRemainPublic(): void
    {
        $health = $this->kernel->handle(new Request('GET', '/health'));
        $ready = $this->kernel->handle(new Request('GET', '/ready'));

        self::assertSame(200, $health->status);
        self::assertSame(200, $ready->status);

        $readyPayload = $this->decodeJson($ready->body);
        self::assertSame('ready', $readyPayload['status'] ?? null);
        self::assertIsArray($readyPayload['checks'] ?? null);
        self::assertSame('ok', $readyPayload['checks']['postgres'] ?? null);
        self::assertSame('ok', $readyPayload['checks']['redis'] ?? null);
    }

    public function testProtectedEndpointsReturn401WithoutAuthorizationHeader(): void
    {
        $accountResponse = $this->kernel->handle(new Request('GET', '/accounts/' . self::ACCOUNT_A));
        self::assertSame(401, $accountResponse->status);
        self::assertSame(['error' => 'unauthorized'], $this->decodeJson($accountResponse->body));

        $transferResponse = $this->kernel->handle(new Request(
            method: 'POST',
            path: '/transfers',
            body: json_encode([
                'from_account_id' => self::ACCOUNT_A,
                'to_account_id' => self::ACCOUNT_B,
                'amount_cents' => 1000,
                'expected_from_version' => 1,
                'reference' => 'No auth',
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(401, $transferResponse->status);
        self::assertSame(['error' => 'unauthorized'], $this->decodeJson($transferResponse->body));

        $auditResponse = $this->kernel->handle(new Request('GET', '/audit-logs'));
        self::assertSame(401, $auditResponse->status);
        self::assertSame(['error' => 'unauthorized'], $this->decodeJson($auditResponse->body));
    }

    public function testProtectedEndpointReturns401WithCorruptToken(): void
    {
        $response = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_A,
            headers: ['Authorization' => 'Bearer not.a.valid.jwt'],
        ));

        self::assertSame(401, $response->status);
        self::assertSame(['error' => 'unauthorized'], $this->decodeJson($response->body));
    }

    public function testUserCannotReadAnotherUsersAccountEvenWhenCached(): void
    {
        $tokenUserA = $this->jwt->issue(self::OWNER_A, Role::USER);
        $tokenUserB = $this->jwt->issue(self::OWNER_B, Role::USER);

        $warmCache = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_A,
            headers: ['Authorization' => 'Bearer ' . $tokenUserA],
        ));
        self::assertSame(200, $warmCache->status);
        self::assertSame('MISS', $warmCache->header('X-Cache'));

        $response = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_A,
            headers: ['Authorization' => 'Bearer ' . $tokenUserB],
        ));

        self::assertSame(403, $response->status);
        self::assertSame(['error' => 'forbidden'], $this->decodeJson($response->body));
    }

    public function testUserCannotTransferFromAnotherUsersAccountIdorBlocked(): void
    {
        $tokenUserB = $this->jwt->issue(self::OWNER_B, Role::USER);

        $response = $this->kernel->handle(new Request(
            method: 'POST',
            path: '/transfers',
            headers: ['Authorization' => 'Bearer ' . $tokenUserB],
            body: json_encode([
                'from_account_id' => self::ACCOUNT_A,
                'to_account_id' => self::ACCOUNT_B,
                'amount_cents' => 5000,
                'expected_from_version' => 1,
                'reference' => 'IDOR transfer attempt',
            ], JSON_THROW_ON_ERROR),
        ));

        self::assertSame(403, $response->status);
        self::assertSame(['error' => 'forbidden'], $this->decodeJson($response->body));
    }

    public function testUserCanReadAndTransferFromOwnAccount(): void
    {
        $tokenUserA = $this->jwt->issue(self::OWNER_A, Role::USER);

        $readResponse = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_A,
            headers: ['Authorization' => 'Bearer ' . $tokenUserA],
        ));

        self::assertSame(200, $readResponse->status);
        self::assertSame('MISS', $readResponse->header('X-Cache'));
        $readPayload = $this->decodeJson($readResponse->body);
        self::assertIsArray($readPayload['account'] ?? null);
        self::assertSame(self::ACCOUNT_A, $readPayload['account']['id'] ?? null);

        $cachedResponse = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_A,
            headers: ['Authorization' => 'Bearer ' . $tokenUserA],
        ));
        self::assertSame(200, $cachedResponse->status);
        self::assertSame('HIT', $cachedResponse->header('X-Cache'));

        $transferResponse = $this->kernel->handle(new Request(
            method: 'POST',
            path: '/transfers',
            headers: ['Authorization' => 'Bearer ' . $tokenUserA],
            body: json_encode([
                'from_account_id' => self::ACCOUNT_A,
                'to_account_id' => self::ACCOUNT_B,
                'amount_cents' => 5000,
                'expected_from_version' => 1,
                'reference' => 'Authorized owner transfer',
            ], JSON_THROW_ON_ERROR),
        ));

        self::assertSame(201, $transferResponse->status);
        $transferPayload = $this->decodeJson($transferResponse->body);
        self::assertIsString($transferPayload['transaction_id'] ?? null);
        self::assertSame(5000, $transferPayload['amount_cents'] ?? null);
    }

    public function testAdminCanAuditAnyUsersAccountAndReadAuditLogsWhileUserGets403(): void
    {
        $userToken = $this->jwt->issue(self::OWNER_A, Role::USER);
        $adminToken = $this->jwt->issue(self::ADMIN_ID, Role::ADMIN);

        $userAudit = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/audit-logs',
            headers: ['Authorization' => 'Bearer ' . $userToken],
        ));
        self::assertSame(403, $userAudit->status);
        self::assertSame(['error' => 'forbidden'], $this->decodeJson($userAudit->body));

        $adminAudit = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/audit-logs',
            headers: ['Authorization' => 'Bearer ' . $adminToken],
        ));
        self::assertSame(200, $adminAudit->status);
        $auditPayload = $this->decodeJson($adminAudit->body);
        self::assertIsArray($auditPayload['audit_logs'] ?? null);
        self::assertCount(1, $auditPayload['audit_logs']);

        $responseA = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_A,
            headers: ['Authorization' => 'Bearer ' . $adminToken],
        ));
        $responseB = $this->kernel->handle(new Request(
            method: 'GET',
            path: '/accounts/' . self::ACCOUNT_B,
            headers: ['Authorization' => 'Bearer ' . $adminToken],
        ));

        self::assertSame(200, $responseA->status);
        self::assertSame(200, $responseB->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
