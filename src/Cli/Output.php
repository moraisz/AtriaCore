<?php

declare(strict_types=1);

namespace Atria\Cli;

/**
 * Writes command output, with ANSI colors only when they will be rendered.
 *
 * Colors are on when the stream is a terminal (stream_isatty()) and NO_COLOR
 * is not set; --ansi and --no-ansi force them. Errors go to stderr so stdout
 * stays pipeable.
 */
final class Output
{
    private const STYLES = [
        'bold' => '1',
        'dim' => '2',
        'red' => '31',
        'green' => '32',
        'yellow' => '33',
        'blue' => '34',
        'cyan' => '36',
    ];

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    private bool $decorated;
    private bool $verbose = false;

    /**
     * @param resource|null $stdout Defaults to STDOUT.
     * @param resource|null $stderr Defaults to STDERR.
     * @param bool|null $decorated Null detects it from the stream and NO_COLOR.
     */
    public function __construct($stdout = null, $stderr = null, ?bool $decorated = null)
    {
        $this->stdout = $stdout ?? STDOUT;
        $this->stderr = $stderr ?? STDERR;
        $this->decorated = $decorated ?? self::supportsColor($this->stdout);
    }

    /**
     * @internal Used by the constructor.
     * @param resource $stream
     */
    public static function supportsColor($stream): bool
    {
        $noColor = getenv('NO_COLOR');

        if (is_string($noColor) && $noColor !== '') {
            return false;
        }

        return stream_isatty($stream);
    }

    /**
     * @internal Called by CommandRunner for --ansi and --no-ansi.
     */
    public function setDecorated(bool $decorated): void
    {
        $this->decorated = $decorated;
    }

    public function isDecorated(): bool
    {
        return $this->decorated;
    }

    /**
     * @internal Called by CommandRunner for --verbose.
     */
    public function setVerbose(bool $verbose): void
    {
        $this->verbose = $verbose;
    }

    public function isVerbose(): bool
    {
        return $this->verbose;
    }

    /**
     * Wraps the text in the given styles (bold, dim, red, green, yellow, blue, cyan).
     */
    public function style(string $text, string ...$styles): string
    {
        if (!$this->decorated || $styles === []) {
            return $text;
        }

        $codes = array_map(static fn(string $style): string => self::STYLES[$style] ?? '0', $styles);

        return "\033[" . implode(';', $codes) . 'm' . $text . "\033[0m";
    }

    public function write(string $text): void
    {
        fwrite($this->stdout, $text);
    }

    public function line(string $text = ''): void
    {
        $this->write($text . PHP_EOL);
    }

    public function newLine(int $count = 1): void
    {
        $this->write(str_repeat(PHP_EOL, $count));
    }

    public function info(string $message): void
    {
        $this->line($this->style('ℹ', 'blue') . ' ' . $message);
    }

    public function success(string $message): void
    {
        $this->line($this->style('✔', 'green') . ' ' . $message);
    }

    public function warning(string $message): void
    {
        $this->line($this->style('⚠', 'yellow') . ' ' . $this->style($message, 'yellow'));
    }

    public function error(string $message): void
    {
        fwrite($this->stderr, $this->style('✖', 'red') . ' ' . $this->style($message, 'red') . PHP_EOL);
    }

    /**
     * Writes a table with box-drawing borders. Cells may contain styled text.
     *
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function table(array $headers, array $rows): void
    {
        $widths = array_map(fn(string $header): int => $this->width($header), $headers);

        foreach ($rows as $row) {
            foreach ($row as $column => $cell) {
                $widths[$column] = max($widths[$column] ?? 0, $this->width($cell));
            }
        }

        $border = fn(string $left, string $middle, string $right): string => $this->style(
            $left . implode($middle, array_map(static fn(int $width): string => str_repeat('─', $width + 2), $widths)) . $right,
            'dim',
        );
        $this->line($border('┌', '┬', '┐'));
        $this->line($this->tableRow(array_map(fn(string $header): string => $this->style($header, 'bold'), $headers), $widths));
        $this->line($border('├', '┼', '┤'));

        foreach ($rows as $row) {
            $this->line($this->tableRow($row, $widths));
        }

        $this->line($border('└', '┴', '┘'));
    }

    /**
     * @param list<string> $cells
     * @param array<int, int> $widths
     */
    private function tableRow(array $cells, array $widths): string
    {
        $bar = $this->style('│', 'dim');
        $padded = [];

        foreach ($widths as $column => $width) {
            $cell = $cells[$column] ?? '';
            $padded[] = ' ' . $cell . str_repeat(' ', max(0, $width - $this->width($cell))) . ' ';
        }

        return $bar . implode($bar, $padded) . $bar;
    }

    /**
     * Columns the text takes on screen: ANSI codes take none, and wide
     * characters (CJK, emoji) take two when ext-mbstring is available.
     */
    public function width(string $text): int
    {
        $plain = (string) preg_replace('/\033\[[0-9;]*m/', '', $text);

        return function_exists('mb_strwidth') ? mb_strwidth($plain) : strlen($plain);
    }
}
