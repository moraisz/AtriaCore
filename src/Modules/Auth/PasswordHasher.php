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

    /**
     * Like verify(), but a refusal costs the same as with UNKNOWN_USER_HASH also when the
     * hash is a cheaper bcrypt one, of an older account. Its time then does not tell that
     * the account exists.
     */
    public function verifyAtFullCost(string $password, string $hash): bool
    {
        if ($this->verify($password, $hash)) {
            return true;
        }

        if (preg_match('/^\$2[abxy]\$(\d\d)\$/', $hash, $matches) === 1) {
            $fullCost = (int) substr(self::UNKNOWN_USER_HASH, 4, 2);

            // Each cost is twice the work of the previous one: a check at the cost of the hash
            // and one at each cost from it to the last below the full one add up to the full one
            for ($cost = (int) $matches[1]; $cost < $fullCost; $cost++) {
                $this->verify($password, substr_replace(self::UNKNOWN_USER_HASH, sprintf('%02d', $cost), 4, 2));
            }
        }

        return false;
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }
}
