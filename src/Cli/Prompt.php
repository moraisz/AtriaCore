<?php

declare(strict_types=1);

namespace Atria\Cli;

use Closure;

/**
 * Asks the user questions. Uses ext-readline when available (line editing and
 * history), reading STDIN otherwise. When not interactive (--no-interaction
 * or input that is not a terminal), every question returns its default.
 */
final class Prompt
{
    /** @var Closure(string): (string|false) */
    private readonly Closure $reader;

    /**
     * Commands do not create it: they receive one in $this->prompt.
     *
     * @param (Closure(string): (string|false))|null $reader Reads one answer for a prompt; injectable for tests.
     */
    public function __construct(
        private readonly Output $output,
        private readonly bool $interactive,
        ?Closure $reader = null,
    ) {
        $this->reader = $reader ?? self::defaultReader(...);
    }

    /** Whether there is someone to answer. When false, questions return their defaults unasked. */
    public function isInteractive(): bool
    {
        return $this->interactive;
    }

    /**
     * Asks a yes/no question, again until the answer is one of them. An empty answer or the end of
     * the input takes the default.
     */
    public function confirm(string $question, bool $default = false): bool
    {
        if (!$this->interactive) {
            return $default;
        }

        $hint = $default ? '[Y/n]' : '[y/N]';

        while (true) {
            $answer = ($this->reader)($this->output->style('?', 'cyan') . " {$question} {$this->output->style($hint, 'dim')} ");

            if ($answer === false) {
                return $default;
            }

            $answer = strtolower(trim($answer));

            if ($answer === '') {
                return $default;
            }

            if (in_array($answer, ['y', 'yes', 's', 'sim'], true)) {
                return true;
            }

            if (in_array($answer, ['n', 'no', 'nao', 'não'], true)) {
                return false;
            }

            $this->output->warning('Please answer yes or no.');
        }
    }

    private static function defaultReader(string $prompt): string|false
    {
        if (function_exists('readline')) {
            return readline($prompt);
        }

        echo $prompt;
        $line = fgets(STDIN);

        return $line === false ? false : rtrim($line, "\r\n");
    }
}
