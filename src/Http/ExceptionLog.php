<?php

declare(strict_types=1);

namespace Atria\Http;

/**
 * Writes exceptions to the PHP error log.
 *
 * @internal Used by HttpExceptionHandler and App.
 */
final class ExceptionLog
{
    /**
     * Writes the exception, its stack trace and the exceptions that caused it, without the arguments
     * of the calls.
     *
     * @param string $context Text that goes before the exception.
     */
    public static function write(\Throwable $exception, string $context = ''): void
    {
        error_log(($context === '' ? '' : "{$context} ") . self::describe($exception));
    }

    /**
     * Describes the exception and what caused it. getTraceAsString() is not used because it
     * includes the arguments of the calls, which may be passwords or tokens.
     */
    private static function describe(\Throwable $exception): string
    {
        $description = sprintf(
            '%s: %s in %s:%d',
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
        );

        foreach ($exception->getTrace() as $index => $frame) {
            $description .= sprintf(
                "\n#%d %s: %s%s%s()",
                $index,
                isset($frame['file'], $frame['line']) ? "{$frame['file']}:{$frame['line']}" : '[internal function]',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        $previous = $exception->getPrevious();

        return $previous === null ? $description : "$description\nCaused by " . self::describe($previous);
    }
}
