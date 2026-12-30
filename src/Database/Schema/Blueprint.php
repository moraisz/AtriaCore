<?php

declare(strict_types=1);

namespace Atria\Database\Schema;

/**
 * Dialect-neutral table definition compiled by a SchemaGrammar.
 */
final class Blueprint
{
    /** @var array<int, ColumnDefinition> */
    private array $columns = [];

    /** @var array<int, array{name: string, columns: array<int, string>, unique: bool}> */
    private array $indexes = [];

    /**
     * @internal Created by Schema::create().
     */
    public function __construct(public readonly string $table) {}

    /**
     * Auto-incrementing big integer primary key.
     */
    public function id(string $name = 'id'): ColumnDefinition
    {
        return $this->addColumn('id', $name);
    }

    /** 32-bit integer. SQLite does not enforce the size. */
    public function integer(string $name): ColumnDefinition
    {
        return $this->addColumn('integer', $name);
    }

    /** 64-bit signed integer. For a foreign key to id(), use foreignId(). */
    public function bigInteger(string $name): ColumnDefinition
    {
        return $this->addColumn('bigInteger', $name);
    }

    /**
     * Big integer column matching the type of id(), for foreign keys.
     */
    public function foreignId(string $name): ColumnDefinition
    {
        return $this->addColumn('foreignId', $name);
    }

    /**
     * Text with a maximum length, VARCHAR. SQLite does not enforce the length.
     *
     * @param int $length In characters.
     */
    public function string(string $name, int $length = 255): ColumnDefinition
    {
        return $this->addColumn('string', $name, ['length' => $length]);
    }

    /** Text without a declared length. MySQL and MariaDB limit it to 64 KB. */
    public function text(string $name): ColumnDefinition
    {
        return $this->addColumn('text', $name);
    }

    /**
     * True or false. MySQL, MariaDB and SQLite store 1 or 0 and return that integer; PostgreSQL
     * returns a bool.
     */
    public function boolean(string $name): ColumnDefinition
    {
        return $this->addColumn('boolean', $name);
    }

    /**
     * Exact decimal number, for values such as money. PostgreSQL, MySQL and MariaDB return it as a
     * string; SQLite converts it to an integer or a float, so it may lose precision there.
     *
     * @param int $precision Total number of digits.
     * @param int $scale Digits after the decimal point, out of the total.
     */
    public function decimal(string $name, int $precision = 8, int $scale = 2): ColumnDefinition
    {
        return $this->addColumn('decimal', $name, ['precision' => $precision, 'scale' => $scale]);
    }

    /** Date without a time. */
    public function date(string $name): ColumnDefinition
    {
        return $this->addColumn('date', $name);
    }

    /**
     * Date and time without a time zone: TIMESTAMP in PostgreSQL, DATETIME in the others. The
     * application chooses the time zone of what it stores.
     */
    public function timestamp(string $name): ColumnDefinition
    {
        return $this->addColumn('timestamp', $name);
    }

    /**
     * JSON document: JSONB in PostgreSQL, JSON in MySQL and MariaDB, TEXT, without validation, in
     * SQLite. Queries return the text; decode it in the application.
     */
    public function json(string $name): ColumnDefinition
    {
        return $this->addColumn('json', $name);
    }

    /**
     * Adds `created_at` (defaults to now) and nullable `updated_at`.
     */
    public function timestamps(): void
    {
        $this->timestamp('created_at')->useCurrent();
        $this->timestamp('updated_at')->nullable();
    }

    /**
     * Adds an index on the columns, in the given order.
     *
     * @param array<int, string> $columns
     * @param string|null $name `{table}_{columns}_index` by default, with the columns joined by `_`.
     */
    public function index(array $columns, ?string $name = null): void
    {
        $this->addIndex($columns, $name, false);
    }

    /**
     * Adds a unique index: no two rows may have the same combination of values in the columns.
     *
     * @param array<int, string> $columns
     * @param string|null $name `{table}_{columns}_unique` by default, with the columns joined by `_`.
     */
    public function unique(array $columns, ?string $name = null): void
    {
        $this->addIndex($columns, $name, true);
    }

    /**
     * The declared columns, in order.
     *
     * @internal Called by SchemaGrammar.
     * @return array<int, ColumnDefinition>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * The indexes added by index() and unique(). Those of ColumnDefinition::unique() are not here.
     *
     * @internal Called by SchemaGrammar.
     * @return array<int, array{name: string, columns: array<int, string>, unique: bool}>
     */
    public function indexes(): array
    {
        return $this->indexes;
    }

    /**
     * @param array<string, int> $parameters
     */
    private function addColumn(string $type, string $name, array $parameters = []): ColumnDefinition
    {
        $column = new ColumnDefinition($name, $type, $parameters);
        $this->columns[] = $column;

        return $column;
    }

    /**
     * @param array<int, string> $columns
     */
    private function addIndex(array $columns, ?string $name, bool $unique): void
    {
        $this->indexes[] = [
            'name' => $name ?? $this->table . '_' . implode('_', $columns) . ($unique ? '_unique' : '_index'),
            'columns' => $columns,
            'unique' => $unique,
        ];
    }
}
