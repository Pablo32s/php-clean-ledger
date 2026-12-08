<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exception\DomainValidationException;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class LedgerEntry
{
    public string $transactionId;
    public string $accountId;
    public int $amountCents;
    public ?int $id;
    public ?DateTimeImmutable $createdAt;

    public function __construct(
        string $transactionId,
        string $accountId,
        int $amountCents,
        ?int $id = null,
        ?DateTimeImmutable $createdAt = null,
    ) {
        if (trim($transactionId) === '') {
            throw new DomainValidationException('LedgerEntry transaction_id must not be empty.');
        }

        if (trim($accountId) === '') {
            throw new DomainValidationException('LedgerEntry account_id must not be empty.');
        }

        if ($amountCents === 0) {
            throw new DomainValidationException('LedgerEntry amount_cents must be non-zero.');
        }

        $this->transactionId = trim($transactionId);
        $this->accountId = trim($accountId);
        $this->amountCents = $amountCents;
        $this->id = $id;
        $this->createdAt = $createdAt;
    }

    /**
     * @return array{
     *     id: int|null,
     *     transaction_id: string,
     *     account_id: string,
     *     amount_cents: int,
     *     created_at: string|null
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'transaction_id' => $this->transactionId,
            'account_id' => $this->accountId,
            'amount_cents' => $this->amountCents,
            'created_at' => $this->createdAt?->format(DateTimeInterface::ATOM),
        ];
    }
}
