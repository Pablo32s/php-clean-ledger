<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exception\DomainValidationException;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class Account
{
    public string $id;
    public string $ownerId;
    public string $name;
    public Currency $currency;
    public int $balanceCents;
    public int $version;
    public DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        string $ownerId,
        string $name,
        Currency $currency,
        int $balanceCents,
        int $version,
        DateTimeImmutable $createdAt,
    ) {
        if (trim($id) === '') {
            throw new DomainValidationException('Account id must not be empty.');
        }

        if (trim($ownerId) === '') {
            throw new DomainValidationException('Account owner_id must not be empty.');
        }

        if (trim($name) === '') {
            throw new DomainValidationException('Account name must not be empty.');
        }

        if ($balanceCents < 0) {
            throw new DomainValidationException('Account balance_cents must be >= 0.');
        }

        if ($version < 1) {
            throw new DomainValidationException('Account version must be >= 1.');
        }

        $this->id = trim($id);
        $this->ownerId = trim($ownerId);
        $this->name = trim($name);
        $this->currency = $currency;
        $this->balanceCents = $balanceCents;
        $this->version = $version;
        $this->createdAt = $createdAt;
    }

    /**
     * @return array{
     *     id: string,
     *     owner_id: string,
     *     name: string,
     *     currency: string,
     *     balance_cents: int,
     *     version: int,
     *     created_at: string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'owner_id' => $this->ownerId,
            'name' => $this->name,
            'currency' => $this->currency->value,
            'balance_cents' => $this->balanceCents,
            'version' => $this->version,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
        ];
    }
}
