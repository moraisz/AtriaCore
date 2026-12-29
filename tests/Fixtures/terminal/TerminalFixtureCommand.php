<?php

declare(strict_types=1);

use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Input;
use Atria\Cli\Output;

/**
 * Registered by tests/Fixtures/terminal/config/commands.php.
 */
final class TerminalFixtureCommand extends Command
{
    public static function name(): string
    {
        return 'app:hello';
    }

    public static function description(): string
    {
        return 'Command registered by the application';
    }

    public function handle(Input $input, Output $output): int
    {
        $output->line('hello from the app');

        return self::SUCCESS;
    }
}
