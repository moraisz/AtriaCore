<?php

declare(strict_types=1);

use Atria\Modules\Auth\PasswordHasher;

/** Counts the password checks. An unknown hash is answered at once, to keep tests fast. */
final class CountingHasher extends PasswordHasher
{
    public int $checks = 0;

    public function verify(string $password, string $hash): bool
    {
        $this->checks++;

        return $hash !== self::UNKNOWN_USER_HASH && parent::verify($password, $hash);
    }
}
