<?php

declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;

final readonly class AuthContext
{
    public string $userId;
    public Role $role;

    public function __construct(string $userId, Role $role)
    {
        $cleanUserId = trim($userId);
        if ($cleanUserId === '') {
            throw new InvalidArgumentException('Authenticated user_id must not be empty.');
        }

        $this->userId = $cleanUserId;
        $this->role = $role;
    }

    public function canAccessOwner(string $ownerId): bool
    {
        return $this->role === Role::ADMIN || $this->userId === trim($ownerId);
    }
}
