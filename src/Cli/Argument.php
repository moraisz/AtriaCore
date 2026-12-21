<?php

declare(strict_types=1);

namespace Atria\Cli;

/**
 * Positional argument of a command.
 */
final readonly class Argument
{
    public function __construct(
        public string $name,
        public string $description = '',
        public bool $required = false,
        public ?string $default = null,
    ) {}
}
