<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Database\Migrator;
use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Output;
use Closure;

/**
 * Shared output of the migrate:* commands.
 *
 * @internal Extended by the migrate:* commands.
 */
abstract class MigrateCommand extends Command
{
    public function __construct(protected readonly Migrator $migrator) {}

    /**
     * Creates the callback that prints a line, with the time taken, for each migration that ran or
     * was rolled back. The Migrator calls it with the event, the migration and the seconds.
     *
     * @return Closure(string, string, float): void
     */
    protected function reporter(Output $output): Closure
    {
        return static function (string $event, string $migration, float $seconds) use ($output): void {
            match ($event) {
                'migrated' => $output->line(sprintf(
                    '  %s %s %s',
                    $output->style('✔', 'green'),
                    $migration,
                    $output->style(sprintf('%.1f ms', $seconds * 1000), 'dim'),
                )),
                'rolled back' => $output->line(sprintf(
                    '  %s %s %s',
                    $output->style('↺', 'yellow'),
                    $migration,
                    $output->style(sprintf('%.1f ms', $seconds * 1000), 'dim'),
                )),
                default => null,
            };
        };
    }

    /**
     * Creates the callback that tells the Migrator, before each migration, whether Ctrl+C was pressed.
     *
     * @return Closure(): bool
     */
    protected function stopRequested(): Closure
    {
        return fn(): bool => $this->signals->interrupted();
    }

    /**
     * Warns when Ctrl+C stopped the command before it finished.
     */
    protected function reportInterruption(Output $output, int $done, string $what): void
    {
        if ($this->signals->interrupted()) {
            $output->warning("Stopped by Ctrl+C after {$done} {$what}.");
        }
    }
}
