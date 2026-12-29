<?php

declare(strict_types=1);

namespace Atria\Database;

use Atria\Database\AbstractClasses\Migration;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Schema\Blueprint;
use Atria\Database\Schema\Schema;
use Closure;

/**
 * Runs and reverts the migrations found in the configured directories, in the order of their
 * file names, and records the executed ones in the `migrations` table.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class Migrator
{
    private readonly QueryBuilder $queryBuilder;
    private readonly Schema $schema;
    /** @var array<int, string> */
    private readonly array $migrationPaths;

    /**
     * Connects to the database and creates the `migrations` table when it does not exist.
     *
     * @param string|array<int, string> $migrationsPath One or more directories.
     */
    public function __construct(QueryBuilder $queryBuilder, Schema $schema, string|array $migrationsPath)
    {
        $this->queryBuilder = $queryBuilder;
        $this->schema = $schema;
        if (is_array($migrationsPath)) {
            $paths = array_values(array_filter($migrationsPath, 'is_string'));
        } else {
            $paths = [$migrationsPath];
        }

        $this->migrationPaths = $paths;
        $this->createMigrationsTable();
    }

    private function createMigrationsTable(): void
    {
        $this->schema->create('migrations', static function (Blueprint $table): void {
            $table->id();
            $table->string('migration');
            $table->integer('batch');
            $table->timestamp('executed_at')->nullable()->useCurrent();
        });
    }

    /**
     * Runs every pending migration in one new batch.
     *
     * @param (Closure(string, string, float): void)|null $report Called with ('migrating'|'migrated', migration, seconds).
     * @param (Closure(): bool)|null $shouldStop Checked before each migration, e.g. after Ctrl+C.
     * @return list<string> The migrations that ran.
     */
    public function run(?Closure $report = null, ?Closure $shouldStop = null): array
    {
        $executed = $this->getExecutedMigrations();
        $batch = $this->getNextBatch();
        $pending = [];
        $ran = [];

        foreach ($this->migrationFiles() as $migration => $file) {
            if (!in_array($migration, $executed, true)) {
                $pending[$migration] = $this->load($migration, $file);
            }
        }

        foreach ($pending as $instance) {
            $instance->checkUp();
        }

        foreach ($pending as $migration => $instance) {
            if ($shouldStop !== null && $shouldStop()) {
                break;
            }

            $report?->__invoke('migrating', $migration, 0.0);
            $start = hrtime(true);

            $instance->up();
            $this->logMigration($migration, $batch);

            $report?->__invoke('migrated', $migration, (hrtime(true) - $start) / 1e9);
            $ran[] = $migration;
        }

        return $ran;
    }

    /**
     * Rolls back the last batches, newest migration first.
     *
     * @param int $steps Batches to roll back; 0 or less rolls back every batch.
     * @param (Closure(string, string, float): void)|null $report Called with ('rolling back'|'rolled back', migration, seconds).
     * @param (Closure(): bool)|null $shouldStop Checked before each migration.
     * @return list<string> The migrations rolled back.
     */
    public function rollback(int $steps = 1, ?Closure $report = null, ?Closure $shouldStop = null): array
    {
        $files = $this->migrationFiles();

        $batches = $this->queryBuilder
            ->select(['DISTINCT batch'])
            ->from('migrations')
            ->orderBy('batch', 'DESC');

        if ($steps > 0) {
            $batches->limit($steps);
        }

        $batches = $batches->execute();

        if ($batches === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $migrations */
        $migrations = $this->queryBuilder
            ->select(['migration'])
            ->from('migrations')
            ->where('batch', 'IN', array_column($batches, 'batch'))
            ->orderBy('id', 'DESC')
            ->execute();

        $instances = [];
        $rolledBack = [];

        foreach ($migrations as $migration) {
            $migrationName = is_string($migration['migration'] ?? null) ? $migration['migration'] : '';
            $file = $files[$migrationName] ?? null;

            if (!is_string($file)) {
                throw new \RuntimeException("Migration file not found for {$migrationName}");
            }

            $instances[$migrationName] = $this->load($migrationName, $file);
        }

        foreach ($instances as $instance) {
            $instance->checkDown();
        }

        foreach ($instances as $migrationName => $instance) {
            if ($shouldStop !== null && $shouldStop()) {
                break;
            }

            $report?->__invoke('rolling back', $migrationName, 0.0);
            $start = hrtime(true);

            $instance->down();
            $this->removeMigration($migrationName);

            $report?->__invoke('rolled back', $migrationName, (hrtime(true) - $start) / 1e9);
            $rolledBack[] = $migrationName;
        }

        return $rolledBack;
    }

    /**
     * Every known migration, in order, with the batch it ran in (null when pending).
     * Migrations recorded in the database whose file is gone are listed too.
     *
     * @return list<array{migration: string, batch: ?int}>
     */
    public function status(): array
    {
        $rows = $this->queryBuilder
            ->select(['migration', 'batch'])
            ->from('migrations')
            ->execute();

        $batches = [];
        foreach ($rows as $row) {
            if (is_string($row['migration'] ?? null) && is_numeric($row['batch'] ?? null)) {
                $batches[$row['migration']] = (int) $row['batch'];
            }
        }

        $names = array_unique([...array_keys($this->migrationFiles()), ...array_keys($batches)]);
        sort($names);

        return array_map(
            static fn(string $migration): array => ['migration' => $migration, 'batch' => $batches[$migration] ?? null],
            $names,
        );
    }

    /**
     * Drops every table of the database and runs all migrations from scratch.
     *
     * @param (Closure(string, string, float): void)|null $report See run().
     * @param (Closure(): bool)|null $shouldStop See run().
     * @return list<string> The migrations that ran.
     */
    public function fresh(?Closure $report = null, ?Closure $shouldStop = null): array
    {
        $this->schema->dropAllTables();
        $this->createMigrationsTable();

        return $this->run($report, $shouldStop);
    }

    private function load(string $migration, string $file): Migration
    {
        $instance = require $file;

        if (!$instance instanceof Migration) {
            throw new \RuntimeException("Migration {$migration} must return a Migration instance");
        }

        $instance->setQueryBuilder($this->queryBuilder);
        $instance->setSchema($this->schema);

        return $instance;
    }

    /**
     * @return array<int, string>
     */
    private function getExecutedMigrations(): array
    {
        $result = $this->queryBuilder
            ->select(['migration'])
            ->from('migrations')
            ->execute();

        /** @var array<int, string> $migrations */
        $migrations = array_column($result, 'migration');
        return $migrations;
    }

    private function getNextBatch(): int
    {
        $result = $this->queryBuilder
            ->select(['MAX(batch) as batch'])
            ->from('migrations')
            ->execute();

        $batchValue = $result[0]['batch'] ?? 0;
        $batch = is_numeric($batchValue) ? (int) $batchValue : 0;
        return $batch + 1;
    }

    private function logMigration(string $migration, int $batch): void
    {
        $this->queryBuilder
            ->insertInto('migrations', [
                'migration',
                'batch',
            ])
            ->values([
                $migration,
                $batch,
            ])
            ->execute();
    }

    private function removeMigration(string $migration): void
    {
        $this->queryBuilder
            ->deleteFrom('migrations')
            ->where('migration', '=', $migration)
            ->execute();
    }

    /**
     * @return array<string, string>
     */
    private function migrationFiles(): array
    {
        $files = [];

        foreach ($this->migrationPaths as $path) {
            foreach (glob($path . '/*.php') ?: [] as $file) {
                $migration = basename($file, '.php');

                if (isset($files[$migration]) && $files[$migration] !== $file) {
                    throw new \RuntimeException("Duplicate migration detected: {$migration}");
                }

                $files[$migration] = $file;
            }
        }

        ksort($files);

        return $files;
    }
}
