<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Atria\Modules\Auth\Contracts\PasswordHasher;

/**
 * Hashes with the password functions of PHP and PASSWORD_DEFAULT.
 *
 * It accepts every hash that password_verify() does, but a refusal only takes the same time
 * for bcrypt ones up to the cost of unknownUserHash(). A costlier bcrypt hash or an Argon2 one,
 * such as those of accounts imported from another system, is refused in its own time, which
 * tells that the account exists. needsRehash() is true for them, so each one stops doing so at
 * the next login of its account, which replaces the hash.
 */
final class NativePasswordHasher implements PasswordHasher
{
    /**
     * Hash of a discarded random password, with the algorithm and cost of
     * PASSWORD_DEFAULT. It is a constant because creating it on demand would
     * itself take longer than checking a real one.
     */
    private const string UNKNOWN_USER_HASH = '$2y$12$b3JlM9m2CzfdZjHWsGP2EOllJqcZxsIT4TzcCYRtZaCqhSJpbVlUe';

    public function hash(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /**
     * A refusal costs the same as with unknownUserHash() also when the hash is a cheaper
     * bcrypt one, of an older account. Its time then does not tell that the account exists.
     * The class describes the hashes for which it does.
     */
    public function verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        if (password_verify($password, $hash)) {
            return true;
        }

        if (preg_match('/^\$2[abxy]\$(\d\d)\$/', $hash, $matches) === 1) {
            $fullCost = (int) substr(self::UNKNOWN_USER_HASH, 4, 2);

            // Each cost is twice the work of the previous one: a check at the cost of the hash
            // and one at each cost from it to the last below the full one add up to the full one
            for ($cost = (int) $matches[1]; $cost < $fullCost; $cost++) {
                password_verify($password, substr_replace(self::UNKNOWN_USER_HASH, sprintf('%02d', $cost), 4, 2));
            }
        }

        return false;
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    public function unknownUserHash(): string
    {
        return self::UNKNOWN_USER_HASH;
    }
}
