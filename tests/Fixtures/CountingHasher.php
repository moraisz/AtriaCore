<?php

declare(strict_types=1);

use Atria\Modules\Auth\PasswordHasher;

/** Counts the password checks, and answers a refusal at once, to keep tests fast. */
final class CountingHasher extends PasswordHasher
{
    public int $checks = 0;

    public function verifyAtFullCost(string $password, string $hash): bool
    {
        $this->checks++;

        return $hash !== self::UNKNOWN_USER_HASH && $this->verify($password, $hash);
    }
}
