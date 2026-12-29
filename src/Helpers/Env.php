<?php

declare(strict_types=1);

namespace Atria\Helpers;

use InvalidArgumentException;

/**
 * Reads environment variables for the files in config/.
 *
 * Only the environment of the process counts: a .env file is not loaded. A variable that
 * is not set gives the default; one set to an empty string is set.
 */
final class Env
{
    /** Returns the variable as a string, without conversion, or the default when it is not set. */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        if ($value === false) {
            return $default;
        }

        return $value;
    }

    /**
     * Returns the variable as an integer, or the default when it is not set.
     *
     * @return ($default is null ? int|null : int)
     * @throws InvalidArgumentException When the variable is set to something that is not an integer.
     */
    public static function int(string $key, ?int $default = null): ?int
    {
        $value = getenv($key);

        if ($value === false) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            ?? throw new InvalidArgumentException("Environment variable {$key} must be an integer.");
    }

    /**
     * Returns the variable as a boolean, or the default when it is not set. Accepts what
     * FILTER_VALIDATE_BOOL accepts; an empty string is false.
     *
     * @return ($default is null ? bool|null : bool)
     * @throws InvalidArgumentException When the variable is set to something that is not a boolean.
     */
    public static function bool(string $key, ?bool $default = null): ?bool
    {
        $value = getenv($key);

        if ($value === false) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            ?? throw new InvalidArgumentException("Environment variable {$key} must be a boolean.");
    }
}
