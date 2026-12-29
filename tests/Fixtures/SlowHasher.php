<?php

declare(strict_types=1);

use Atria\Modules\Auth\Contracts\PasswordHasher;

/**
 * Waits after each password check, so that what runs in parallel can change the
 * password in between. Its new hashes are cheap, and always due for an update.
 */
final class SlowHasher implements PasswordHasher
{
    /** @param Closure(): mixed $wait */
    public function __construct(private readonly Closure $wait) {}

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function verify(string $password, string $hash): bool
    {
        $valid = password_verify($password, $hash);
        ($this->wait)();

        return $valid;
    }

    public function needsRehash(string $hash): bool
    {
        return true;
    }

    public function unknownUserHash(): string
    {
        return 'unknown user';
    }
}
