<?php

declare(strict_types=1);

namespace Atria\Database\Schema\Grammars;

use Atria\Database\Schema\ColumnDefinition;

/**
 * SQLite dialect. Most declared types only suggest how SQLite stores the value.
 *
 * @internal Created by Config for the driver of config/database.php.
 */
final class SqliteSchemaGrammar extends SchemaGrammar
{
    protected function type(ColumnDefinition $column): string
    {
        return match ($column->type) {
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'integer', 'bigInteger', 'foreignId', 'boolean' => 'INTEGER',
            'string' => $this->varcharType($column),
            'text', 'json' => 'TEXT',
            'decimal' => $this->decimalType($column),
            'date' => 'DATE',
            'timestamp' => 'DATETIME',
            default => throw new \InvalidArgumentException("Unsupported column type: {$column->type}"),
        };
    }

    public function compileListTables(): string
    {
        return "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'";
    }

    public function compileListColumns(): string
    {
        return 'SELECT name FROM pragma_table_info(?)';
    }

    public function compileDropAll(array $tables): array
    {
        return [
            'PRAGMA foreign_keys = OFF',
            ...array_map(fn(string $table): string => 'DROP TABLE IF EXISTS ' . $this->quoteIdentifier($table), $tables),
            'PRAGMA foreign_keys = ON',
        ];
    }

    /**
     * PRAGMA foreign_keys is a no-op inside a transaction.
     */
    public function dropAllInTransaction(): bool
    {
        return false;
    }
}
