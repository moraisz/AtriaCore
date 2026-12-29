<?php

declare(strict_types=1);

namespace Atria\Cli;

use Closure;

/**
 * Turns Ctrl+C into a request to stop instead of an immediate kill.
 *
 * With ext-pcntl, the first SIGINT marks interrupted() so commands can stop
 * after the current step (e.g. between migrations); a second one exits with
 * code 130. Without ext-pcntl nothing is intercepted.
 */
final class Signals
{
    private bool $interrupted = false;
    private bool $listening = false;

    /**
     * @param (Closure(): void)|null $onInterrupt Called on the first Ctrl+C, e.g. to tell the user.
     * @param (Closure(int): never)|null $exit Ends the process on the second Ctrl+C; injectable for tests.
     */
    public function __construct(
        private readonly ?Closure $onInterrupt = null,
        private readonly ?Closure $exit = null,
    ) {}

    /**
     * Whether the functions of ext-pcntl that listen() needs exist.
     *
     * @internal Used by listen().
     */
    public static function supported(): bool
    {
        return function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
    }

    /**
     * Starts to intercept Ctrl+C. Does nothing without ext-pcntl or when it already does.
     *
     * @internal Called by CommandRunner before the command.
     */
    public function listen(): void
    {
        if (!self::supported() || $this->listening) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGINT, function (): void {
            if ($this->interrupted) {
                $this->exit !== null ? ($this->exit)(130) : exit(130);
            }

            $this->interrupted = true;

            if ($this->onInterrupt !== null) {
                ($this->onInterrupt)();
            }
        });

        $this->listening = true;
    }

    /**
     * Gives Ctrl+C back its default effect, which is to end the process. interrupted() keeps its
     * answer.
     *
     * @internal Called by CommandRunner after the command.
     */
    public function restore(): void
    {
        if ($this->listening) {
            pcntl_signal(SIGINT, SIG_DFL);
            $this->listening = false;
        }
    }

    /** Whether Ctrl+C was pressed. A long command checks it between steps, and stops when true. */
    public function interrupted(): bool
    {
        return $this->interrupted;
    }
}
