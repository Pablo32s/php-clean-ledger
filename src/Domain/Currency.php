<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exception\DomainValidationException;

enum Currency: string
{
    case ARS = 'ARS';
    case USD = 'USD';

    public static function fromString(string $value): self
    {
        $normalized = strtoupper(trim($value));

        return self::tryFrom($normalized)
            ?? throw new DomainValidationException(sprintf('Unsupported currency: %s', $value));
    }
}
