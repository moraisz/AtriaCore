<?php

declare(strict_types=1);

use Atria\System\App;
use Atria\Cli\Output;

beforeEach(function () {
    $this->database = sys_get_temp_dir() . '/atria-terminal-' . bin2hex(random_bytes(4)) . '.sqlite';
    putenv("ATRIA_TERMINAL_DB={$this->database}");
    putenv('AUTH_DRIVER=off');
    putenv('MERCURE_ENABLED=0');
});

afterEach(function () {
    putenv('ATRIA_TERMINAL_DB');
    putenv('AUTH_DRIVER');
    putenv('MERCURE_ENABLED');
    if (is_file($this->database)) {
        unlink($this->database);
    }
});

/**
 * Runs `atria ...` through App, like bin/atria, and returns [exit code, stdout + stderr].
 *
 * @return array{int, string}
 */
function atria(string ...$args): array
{
    $stream = fopen('php://memory', 'w+');
    assert($stream !== false);

    $code = new App(dirname(__DIR__, 3) . '/Fixtures/terminal/config')
        ->handleCommand(['atria', ...$args], new Output($stream, $stream, false));

    rewind($stream);

    return [$code, (string) stream_get_contents($stream)];
}

/**
 * @return list<string>
 */
function sqliteTables(string $database): array
{
    $db = new SQLite3($database);
    $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
    $names = [];

    while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
        $names[] = $row['name'];
    }

    $db->close();

    return $names;
}

test('list includes Core and application commands', function () {
    [$code, $out] = atria('list');

    expect($code)->toBe(0)
        ->and($out)->toContain('migrate:run')
        ->and($out)->toContain('migrate:fresh')
        ->and($out)->toContain('tls:trust')
        ->and($out)->toContain('app:hello');

    expect(atria('app:hello')[1])->toBe("hello from the app\n");
});

test('migrate:run, status and rollback work end to end', function () {
    [$code, $out] = atria('migrate:run');

    expect($code)->toBe(0)
        ->and($out)->toContain('0001_create_authors')
        ->and($out)->toContain('0002_create_books')
        ->and($out)->toContain('Ran 2 migration(s).');

    expect(atria('migrate:run')[1])->toContain('Nothing to migrate.');

    [, $status] = atria('migrate:status');
    expect($status)->toContain('0001_create_authors')
        ->and($status)->toContain('Ran')
        ->and($status)->toContain('2 ran, 0 pending.');

    [$code, $out] = atria('migrate:rollback', '--steps=1');
    expect($code)->toBe(0)
        ->and($out)->toContain('Rolled back 2 migration(s).')
        ->and(sqliteTables($this->database))->toBe(['migrations']);

    [, $status] = atria('migrate:status');
    expect($status)->toContain('0 ran, 2 pending.');
});

test('migrate:rollback validates --steps', function () {
    [$code] = atria('migrate:rollback', '--steps=0');

    expect($code)->toBe(1);
});

test('migrate:fresh refuses without a terminal unless forced', function () {
    atria('migrate:run');

    [$code] = atria('migrate:fresh', '-n');
    expect($code)->toBe(1)
        ->and(sqliteTables($this->database))->toBe(['authors', 'books', 'migrations']);

    [$code, $out] = atria('migrate:fresh', '--force');
    expect($code)->toBe(0)
        ->and($out)->toContain('Database rebuilt with 2 migration(s).')
        ->and(sqliteTables($this->database))->toBe(['authors', 'books', 'migrations']);
});

test('old command names point to the new ones', function () {
    [$code, $out] = atria('migrate', 'run');

    expect($code)->toBe(2)
        ->and($out)->toContain('Did you mean "migrate:run"?');
});

test('configuration errors are reported instead of a PHP fatal error', function () {
    putenv('AUTH_DRIVER=standard');
    putenv('AUTH_SECRET=');
    putenv('APP_KEY=');

    try {
        [$code, $out] = atria('list');
    } finally {
        putenv('AUTH_SECRET');
        putenv('APP_KEY');
    }

    expect($code)->toBe(1)
        ->and($out)->toContain('Could not load the application configuration: Auth secret is required');
});
