<?php

declare(strict_types=1);

namespace Atria\Http\Contracts;

use Atria\Http\Request;
use Atria\Http\Response;

/**
 * Turns an exception that reached the end of a request into its response. An
 * application registers its own in config/container.php; without one, the Core uses
 * Atria\Http\HttpExceptionHandler, which the application's handler can receive in its
 * constructor to delegate to.
 */
interface ExceptionHandler
{
    /**
     * The handler decides what goes to the log: the Core writes nothing when this
     * returns. If it throws, the Core logs both exceptions and answers by itself.
     *
     * @param Request|null $request Null when the request itself could not be read.
     */
    public function handle(\Throwable $exception, ?Request $request): Response;
}
