<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

use Atria\Http\Exceptions\HttpException;

/** A new password does not satisfy PasswordRule. */
final class InvalidPasswordException extends HttpException
{
    /** Always has the status 422. The message tells the visitor what to correct. */
    public function __construct(string $message)
    {
        parent::__construct($message, 422);
    }
}
