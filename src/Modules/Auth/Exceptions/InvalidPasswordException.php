<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

use Atria\Http\Exceptions\HttpException;

final class InvalidPasswordException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 422);
    }
}
