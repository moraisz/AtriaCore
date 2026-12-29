<?php

declare(strict_types=1);

use Atria\Async\Task;
use Atria\Database\AbstractClasses\Model;
use Atria\Database\Contracts\DatabaseConnection;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Drivers;
use Atria\Database\Exceptions\QueryException;
use Atria\Database\Migrator;
use Atria\Database\Schema\Blueprint;
use Atria\Database\Schema\Schema;
use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;

/*
 * Runs against real databases. SQLite always runs in memory; PostgreSQL and
 * MySQL run only when DB_TEST_{PGSQL,MYSQL}_HOST is set, using the matching
 * _PORT, _DATABASE, _USERNAME and _PASSWORD variables. Each driver also needs
 * its PHP extension (sqlite3, pgsql or mysqli). The asynchronous query paths
 * are covered by ConcurrencyTest.
 */

const AUTH_MIGRATIONS = __DIR__ . '/../../../src/Modules/Auth/Migrations';

final class IntegrationItem extends Model
{
    protected static function table(): string
    {
        return 'integration_items';
    }

    protected static function fillable(): array
    {
        return ['name', 'active'];
    }
}

/**
 * @return array{connection: DatabaseConnection, queryBuilder: Closure(): QueryBuilder, schema: Schema}|null
 */
function integrationDriver(string $driver): ?array
{
    $extension = ['sqlite' => 'sqlite3', 'pgsql' => 'pgsql', 'mysql' => 'mysqli'][$driver];

    if (!extension_loaded($extension)) {
        return null;
    }

    if ($driver === 'sqlite') {
        $config = ['database' => ':memory:'];
    } else {
        $prefix = 'DB_TEST_' . strtoupper($driver) . '_';
        $host = getenv($prefix . 'HOST');
        if (!is_string($host) || $host === '') {
            return null;
        }

        $config = [
            'host' => $host,
            'port' => (string) getenv($prefix . 'PORT'),
            'database' => (string) getenv($prefix . 'DATABASE'),
            'username' => (string) getenv($prefix . 'USERNAME'),
            'password' => (string) getenv($prefix . 'PASSWORD'),
        ];
    }

    $resolved = Drivers::resolve($driver);
    assert($resolved !== null);

    $connection = new $resolved['connection']($config);
    $builder = $resolved['query_builder'];
    $grammar = $resolved['schema_grammar'];

    return [
        'connection' => $connection,
        'queryBuilder' => static fn(): QueryBuilder => new $builder($connection),
        'schema' => new Schema($connection, new $grammar()),
    ];
}

/**
 * @return array{connection: DatabaseConnection, queryBuilder: Closure(): QueryBuilder, schema: Schema}
 */
function freshIntegrationDatabase(string $driver): array
{
    $db = integrationDriver($driver);
    if ($db === null) {
        test()->markTestSkipped("{$driver}: DB_TEST_*_HOST is not set or the PHP extension is missing");
    }

    foreach (['login_attempts', 'logins', 'refresh_tokens', 'integration_notes', 'users', 'integration_items', 'integration_after', 'migrations'] as $table) {
        $db['schema']->drop($table);
    }

    $db['schema']->create('integration_items', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('active')->default(true);
        $table->timestamps();
    });

    Model::setResolver($db['queryBuilder']);

    return $db;
}

dataset('drivers', ['sqlite', 'pgsql', 'mysql']);

test('model create returns the inserted row', function (string $driver) {
    freshIntegrationDatabase($driver);

    $row = IntegrationItem::create(['name' => 'first', 'active' => false, 'ignored' => 'x']);

    expect((int) $row['id'])->toBeGreaterThan(0);
    expect($row['name'])->toBe('first');
    expect((bool) $row['active'])->toBeFalse();
    expect($row['created_at'])->not->toBeNull();
    expect(IntegrationItem::findById((int) $row['id'])['name'] ?? null)->toBe('first');
})->with('drivers');

test('select honours limit and offset', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    foreach (['a', 'b', 'c', 'd'] as $name) {
        IntegrationItem::create(['name' => $name]);
    }

    $page = ($db['queryBuilder'])()->select(['name'])->from('integration_items')->orderBy('name')->limit(2)->offset(1)->execute();
    $tail = ($db['queryBuilder'])()->select(['name'])->from('integration_items')->orderBy('name')->offset(3)->execute();

    expect(array_column($page, 'name'))->toBe(['b', 'c']);
    expect(array_column($tail, 'name'))->toBe(['d']);
})->with('drivers');

test('affected counts matched rows', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    IntegrationItem::create(['name' => 'a']);
    IntegrationItem::create(['name' => 'b']);

    $updated = ($db['queryBuilder'])()->update('integration_items')->set(['active' => true])->affected();
    $deleted = ($db['queryBuilder'])()->deleteFrom('integration_items')->where('name', '=', 'a')->affected();

    expect($updated)->toBe(2);
    expect($deleted)->toBe(1);
})->with('drivers');

test('transaction rolls back on failure', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $queryBuilder = ($db['queryBuilder'])();

    expect(fn() => $queryBuilder->transaction(function (QueryBuilder $qb): void {
        $qb->insertInto('integration_items', ['name'])->values(['rolled back'])->execute();
        throw new RuntimeException('abort');
    }))->toThrow(RuntimeException::class, 'abort');

    expect($db['connection']->inTransaction())->toBeFalse();
    expect(IntegrationItem::findAll())->toBeNull();
})->with('drivers');

test('migrator runs and rolls back the auth migrations', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $migrator = new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS);

    ob_start();
    $migrator->run();
    $migrator->run();
    ob_end_clean();

    $migrated = ($db['queryBuilder'])()->select(['migration'])->from('migrations')->orderBy('migration')->execute();
    expect(array_column($migrated, 'migration'))->toBe([
        '0000_00_00_000000_create_users_table',
        '0000_00_00_000001_create_refresh_tokens_table',
        '0000_00_00_000002_create_logins_table',
        '0000_00_00_000003_create_login_attempts_table',
    ]);
    expect($db['schema']->tables())->toContain('logins')->toContain('login_attempts')->not->toContain('refresh_tokens');

    ob_start();
    $migrator->rollback();
    ob_end_clean();

    expect(($db['queryBuilder'])()->select(['migration'])->from('migrations')->execute())->toBe([]);
    expect($db['schema']->tables())->not->toContain('logins')->not->toContain('login_attempts')->not->toContain('refresh_tokens')->toContain('users');
})->with('drivers');

test('a database with the auth migrations of 1.0.0 migrates and keeps its users', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $migrations = AUTH_MIGRATIONS;
    $published = sys_get_temp_dir() . '/atria-auth-1.0.0-' . bin2hex(random_bytes(6));
    mkdir($published);

    try {
        foreach (['0000_00_00_000000_create_users_table.php', '0000_00_00_000001_create_refresh_tokens_table.php'] as $file) {
            copy("{$migrations}/{$file}", "{$published}/{$file}");
        }
        new Migrator(($db['queryBuilder'])(), $db['schema'], $published)->run();
    } finally {
        array_map(unlink(...), glob($published . '/*') ?: []);
        rmdir($published);
    }

    $auth = new AuthFixture(queryBuilder: $db['queryBuilder']);
    $userId = $auth->addUser();
    $auth->query()
        ->insertInto('refresh_tokens', ['user_id', 'token_hash', 'device_info', 'expires_at'])
        ->values([$userId, 'old', 'browser', '2030-01-01 00:00:00'])
        ->execute();

    $ran = new Migrator(($db['queryBuilder'])(), $db['schema'], $migrations)->run();

    expect($ran)->toBe(['0000_00_00_000002_create_logins_table', '0000_00_00_000003_create_login_attempts_table'])
        ->and($db['schema']->tables())->not->toContain('refresh_tokens')
        ->and($auth->userIdFor($auth->enter()))->toBe($userId);
})->with('drivers');

test('the auth migrations use a users table of the application and never delete it', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $db['schema']->create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name', 100)->nullable();
        $table->string('email', 100)->unique();
        $table->string('password_hash');
        $table->string('document')->nullable();
    });
    $db['schema']->create('integration_notes', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id')->references('users')->cascadeOnDelete();
    });
    $auth = new AuthFixture(queryBuilder: $db['queryBuilder']);
    $userId = $auth->addUser();
    $auth->query()->insertInto('integration_notes', ['user_id'])->values([$userId])->execute();
    $migrator = new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS);

    $migrator->run();
    expect($auth->userIdFor($auth->enter()))->toBe($userId);

    expect($migrator->rollback())->toHaveCount(4)
        ->and($db['schema']->tables())->not->toContain('logins')->not->toContain('login_attempts')->not->toContain('refresh_tokens')
        ->and($auth->query()->select(['user_id'])->from('integration_notes')->execute())->toBe([['user_id' => $userId]])
        ->and($auth->query()->select(['email'])->from('users')->execute())->toBe([['email' => 'ana@example.com']]);

    $migrator->run();
    expect($auth->userIdFor($auth->enter()))->toBe($userId);
})->with('drivers');

test('a table that the auth migrations cannot use stops them before any change', function (string $driver, string $table, string $message) {
    $db = freshIntegrationDatabase($driver);
    $db['schema']->create($table, static function (Blueprint $table): void {
        $table->id();
        $table->string('email');
        $table->string('note');
    });
    ($db['queryBuilder'])()->insertInto($table, ['email', 'note'])->values(['ana@example.com', 'mine'])->execute();
    $tables = $db['schema']->tables();
    $migrator = new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS);

    expect(fn() => $migrator->run())->toThrow(RuntimeException::class, $message)
        ->and($db['schema']->tables())->toEqualCanonicalizing([...$tables, 'migrations'])
        ->and(array_column($migrator->status(), 'batch'))->toBe([null, null, null, null])
        ->and(($db['queryBuilder'])()->select(['note'])->from($table)->execute())->toBe([['note' => 'mine']]);
})->with('drivers')->with([
    'users' => ['users', 'The table "users" has no name, password_hash'],
    'refresh_tokens' => ['refresh_tokens', 'The table "refresh_tokens" was not created by Atria'],
    'logins' => ['logins', 'The table "logins" was not created by Atria'],
    'login_attempts' => ['login_attempts', 'The table "login_attempts" was not created by Atria'],
]);

test('tables that an interrupted run of the auth migrations left are finished by the next one', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $migrator = new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS);
    $migrator->run();
    ($db['queryBuilder'])()->deleteFrom('migrations')->where('migration', '!=', '0000_00_00_000000_create_users_table')->execute();

    expect($migrator->run())->toHaveCount(3);
})->with('drivers');

test('a refresh_tokens table that the application created later stops the rollback before any change', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $migrator = new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS);
    $migrator->run();
    $db['schema']->create('refresh_tokens', static function (Blueprint $table): void {
        $table->id();
        $table->string('note');
    });
    $before = [$db['schema']->tables(), $migrator->status()];

    expect(fn() => $migrator->rollback())->toThrow(RuntimeException::class, 'The table "refresh_tokens" was not created by Atria')
        ->and([$db['schema']->tables(), $migrator->status()])->toBe($before);
})->with('drivers');

test('logins authenticate, record their use, expire and end with their user', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS)->run();
    $auth = new AuthFixture(queryBuilder: $db['queryBuilder']);
    $userId = $auth->addUser();
    $used = $auth->enter();
    $unused = $auth->enter();

    $auth->now += 6 * 86400;
    expect($auth->userIdFor($used))->toBe($userId);

    $auth->now += 86400;
    expect($auth->userIdFor($unused))->toBeNull()
        ->and($auth->userIdFor($used))->toBe($userId);

    $current = $auth->enter();
    expect($auth->query()->select(['id'])->from('logins')->execute())->toHaveCount(2);

    $auth->query()->deleteFrom('users')->where('id', '=', $userId)->execute();
    expect($auth->userIdFor($current))->toBeNull()
        ->and($auth->query()->select(['id'])->from('logins')->execute())->toBe([]);
})->with('drivers');

test('failed attempts block, expire and are cleared by an entry', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS)->run();
    $auth = new AuthFixture(new CountingHasher(), $db['queryBuilder']);
    $auth->addUser();

    $auth->fail(1);
    $auth->now += 100;
    $auth->fail(4);
    expect($auth->refusal()?->retryAfter)->toBe(800)
        ->and($auth->enter(ip: '192.0.2.2'))->not->toBe('');

    $auth->now += 800;
    expect($auth->enter())->not->toBe('');

    // Only the 4 failures of the IP still in the window are left
    expect($auth->query()->select(['id'])->from('login_attempts')->execute())->toHaveCount(4);
})->with('drivers');

test('an email that no database accepts is a wrong credential and counts for the limits', function (string $driver, string $email) {
    $db = freshIntegrationDatabase($driver);
    new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS)->run();
    $auth = new AuthFixture(new CountingHasher(), $db['queryBuilder']);

    $auth->fail(5, $email);

    expect($auth->refusal($email))->toBeInstanceOf(TooManyAttemptsException::class)
        ->and(fn() => $auth->manager->register('Ana', $email, 'twelve chars'))->toThrow(HttpException::class, 'The email address is invalid.')
        ->and(fn() => $auth->manager->register("Ana\0", 'ana@example.com', 'twelve chars'))->toThrow(HttpException::class, 'The name must be valid text');
})->with('drivers')->with([
    'invalid UTF-8' => ["ana\xFF@example.com"],
    'null byte' => ["ana@example.com\0"],
]);

test('every spelling of an email that the database matches shares its limit', function (string $driver, ?string $collation, string $variant) {
    $db = freshIntegrationDatabase($driver);
    new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS)->run();
    if ($collation !== null) {
        $db['connection']->execute("ALTER TABLE users MODIFY email VARCHAR(100) CHARACTER SET utf8mb4 COLLATE {$collation} NOT NULL", []);
    }
    $auth = new AuthFixture(new CountingHasher(), $db['queryBuilder']);
    $userId = $auth->addUser();
    expect($auth->userIdFor($auth->enter($variant)))->toBe($userId);

    $auth->fail(3, $variant);
    $auth->fail(2);

    expect($auth->refusal($variant))->toBeInstanceOf(TooManyAttemptsException::class)
        ->and($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class);
})->with([
    'accent, default collation' => ['mysql', null, 'ána@example.com'],
    'trailing space, padded collation' => ['mysql', 'utf8mb4_unicode_ci', 'ana@example.com '],
]);

test('any User-Agent header can enter', function (string $driver, string $userAgent, string $stored) {
    $db = freshIntegrationDatabase($driver);
    new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS)->run();
    $auth = new AuthFixture(queryBuilder: $db['queryBuilder']);
    $userId = $auth->addUser();

    $token = $auth->enter(userAgent: $userAgent);

    expect($auth->userIdFor($token))->toBe($userId)
        ->and($auth->query()->select(['user_agent'])->from('logins')->first())->toBe(['user_agent' => $stored]);
})->with('drivers')->with([
    '1000 characters' => [str_repeat('a', 1000), str_repeat('a', 255)],
    'invalid UTF-8' => ["agent \xE9\xFF", 'agent ??'],
]);

test('of two registrations with the same email at the same time, one works and the other receives 422', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    new Migrator(($db['queryBuilder'])(), $db['schema'], AUTH_MIGRATIONS)->run();
    $auth = new AuthFixture(queryBuilder: $db['queryBuilder']);
    $register = static function () use ($auth): int {
        try {
            $auth->manager->register('Ana', 'ana@example.com', 'twelve chars');

            return 200;
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    };

    // On PostgreSQL and MySQL each task has its own connection
    $statuses = Task::concurrently($register, $register);
    sort($statuses);

    expect($statuses)->toBe([200, 422])
        ->and($register())->toBe(422)
        ->and($auth->query()->select(['name', 'email'])->from('users')->execute())
        ->toBe([['name' => 'Ana', 'email' => 'ana@example.com']]);
})->with('drivers');

test('the error of a registration the database refuses has no value of the row', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    // An application's required column without a default, which register() cannot fill
    $db['schema']->create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name', 100)->nullable();
        $table->string('email', 100)->unique();
        $table->string('password_hash');
        $table->string('document');
    });
    $auth = new AuthFixture(queryBuilder: $db['queryBuilder']);
    $register = static function () use ($auth): ?QueryException {
        try {
            $auth->manager->register('Zoe', 'zoe@example.com', 'twelve chars');
        } catch (QueryException $e) {
            return $e;
        }

        return null;
    };

    // MySQL has another query path inside a task
    foreach ([$register(), Task::run($register)->await()] as $error) {
        expect($error?->isUniqueViolation())->toBeFalse()
            ->and($error?->getMessage())->toContain('document');

        // The log has the message of the exception and of those that caused it
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            expect($cause->getMessage())->not->toContain('Zoe')
                ->not->toContain('zoe@example.com')
                ->not->toContain('$2y$');
        }
    }
})->with('drivers');

test('only a repeated unique value is a unique violation', function (string $driver) {
    $db = freshIntegrationDatabase($driver);
    $db['schema']->create('integration_after', static function (Blueprint $table): void {
        $table->id();
        $table->string('code')->unique();
    });
    $insert = static function (?string $code) use ($db): ?bool {
        try {
            ($db['queryBuilder'])()->insertInto('integration_after', ['code'])->values([$code])->execute();

            return null;
        } catch (QueryException $e) {
            return $e->isUniqueViolation();
        }
    };

    try {
        expect($insert('a'))->toBeNull()
            ->and($insert('a'))->toBeTrue()
            ->and($insert(null))->toBeFalse()
            ->and($insert('b'))->toBeNull();
    } finally {
        $db['schema']->drop('integration_after');
    }
})->with('drivers');

test('dropAllTables removes every table, including ones linked by foreign keys', function (string $driver) {
    $db = freshIntegrationDatabase($driver);

    $db['schema']->create('integration_authors', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    $db['schema']->create('integration_books', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('author_id')->references('integration_authors')->cascadeOnDelete();
    });

    expect($db['schema']->tables())->toContain('integration_books');

    $db['schema']->dropAllTables();

    expect($db['schema']->tables())->toBe([])
        ->and($db['connection']->inTransaction())->toBeFalse();

    // The connection stays usable, foreign keys still enforced afterwards.
    $db['schema']->create('integration_after', static function (Blueprint $table): void {
        $table->id();
    });
    expect($db['schema']->tables())->toBe(['integration_after']);
})->with('drivers');
