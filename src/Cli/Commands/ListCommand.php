<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Input;
use Atria\Cli\Output;
use Atria\Cli\CommandRunner;

/**
 * Lists every command, grouped by the prefix of its name. Runs when `atria` receives no command.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class ListCommand extends Command
{
    public function __construct(private readonly CommandRunner $terminal) {}

    public static function name(): string
    {
        return 'list';
    }

    public static function description(): string
    {
        return 'List every command';
    }

    public function handle(Input $input, Output $output): int
    {
        $output->line($output->style('Atria', 'bold', 'cyan') . ' command line');
        $output->newLine();
        $output->line($output->style('Usage:', 'yellow'));
        $output->line('  atria <command> [options] [arguments]');
        $output->newLine();

        $groups = [];
        foreach ($this->terminal->commands() as $name => $command) {
            $group = str_contains($name, ':') ? strstr($name, ':', true) : '';
            $groups[$group][] = [$name, $command::description()];
        }

        ksort($groups);

        // One width for every group, so all descriptions line up.
        $width = max(array_map(fn(string $name): int => $output->width($name), array_keys($this->terminal->commands())) ?: [0]);

        $output->line($output->style('Available commands:', 'yellow'));
        foreach ($groups as $group => $rows) {
            // Array keys turn numeric group names into ints.
            $group = (string) $group;

            if ($group !== '') {
                $output->line(' ' . $output->style($group, 'yellow'));
            }

            $this->terminal->columns($rows, $width);
        }

        $output->newLine();
        $output->line($output->style('Run "atria <command> --help" for the options of a command.', 'dim'));

        return self::SUCCESS;
    }
}
