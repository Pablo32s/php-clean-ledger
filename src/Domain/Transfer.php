<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exception\DomainValidationException;
use LogicException;

final readonly class Transfer
{
    public string $transactionId;
    public string $fromAccountId;
    public string $toAccountId;
    public Currency $currency;
    public int $amountCents;
    public string $reference;

    public function __construct(
        string $fromAccountId,
        string $toAccountId,
        Currency $fromCurrency,
        Currency $toCurrency,
        int $amountCents,
        string $reference,
        ?string $transactionId = null,
    ) {
        $fromId = trim($fromAccountId);
        $toId = trim($toAccountId);
        $cleanReference = trim($reference);

        if ($fromId === '' || $toId === '') {
            throw new DomainValidationException('Source and destination account IDs are required.');
        }

        if ($fromId === $toId) {
            throw new DomainValidationException('Source and destination accounts must be different.');
        }

        if ($fromCurrency !== $toCurrency) {
            throw new DomainValidationException(sprintf(
                'Currency mismatch: cannot transfer from %s to %s.',
                $fromCurrency->value,
                $toCurrency->value,
            ));
        }

        if ($amountCents <= 0) {
            throw new DomainValidationException('Transfer amount_cents must be greater than zero.');
        }

        if ($cleanReference === '') {
            throw new DomainValidationException('Transfer reference must not be empty.');
        }

        $resolvedTransactionId = $transactionId !== null ? trim($transactionId) : self::generateUuidV4();
        if ($resolvedTransactionId === '') {
            throw new DomainValidationException('Transfer transaction_id must not be empty.');
        }

        $this->transactionId = $resolvedTransactionId;
        $this->fromAccountId = $fromId;
        $this->toAccountId = $toId;
        $this->currency = $fromCurrency;
        $this->amountCents = $amountCents;
        $this->reference = $cleanReference;
    }

    public static function betweenAccounts(
        Account $from,
        Account $to,
        int $amountCents,
        string $reference,
        ?string $transactionId = null,
    ): self {
        return new self(
            fromAccountId: $from->id,
            toAccountId: $to->id,
            fromCurrency: $from->currency,
            toCurrency: $to->currency,
            amountCents: $amountCents,
            reference: $reference,
            transactionId: $transactionId,
        );
    }

    /**
     * Generates the two immutable double-entry postings (-amount and +amount) guaranteed to sum to zero.
     *
     * @return array{0: LedgerEntry, 1: LedgerEntry}
     */
    public function entries(): array
    {
        $debit = new LedgerEntry(
            transactionId: $this->transactionId,
            accountId: $this->fromAccountId,
            amountCents: -$this->amountCents,
        );

        $credit = new LedgerEntry(
            transactionId: $this->transactionId,
            accountId: $this->toAccountId,
            amountCents: $this->amountCents,
        );

        if ($debit->amountCents + $credit->amountCents !== 0) {
            throw new LogicException('Double-entry invariant violated: entries must sum to zero.');
        }

        return [$debit, $credit];
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
