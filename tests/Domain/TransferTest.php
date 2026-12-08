<?php

declare(strict_types=1);

namespace Tests\Domain;

use App\Domain\Account;
use App\Domain\Currency;
use App\Domain\Exception\DomainValidationException;
use App\Domain\Transfer;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TransferTest extends TestCase
{
    public function testTransferGeneratesZeroSumDoubleEntryPair(): void
    {
        $from = new Account(
            id: '11111111-1111-4111-8111-111111111111',
            ownerId: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            name: 'Treasury ARS',
            currency: Currency::ARS,
            balanceCents: 100000,
            version: 1,
            createdAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );

        $to = new Account(
            id: '22222222-2222-4222-8222-222222222222',
            ownerId: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            name: 'Operating ARS',
            currency: Currency::ARS,
            balanceCents: 50000,
            version: 1,
            createdAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );

        $transfer = Transfer::betweenAccounts($from, $to, 25000, 'Invoice #42');
        $entries = $transfer->entries();

        self::assertCount(2, $entries);
        self::assertSame($transfer->transactionId, $entries[0]->transactionId);
        self::assertSame($transfer->transactionId, $entries[1]->transactionId);
        self::assertSame($from->id, $entries[0]->accountId);
        self::assertSame(-25000, $entries[0]->amountCents);
        self::assertSame($to->id, $entries[1]->accountId);
        self::assertSame(25000, $entries[1]->amountCents);
        self::assertSame(0, $entries[0]->amountCents + $entries[1]->amountCents);
    }

    public function testRejectsZeroAmount(): void
    {
        $this->expectException(DomainValidationException::class);

        new Transfer(
            fromAccountId: '11111111-1111-4111-8111-111111111111',
            toAccountId: '22222222-2222-4222-8222-222222222222',
            fromCurrency: Currency::ARS,
            toCurrency: Currency::ARS,
            amountCents: 0,
            reference: 'Zero transfer',
        );
    }

    public function testRejectsNegativeAmount(): void
    {
        $this->expectException(DomainValidationException::class);

        new Transfer(
            fromAccountId: '11111111-1111-4111-8111-111111111111',
            toAccountId: '22222222-2222-4222-8222-222222222222',
            fromCurrency: Currency::USD,
            toCurrency: Currency::USD,
            amountCents: -100,
            reference: 'Negative transfer',
        );
    }

    public function testRejectsSameSourceAndDestinationAccount(): void
    {
        $this->expectException(DomainValidationException::class);

        new Transfer(
            fromAccountId: '11111111-1111-4111-8111-111111111111',
            toAccountId: '11111111-1111-4111-8111-111111111111',
            fromCurrency: Currency::ARS,
            toCurrency: Currency::ARS,
            amountCents: 500,
            reference: 'Self transfer',
        );
    }

    public function testRejectsDifferentCurrencies(): void
    {
        $this->expectException(DomainValidationException::class);

        new Transfer(
            fromAccountId: '11111111-1111-4111-8111-111111111111',
            toAccountId: '33333333-3333-4333-8333-333333333333',
            fromCurrency: Currency::ARS,
            toCurrency: Currency::USD,
            amountCents: 1000,
            reference: 'Cross-currency transfer',
        );
    }

    public function testRejectsEmptyReference(): void
    {
        $this->expectException(DomainValidationException::class);

        new Transfer(
            fromAccountId: '11111111-1111-4111-8111-111111111111',
            toAccountId: '22222222-2222-4222-8222-222222222222',
            fromCurrency: Currency::ARS,
            toCurrency: Currency::ARS,
            amountCents: 1000,
            reference: '   ',
        );
    }
}
