<?php

declare(strict_types=1);

namespace Atria\Database\AbstractClasses;

use Closure;
use Atria\Database\Contracts\QueryBuilder;

/**
 * Static access to one table, for simple reads and inserts. Rows are associative arrays, not
 * instances of the model. For any other query, a subclass uses queryBuilder().
 */
abstract class Model
{
    /** @var Closure(): QueryBuilder|null */
    private static ?Closure $resolver = null;

    /** Name of the table. It enters the SQL unescaped. */
    abstract protected static function table(): string;

    /**
     * Columns that create() accepts; it ignores the others.
     *
     * @return array<int, string>
     */
    abstract protected static function fillable(): array;

    /**
     * Sets, for every model, the function that creates the query builders.
     *
     * @internal Called by Config with the query builder of the container.
     * @param Closure(): QueryBuilder $resolver
     */
    final public static function setResolver(Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * Returns a query builder from the container, with no table selected.
     *
     * @throws \RuntimeException When the application has not configured the database.
     */
    protected static function queryBuilder(): QueryBuilder
    {
        if (self::$resolver === null) {
            throw new \RuntimeException('Nenhum resolver de query builder foi configurado.');
        }

        return (self::$resolver)();
    }

    /**
     * Returns the row whose `id` column has the value, or null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public static function findById(int|string $id): ?array
    {
        $result = static::queryBuilder()
            ->select(['*'])
            ->from(static::table())
            ->where('id', '=', $id)
            ->execute();

        return $result[0] ?? null;
    }

    /**
     * Returns every row of the table, without a limit, or null when it is empty.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function findAll(): ?array
    {
        $result = static::queryBuilder()
            ->select(['*'])
            ->from(static::table())
            ->execute();

        return $result !== [] ? $result : null;
    }

    /**
     * Inserts one row and returns it as the database stored it, with generated values. Keys that
     * are not in fillable() are dropped without an error.
     *
     * On MySQL and MariaDB the row is read back by its generated id, so the table needs an
     * auto-increment `id`.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function create(array $data): array
    {
        $data = array_intersect_key($data, array_flip(static::fillable()));

        $result = static::queryBuilder()
            ->insertInto(static::table(), array_keys($data))
            ->values(array_values($data))
            ->execute();

        return $result[0];
    }
}
