<?php

declare(strict_types=1);

use Atria\Cli\Output;

/**
 * @return array{Output, resource, resource}
 */
function memoryOutput(?bool $decorated): array
{
    $stdout = fopen('php://memory', 'w+');
    $stderr = fopen('php://memory', 'w+');
    assert($stdout !== false && $stderr !== false);

    return [new Output($stdout, $stderr, $decorated), $stdout, $stderr];
}

/**
 * @param resource $stream
 */
function streamContents($stream): string
{
    rewind($stream);

    return (string) stream_get_contents($stream);
}

test('styles only when decorated', function () {
    [$plain] = memoryOutput(false);
    [$colored] = memoryOutput(true);

    expect($plain->style('ok', 'green'))->toBe('ok')
        ->and($colored->style('ok', 'green', 'bold'))->toBe("\033[32;1mok\033[0m");
});

test('streams that are not terminals get no colors, and NO_COLOR always wins', function () {
    $stream = fopen('php://memory', 'w+');
    assert($stream !== false);

    expect(Output::supportsColor($stream))->toBeFalse();

    putenv('NO_COLOR=1');
    try {
        expect(Output::supportsColor(STDOUT))->toBeFalse();
    } finally {
        putenv('NO_COLOR');
    }
});

test('errors go to stderr and the rest to stdout', function () {
    [$output, $stdout, $stderr] = memoryOutput(false);

    $output->success('done');
    $output->error('failed');

    expect(streamContents($stdout))->toBe("✔ done\n")
        ->and(streamContents($stderr))->toBe("✖ failed\n");
});

test('tables align columns by display width, ignoring colors', function () {
    [$output, $stdout] = memoryOutput(false);

    $output->table(['Name', 'Status'], [['ação', 'Ran'], ['日本', 'Pending']]);

    expect(streamContents($stdout))->toBe(<<<'TABLE'
        ┌──────┬─────────┐
        │ Name │ Status  │
        ├──────┼─────────┤
        │ ação │ Ran     │
        │ 日本 │ Pending │
        └──────┴─────────┘

        TABLE);
});

test('width ignores ANSI codes', function () {
    [$output] = memoryOutput(true);

    expect($output->width($output->style('abc', 'red')))->toBe(3);
});
