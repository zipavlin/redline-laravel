<?php

namespace Zipavlin\Redline\Providers\Auth;

use Zipavlin\Redline\Models\User;

/**
 * Cloud auth: authentication and user management are handled by the remote
 * Redline cloud service, so neither self-registration nor local login applies.
 */
class CloudAuthProvider extends AuthProvider
{
    public function canRegister(): bool
    {
        return false;
    }

    public function canLogin(): bool
    {
        return false;
    }

    public function register(array $data): User
    {
        throw new \RuntimeException('CloudAuthProvider: user management is handled by the remote service.');
    }

    public function login(array $data): array
    {
        throw new \RuntimeException('CloudAuthProvider: login is handled by the remote service.');
    }
}
