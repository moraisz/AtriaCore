<?php

declare(strict_types=1);

namespace Atria\Cli;

use LogicException;

/**
 * Arguments and options a command accepts.
 */
final readonly class Definition
{
    /** @var array<string, Argument> */
    public array $arguments;

    /** @var array<string, Option> */
    public array $options;

    /**
     * Indexes the arguments and options by name; of two with the same name, the last one stays.
     *
     * @param list<Argument> $arguments In the order they are typed.
     * @param list<Option> $options
     * @throws LogicException When a required argument comes after an optional one.
     */
    public function __construct(array $arguments = [], array $options = [])
    {
        $byName = [];
        $optional = false;

        foreach ($arguments as $argument) {
            if ($argument->required && $optional) {
                throw new LogicException("Required argument {$argument->name} cannot follow an optional one.");
            }

            $optional = $optional || !$argument->required;
            $byName[$argument->name] = $argument;
        }

        $this->arguments = $byName;

        $optionsByName = [];
        foreach ($options as $option) {
            $optionsByName[$option->name] = $option;
        }

        $this->options = $optionsByName;
    }

    /**
     * The same definition with more options (e.g. the global ones).
     *
     * @internal Called by CommandRunner.
     * @param list<Option> $options
     */
    public function withOptions(array $options): self
    {
        return new self(array_values($this->arguments), [...array_values($this->options), ...$options]);
    }

    /**
     * The option with this one-letter shortcut, given without the dash, or null when there is none.
     *
     * @internal Called by Input::parse().
     */
    public function optionByShortcut(string $shortcut): ?Option
    {
        foreach ($this->options as $option) {
            if ($option->shortcut === $shortcut) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Usage line, e.g. `migrate:rollback [options]` or `make:thing <name> [<path>]`.
     *
     * @internal Called by CommandRunner.
     */
    public function usage(string $command): string
    {
        $parts = [$command];

        if ($this->options !== []) {
            $parts[] = '[options]';
        }

        foreach ($this->arguments as $argument) {
            $parts[] = $argument->required ? "<{$argument->name}>" : "[<{$argument->name}>]";
        }

        return implode(' ', $parts);
    }
}
