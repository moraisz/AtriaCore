<?php

declare(strict_types=1);

namespace Atria\Database\Schema\Grammars;

use Atria\Database\Schema\ColumnDefinition;

/**
 * MySQL and MariaDB dialect. Tables use InnoDB and utf8mb4, and declare their indexes inside
 * CREATE TABLE.
 *
 * @internal Created by Config for the driver of config/database.php.
 */
final class MySqlSchemaGrammar extends SchemaGrammar
{
    protected function type(ColumnDefinition $column): string
    {
        return match ($column->type) {
            'id' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
            'integer' => 'INT',
            'bigInteger' => 'BIGINT',
            'foreignId' => 'BIGINT UNSIGNED',
            'string' => $this->varcharType($column),
            'text' => 'TEXT',
            'boolean' => 'TINYINT(1)',
            'decimal' => $this->decimalType($column),
            'date' => 'DATE',
            'timestamp' => 'DATETIME',
            'json' => 'JSON',
            default => throw new \InvalidArgumentException("Unsupported column type: {$column->type}"),
        };
    }

    protected function indexesInsideTable(): bool
    {
        return true;
    }

    protected function tableOptions(): string
    {
        return 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    }

    public function compileListTables(): string
    {
        return "SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'";
    }

    public function compileListColumns(): string
    {
        return 'SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?';
    }

    /**
     * FOREIGN_KEY_CHECKS is per connection, hence dropAllInTransaction() pinning one.
     */
    public function compileDropAll(array $tables): array
    {
        return [
            'SET FOREIGN_KEY_CHECKS = 0',
            'DROP TABLE IF EXISTS ' . implode(', ', array_map($this->quoteIdentifier(...), $tables)),
            'SET FOREIGN_KEY_CHECKS = 1',
        ];
    }

    protected function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
