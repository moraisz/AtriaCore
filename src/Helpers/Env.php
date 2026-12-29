<?php

declare(strict_types=1);

namespace Atria\Helpers;

use InvalidArgumentException;

final class Env
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        if ($value === false) {
            return $default;
        }

        return $value;
    }

    /**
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
     * Accepts what FILTER_VALIDATE_BOOL accepts; an empty string is false.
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
