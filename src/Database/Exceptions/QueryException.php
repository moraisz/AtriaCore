<?php

declare(strict_types=1);

namespace Atria\Database\Exceptions;

use RuntimeException;

/**
 * Database error raised by every driver, with the SQLSTATE of the failure.
 */
final class QueryException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $sqlState = 'HY000',
        ?\Throwable $previous = null,
        private readonly bool $uniqueViolation = false,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function sqlState(): string
    {
        return $this->sqlState;
    }

    /**
     * Whether a unique index or primary key already has the value. Drivers whose
     * SQLSTATE does not tell it from other constraints say so in the constructor.
     */
    public function isUniqueViolation(): bool
    {
        return $this->uniqueViolation || $this->sqlState === '23505';
    }

    /**
     * SQLSTATE class 08 means the connection itself failed.
     */
    public function isConnectionError(): bool
    {
        return str_starts_with($this->sqlState, '08');
    }
}
