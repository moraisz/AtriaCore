<?php

declare(strict_types=1);

namespace Atria\System\Contracts;

/**
 * @internal Used by App and EarlyHints to talk to the server; the Core's tests replace it.
 */
interface WorkerRuntime
{
    /** @param callable(): void $handler */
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
