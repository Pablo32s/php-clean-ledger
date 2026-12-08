<?php

declare(strict_types=1);

namespace App\Database;

use App\Domain\Account;
use App\Domain\LedgerEntry;
use App\Domain\Transfer;
use App\Security\AuthContext;

interface LedgerRepositoryInterface
{
    public function ping(): bool;

    public function findAccount(string $accountId): ?Account;

    /**
     * @return array{account: Account, entries: list<LedgerEntry>}|null
     */
    public function findAccountWithEntries(string $accountId, int $limit = 50): ?array;

    public function executeTransfer(Transfer $transfer, int $expectedFromVersion, AuthContext $actor): string;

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
    public function findAuditLogs(int $limit = 50): array;
}
