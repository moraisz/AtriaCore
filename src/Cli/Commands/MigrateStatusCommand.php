<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\Input;
use Atria\Cli\Output;

/**
 * Shows a table with each migration and the batch it ran in, including those that ran but whose
 * file no longer exists.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class MigrateStatusCommand extends MigrateCommand
{
    public static function name(): string
    {
        return 'migrate:status';
    }

    public static function description(): string
    {
        return 'Show which migrations ran and which are pending';
    }

    public function handle(Input $input, Output $output): int
    {
        $status = $this->migrator->status();

        if ($status === []) {
            $output->info('No migrations found.');

            return self::SUCCESS;
        }

        $rows = [];
        $pending = 0;

        foreach ($status as $migration) {
            $ran = $migration['batch'] !== null;
            $pending += $ran ? 0 : 1;

            $rows[] = [
                $migration['migration'],
                $ran ? (string) $migration['batch'] : '',
                $ran ? $output->style('Ran', 'green') : $output->style('Pending', 'yellow'),
            ];
        }

        $output->table(['Migration', 'Batch', 'Status'], $rows);
        $output->line(sprintf('%d ran, %d pending.', count($status) - $pending, $pending));

        return self::SUCCESS;
    }
}
