<?php

declare(strict_types=1);

namespace Atria\Database\Schema;

use Atria\Database\Contracts\DatabaseConnection;
use Atria\Database\Schema\Grammars\SchemaGrammar;
use Closure;

final class Schema
{
    /**
     * @internal Created by Config.
     */
    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly SchemaGrammar $grammar,
    ) {}

    /**
     * Creates the table and its indexes when the table does not exist yet.
     *
     * @param Closure(Blueprint): void $callback
     */
    public function create(string $table, Closure $callback): void
    {
        $blueprint = new Blueprint($table);
        $callback($blueprint);

        foreach ($this->grammar->compileCreate($blueprint) as $sql) {
            $this->connection->execute($sql, []);
        }
    }

    public function drop(string $table): void
    {
        $this->connection->execute($this->grammar->compileDrop($table), []);
    }

    /**
     * Names of every table in the current database.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        return $this->names($this->grammar->compileListTables());
    }

    /**
     * Names of the table's columns, or an empty list when the table does not exist.
     *
     * @return list<string>
     */
    public function columns(string $table): array
    {
        return $this->names($this->grammar->compileListColumns(), [$table]);
    }

    /**
     * Drops every table of the current database, ignoring foreign keys between them.
     */
    public function dropAllTables(): void
    {
        $tables = $this->tables();

        if ($tables === []) {
            return;
        }

        $statements = $this->grammar->compileDropAll($tables);

        if (!$this->grammar->dropAllInTransaction()) {
            foreach ($statements as $sql) {
                $this->connection->execute($sql, []);
            }

            return;
        }

        $this->connection->beginTransaction();

        try {
            foreach ($statements as $sql) {
                $this->connection->execute($sql, []);
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollback();
            }

            throw $e;
        }
    }

    /**
     * @param array<int, mixed> $bindings
     * @return list<string> The `name` column of the result.
     */
    private function names(string $sql, array $bindings = []): array
    {
        return array_values(array_filter(
            array_column($this->connection->execute($sql, $bindings)->rows, 'name'),
            is_string(...),
        ));
    }
}
