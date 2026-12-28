<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

use Atria\Http\Exceptions\HttpException;

class AuthenticationException extends HttpException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $message, int $statusCode = 401, array $headers = [])
    {
        parent::__construct($message, $statusCode, $headers);
    }
}
