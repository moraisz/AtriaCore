<?php

declare(strict_types=1);

namespace Atria\Database\Contracts;

use Atria\Database\Result;

/**
 * A connection that can keep a query planned on the server, for the few queries that
 * run on almost every request.
 *
 * @internal Used through SqlQueryBuilder::prepared().
 */
interface PreparesQueries
{
    /**
     * Same result as execute(). The text of the query must be constant, with every
     * value in the bindings.
     *
     * @param array<int, mixed> $bindings
     */
    public function executePrepared(string $query, array $bindings): Result;
}
