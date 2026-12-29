<?php

declare(strict_types=1);

use Atria\Async\Async;
use Atria\Database\AbstractClasses\PooledConnection;
use Atria\Modules\Auth\NativePasswordHasher;

/*
 * PostgreSQL keeps the login query planned on each connection. Uses the helpers and
 * the DB_TEST_PGSQL_* variables of ConcurrencyTest.
 */

/**
 * @param array<string, mixed> $overrides
 * @return array{PooledConnection, AuthFixture, string} The connection, the auth and the token of a login.
 */
function preparedLogin(array $overrides = []): array
{
    $db = concurrencyConnection('pgsql', $overrides);
    $auth = concurrencyAuth('pgsql', $db, new NativePasswordHasher());
    $auth->addUser();

    return [$db, $auth, $auth->enter()];
}

/** How many queries the connection of the main flow keeps prepared. */
function preparedQueries(PooledConnection $db): int
{
    return (int) $db->execute('SELECT count(*) AS total FROM pg_prepared_statements', [])->rows[0]['total'];
}

test('only the login query is prepared, once on each connection', function () {
    [$db, $auth, $token] = preparedLogin(['pool_size' => 1]);
    $before = preparedQueries($db);

    $users = [$auth->userIdFor($token), $auth->userIdFor($token), Async::run(fn() => $auth->userIdFor($token))->await()];

    expect($before)->toBe(0)
        ->and($users)->toBe([1, 1, 1])
        ->and(preparedQueries($db))->toBe(1);
});

test('a login still authenticates after the server drops or invalidates the prepared query', function (string $change) {
    [$db, $auth, $token] = preparedLogin(['pool_size' => 1]);
    $auth->userIdFor($token);

    $db->execute($change, []);

    expect($auth->userIdFor($token))->toBe(1)
        ->and($auth->userIdFor($token))->toBe(1);
})->with([
    'DISCARD ALL' => ['DISCARD ALL'],
    'a migration changes a column' => ['ALTER TABLE users ALTER COLUMN name TYPE text'],
]);

test('a lost prepared query does not abort the transaction of the caller', function () {
    [$db, $auth, $token] = preparedLogin(['pool_size' => 1]);
    $auth->userIdFor($token);
    $db->execute('DEALLOCATE ALL', []);

    $db->beginTransaction();
    $user = $auth->userIdFor($token);
    $db->execute('UPDATE users SET name = ?', ['Bia']);
    $db->commit();

    expect($user)->toBe(1)
        ->and($db->execute('SELECT name FROM users', [])->rows)->toBe([['name' => 'Bia']]);
});

test('a new connection prepares the login query again', function (Closure $lose) {
    [$db, $auth, $token] = preparedLogin(['pool_size' => 1, 'max_lifetime' => 1]);
    $auth->userIdFor($token);
    $pid = $db->execute('SELECT pg_backend_pid() AS pid', [])->rows[0]['pid'];

    $lose($db, $pid);

    expect($auth->userIdFor($token))->toBe(1)
        ->and($db->execute('SELECT pg_backend_pid() AS pid', [])->rows[0]['pid'])->not->toBe($pid)
        ->and(preparedQueries($db))->toBe(1);
})->with([
    'the server ends the connection' => [static function (PooledConnection $db, int $pid): void {
        concurrencyConnection('pgsql')->execute('SELECT pg_terminate_backend(?::int)', [$pid]);
        usleep(100_000);
    }],
    'max_lifetime passes' => [static function (PooledConnection $db): void {
        usleep(1_100_000);
        $db->reset();
    }],
]);

test('parallel requests prepare the login query on every connection of the pool', function () {
    [$db, $auth, $token] = preparedLogin();
    openPool('pgsql', $db, 4);

    $authenticate = fn(): array => Async::concurrently(...array_fill(0, 8, fn() => $auth->userIdFor($token)));

    expect([...$authenticate(), ...$authenticate()])->toBe(array_fill(0, 16, 1));
});

test('a login authenticates on a connection where a pooler left the query of another client', function () {
    [$db, $auth, $token] = preparedLogin(['pool_size' => 1]);
    $auth->userIdFor($token);
    $name = $db->execute('SELECT name FROM pg_prepared_statements', [])->rows[0]['name'];

    // Another connection of the server, which already has a query with that name
    $db->disconnect();
    $db->execute("PREPARE {$name} AS SELECT 1", []);

    expect($auth->userIdFor($token))->toBe(1)
        ->and($auth->userIdFor($token))->toBe(1);
});
