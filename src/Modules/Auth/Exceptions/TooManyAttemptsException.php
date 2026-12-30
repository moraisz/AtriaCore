<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

/**
 * The password was not checked, because there were too many attempts. An application
 * can throw it again with a message in its own language.
 */
final class TooManyAttemptsException extends AuthenticationException
{
    /**
     * Always has the status 429 and the Retry-After header. Without a message, creates one in
     * English with the wait in minutes.
     *
     * @param int $retryAfter Seconds until another attempt is accepted.
     */
    public function __construct(public readonly int $retryAfter, ?string $message = null)
    {
        $minutes = $this->minutes();

        parent::__construct(
            $message ?? "Too many attempts. Try again in {$minutes} " . ($minutes === 1 ? 'minute.' : 'minutes.'),
            429,
            ['Retry-After' => (string) $retryAfter],
        );
    }

    /** The wait in whole minutes, rounded up. */
    public function minutes(): int
    {
        return (int) ceil($this->retryAfter / 60);
    }
}
