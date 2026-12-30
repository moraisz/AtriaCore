<?php

declare(strict_types=1);

namespace Atria\Cli;

use Atria\Cli\AbstractClasses\Command;
use Atria\System\Container;
use Atria\Cli\Exceptions\InvalidInputException;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Runs `atria` commands: finds the command, parses its input, handles the
 * global options and turns failures into readable messages and exit codes.
 *
 * @internal Created by Config and run by App::handleCommand().
 */
final class CommandRunner
{
    /** @var array<string, class-string<Command>> */
    private array $commands = [];

    private readonly Output $output;

    /**
     * Registers the commands. Their classes are only instantiated when they run.
     *
     * @param list<class-string<Command>> $commands
     * @param resource|null $stdin Defaults to STDIN; decides whether prompts are interactive.
     * @param (Closure(string): (string|false))|null $reader Prompt reader; injectable for tests.
     */
    public function __construct(
        private readonly Container $container,
        array $commands = [],
        ?Output $output = null,
        private $stdin = null,
        private readonly ?Closure $reader = null,
    ) {
        $this->output = $output ?? new Output();

        foreach ($commands as $command) {
            $this->add($command);
        }
    }

    /**
     * Registers a command. It replaces an earlier one with the same name.
     *
     * @param class-string<Command> $command
     * @throws InvalidArgumentException When the class does not extend Command.
     */
    public function add(string $command): void
    {
        if (!is_subclass_of($command, Command::class)) {
            throw new InvalidArgumentException("{$command} must extend " . Command::class . '.');
        }

        $this->commands[$command::name()] = $command;
    }

    /**
     * The registered commands, sorted by name.
     *
     * @return array<string, class-string<Command>>
     */
    public function commands(): array
    {
        $commands = $this->commands;
        ksort($commands);

        return $commands;
    }

    /**
     * Options every command accepts.
     *
     * @return list<Option>
     */
    public static function globalOptions(): array
    {
        return [
            new Option('help', 'Show help for the command', 'h'),
            new Option('verbose', 'Show details such as stack traces', 'v'),
            new Option('no-interaction', 'Never ask questions; use the defaults', 'n'),
            new Option('ansi', 'Force colors'),
            new Option('no-ansi', 'Disable colors'),
        ];
    }

    /**
     * Runs the command named in the arguments, or `list` when there is no name.
     *
     * An unknown command or invalid input gives Command::INVALID. An exception thrown by the
     * command is written as an error, with its trace only in verbose mode, and gives
     * Command::FAILURE.
     *
     * @param list<string> $argv Including the script name, like $_SERVER['argv'].
     * @return int Exit code.
     */
    public function run(array $argv): int
    {
        $tokens = array_slice($argv, 1);
        $this->applyOutputOptions($tokens);

        $position = self::commandPosition($tokens);
        $name = $position === null ? 'list' : $tokens[$position];

        if ($position !== null) {
            array_splice($tokens, $position, 1);
        }

        $command = $this->commands[$name] ?? null;

        if ($command === null) {
            return $this->unknownCommand($name, $tokens);
        }

        // Before parsing, so --help works even without the required arguments.
        if (self::wantsHelp($tokens)) {
            $this->help($command);

            return Command::SUCCESS;
        }

        $definition = $command::definition()->withOptions(self::globalOptions());

        try {
            $input = Input::parse($definition, $tokens);
        } catch (InvalidInputException $e) {
            $this->output->error($e->getMessage());
            $this->output->line('Usage: ' . $definition->usage($name));
            $this->output->line("Run \"atria {$name} --help\" for more information.");

            return Command::INVALID;
        }

        // Also covers grouped short flags such as -nv.
        if ($input->hasOption('verbose')) {
            $this->output->setVerbose(true);
        }

        return $this->execute($command, $input);
    }

    /**
     * Writes the description, usage, arguments and options of the command, without creating it.
     *
     * @param class-string<Command> $command
     */
    public function help(string $command): void
    {
        $out = $this->output;
        $definition = $command::definition();

        $out->line($out->style('Description:', 'yellow'));
        $out->line('  ' . $command::description());
        $out->newLine();
        $out->line($out->style('Usage:', 'yellow'));
        $out->line('  atria ' . $definition->usage($command::name()));

        if ($definition->arguments !== []) {
            $out->newLine();
            $out->line($out->style('Arguments:', 'yellow'));
            $rows = [];
            foreach ($definition->arguments as $argument) {
                $default = $argument->default !== null ? " [default: {$argument->default}]" : '';
                $rows[] = [$argument->name, $argument->description . $default];
            }
            $this->columns($rows);
        }

        $out->newLine();
        $out->line($out->style('Options:', 'yellow'));
        $rows = [];
        foreach ([...array_values($definition->options), ...self::globalOptions()] as $option) {
            $default = $option->acceptsValue && $option->default !== null ? " [default: {$option->default}]" : '';
            $rows[] = [$option->signature(), $option->description . $default];
        }
        $this->columns($rows);
    }

    /**
     * Writes two aligned columns, the first one green.
     *
     * @param list<array{string, string}> $rows
     * @param int|null $width Width of the first column; defaults to its widest cell.
     */
    public function columns(array $rows, ?int $width = null): void
    {
        $width ??= max(array_map(fn(array $row): int => $this->output->width($row[0]), $rows) ?: [0]);

        foreach ($rows as [$left, $right]) {
            $padding = str_repeat(' ', $width - $this->output->width($left) + 2);
            $this->output->line('  ' . $this->output->style($left, 'green') . $padding . $right);
        }
    }

    /**
     * @param class-string<Command> $commandClass
     */
    private function execute(string $commandClass, Input $input): int
    {
        $interactive = !$input->hasOption('no-interaction') && stream_isatty($this->stdin ?? STDIN);
        $signals = new Signals(fn() => $this->output->warning('Stopping after the current step... (Ctrl+C again to abort)'));

        try {
            $command = $this->container->make($commandClass);

            if (!$command instanceof Command) {
                throw new InvalidArgumentException("{$commandClass} did not resolve to a command.");
            }

            $command->bind(new Prompt($this->output, $interactive, $this->reader), $signals);
            $signals->listen();

            $code = $command->handle($input, $this->output);

            return $signals->interrupted() ? Command::INTERRUPTED : $code;
        } catch (Throwable $e) {
            $this->output->error($e->getMessage());

            if ($this->output->isVerbose()) {
                $this->output->line($this->output->style(get_class($e) . ' in ' . $e->getFile() . ':' . $e->getLine(), 'dim'));
                $this->output->line($this->output->style($e->getTraceAsString(), 'dim'));
            } else {
                $this->output->line($this->output->style('Run again with -v for details.', 'dim'));
            }

            return Command::FAILURE;
        } finally {
            $signals->restore();
        }
    }

    /**
     * @param list<string> $tokens
     */
    private function unknownCommand(string $name, array $tokens): int
    {
        // Old space-separated names ("migrate run") map to "migrate:run".
        $joined = isset($tokens[0]) ? "{$name}:{$tokens[0]}" : $name;
        $suggestion = isset($this->commands[$joined]) ? $joined : $this->closest($name);

        $this->output->error("Command \"{$name}\" is not defined.");

        if ($suggestion !== null) {
            $this->output->line("Did you mean \"{$suggestion}\"?");
        }

        $this->output->line('Run "atria list" to see every command.');

        return Command::INVALID;
    }

    private function closest(string $name): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach (array_keys($this->commands) as $candidate) {
            $distance = levenshtein($name, $candidate);

            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$candidate, $distance];
            }
        }

        return $best !== null && $bestDistance <= max(3, intdiv(strlen($name), 3)) ? $best : null;
    }

    /**
     * Applies --ansi, --no-ansi and -v before parsing, so even usage errors honour them.
     *
     * @param list<string> $tokens
     */
    private function applyOutputOptions(array $tokens): void
    {
        foreach ($tokens as $token) {
            if ($token === '--') {
                return;
            }

            match (true) {
                $token === '--ansi' => $this->output->setDecorated(true),
                $token === '--no-ansi' => $this->output->setDecorated(false),
                $token === '--verbose', $token === '-v' => $this->output->setVerbose(true),
                default => null,
            };
        }
    }

    /**
     * @param list<string> $tokens
     */
    private static function wantsHelp(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token === '--') {
                return false;
            }

            if ($token === '--help' || $token === '-h') {
                return true;
            }
        }

        return false;
    }

    /**
     * Index of the command name: the first token that is not an option.
     *
     * @param list<string> $tokens
     */
    private static function commandPosition(array $tokens): ?int
    {
        foreach ($tokens as $index => $token) {
            if ($token === '--') {
                return null;
            }

            if (!str_starts_with($token, '-')) {
                return $index;
            }
        }

        return null;
    }
}
