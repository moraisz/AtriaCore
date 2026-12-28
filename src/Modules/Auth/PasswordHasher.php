<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

class PasswordHasher
{
    /**
     * Hash of a discarded random password, with the algorithm and cost of
     * PASSWORD_DEFAULT. It is a constant because creating it on demand would
     * itself take longer than checking a real one.
     */
    public const string UNKNOWN_USER_HASH = '$2y$12$b3JlM9m2CzfdZjHWsGP2EOllJqcZxsIT4TzcCYRtZaCqhSJpbVlUe';

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }
}
