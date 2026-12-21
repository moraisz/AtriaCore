<?php

declare(strict_types=1);

/**
 * Runs bin/atria in its own process from $cwd and returns [exit code, stdout, stderr].
 *
 * @return array{int, string, string}
 */
function runBin(string $cwd, string ...$args): array
{
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__, 4) . '/bin/atria', ...$args],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        ['AUTH_DRIVER' => 'off', 'MERCURE_ENABLED' => '0', 'NO_COLOR' => '1', 'PATH' => (string) getenv('PATH')],
    );

    if ($process === false) {
        throw new RuntimeException('Could not start bin/atria.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

test('finds the application root from a subdirectory and runs the command', function () {
    [$code, $out] = runBin(dirname(__DIR__, 3) . '/Fixtures/terminal/migrations', 'list');

    expect($code)->toBe(0)
        ->and($out)->toContain('migrate:status')
        ->and($out)->toContain('app:hello');
});

test('fails with a clear message outside an application', function () {
    $dir = sys_get_temp_dir() . '/atria-bin-' . bin2hex(random_bytes(4));
    mkdir($dir);

    try {
        [$code, , $err] = runBin($dir, 'list');
    } finally {
        rmdir($dir);
    }

    expect($code)->toBe(1)
        ->and($err)->toContain('could not find the application');
});
