<?php

declare(strict_types=1);

namespace Atria\Cli\AbstractClasses;

use Atria\Cli\Definition;
use Atria\Cli\Input;
use Atria\Cli\Output;
use Atria\Cli\Prompt;
use Atria\Cli\Signals;

/**
 * Base class of `atria` commands.
 *
 * Name, description and definition are static so `atria list` and `--help`
 * never build the command (and its dependencies, like a database connection).
 * handle() runs on an instance resolved through the container, so constructor
 * dependencies are injected.
 */
abstract class Command
{
    public const SUCCESS = 0;
    public const FAILURE = 1;
    public const INVALID = 2;
    public const INTERRUPTED = 130;

    protected Prompt $prompt;
    protected Signals $signals;

    /**
     * Name typed on the command line, e.g. `migrate:run`.
     */
    abstract public static function name(): string;

    /**
     * One line shown by `atria list`.
     */
    abstract public static function description(): string;

    /**
     * The arguments and options that the command accepts; none by default. The global options,
     * such as --help and --verbose, are added to every command.
     */
    public static function definition(): Definition
    {
        return new Definition();
    }

    /**
     * Runs the command. The input was already checked against definition().
     *
     * An exception thrown here becomes an error message and self::FAILURE. After a Ctrl+C the exit
     * code is self::INTERRUPTED, whatever this returns.
     *
     * @return int Exit code (self::SUCCESS, self::FAILURE, ...).
     */
    abstract public function handle(Input $input, Output $output): int;

    /**
     * Fills $prompt and $signals, which are therefore not available in the constructor.
     *
     * @internal Called by CommandRunner before handle().
     */
    final public function bind(Prompt $prompt, Signals $signals): void
    {
        $this->prompt = $prompt;
        $this->signals = $signals;
    }
}
