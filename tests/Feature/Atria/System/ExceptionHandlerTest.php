<?php

declare(strict_types=1);

use Atria\Http\AbstractClasses\Controller;
use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Http\Router;
use Atria\Http\Session;
use Atria\System\App;
use Atria\System\Contracts\WorkerRuntime;

final class ExceptionHandlerRoutes
{
    public static function register(Router $router): void
    {
        $router->get('/fail', static fn(): never => throw new RuntimeException('Original failure.'));
        $router->get('/refuse', static fn(): never => throw new HttpException('Refused by the application.', 403));
        $router->post('/form', static fn(): never => throw new HttpException('Refused form.', 422));
        $router->get('/store', static function (Request $request, Response $response): Response {
            new Session()->put('visitor', 'Ana');

            return $response->text('stored');
        });
        $router->get('/state', [ExceptionHandlerStateController::class, 'show']);
        $router->get('/ok', static fn(Request $request, Response $response): Response => $response->text('ok'));
    }
}

/** Registered as scoped: another request must not find what one stored in it. */
final class ExceptionHandlerRequestState
{
    public int $uses = 0;
}

final class ExceptionHandlerStateController extends Controller
{
    public function __construct(private readonly ExceptionHandlerRequestState $state) {}

    public function show(): Response
    {
        ++$this->state->uses;

        // $_SESSION and not Session, which would load the session of this request
        return new Response()->json(['uses' => $this->state->uses, 'session' => $_SESSION ?? []]);
    }
}

/** A store that opens sessions but cannot save them, such as one on a full disk. */
final class ExceptionHandlerFullStore implements SessionHandlerInterface
{
    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        return '';
    }

    public function write(string $id, string $data): bool
    {
        return false;
    }

    public function destroy(string $id): bool
    {
        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }
}

/** Answers everything by itself. */
final class ExceptionHandlerStandalone implements ExceptionHandler
{
    public function handle(Throwable $exception, ?Request $request): Response
    {
        return new Response()->html("<h1>Sorry, {$request?->getPath()} failed</h1>", 500);
    }
}

/** Changes only the 403 and delegates the rest. */
final class ExceptionHandlerDelegating implements ExceptionHandler
{
    public function __construct(private readonly HttpExceptionHandler $default) {}

    public function handle(Throwable $exception, ?Request $request): Response
    {
        return $exception instanceof HttpException && $exception->getStatusCode() === 403
            ? new Response()->text('custom 403', 403)
            : $this->default->handle($exception, $request);
    }
}

/** Fails in the middle of its own page. */
final class ExceptionHandlerFailing implements ExceptionHandler
{
    public function handle(Throwable $exception, ?Request $request): Response
    {
        ob_start();
        echo '<h1>Unfinished page';

        $this->report('argument-secret');
    }

    private function report(string $token): never
    {
        throw new LogicException('Handler failure.');
    }
}

final class ExceptionHandlerUnbuildable implements ExceptionHandler
{
    /** @param array<string, string>|string $options */
    public function __construct(array|string $options) {}

    public function handle(Throwable $exception, ?Request $request): Response
    {
        return new Response();
    }
}

final class ExceptionHandlerRuntime implements WorkerRuntime
{
    /** @var list<string> */
    public array $bodies = [];

    /** @var list<int|false> */
    public array $statuses = [];

    /** @param list<string> $paths A path is requested with GET, unless the method comes before it */
    public function __construct(private array $paths) {}

    public function handle(callable $handler): bool
    {
        $_GET = $_POST = $_COOKIE = [];
        $request = explode(' ', (string) array_shift($this->paths));
        $_SERVER = ['REQUEST_METHOD' => count($request) === 2 ? $request[0] : 'GET', 'REQUEST_URI' => end($request)];
        http_response_code(200);

        $level = ob_get_level();
        ob_start();

        try {
            $handler();
        } finally {
            // Like the server, sends what the request left in open buffers
            while (ob_get_level() > $level + 1) {
                ob_end_flush();
            }

            $this->bodies[] = (string) ob_get_clean();
            $this->statuses[] = http_response_code();
        }

        return $this->paths !== [];
    }

    public function sendEarlyHints(array $links): void {}
}

beforeEach(function () {
    putenv('DB_CONNECTION=pgsql');
    putenv('MERCURE_ENABLED=0');

    $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'atria-error-log-');
    $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);

    $this->configPath = sys_get_temp_dir() . '/atria-core_exception_handler_' . bin2hex(random_bytes(4));
    mkdir($this->configPath);

    foreach (['database', 'mercure', 'view'] as $name) {
        $file = dirname(__DIR__, 3) . "/Fixtures/worker-lifecycle/config/{$name}.php";
        file_put_contents("{$this->configPath}/{$name}.php", '<?php return require ' . var_export($file, true) . ';');
    }

    file_put_contents("{$this->configPath}/routes.php", '<?php return [\ExceptionHandlerRoutes::class];');
    file_put_contents("{$this->configPath}/franken.php", "<?php return ['worker_mode' => true, 'max_requests' => 0];");

    // Runs the requests in one worker, with the given handler, and returns the bodies
    $this->serve = function (?string $handler, string ...$paths): array {
        $container = [
            'bindings' => [],
            'singletons' => $handler === null ? [] : [ExceptionHandler::class => $handler],
            'scoped' => [ExceptionHandlerRequestState::class => ExceptionHandlerRequestState::class],
        ];
        file_put_contents("{$this->configPath}/container.php", '<?php return ' . var_export($container, true) . ';');

        $runtime = new ExceptionHandlerRuntime(array_values($paths));
        new App($this->configPath, $runtime)->run();
        $this->statuses = $runtime->statuses;

        return $runtime->bodies;
    };

    // What many applications do in public/index.php
    $this->serveWithWarningsAsExceptions = function (?string $handler, string ...$paths): array {
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });

        try {
            return ($this->serve)($handler, ...$paths);
        } finally {
            restore_error_handler();
        }
    };
});

afterEach(function () {
    putenv('DB_CONNECTION');
    putenv('MERCURE_ENABLED');
    ini_set('error_log', $this->previousErrorLog);
    unlink($this->errorLog);
    array_map('unlink', glob($this->configPath . '/*') ?: []);
    rmdir($this->configPath);
    $_GET = $_POST = $_COOKIE = $_SERVER = [];
});

test('without an application handler the default one answers and logs', function () {
    expect(($this->serve)(null, '/fail', '/refuse'))
        ->toBe(['{"error":"Internal Server Error"}', '{"error":"Refused by the application."}'])
        ->and(file_get_contents($this->errorLog))
        ->toContain('RuntimeException: Original failure.')
        ->not->toContain('Refused by the application.');
});

test('the application handler controls the response and the log', function () {
    expect(($this->serve)(ExceptionHandlerStandalone::class, '/fail'))
        ->toBe(['<h1>Sorry, /fail failed</h1>'])
        ->and(file_get_contents($this->errorLog))->toBe('');
});

test('the application handler can delegate to the default one', function () {
    expect(($this->serve)(ExceptionHandlerDelegating::class, '/refuse', '/fail'))
        ->toBe(['custom 403', '{"error":"Internal Server Error"}'])
        ->and(substr_count((string) file_get_contents($this->errorLog), 'RuntimeException: Original failure.'))->toBe(1);
});

test('when the application handler fails, the default one answers and both exceptions are logged', function (
    string $handler,
    string $failure,
) {
    $bodies = ($this->serve)($handler, '/fail', '/refuse', '/ok');

    // The worker survives and answers the next requests
    expect($bodies)->toBe([
        '{"error":"Internal Server Error"}',
        '{"error":"Refused by the application."}',
        'ok',
    ]);

    $log = (string) file_get_contents($this->errorLog);

    // The default handler does not log a 403, but here the failure would hide it
    expect(substr_count($log, $failure))->toBe(2)
        ->and(substr_count($log, 'RuntimeException: Original failure.'))->toBe(1)
        ->and(substr_count($log, 'HttpException: Refused by the application.'))->toBe(1);
})->with([
    'handle() throws' => [ExceptionHandlerFailing::class, 'LogicException: Handler failure.'],
    'cannot be built' => [ExceptionHandlerUnbuildable::class, 'Exception: Cannot resolve parameter options'],
    'does not implement the contract' => [stdClass::class, 'must implement'],
]);

test('the log of a failed handler has no call arguments', function () {
    $previousSetting = ini_set('zend.exception_ignore_args', '0');

    try {
        ($this->serve)(ExceptionHandlerFailing::class, '/fail');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previousSetting);
    }

    expect(file_get_contents($this->errorLog))
        ->toContain('ExceptionHandlerFailing->report()')
        ->not->toContain('argument-secret');
});

test('when the default handler fails too, the application still answers and the worker continues', function (
    ?string $handler,
    string ...$logged,
) {
    $savePath = (string) ini_set('session.save_path', "{$this->configPath}/missing");
    $ignoreArguments = (string) ini_set('zend.exception_ignore_args', '0');

    try {
        $bodies = ($this->serveWithWarningsAsExceptions)($handler, 'POST /form', '/ok');
    } finally {
        ini_set('session.save_path', $savePath);
        ini_set('zend.exception_ignore_args', $ignoreArguments);
    }

    expect($bodies)->toBe(['{"error":"Internal Server Error"}', 'ok'])
        ->and($this->statuses)->toBe([500, 200])
        ->and(file_get_contents($this->errorLog))->toContain(
            'HttpException: Refused form.',
            'ErrorException: session_start()',
            'The default exception handler failed too.',
            ...$logged,
        )
        ->not->toContain('argument-secret');
})->with([
    'without an application handler' => [null],
    'after the application handler' => [ExceptionHandlerFailing::class, 'LogicException: Handler failure.'],
]);

test('when the session cannot be saved, the worker continues and the next request finds nothing of it', function () {
    session_set_save_handler(new ExceptionHandlerFullStore(), false);

    try {
        $bodies = ($this->serveWithWarningsAsExceptions)(null, '/state', '/store', '/state');
    } finally {
        session_module_name('files');
    }

    expect($bodies)->toBe(['{"uses":1,"session":[]}', 'stored', '{"uses":1,"session":[]}'])
        ->and(file_get_contents($this->errorLog))
        ->toContain('The session could not be closed. ErrorException: session_write_close()');
});
