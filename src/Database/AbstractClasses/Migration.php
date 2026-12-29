<?php

declare(strict_types=1);

namespace Atria\Database\AbstractClasses;

use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Schema\Schema;

abstract class Migration
{
    protected QueryBuilder $queryBuilder;
    protected Schema $schema;

    /**
     * @internal Called by Migrator before the migration runs.
     */
    final public function setQueryBuilder(QueryBuilder $queryBuilder): void
    {
        $this->queryBuilder = $queryBuilder;
    }

    /**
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

    abstract public function up(): void;
    abstract public function down(): void;
}
