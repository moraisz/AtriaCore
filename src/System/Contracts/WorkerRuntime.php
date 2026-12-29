<?php

declare(strict_types=1);

namespace Atria\System\Contracts;

/**
 * What the Core needs from the server that runs the PHP worker.
 *
 * @internal Used by App and EarlyHints to talk to the server; the Core's tests replace it.
 */
interface WorkerRuntime
{
    /**
     * Waits for the next request and runs the handler for it.
     *
     * @param callable(): void $handler
     * @return bool false when the worker must stop.
     */
    public function handle(callable $handler): bool;

    /**
     * Sends a 103 Early Hints response with the given Link header values, inside
     * or outside worker mode. Does nothing where the server cannot send a 103. The
     * final response must keep its own status and Link headers.
     *
     * @param list<string> $links
     */
    public function sendEarlyHints(array $links): void;
}
