<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Contracts;

/**
 * Creates and checks the password hashes of the `users` table. An application replaces
 * NativePasswordHasher by registering its own for this contract in config/container.php.
 */
interface PasswordHasher
{
    /**
     * The hash to store for a new password, with at most 255 characters.
     */
    public function hash(#[\SensitiveParameter] string $password): string;

    /**
     * Whether the hash is of the password.
     *
     * A refusal must take the same time with every hash this hasher accepts, including the
     * older or cheaper ones, and with unknownUserHash(). Otherwise the response time of the
     * login tells whether an email has an account. A hash in a format it does not know is
     * refused, without an exception.
     */
    public function verify(#[\SensitiveParameter] string $password, string $hash): bool;

    /**
     * Whether the hash is outdated. The login then replaces it by a new one of the password
     * that was just accepted.
     */
    public function needsRehash(string $hash): bool;

    /**
     * The hash that the password is checked against when the email has no account.
     *
     * It must be one that verify() accepts as valid but no known password matches, such as
     * the hash of a discarded random password, and be ready to return: creating it on demand
     * would take time that a login with an account does not.
     */
    public function unknownUserHash(): string;
}
