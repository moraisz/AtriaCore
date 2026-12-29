<?php

declare(strict_types=1);

namespace Atria\Database\Contracts;

/**
 * Builds and runs one query at a time. The query is sent by execute(), first(), exists() or
 * affected(), and success clears the builder for the next one.
 *
 * Values are sent as bindings, but table names, column names and column definitions
 * enter the SQL unescaped and unvalidated, because expressions such as
 * `COUNT(*) AS total` are legitimate. Never take them from user input.
 */
interface QueryBuilder
{
    /**
     * Specifies the columns or expressions of a SELECT query. The table comes from from().
     *
     * @param array<int, string> $columns
     */
    public function select(array $columns): self;

    /** Specifies the table of a SELECT query. UPDATE and DELETE name theirs in update() and deleteFrom(). */
    public function from(string $table): self;

    /**
     * Adds a WHERE condition, joined to the previous ones by AND.
     *
     * @param string $operator =, !=, <, >, <=, >=, LIKE, IN or NOT IN, in upper case.
     * @param mixed $value A non-empty array for IN and NOT IN. For NULL, use whereNull() or whereNotNull().
     * @throws \InvalidArgumentException When the operator is not one of these.
     */
    public function where(string $column, string $operator, mixed $value): self;

    /**
     * Adds an INNER JOIN clause to the query.
     *
     * @param string $first Column of one side of the comparison, qualified by its table when ambiguous.
     * @param string $operator Comparison operator used to join both columns: =, !=, <>, <, >, <= or >=.
     * @param string $second Column of the other side.
     * @throws \InvalidArgumentException When the operator is not one of these.
     */
    public function join(string $table, string $first, string $operator, string $second): self;

    /**
     * Adds a LEFT JOIN clause to the query.
     *
     * @param string $first Column of one side of the comparison, qualified by its table when ambiguous.
     * @param string $operator Comparison operator used to join both columns: =, !=, <>, <, >, <= or >=.
     * @param string $second Column of the other side.
     * @throws \InvalidArgumentException When the operator is not one of these.
     */
    public function leftJoin(string $table, string $first, string $operator, string $second): self;

    /**
     * Adds a column to the ORDER BY clause, after those of previous calls.
     *
     * @param string $direction Sort direction, either 'ASC' or 'DESC', in any case.
     * @throws \InvalidArgumentException When the direction is anything else.
     */
    public function orderBy(string $column, string $direction = 'ASC'): self;

    /** Limits the number of rows returned by the query. */
    public function limit(int $limit): self;

    /** Skips the given number of rows before returning results. */
    public function offset(int $offset): self;

    /**
     * Starts an INSERT INTO query for the given table and columns.
     *
     * @param array<int, string> $columns Columns that will receive values.
     */
    public function insertInto(string $tableName, array $columns): self;

    /**
     * Adds a row to be inserted, with the values in the order of the columns of insertInto().
     * Call it once per row.
     *
     * @param array<int, mixed> $data
     */
    public function values(array $data): self;

    /** Starts an UPDATE query for the given table. Without where(), it changes every row. */
    public function update(string $tableName): self;

    /**
     * Defines the column-value pairs to be updated. Call it once and before where(), because the
     * bindings are sent in the order of the calls.
     *
     * @param array<string, mixed> $data Associative array of column => value.
     */
    public function set(array $data): self;

    /**
     * Adds a `column IS NULL` condition to the query.
     */
    public function whereNull(string $column): self;

    /**
     * Adds a `column IS NOT NULL` condition to the query.
     */
    public function whereNotNull(string $column): self;

    /**
     * Makes execute() return these columns of the rows that an INSERT, UPDATE or DELETE changed.
     * Without it, an INSERT returns every column and the others return no rows.
     *
     * MySQL and MariaDB do not support it: running the query throws a LogicException.
     *
     * @param array<int, string> $columns
     */
    public function returning(array $columns = ['*']): self;

    /** Starts a DELETE query for the given table. Without where(), it deletes every row. */
    public function deleteFrom(string $tableName): self;

    /**
     * Starts a CREATE TABLE query, which does nothing when the table already exists.
     *
     * @param array<string, string> $columns Associative array of column name => column definition.
     */
    public function createTable(string $tableName, array $columns): self;

    /** Starts a DROP TABLE query, which does nothing when the table does not exist. */
    public function dropTable(string $tableName): self;

    /**
     * Creates a regular (non-unique) index on one or more columns of a table. Runs right away,
     * without execute(). When the index already exists, MySQL and MariaDB fail and the others
     * do nothing.
     *
     * @param array<int, string> $columns Columns to be included in the index, in order.
     */
    public function createIndex(string $indexName, string $tableName, array $columns): self;

    /**
     * Creates a unique index on one or more columns of a table. Runs right away, without execute().
     * When the index already exists, only SQLite does nothing; the others fail.
     *
     * @param array<int, string> $columns Columns to be included in the index, in order.
     */
    public function createUniqueIndex(string $indexName, string $tableName, array $columns): self;

    /**
     * Drops an index. Runs right away, without execute(). When the index does not exist, MySQL and
     * MariaDB fail and the others do nothing.
     *
     * @param string|null $tableName Required by MySQL and MariaDB, where the index is scoped to the
     *                               table, and ignored by PostgreSQL and SQLite.
     * @throws \InvalidArgumentException When MySQL or MariaDB does not receive the table name.
     */
    public function dropIndex(string $indexName, ?string $tableName = null): self;

    /** Returns the SQL built so far, with `?` in place of the values. Does not run it. */
    public function getQuery(): string;

    /**
     * Executes the built query and returns the first row or null. Adds LIMIT 1 unless limit() was
     * called.
     *
     * @return array<string, mixed>|null
     */
    public function first(): ?array;

    /**
     * Executes the built query and returns whether any row matches. Adds LIMIT 1 unless limit()
     * was called.
     */
    public function exists(): bool;

    /**
     * Executes the built query and returns the resulting rows.
     *
     * An INSERT returns the inserted rows. MySQL and MariaDB read the row back by its generated `id`,
     * so they return an empty array when several rows were inserted or no id was generated.
     *
     * @return array<int, array<string, mixed>>
     * @throws \Atria\Database\Exceptions\QueryException When the query or the connection fails.
     */
    public function execute(): array;

    /**
     * Executes the built query and returns the number of affected rows. An UPDATE counts every row
     * that matches, even one that already had the values.
     */
    public function affected(): int;

    /**
     * Runs the callback inside a transaction, committing on success and rolling
     * back on any exception. Joins the current transaction when one is open.
     *
     * @template T
     * @param \Closure(self): T $callback
     * @return T
     */
    public function transaction(\Closure $callback): mixed;

    /**
     * Executes a raw SQL statement with bindings and returns its rows. Discards a query that was
     * being built.
     *
     * @param array<int, mixed> $bindings Values for the `?` placeholders, in order.
     * @return array<int, array<string, mixed>>
     */
    public function statement(string $sql, array $bindings = []): array;
}
