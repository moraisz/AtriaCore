<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Atria\Modules\Auth\Exceptions\InvalidPasswordException;

/**
 * What a new password must satisfy: only its length matters, not its composition.
 */
final readonly class PasswordRule
{
    /** bcrypt silently ignores what comes after. */
    public const int MAX_BYTES = 72;

    public function __construct(private int $minLength) {}

    /**
     * Accepts the password or throws, with a message that tells the visitor what to correct.
     *
     * @throws InvalidPasswordException When it is too short, is longer than MAX_BYTES or has a null
     *                                  character.
     */
    public function check(#[\SensitiveParameter] string $password): void
    {
        if (str_contains($password, "\0")) {
            throw new InvalidPasswordException('The password must not have null characters.');
        }

        if ($this->length($password) < $this->minLength) {
            throw new InvalidPasswordException("The password must have at least {$this->minLength} characters.");
        }

        if (strlen($password) > self::MAX_BYTES) {
            throw new InvalidPasswordException(sprintf(
                'The password must have at most %d bytes; accented letters and symbols take more than one.',
                self::MAX_BYTES,
            ));
        }
    }

    /**
     * Without mbstring an accented letter counts as its bytes.
     */
    private function length(#[\SensitiveParameter] string $password): int
    {
        return function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
    }
}
