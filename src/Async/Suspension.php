<?php

declare(strict_types=1);

namespace Atria\Async;

use Fiber;
use LogicException;
use Throwable;

/**
 * Waits for a single value in the current execution context.
 *
 * Inside a Task::run() Fiber, suspend() suspends the Fiber until resume() or
 * throw() schedules it back. Anywhere else it runs the event loop until the
 * value arrives, which makes the caller block like synchronous code.
 *
 * @internal Created by EventLoop::getSuspension() for Future, HttpClient and the database drivers.
 */
final class Suspension
{
    private bool $pending = true;
    private bool $suspended = false;
    private mixed $value = null;
    private ?Throwable $error = null;

    /**
     * @param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    public function __construct(
        private readonly EventLoop $loop,
        private readonly ?Fiber $fiber,
    ) {}

    /**
     * Waits for resume() or throw(), and returns the value or throws the exception it was
     * given. Returns right away when one of them was already called.
     *
     * @throws LogicException When called twice, or when the loop has nothing left to run
     *                        before the value arrives.
     */
    public function suspend(): mixed
    {
        if ($this->suspended) {
            throw new LogicException('Suspension already awaited.');
        }

        $this->suspended = true;

        if ($this->fiber !== null) {
            if ($this->pending) {
                Fiber::suspend();
            }
        } else {
            while ($this->pending) {
                if (!$this->loop->tick()) {
                    throw new LogicException('Event loop stopped before the awaited value was ready.');
                }
            }
        }

        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->value;
    }

    /**
     * Delivers the value that suspend() returns. A suspended Fiber continues on the next tick.
     *
     * @throws LogicException When the Suspension already has a value or an exception.
     */
    public function resume(mixed $value = null): void
    {
        $this->settle($value, null);
    }

    /**
     * Delivers the exception that suspend() throws. A suspended Fiber continues on the next tick.
     *
     * @throws LogicException When the Suspension already has a value or an exception.
     */
    public function throw(Throwable $error): void
    {
        $this->settle(null, $error);
    }

    private function settle(mixed $value, ?Throwable $error): void
    {
        if (!$this->pending) {
            throw new LogicException('Suspension already resumed.');
        }

        $this->pending = false;
        $this->value = $value;
        $this->error = $error;

        $fiber = $this->fiber;

        if ($fiber !== null && $this->suspended) {
            $this->loop->defer(static function () use ($fiber): void {
                $fiber->resume();
            });
        }
    }
}
