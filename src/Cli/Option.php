<?php

declare(strict_types=1);

namespace Atria\Cli;

/**
 * Named option of a command: a flag (`--force`) or, with $acceptsValue, an
 * option that takes a value (`--steps=2`, `--steps 2`).
 */
final readonly class Option
{
    public function __construct(
        public string $name,
        public string $description = '',
        public ?string $shortcut = null,
        public bool $acceptsValue = false,
        public ?string $default = null,
    ) {}

    /**
     * How the option is written in help texts, e.g. `-s, --steps=STEPS`.
     *
     * @internal Called by CommandRunner.
     */
    public function signature(): string
    {
        $long = '--' . $this->name . ($this->acceptsValue ? '=' . strtoupper($this->name) : '');

        return $this->shortcut !== null ? "-{$this->shortcut}, {$long}" : "    {$long}";
    }
}
