<?php

namespace Zipavlin\Redline\Providers\Auth;

use Zipavlin\Redline\Contracts\Listable;
use Zipavlin\Redline\Models\User;

/**
 * Closed registration: admins create all users from the dashboard or
 * `php artisan redline:user`; existing users log in normally.
 */
class ClosedAuthProvider extends AuthProvider implements Listable
{
    public static function title(): string
    {
        return 'Closed (admin creates all users - no self-registration)';
    }

    public static function position(): int
    {
        return 5;
    }

    public function canRegister(): bool
    {
        return false;
    }

    public function register(array $data): User
    {
        throw new \RuntimeException('Self-registration is disabled. Contact your administrator.');
    }
}
