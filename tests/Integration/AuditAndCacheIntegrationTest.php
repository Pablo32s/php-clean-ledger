<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cache\RedisCache;
use App\Database\LedgerRepository;
use App\Database\LedgerRepositoryInterface;
use App\Database\PdoFactory;
use App\Domain\Currency;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Router;
use App\Http\Routes;
use App\Observability\JsonLogger;
use App\Security\JwtService;
use App\Security\Role;
use PDO;
use PHPUnit\Framework\TestCase;

final class AuditAndCacheIntegrationTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?RedisCache $cache = null;
    private ?Kernel $kernel = null;
    private ?JwtService $jwt = null;

    /** @var list<string> */
    private array $createdAccountIds = [];

    /** @var list<string> */
    private array $createdTransactionIds = [];

    protected function setUp(): void
    {
        $databaseUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
        $redisUrl = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');

        if (
            !is_string($databaseUrl) || trim($databaseUrl) === ''
            || !is_string($redisUrl) || trim($redisUrl) === ''
        ) {
            self::markTestSkipped('DATABASE_URL and REDIS_URL are required for full audit + cache integration tests.');
        }

        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);
        $logger = new JsonLogger($stream);

        $this->pdo = PdoFactory::fromDatabaseUrl($databaseUrl);
        $repository = new LedgerRepository($this->pdo);
        $this->cache = new RedisCache($redisUrl, $logger);
        $this->jwt = new JwtService('integration-jwt-secret');

        $router = new Router();
        Routes::register($router, static fn (): LedgerRepositoryInterface => $repository, $this->jwt, $this->cache);
        $this->kernel = new Kernel($router, $logger);
    }

    protected function tearDown(): void
    {
        if ($this->cache !== null) {
            foreach ($this->createdAccountIds as $accountId) {
                $this->cache->del('account:' . $accountId);
            }
        }

        if ($this->pdo !== null) {
            if ($this->createdTransactionIds !== []) {
                $auditStmt = $this->pdo->prepare('DELETE FROM audit_logs WHERE resource_id = :id');
                $entryStmt = $this->pdo->prepare('DELETE FROM ledger_entries WHERE transaction_id = :id');
                $txStmt = $this->pdo->prepare('DELETE FROM ledger_transactions WHERE id = :id');
                foreach ($this->createdTransactionIds as $txId) {
                    $auditStmt->execute(['id' => $txId]);
                    $entryStmt->execute(['id' => $txId]);
                    $txStmt->execute(['id' => $txId]);
                }
            }

            if ($this->createdAccountIds !== []) {
                $accStmt = $this->pdo->prepare('DELETE FROM accounts WHERE id = :id');
                foreach ($this->createdAccountIds as $accountId) {
                    $accStmt->execute(['id' => $accountId]);
                }
            }
        }

        $this->createdAccountIds = [];
        $this->createdTransactionIds = [];
    }

    public function testTransferInvalidatesBothAccountsCacheAndRecordsAuditLogVisibleOnlyToAdmin(): void
    {
        $ownerA = self::generateUuidV4();
        $ownerB = self::generateUuidV4();
        $adminId = self::generateUuidV4();

        $accountA = $this->insertAccount($ownerA, 'Cache Source ARS', Currency::ARS, 80000);
        $accountB = $this->insertAccount($ownerB, 'Cache Target ARS', Currency::ARS, 20000);

        $tokenA = $this->jwt()->issue($ownerA, Role::USER);
        $tokenB = $this->jwt()->issue($ownerB, Role::USER);
        $adminToken = $this->jwt()->issue($adminId, Role::ADMIN);

        // 1. First reads -> MISS
        $readA1 = $this->kernel()->handle(new Request('GET', '/accounts/' . $accountA, ['Authorization' => 'Bearer ' . $tokenA]));
        $readB1 = $this->kernel()->handle(new Request('GET', '/accounts/' . $accountB, ['Authorization' => 'Bearer ' . $tokenB]));
        self::assertSame(200, $readA1->status);
        self::assertSame('MISS', $readA1->header('X-Cache'));
        self::assertSame(200, $readB1->status);
        self::assertSame('MISS', $readB1->header('X-Cache'));

        // 2. Second reads -> HIT
        $readA2 = $this->kernel()->handle(new Request('GET', '/accounts/' . $accountA, ['Authorization' => 'Bearer ' . $tokenA]));
        $readB2 = $this->kernel()->handle(new Request('GET', '/accounts/' . $accountB, ['Authorization' => 'Bearer ' . $tokenB]));
        self::assertSame(200, $readA2->status);
        self::assertSame('HIT', $readA2->header('X-Cache'));
        self::assertSame(200, $readB2->status);
        self::assertSame('HIT', $readB2->header('X-Cache'));

        // 3. Transfer -> 201 + audit_logs + invalidates BOTH caches
        $transferRes = $this->kernel()->handle(new Request(
            method: 'POST',
            path: '/transfers',
            headers: ['Authorization' => 'Bearer ' . $tokenA],
            body: json_encode([
                'from_account_id' => $accountA,
                'to_account_id' => $accountB,
                'amount_cents' => 15000,
                'expected_from_version' => 1,
                'reference' => 'Cache invalidation & audit test',
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(201, $transferRes->status);

        $transferPayload = $this->decodeJson($transferRes->body);
        $txId = $transferPayload['transaction_id'] ?? null;
        self::assertIsString($txId);
        $this->createdTransactionIds[] = $txId;

        // 4. Subsequent reads -> MISS with updated balances and versions
        $readA3 = $this->kernel()->handle(new Request('GET', '/accounts/' . $accountA, ['Authorization' => 'Bearer ' . $tokenA]));
        $readB3 = $this->kernel()->handle(new Request('GET', '/accounts/' . $accountB, ['Authorization' => 'Bearer ' . $tokenB]));

        self::assertSame('MISS', $readA3->header('X-Cache'));
        self::assertSame('MISS', $readB3->header('X-Cache'));

        $payloadA3 = $this->decodeJson($readA3->body);
        $payloadB3 = $this->decodeJson($readB3->body);
        self::assertIsArray($payloadA3['account'] ?? null);
        self::assertIsArray($payloadB3['account'] ?? null);
        self::assertSame(65000, $payloadA3['account']['balance_cents'] ?? null);
        self::assertSame(2, $payloadA3['account']['version'] ?? null);
        self::assertSame(35000, $payloadB3['account']['balance_cents'] ?? null);
        self::assertSame(2, $payloadB3['account']['version'] ?? null);

        // 5. GET /audit-logs -> 403 for USER, 200 with recorded event for ADMIN
        $userAudit = $this->kernel()->handle(new Request('GET', '/audit-logs', ['Authorization' => 'Bearer ' . $tokenA]));
        self::assertSame(403, $userAudit->status);
        self::assertSame(['error' => 'forbidden'], $this->decodeJson($userAudit->body));

        $adminAudit = $this->kernel()->handle(new Request('GET', '/audit-logs', ['Authorization' => 'Bearer ' . $adminToken]));
        self::assertSame(200, $adminAudit->status);
        $auditPayload = $this->decodeJson($adminAudit->body);
        self::assertIsArray($auditPayload['audit_logs'] ?? null);

        $matching = array_values(array_filter(
            $auditPayload['audit_logs'],
            static fn (mixed $item): bool => is_array($item) && ($item['resource_id'] ?? null) === $txId,
        ));
        self::assertCount(1, $matching);
        self::assertSame('transfer.completed', $matching[0]['action'] ?? null);
        self::assertSame($ownerA, $matching[0]['actor_id'] ?? null);
        self::assertSame('user', $matching[0]['actor_role'] ?? null);
    }

    private function insertAccount(string $ownerId, string $name, Currency $currency, int $balanceCents): string
    {
        $id = self::generateUuidV4();

        $stmt = $this->db()->prepare(
            'INSERT INTO accounts (id, owner_id, name, currency, balance_cents, version)
             VALUES (:id, :owner_id, :name, :currency, :balance_cents, 1)',
        );
        $stmt->execute([
            'id' => $id,
            'owner_id' => $ownerId,
            'name' => $name,
            'currency' => $currency->value,
            'balance_cents' => $balanceCents,
        ]);

        $this->createdAccountIds[] = $id;

        return $id;
    }

    private function db(): PDO
    {
        self::assertNotNull($this->pdo);

        return $this->pdo;
    }

    private function kernel(): Kernel
    {
        self::assertNotNull($this->kernel);

        return $this->kernel;
    }

    private function jwt(): JwtService
    {
        self::assertNotNull($this->jwt);

        return $this->jwt;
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

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
