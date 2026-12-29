<?php

declare(strict_types=1);

use Atria\Modules\Auth\Contracts\PasswordHasher;

/** Counts the password checks, and uses cheap hashes, to keep tests fast. */
final class CountingHasher implements PasswordHasher
{
    public int $checks = 0;

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function verify(string $password, string $hash): bool
    {
        $this->checks++;

        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return false;
    }

    public function unknownUserHash(): string
    {
        return 'unknown user';
    }
}
