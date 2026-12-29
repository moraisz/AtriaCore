<?php

declare(strict_types=1);

use Atria\Modules\Auth\PasswordHasher;

/**
 * Waits after each password check, so that what runs in parallel can change the
 * password in between. Its new hashes are cheap, and always due for an update.
 */
final class SlowHasher extends PasswordHasher
{
    /** @param Closure(): mixed $wait */
    public function __construct(private readonly Closure $wait) {}

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function verifyAtFullCost(string $password, string $hash): bool
    {
        return $this->verify($password, $hash);
    }

    public function verify(string $password, string $hash): bool
    {
        $valid = parent::verify($password, $hash);
        ($this->wait)();

        return $valid;
    }
}
