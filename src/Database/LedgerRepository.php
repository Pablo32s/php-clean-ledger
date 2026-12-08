<?php

declare(strict_types=1);

namespace App\Database;

use App\Domain\Account;
use App\Domain\Currency;
use App\Domain\Exception\AccountNotFoundException;
use App\Domain\Exception\ConcurrencyConflictException;
use App\Domain\Exception\DomainValidationException;
use App\Domain\Exception\InsufficientFundsException;
use App\Domain\LedgerEntry;
use App\Domain\Transfer;
use App\Security\AuthContext;
use DateTimeImmutable;
use DateTimeInterface;
use PDO;
use Throwable;

final readonly class LedgerRepository implements LedgerRepositoryInterface
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private PDO $pdo,
    ) {}

    public function ping(): bool
    {
        try {
            $stmt = $this->pdo->query('SELECT 1');

            return $stmt !== false && (int) $stmt->fetchColumn() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    public function findAccount(string $accountId): ?Account
    {
        if (!self::isValidUuid($accountId)) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, owner_id, name, currency, balance_cents, version, created_at
             FROM accounts
             WHERE id = :id',
        );
        $stmt->execute(['id' => $accountId]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        return self::hydrateAccount($row);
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

        $safeLimit = max(1, min($limit, 200));

        $stmt = $this->pdo->prepare(
            'SELECT id, transaction_id, account_id, amount_cents, created_at
             FROM ledger_entries
             WHERE account_id = :account_id
             ORDER BY created_at DESC, id DESC
             LIMIT :limit',
        );
        $stmt->bindValue('account_id', $account->id, PDO::PARAM_STR);
        $stmt->bindValue('limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();
        $entries = [];

        foreach ($rows as $row) {
            $entries[] = self::hydrateEntry($row);
        }

        return [
            'account' => $account,
            'entries' => $entries,
        ];
    }

    public function executeTransfer(Transfer $transfer, int $expectedFromVersion, AuthContext $actor): string
    {
        if ($expectedFromVersion < 1) {
            throw new DomainValidationException('expected_from_version must be >= 1.');
        }

        if (
            !self::isValidUuid($transfer->transactionId)
            || !self::isValidUuid($transfer->fromAccountId)
            || !self::isValidUuid($transfer->toAccountId)
            || !self::isValidUuid($actor->userId)
        ) {
            throw new DomainValidationException('Account, transaction, and actor IDs must be valid UUIDs.');
        }

        $entries = $transfer->entries();

        $this->pdo->beginTransaction();

        try {
            $debitStmt = $this->pdo->prepare(
                'UPDATE accounts
                 SET balance_cents = balance_cents - :debit_amount,
                     version = version + 1
                 WHERE id = :id
                   AND version = :expected_version
                   AND currency = :currency
                   AND balance_cents >= :min_balance',
            );
            $debitStmt->execute([
                'debit_amount' => $transfer->amountCents,
                'id' => $transfer->fromAccountId,
                'expected_version' => $expectedFromVersion,
                'currency' => $transfer->currency->value,
                'min_balance' => $transfer->amountCents,
            ]);

            if ($debitStmt->rowCount() === 0) {
                $this->throwSourceAccountFailure($transfer, $expectedFromVersion);
            }

            $creditStmt = $this->pdo->prepare(
                'UPDATE accounts
                 SET balance_cents = balance_cents + :credit_amount,
                     version = version + 1
                 WHERE id = :id
                   AND currency = :currency',
            );
            $creditStmt->execute([
                'credit_amount' => $transfer->amountCents,
                'id' => $transfer->toAccountId,
                'currency' => $transfer->currency->value,
            ]);

            if ($creditStmt->rowCount() === 0) {
                $this->throwDestinationAccountFailure($transfer);
            }

            $txStmt = $this->pdo->prepare(
                'INSERT INTO ledger_transactions (id, reference)
                 VALUES (:id, :reference)',
            );
            $txStmt->execute([
                'id' => $transfer->transactionId,
                'reference' => $transfer->reference,
            ]);

            $entryStmt = $this->pdo->prepare(
                'INSERT INTO ledger_entries (transaction_id, account_id, amount_cents)
                 VALUES (:transaction_id, :account_id, :amount_cents)',
            );

            foreach ($entries as $entry) {
                $entryStmt->execute([
                    'transaction_id' => $entry->transactionId,
                    'account_id' => $entry->accountId,
                    'amount_cents' => $entry->amountCents,
                ]);
            }

            $auditPayload = json_encode([
                'from_account_id' => $transfer->fromAccountId,
                'to_account_id' => $transfer->toAccountId,
                'currency' => $transfer->currency->value,
                'amount_cents' => $transfer->amountCents,
                'expected_from_version' => $expectedFromVersion,
                'reference' => $transfer->reference,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $auditStmt = $this->pdo->prepare(
                'INSERT INTO audit_logs (actor_id, actor_role, action, resource_id, payload)
                 VALUES (:actor_id, :actor_role, :action, :resource_id, :payload)',
            );
            $auditStmt->execute([
                'actor_id' => $actor->userId,
                'actor_role' => $actor->role->value,
                'action' => 'transfer.completed',
                'resource_id' => $transfer->transactionId,
                'payload' => $auditPayload,
            ]);

            $this->pdo->commit();

            return $transfer->transactionId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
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
        $safeLimit = max(1, min($limit, 200));

        $stmt = $this->pdo->prepare(
            'SELECT id, actor_id, actor_role, action, resource_id, payload, created_at
             FROM audit_logs
             ORDER BY created_at DESC, id DESC
             LIMIT :limit',
        );
        $stmt->bindValue('limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();
        $logs = [];

        foreach ($rows as $row) {
            $rawPayload = self::asString($row['payload'] ?? '{}');
            $decodedPayload = json_decode($rawPayload, true);
            /** @var array<string, mixed> $payload */
            $payload = is_array($decodedPayload) ? $decodedPayload : [];

            $logs[] = [
                'id' => self::asInt($row['id'] ?? 0),
                'actor_id' => self::asString($row['actor_id'] ?? ''),
                'actor_role' => self::asString($row['actor_role'] ?? ''),
                'action' => self::asString($row['action'] ?? ''),
                'resource_id' => self::asString($row['resource_id'] ?? ''),
                'payload' => $payload,
                'created_at' => (new DateTimeImmutable(self::asString($row['created_at'] ?? 'now')))
                    ->format(DateTimeInterface::ATOM),
            ];
        }

        return $logs;
    }

    private function throwSourceAccountFailure(Transfer $transfer, int $expectedFromVersion): never
    {
        $stmt = $this->pdo->prepare(
            'SELECT balance_cents, version, currency FROM accounts WHERE id = :id',
        );
        $stmt->execute(['id' => $transfer->fromAccountId]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new AccountNotFoundException(sprintf('Source account not found: %s', $transfer->fromAccountId));
        }

        $currency = self::asString($row['currency'] ?? '');
        if (trim($currency) !== $transfer->currency->value) {
            throw new DomainValidationException('Source account currency does not match transfer currency.');
        }

        $currentVersion = self::asInt($row['version'] ?? 0);
        if ($currentVersion !== $expectedFromVersion) {
            throw new ConcurrencyConflictException(sprintf(
                'Optimistic locking conflict on account %s: expected version %d, current version %d.',
                $transfer->fromAccountId,
                $expectedFromVersion,
                $currentVersion,
            ));
        }

        $balanceCents = self::asInt($row['balance_cents'] ?? 0);
        if ($balanceCents < $transfer->amountCents) {
            throw new InsufficientFundsException(sprintf(
                'Insufficient funds on account %s.',
                $transfer->fromAccountId,
            ));
        }

        throw new ConcurrencyConflictException(sprintf(
            'Concurrent modification prevented transfer from account %s.',
            $transfer->fromAccountId,
        ));
    }

    private function throwDestinationAccountFailure(Transfer $transfer): never
    {
        $stmt = $this->pdo->prepare('SELECT currency FROM accounts WHERE id = :id');
        $stmt->execute(['id' => $transfer->toAccountId]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new AccountNotFoundException(sprintf('Destination account not found: %s', $transfer->toAccountId));
        }

        throw new DomainValidationException('Destination account currency does not match transfer currency.');
    }

    private static function isValidUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, trim($value)) === 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrateAccount(array $row): Account
    {
        return new Account(
            id: self::asString($row['id'] ?? ''),
            ownerId: self::asString($row['owner_id'] ?? ''),
            name: self::asString($row['name'] ?? ''),
            currency: Currency::fromString(self::asString($row['currency'] ?? '')),
            balanceCents: self::asInt($row['balance_cents'] ?? 0),
            version: self::asInt($row['version'] ?? 1),
            createdAt: new DateTimeImmutable(self::asString($row['created_at'] ?? 'now')),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrateEntry(array $row): LedgerEntry
    {
        return new LedgerEntry(
            transactionId: self::asString($row['transaction_id'] ?? ''),
            accountId: self::asString($row['account_id'] ?? ''),
            amountCents: self::asInt($row['amount_cents'] ?? 0),
            id: self::asInt($row['id'] ?? 0),
            createdAt: new DateTimeImmutable(self::asString($row['created_at'] ?? 'now')),
        );
    }

    private static function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
