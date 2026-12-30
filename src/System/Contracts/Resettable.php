<?php

declare(strict_types=1);

namespace Atria\System\Contracts;

/**
 * A service that outlives the request, in worker mode, and holds state of the request.
 *
 * Implement it in a singleton that cannot be registered with Container::scoped().
 */
interface Resettable
{
    /**
     * Drops the state of the request that ended. Called after every request, including those
     * that fail, when the container has already created the service.
     */
    public function reset(): void;
}
