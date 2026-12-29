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

    public static function definition(): Definition
    {
        return new Definition();
    }

    /**
     * @return int Exit code (self::SUCCESS, self::FAILURE, ...).
     */
    abstract public function handle(Input $input, Output $output): int;

    /**
     * @internal Called by CommandRunner before handle().
     */
    final public function bind(Prompt $prompt, Signals $signals): void
    {
        $this->prompt = $prompt;
        $this->signals = $signals;
    }
}
