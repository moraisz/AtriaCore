<?php

declare(strict_types=1);

namespace Atria\Database\QueryBuilders;

/**
 * SQLite dialect. An INSERT returns the inserted rows through RETURNING.
 *
 * @internal Registered by Config for the driver of config/database.php.
 */
final class SqliteQueryBuilder extends SqlQueryBuilder
{
    protected function unboundedLimit(): string
    {
        return '-1';
    }

    public function createIndex(string $indexName, string $tableName, array $columns): self
    {
        $cols = implode(', ', $columns);
        $this->dbConnection->execute("CREATE INDEX IF NOT EXISTS {$indexName} ON {$tableName} ({$cols})", []);
        return $this;
    }

    public function createUniqueIndex(string $indexName, string $tableName, array $columns): self
    {
        $cols = implode(', ', $columns);
        $this->dbConnection->execute("CREATE UNIQUE INDEX IF NOT EXISTS {$indexName} ON {$tableName} ({$cols})", []);
        return $this;
    }

    public function dropIndex(string $indexName, ?string $tableName = null): self
    {
        $this->dbConnection->execute("DROP INDEX IF EXISTS {$indexName}", []);
        return $this;
    }
}
