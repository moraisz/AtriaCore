<?php

declare(strict_types=1);

namespace Atria\Database\Schema;

/**
 * A column declared on a Blueprint. Columns are NOT NULL unless nullable(). On an id() column,
 * nullable(), default(), useCurrent() and unique() have no effect.
 */
final class ColumnDefinition
{
    public bool $nullable = false;
    public bool $hasDefault = false;
    public mixed $default = null;
    public bool $unique = false;
    public bool $useCurrent = false;
    public ?string $referencesTable = null;
    public string $referencesColumn = 'id';
    public ?string $onDelete = null;

    /**
     * @internal Created by Blueprint.
     * @param array<string, int> $parameters Type parameters such as length, precision and scale.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly array $parameters = [],
    ) {}

    /** Accepts NULL, or, with false, goes back to NOT NULL. */
    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;
        return $this;
    }

    /**
     * Value of the column when an INSERT does not give one. It is always a literal: for the current
     * time, use useCurrent(), which takes precedence over this one.
     *
     * @param mixed $value null, a boolean, a number or a string; Schema::create() rejects other types.
     */
    public function default(mixed $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;
        return $this;
    }

    /** Forbids two rows with the same value. For several columns together, use Blueprint::unique(). */
    public function unique(): self
    {
        $this->unique = true;
        return $this;
    }

    /** Uses the time of the INSERT, CURRENT_TIMESTAMP, when it does not give a value. */
    public function useCurrent(): self
    {
        $this->useCurrent = true;
        return $this;
    }

    /**
     * Makes the column a foreign key. Unless cascadeOnDelete() or nullOnDelete() is called, the
     * database refuses to delete a row that is still referenced.
     */
    public function references(string $table, string $column = 'id'): self
    {
        $this->referencesTable = $table;
        $this->referencesColumn = $column;
        return $this;
    }

    /**
     * Deletes the row together with the one it references. Only has effect with references(), and
     * replaces nullOnDelete().
     */
    public function cascadeOnDelete(): self
    {
        $this->onDelete = 'CASCADE';
        return $this;
    }

    /**
     * Sets the column to NULL when the row it references is deleted. Only has effect with
     * references(), needs nullable(), and replaces cascadeOnDelete().
     */
    public function nullOnDelete(): self
    {
        $this->onDelete = 'SET NULL';
        return $this;
    }
}
