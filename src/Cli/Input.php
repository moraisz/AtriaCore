<?php

declare(strict_types=1);

namespace Atria\Cli;

use Atria\Cli\Exceptions\InvalidInputException;

/**
 * Command line tokens parsed against a Definition.
 *
 * Supports `--flag`, `--option=value`, `--option value`, `-f`, grouped flags
 * (`-nv`), `-s value`, positional arguments and `--` to end option parsing.
 */
final class Input
{
    /**
     * @param array<string, ?string> $arguments
     * @param array<string, string|bool|null> $options
     */
    private function __construct(
        private readonly array $arguments,
        private readonly array $options,
    ) {}

    /**
     * Reads the tokens and fills in the defaults of what was not given.
     *
     * @internal Called by CommandRunner.
     * @param list<string> $tokens Command line without the script and command names.
     * @throws InvalidInputException When an option is unknown or has a wrong value, or when an
     *                               argument is missing or left over.
     */
    public static function parse(Definition $definition, array $tokens): self
    {
        $positional = [];
        /** @var array<string, string|bool> $given */
        $given = [];
        $optionsEnded = false;

        for ($i = 0; $i < count($tokens); $i++) {
            $token = $tokens[$i];

            if ($optionsEnded || $token === '-' || !str_starts_with($token, '-')) {
                $positional[] = $token;
                continue;
            }

            if ($token === '--') {
                $optionsEnded = true;
                continue;
            }

            if (str_starts_with($token, '--')) {
                [$name, $value] = array_pad(explode('=', substr($token, 2), 2), 2, null);
                $option = $definition->options[$name] ?? throw new InvalidInputException("The \"--{$name}\" option does not exist.");
                $given[$name] = self::optionValue($option, $value, $tokens, $i, "--{$name}");
                continue;
            }

            // Short options: -f, -nv (grouped flags), -s value, -s2.
            $letters = substr($token, 1);

            for ($j = 0; $j < strlen($letters); $j++) {
                $letter = $letters[$j];
                $option = $definition->optionByShortcut($letter) ?? throw new InvalidInputException("The \"-{$letter}\" option does not exist.");

                if ($option->acceptsValue) {
                    $rest = substr($letters, $j + 1);
                    $given[$option->name] = self::optionValue($option, $rest !== '' ? $rest : null, $tokens, $i, "-{$letter}");
                    break;
                }

                $given[$option->name] = true;
            }
        }

        return new self(self::assignArguments($definition, $positional), self::withDefaults($definition, $given));
    }

    /**
     * The argument's value, or its default when it was not given. Null when it has no default or
     * the definition does not have it.
     */
    public function argument(string $name): ?string
    {
        return $this->arguments[$name] ?? null;
    }

    /**
     * The option's value: true/false for flags, the string (or default) for value options.
     */
    public function option(string $name): string|bool|null
    {
        return $this->options[$name] ?? null;
    }

    /**
     * Whether a flag was given (or a value option was set).
     */
    public function hasOption(string $name): bool
    {
        $value = $this->options[$name] ?? null;

        return $value !== null && $value !== false;
    }

    /**
     * @param list<string> $tokens
     */
    private static function optionValue(Option $option, ?string $inline, array $tokens, int &$i, string $written): string|bool
    {
        if (!$option->acceptsValue) {
            if ($inline !== null) {
                throw new InvalidInputException("The \"{$written}\" option does not accept a value.");
            }

            return true;
        }

        if ($inline !== null) {
            return $inline;
        }

        $next = $tokens[$i + 1] ?? null;

        if ($next === null || (str_starts_with($next, '-') && $next !== '-')) {
            throw new InvalidInputException("The \"{$written}\" option requires a value.");
        }

        $i++;

        return $next;
    }

    /**
     * @param list<string> $positional
     * @return array<string, ?string>
     */
    private static function assignArguments(Definition $definition, array $positional): array
    {
        if (count($positional) > count($definition->arguments)) {
            $extra = $positional[count($definition->arguments)];

            throw new InvalidInputException("Too many arguments, unexpected \"{$extra}\".");
        }

        $values = [];

        foreach (array_values($definition->arguments) as $index => $argument) {
            $value = $positional[$index] ?? $argument->default;

            if ($argument->required && $value === null) {
                throw new InvalidInputException("Missing required argument \"{$argument->name}\".");
            }

            $values[$argument->name] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, string|bool> $given
     * @return array<string, string|bool|null>
     */
    private static function withDefaults(Definition $definition, array $given): array
    {
        $options = [];

        foreach ($definition->options as $name => $option) {
            $options[$name] = $given[$name] ?? ($option->acceptsValue ? $option->default : false);
        }

        return $options;
    }
}
