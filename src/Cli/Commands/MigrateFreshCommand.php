<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\Definition;
use Atria\Cli\Input;
use Atria\Cli\Option;
use Atria\Cli\Output;

/**
 * Drops every table of the database, even those that no migration created, and runs all the
 * migrations.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class MigrateFreshCommand extends MigrateCommand
{
    public static function name(): string
    {
        return 'migrate:fresh';
    }

    public static function description(): string
    {
        return 'Drop every table and run all migrations from scratch';
    }

    public static function definition(): Definition
    {
        return new Definition(options: [
            new Option('force', 'Do not ask for confirmation', 'f'),
        ]);
    }

    /**
     * Destructive: asks first, and without a terminal (or with -n) it only
     * proceeds with --force.
     */
    public function handle(Input $input, Output $output): int
    {
        if (!$input->hasOption('force')) {
            if (!$this->prompt->isInteractive()) {
                $output->error('migrate:fresh drops every table; run it with --force to confirm without a prompt.');

                return self::FAILURE;
            }

            if (!$this->prompt->confirm('This drops every table in the database. Continue?')) {
                $output->info('Cancelled.');

                return self::SUCCESS;
            }
        }

        $output->warning('Dropping every table...');
        $ran = $this->migrator->fresh($this->reporter($output), $this->stopRequested());

        $this->reportInterruption($output, count($ran), 'migration(s)');

        if (!$this->signals->interrupted()) {
            $output->success(sprintf('Database rebuilt with %d migration(s).', count($ran)));
        }

        return self::SUCCESS;
    }
}
