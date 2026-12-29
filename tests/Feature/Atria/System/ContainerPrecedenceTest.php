<?php

declare(strict_types=1);

use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Input;
use Atria\Cli\Output;
use Atria\Database\AbstractClasses\Model;
use Atria\Database\Connections\SqliteConnection;
use Atria\Database\Contracts\DatabaseConnection;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Migrator;
use Atria\Database\QueryBuilders\SqliteQueryBuilder;
use Atria\Database\Result;
use Atria\Http\AbstractClasses\Controller;
use Atria\Http\Client\HttpClient;
use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\EarlyHints;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Http\Router;
use Atria\Http\Session;
use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\AuthManager;
use Atria\Modules\Auth\Contracts\PasswordHasher;
use Atria\Modules\Auth\Middlewares\AuthMiddleware;
use Atria\Modules\Vite\ViteManager;
use Atria\System\App;
use Atria\System\Container;
use Atria\System\Contracts\WorkerRuntime;

final class PrecedenceExceptionHandler implements ExceptionHandler
{
    public function handle(Throwable $exception, ?Request $request): Response
    {
        return new Response()->text('handled by the application', 500);
    }
}

/** Wraps an in-memory SQLite connection and records what reaches it. */
final class PrecedenceConnection implements DatabaseConnection
{
    /** @var list<string> */
    public array $queries = [];

    private SqliteConnection $inner;

    public function __construct()
    {
        $this->inner = new SqliteConnection(['database' => ':memory:']);
    }

    public function connect(): void
    {
        $this->inner->connect();
    }

    public function disconnect(): void
    {
        $this->inner->disconnect();
    }

    public function getConnection(): mixed
    {
        return $this->inner->getConnection();
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function isConnected(): bool
    {
        return $this->inner->isConnected();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollback(): void
    {
        $this->inner->rollback();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function lastInsertId(): ?string
    {
        return $this->inner->lastInsertId();
    }

    public function execute(string $query, array $bindings): Result
    {
        $this->queries[] = $query;

        return $this->inner->execute($query, $bindings);
    }
}

final class PrecedenceQueryBuilder extends MockQueryBuilder {}

final class PrecedenceAuthor extends Model
{
    protected static function table(): string
    {
        return 'authors';
    }

    protected static function fillable(): array
    {
        return ['name'];
    }
}

/** Gives the test the container that App builds. */
final class PrecedenceProbe extends Controller
{
    public static ?Container $container = null;

    public function __construct(Container $container)
    {
        self::$container = $container;
    }

    public function show(): Response
    {
        return $this->response->text('ok');
    }
}

final class PrecedenceRoutes
{
    public static function register(Router $router): void
    {
        $router->get('/', [PrecedenceProbe::class, 'show']);
    }
}

final class PrecedenceCommand extends Command
{
    public function __construct(PrecedenceProbe $probe) {}

    public static function name(): string
    {
        return 'app:probe';
    }

    public static function description(): string
    {
        return 'Exposes the container';
    }

    public function handle(Input $input, Output $output): int
    {
        return self::SUCCESS;
    }
}

final class PrecedenceRuntime implements WorkerRuntime
{
    public function handle(callable $handler): bool
    {
        $handler();

        return false;
    }

    public function sendEarlyHints(array $links): void {}
}

/** @return list<class-string> Every class and interface of the Core. */
function coreClasses(): array
{
    $source = dirname(__DIR__, 4) . '/src';
    $classes = [];

    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'Atria\\' . strtr(substr($file->getPathname(), strlen($source) + 1, -4), '/', '\\');

        // Migration files return an object instead of declaring a class
        if ($file->getExtension() === 'php' && !preg_match('/\\\\\d/', $class)) {
            $classes[] = $class;
        }
    }

    sort($classes);

    return $classes;
}

beforeEach(function () {
    putenv('MERCURE_ENABLED=0');
    PrecedenceProbe::$container = null;

    $this->configPath = sys_get_temp_dir() . '/atria-core_precedence_' . bin2hex(random_bytes(4));
    mkdir($this->configPath);

    $this->write = function (string $name, array $config): void {
        file_put_contents("{$this->configPath}/{$name}.php", '<?php return ' . var_export($config, true) . ';');
    };

    ($this->write)('database', [
        'default' => 'sqlite',
        'connections' => ['sqlite' => ['database' => ':memory:']],
        'migrations_paths' => [dirname(__DIR__, 3) . '/Fixtures/terminal/migrations'],
    ]);
    copy(dirname(__DIR__, 3) . '/Fixtures/config/mercure.php', "{$this->configPath}/mercure.php");
    ($this->write)('view', ['views' => dirname(__DIR__, 3) . '/Fixtures/views']);
    ($this->write)('franken', ['worker_mode' => true, 'max_requests' => 1]);
    ($this->write)('routes', [PrecedenceRoutes::class]);
    ($this->write)('commands', [PrecedenceCommand::class]);

    // Boots the application like public/index.php or bin/atria, and returns its output
    $this->boot = function (string $entryPoint, array $container = []): string {
        ($this->write)('container', $container + ['bindings' => [], 'singletons' => []]);

        if ($entryPoint === 'cli') {
            $stream = fopen('php://memory', 'w+');
            assert($stream !== false);
            new App($this->configPath)->handleCommand(['atria', 'app:probe'], new Output($stream, $stream, false));
            rewind($stream);

            return (string) stream_get_contents($stream);
        }

        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];
        ob_start();

        try {
            new App($this->configPath, new PrecedenceRuntime())->run();
        } catch (InvalidArgumentException $e) {
            echo $e->getMessage();
        } finally {
            $body = (string) ob_get_clean();
        }

        return $body;
    };
});

afterEach(function () {
    putenv('MERCURE_ENABLED');
    array_map('unlink', glob($this->configPath . '/*') ?: []);
    rmdir($this->configPath);
    $_SERVER = [];
});

test('the application replaces every contract', function (string $entryPoint) {
    ($this->write)('auth', []);

    $replacements = [
        ExceptionHandler::class => PrecedenceExceptionHandler::class,
        PasswordHasher::class => ApplicationHasher::class,
        DatabaseConnection::class => PrecedenceConnection::class,
        QueryBuilder::class => PrecedenceQueryBuilder::class,
    ];
    ($this->boot)($entryPoint, ['singletons' => $replacements]);

    foreach ($replacements as $contract => $implementation) {
        expect(PrecedenceProbe::$container?->make($contract))->toBeInstanceOf($implementation);
    }
})->with(['http', 'cli']);

test('models use the query builder of the application', function (string $entryPoint) {
    ($this->boot)($entryPoint, ['singletons' => [QueryBuilder::class => PrecedenceQueryBuilder::class]]);

    $builder = PrecedenceProbe::$container?->make(QueryBuilder::class);
    $builder->setReturnRows([['id' => 1, 'name' => 'Ana']]);

    expect(PrecedenceAuthor::findAll())->toBe([['id' => 1, 'name' => 'Ana']])
        ->and($builder->log)->toContain(['method' => 'from', 'table' => 'authors']);
})->with(['http', 'cli']);

test('migrations and the default query builder use the connection of the application', function () {
    ($this->boot)('cli', ['singletons' => [DatabaseConnection::class => PrecedenceConnection::class]]);

    PrecedenceProbe::$container?->make(Migrator::class)->run();
    $connection = PrecedenceProbe::$container?->make(DatabaseConnection::class);

    expect(PrecedenceProbe::$container?->make(QueryBuilder::class))->toBeInstanceOf(SqliteQueryBuilder::class)
        ->and(implode("\n", $connection->queries))
        ->toMatch('/CREATE TABLE.*authors/')
        ->toMatch('/INSERT INTO.*migrations/');
});

test('migrations use the query builder of the application', function () {
    ($this->boot)('cli', ['singletons' => [QueryBuilder::class => PrecedenceQueryBuilder::class]]);

    PrecedenceProbe::$container?->make(Migrator::class)->run();

    expect(PrecedenceProbe::$container?->make(QueryBuilder::class)->log)
        ->toContain(['method' => 'insertInto', 'table' => 'migrations', 'columns' => ['migration', 'batch']]);
});

test('registering another service of the Core stops the boot', function (string $entryPoint, string $section) {
    $message = ($this->boot)($entryPoint, [$section => [Session::class => stdClass::class]]);

    expect($message)->toContain(
        'config/container.php cannot register ' . Session::class,
        ExceptionHandler::class,
        PasswordHasher::class,
        DatabaseConnection::class,
        QueryBuilder::class,
    )->and(PrecedenceProbe::$container)->toBeNull();
})->with(['http', 'cli'])->with(['bindings', 'singletons', 'scoped']);

test('the rule covers services that this boot does not register', function (string $entryPoint, string $service) {
    // No config/auth.php, no config/vite.php and Early Hints off
    $message = ($this->boot)($entryPoint, ['singletons' => [$service => stdClass::class]]);

    expect($message)->toContain("config/container.php cannot register {$service}");
})->with(['http', 'cli'])->with([
    AuthManager::class,
    AuthConfig::class,
    AuthMiddleware::class,
    ViteManager::class,
    EarlyHints::class,
    HttpClient::class,
    Migrator::class,
    WorkerRuntime::class,
    Output::class,
]);

test('the application registers its own services', function (string $entryPoint) {
    ($this->boot)($entryPoint, ['scoped' => [ArrayAccess::class => ArrayObject::class]]);

    expect(PrecedenceProbe::$container?->has(ArrayAccess::class))->toBeTrue();
})->with(['http', 'cli']);

/*
 * Fails when the Core registers a service that the list does not know, which the
 * application could then replace without an error, and when the list is out of date.
 */
test('the application can register only what the Core does not, besides the contracts', function () {
    $registered = [];

    $collect = function () use (&$registered): void {
        foreach (['http', 'cli'] as $entryPoint) {
            PrecedenceProbe::$container = null;
            ($this->boot)($entryPoint);
            $container = PrecedenceProbe::$container;
            assert($container instanceof Container);

            foreach (coreClasses() as $class) {
                if ($container->has($class)) {
                    $registered[$class] = true;
                }
            }
        }
    };

    // Every optional module off, then on
    $collect();
    ($this->write)('auth', []);
    ($this->write)('vite', ['entry_path' => ['main.js'], 'base_path' => '/build/', 'build_dir' => '/tmp/build']);
    ($this->write)('franken', ['worker_mode' => true, 'max_requests' => 1, 'early_hints' => ['enabled' => true]]);
    $collect();

    $refused = array_values(array_filter(
        coreClasses(),
        fn(string $class): bool => str_contains(
            ($this->boot)('cli', ['bindings' => [$class => $class]]),
            "config/container.php cannot register {$class}",
        ),
    ));

    $contracts = [ExceptionHandler::class, PasswordHasher::class, DatabaseConnection::class, QueryBuilder::class];
    $expected = array_values(array_diff(array_keys($registered), $contracts));
    sort($expected);

    expect($refused)->toBe($expected);
})->skip(!extension_loaded('curl'), 'Without curl the Core does not register HttpClient.');
