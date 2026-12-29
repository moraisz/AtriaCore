<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

use Atria\Http\Exceptions\HttpException;

/** The request could not be authenticated. An application may extend it for its own cases. */
class AuthenticationException extends HttpException
{
    /**
     * The message reaches the client when the status is below 500, so it must not have secrets.
     *
     * @param array<string, string> $headers Headers of the response with this status.
     */
    public function __construct(string $message, int $statusCode = 401, array $headers = [])
    {
        parent::__construct($message, $statusCode, $headers);
    }
}
