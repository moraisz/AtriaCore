<?php

declare(strict_types=1);

namespace Atria\Http\Exceptions;

/**
 * Ends the request with an HTTP status, such as 404 or 422. Applications throw it and may extend it.
 *
 * With the default handler, HttpExceptionHandler, the client sees the message when the status is
 * below 500, so it must not contain internal details.
 */
class HttpException extends \InvalidArgumentException
{
    /**
     * Receives the message, the status and the headers of the response. The status is not validated.
     *
     * @param array<string, string> $headers Headers of the response with this status.
     */
    public function __construct(string $message, private readonly int $statusCode, private readonly array $headers = [])
    {
        parent::__construct($message);
    }

    /** The HTTP status of the response. */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * The headers of the response, such as Retry-After. The default handler leaves them out when it
     * redirects a form or answers a status from 500 up.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
