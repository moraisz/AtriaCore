<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Closure;
use Atria\Database\Contracts\QueryBuilder;

/**
 * What the classes that write to the module's tables share.
 *
 * @internal Used by AuthManager and AttemptLimiter.
 */
trait AuthTables
{
    /** @var Closure(): QueryBuilder */
    private readonly Closure $queryBuilderResolver;

    private function queryBuilder(): QueryBuilder
    {
        return ($this->queryBuilderResolver)();
    }

    /**
     * Rows are only deleted by id: deletes by different indexes, in parallel, can deadlock.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function deleteById(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            // MySQL reads an inserted row back, and a parallel request may have deleted it
            if (isset($row['id'])) {
                $this->queryBuilder()->deleteFrom($table)->where('id', '=', $row['id'])->execute();
            }
        }
    }

    /** In UTC, whatever the time zone of PHP or of the database. */
    private function databaseTimestamp(int $unixTimestamp): string
    {
        return gmdate('Y-m-d H:i:s', $unixTimestamp);
    }
}
