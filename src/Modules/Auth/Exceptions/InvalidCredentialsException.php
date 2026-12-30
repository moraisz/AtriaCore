<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

/** The password is wrong, or the email has no account. On login it does not tell which. */
final class InvalidCredentialsException extends AuthenticationException
{
    /** Always has the status 401. An application can pass a message in its own language. */
    public function __construct(string $message = 'Invalid credentials.')
    {
        parent::__construct($message);
    }
}
