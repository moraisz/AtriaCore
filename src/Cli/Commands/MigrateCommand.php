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
