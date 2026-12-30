<?php

declare(strict_types=1);

namespace Atria\Database\AbstractClasses;

use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Schema\Schema;

/**
 * A database change that can be applied and reverted. Each migration file returns an instance,
 * usually of an anonymous class, and the file name, without `.php`, identifies it.
 *
 * The Migrator does not open a transaction: when up() or down() fails halfway, what it already
 * did stays in the database. The properties are set before the check methods run, but not yet
 * in the constructor.
 */
abstract class Migration
{
    protected QueryBuilder $queryBuilder;
    protected Schema $schema;

    /**
     * Gives the migration the query builder that it uses in $queryBuilder.
     *
     * @internal Called by Migrator before the migration runs.
     */
    final public function setQueryBuilder(QueryBuilder $queryBuilder): void
    {
        $this->queryBuilder = $queryBuilder;
    }

    /**
     * Gives the migration the schema builder that it uses in $schema.
     *
     * @internal Called by Migrator before the migration runs.
     */
    final public function setSchema(Schema $schema): void
    {
        $this->schema = $schema;
    }

    /**
     * Called for every pending migration before the first one runs. Throwing here stops
     * the command with the database unchanged.
     */
    public function checkUp(): void {}

    /**
     * Called for every migration of a rollback before the first one is reverted.
     * Throwing here stops the command with the database unchanged.
     */
    public function checkDown(): void {}

    /** Applies the change. An exception stops the command, and the migration stays pending. */
    abstract public function up(): void;

    /**
     * Reverts what up() did. An exception stops the command, and the migration stays recorded
     * as executed.
     */
    abstract public function down(): void;
}
