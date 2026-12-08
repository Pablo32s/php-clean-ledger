<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\LedgerRepository;
use App\Database\PdoFactory;
use App\Domain\Currency;
use App\Domain\Exception\ConcurrencyConflictException;
use App\Domain\Exception\InsufficientFundsException;
use App\Domain\Transfer;
use App\Security\AuthContext;
use App\Security\Role;
use PDO;
use PHPUnit\Framework\TestCase;

final class LedgerRepositoryTest extends TestCase
{
    private const string ACTOR_ID = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private ?PDO $pdo = null;
    private ?LedgerRepository $repository = null;

    /** @var list<string> */
    private array $createdAccountIds = [];

    /** @var list<string> */
    private array $createdTransactionIds = [];

    protected function setUp(): void
    {
        $databaseUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
        if (!is_string($databaseUrl) || trim($databaseUrl) === '') {
            self::markTestSkipped('DATABASE_URL is not set; skipping PostgreSQL integration tests.');
        }

        $this->pdo = PdoFactory::fromDatabaseUrl($databaseUrl);
        $this->repository = new LedgerRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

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

        $this->createdTransactionIds = [];
        $this->createdAccountIds = [];
    }

    public function testPingReturnsTrue(): void
    {
        self::assertTrue($this->repo()->ping());
    }

    public function testExecuteTransferUpdatesBalancesVersionsZeroSumEntriesAndAuditLog(): void
    {
        $fromId = $this->insertAccount('Integration Source', Currency::ARS, 50000);
        $toId = $this->insertAccount('Integration Target', Currency::ARS, 10000);
        $actor = new AuthContext(self::ACTOR_ID, Role::USER);

        $transfer = new Transfer(
            fromAccountId: $fromId,
            toAccountId: $toId,
            fromCurrency: Currency::ARS,
            toCurrency: Currency::ARS,
            amountCents: 12500,
            reference: 'Integration transfer #1',
        );

        $transactionId = $this->repo()->executeTransfer($transfer, 1, $actor);
        $this->createdTransactionIds[] = $transactionId;

        self::assertSame($transfer->transactionId, $transactionId);

        $fromResult = $this->repo()->findAccountWithEntries($fromId);
        $toResult = $this->repo()->findAccountWithEntries($toId);

        self::assertNotNull($fromResult);
        self::assertNotNull($toResult);

        self::assertSame(37500, $fromResult['account']->balanceCents);
        self::assertSame(2, $fromResult['account']->version);
        self::assertCount(1, $fromResult['entries']);
        self::assertSame(-12500, $fromResult['entries'][0]->amountCents);

        self::assertSame(22500, $toResult['account']->balanceCents);
        self::assertSame(2, $toResult['account']->version);
        self::assertCount(1, $toResult['entries']);
        self::assertSame(12500, $toResult['entries'][0]->amountCents);

        $sumStmt = $this->db()->prepare(
            'SELECT COALESCE(SUM(amount_cents), 0) FROM ledger_entries WHERE transaction_id = :tx_id',
        );
        $sumStmt->execute(['tx_id' => $transactionId]);
        self::assertSame(0, (int) $sumStmt->fetchColumn());

        $auditLogs = $this->repo()->findAuditLogs(20);
        $matching = array_values(array_filter(
            $auditLogs,
            static fn (array $log): bool => $log['resource_id'] === $transactionId,
        ));
        self::assertCount(1, $matching);
        self::assertSame('transfer.completed', $matching[0]['action']);
        self::assertSame(self::ACTOR_ID, $matching[0]['actor_id']);
        self::assertSame('user', $matching[0]['actor_role']);
        self::assertSame(12500, $matching[0]['payload']['amount_cents'] ?? null);
    }

    public function testExecuteTransferThrowsInsufficientFundsAndRollsBack(): void
    {
        $fromId = $this->insertAccount('Low Balance', Currency::USD, 500);
        $toId = $this->insertAccount('Receiver USD', Currency::USD, 1000);
        $actor = new AuthContext(self::ACTOR_ID, Role::USER);

        $transfer = new Transfer(
            fromAccountId: $fromId,
            toAccountId: $toId,
            fromCurrency: Currency::USD,
            toCurrency: Currency::USD,
            amountCents: 600,
            reference: 'Overdraft attempt',
        );

        try {
            $this->repo()->executeTransfer($transfer, 1, $actor);
            self::fail('Expected InsufficientFundsException was not thrown.');
        } catch (InsufficientFundsException) {
            $from = $this->repo()->findAccount($fromId);
            $to = $this->repo()->findAccount($toId);

            self::assertNotNull($from);
            self::assertNotNull($to);
            self::assertSame(500, $from->balanceCents);
            self::assertSame(1, $from->version);
            self::assertSame(1000, $to->balanceCents);
            self::assertSame(1, $to->version);
        }
    }

    public function testExecuteTransferThrowsConcurrencyConflictOnStaleVersion(): void
    {
        $fromId = $this->insertAccount('Concurrent Source', Currency::ARS, 100000);
        $toId = $this->insertAccount('Concurrent Target', Currency::ARS, 0);
        $actor = new AuthContext(self::ACTOR_ID, Role::USER);

        $firstTransfer = new Transfer(
            fromAccountId: $fromId,
            toAccountId: $toId,
            fromCurrency: Currency::ARS,
            toCurrency: Currency::ARS,
            amountCents: 10000,
            reference: 'First concurrent write',
        );

        $txId = $this->repo()->executeTransfer($firstTransfer, 1, $actor);
        $this->createdTransactionIds[] = $txId;

        $staleTransfer = new Transfer(
            fromAccountId: $fromId,
            toAccountId: $toId,
            fromCurrency: Currency::ARS,
            toCurrency: Currency::ARS,
            amountCents: 10000,
            reference: 'Stale version write',
        );

        try {
            $this->repo()->executeTransfer($staleTransfer, 1, $actor);
            self::fail('Expected ConcurrencyConflictException was not thrown.');
        } catch (ConcurrencyConflictException) {
            $from = $this->repo()->findAccount($fromId);
            $to = $this->repo()->findAccount($toId);

            self::assertNotNull($from);
            self::assertNotNull($to);
            self::assertSame(90000, $from->balanceCents);
            self::assertSame(2, $from->version);
            self::assertSame(10000, $to->balanceCents);
            self::assertSame(2, $to->version);
        }
    }

    private function insertAccount(string $name, Currency $currency, int $balanceCents): string
    {
        $id = self::generateUuidV4();
        $ownerId = self::generateUuidV4();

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

    private function repo(): LedgerRepository
    {
        self::assertNotNull($this->repository);

        return $this->repository;
    }

    private function db(): PDO
    {
        self::assertNotNull($this->pdo);

        return $this->pdo;
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
