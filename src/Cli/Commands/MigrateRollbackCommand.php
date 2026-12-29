<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\Definition;
use Atria\Cli\Exceptions\InvalidInputException;
use Atria\Cli\Input;
use Atria\Cli\Option;
use Atria\Cli\Output;

/**
 * Rolls back the last batch of migrations, or as many as --steps or --all say, newest first.
 * Ctrl+C stops it after the current migration.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class MigrateRollbackCommand extends MigrateCommand
{
    public static function name(): string
    {
        return 'migrate:rollback';
    }

    public static function description(): string
    {
        return 'Roll back the last batches of migrations';
    }

    public static function definition(): Definition
    {
        return new Definition(options: [
            new Option('steps', 'How many batches to roll back', 's', acceptsValue: true, default: '1'),
            new Option('all', 'Roll back every batch'),
        ]);
    }

    public function handle(Input $input, Output $output): int
    {
        $steps = $input->hasOption('all') ? 0 : self::steps($input->option('steps'));
        $rolledBack = $this->migrator->rollback($steps, $this->reporter($output), $this->stopRequested());

        if ($rolledBack === [] && !$this->signals->interrupted()) {
            $output->info('Nothing to roll back.');

            return self::SUCCESS;
        }

        $this->reportInterruption($output, count($rolledBack), 'migration(s)');

        if (!$this->signals->interrupted()) {
            $output->success(sprintf('Rolled back %d migration(s).', count($rolledBack)));
        }

        return self::SUCCESS;
    }

    private static function steps(string|bool|null $value): int
    {
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new InvalidInputException('The "--steps" option must be a positive integer.');
        }

        return (int) $value;
    }
}
