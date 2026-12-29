<?php

declare(strict_types=1);

namespace Atria\Database\Schema\Grammars;

use Atria\Database\Schema\Blueprint;
use Atria\Database\Schema\ColumnDefinition;

/**
 * @internal Extended by the grammar of each driver and used by Schema.
 */
abstract class SchemaGrammar
{
    /**
     * Returns the SQL type for a column, including any dialect-specific key clause.
     */
    abstract protected function type(ColumnDefinition $column): string;

    /**
     * @return array<int, string> CREATE TABLE followed by CREATE INDEX statements.
     */
    public function compileCreate(Blueprint $blueprint): array
    {
        $definitions = [];
        $foreignKeys = [];

        foreach ($blueprint->columns() as $column) {
            $definitions[] = $this->compileColumn($column);

            if ($column->referencesTable !== null) {
                $foreignKeys[] = $this->compileForeignKey($column);
            }
        }

        $inlineIndexes = [];
        $indexStatements = [];
        foreach ($blueprint->indexes() as $index) {
            if ($this->indexesInsideTable()) {
                $inlineIndexes[] = ($index['unique'] ? 'UNIQUE INDEX ' : 'INDEX ') . "{$index['name']} (" . implode(', ', $index['columns']) . ')';
            } else {
                $indexStatements[] = $this->compileIndex($blueprint->table, $index['name'], $index['columns'], $index['unique']);
            }
        }

        $body = implode(', ', array_merge($definitions, $foreignKeys, $inlineIndexes));
        $table = trim("CREATE TABLE IF NOT EXISTS {$blueprint->table} ({$body}) " . $this->tableOptions());

        return [$table, ...$indexStatements];
    }

    public function compileDrop(string $table): string
    {
        return "DROP TABLE IF EXISTS {$table}";
    }

    /**
     * Query listing every table of the current database in a `name` column.
     */
    abstract public function compileListTables(): string;

    /**
     * Query with one `name` column listing the columns of the table bound to its only
     * placeholder, as an unqualified name in another statement would find it.
     */
    abstract public function compileListColumns(): string;

    /**
     * Statements that drop the given tables regardless of foreign keys between them.
     *
     * @param list<string> $tables
     * @return list<string>
     */
    abstract public function compileDropAll(array $tables): array;

    /**
     * Whether compileDropAll() must run in a transaction (and therefore on one connection).
     */
    public function dropAllInTransaction(): bool
    {
        return true;
    }

    protected function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function compileColumn(ColumnDefinition $column): string
    {
        $sql = "{$column->name} {$this->type($column)}";

        if ($column->type === 'id') {
            return $sql;
        }

        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';

        if ($column->useCurrent) {
            $sql .= ' DEFAULT CURRENT_TIMESTAMP';
        } elseif ($column->hasDefault) {
            $sql .= ' DEFAULT ' . $this->defaultValue($column->default);
        }

        if ($column->unique) {
            $sql .= ' UNIQUE';
        }

        return $sql;
    }

    private function compileForeignKey(ColumnDefinition $column): string
    {
        $sql = "FOREIGN KEY ({$column->name}) REFERENCES {$column->referencesTable}({$column->referencesColumn})";

        if ($column->onDelete !== null) {
            $sql .= " ON DELETE {$column->onDelete}";
        }

        return $sql;
    }

    /**
     * @param array<int, string> $columns
     */
    private function compileIndex(string $table, string $name, array $columns, bool $unique): string
    {
        $type = $unique ? 'UNIQUE INDEX' : 'INDEX';

        return "CREATE {$type} IF NOT EXISTS {$name} ON {$table} (" . implode(', ', $columns) . ')';
    }

    /**
     * Whether indexes are declared inside CREATE TABLE, for dialects without
     * CREATE INDEX IF NOT EXISTS.
     */
    protected function indexesInsideTable(): bool
    {
        return false;
    }

    protected function tableOptions(): string
    {
        return '';
    }

    private function defaultValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $this->booleanLiteral($value),
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => "'" . str_replace("'", "''", $value) . "'",
            default => throw new \InvalidArgumentException('Unsupported column default value type: ' . get_debug_type($value)),
        };
    }

    protected function booleanLiteral(bool $value): string
    {
        return $value ? '1' : '0';
    }

    protected function decimalType(ColumnDefinition $column): string
    {
        return sprintf('DECIMAL(%d, %d)', $column->parameters['precision'] ?? 8, $column->parameters['scale'] ?? 2);
    }

    protected function varcharType(ColumnDefinition $column): string
    {
        return sprintf('VARCHAR(%d)', $column->parameters['length'] ?? 255);
    }
}
