<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\Input;
use Atria\Cli\Output;

/**
 * Runs the pending migrations, all in one new batch. Ctrl+C stops it after the current one.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class MigrateRunCommand extends MigrateCommand
{
    public static function name(): string
    {
        return 'migrate:run';
    }

    public static function description(): string
    {
        return 'Run the pending migrations';
    }

    public function handle(Input $input, Output $output): int
    {
        $ran = $this->migrator->run($this->reporter($output), $this->stopRequested());

        if ($ran === [] && !$this->signals->interrupted()) {
            $output->info('Nothing to migrate.');

            return self::SUCCESS;
        }

        $this->reportInterruption($output, count($ran), 'migration(s)');

        if (!$this->signals->interrupted()) {
            $output->success(sprintf('Ran %d migration(s).', count($ran)));
        }

        return self::SUCCESS;
    }
}
