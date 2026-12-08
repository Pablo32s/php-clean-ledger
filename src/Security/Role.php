<?php

declare(strict_types=1);

namespace App\Security;

enum Role: string
{
    case USER = 'user';
    case ADMIN = 'admin';
}
