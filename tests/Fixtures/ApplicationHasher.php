<?php

declare(strict_types=1);

use Atria\Modules\Auth\Contracts\PasswordHasher;

/** The hasher of an application, whose hashes no other hasher accepts. */
final class ApplicationHasher implements PasswordHasher
{
    /** @var list<string> The hashes that passwords were checked against. */
    public array $checked = [];

    public function hash(string $password): string
    {
        return 'app:' . hash('sha256', $password);
    }

    public function verify(string $password, string $hash): bool
    {
        $this->checked[] = $hash;

        return hash_equals($hash, $this->hash($password));
    }

    public function needsRehash(string $hash): bool
    {
        return false;
    }

    public function unknownUserHash(): string
    {
        return 'app:unknown user';
    }
}
