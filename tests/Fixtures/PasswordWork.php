<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

/** The bcrypt rounds the Auth module has run, which is the time its password checks take. */
final class PasswordWork
{
    public static int $rounds = 0;
}

/**
 * PHP finds this function before its own in the calls of this namespace, so the real work
 * of the final NativePasswordHasher can be measured without a clock.
 */
function password_verify(string $password, string $hash): bool
{
    // The first field of a bcrypt hash after its version is the base-2 logarithm of its rounds
    if (preg_match('/^\$2[abxy]\$(\d\d)\$/', $hash, $matches) === 1) {
        PasswordWork::$rounds += 2 ** (int) $matches[1];
    }

    return \password_verify($password, $hash);
}
