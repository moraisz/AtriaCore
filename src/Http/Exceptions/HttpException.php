<?php

declare(strict_types=1);

namespace Atria\Http\Exceptions;

class HttpException extends \InvalidArgumentException
{
    /**
     * @param array<string, string> $headers Headers of the response with this status.
     */
    public function __construct(string $message, private readonly int $statusCode, private readonly array $headers = [])
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
