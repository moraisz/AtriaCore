<?php

declare(strict_types=1);

use Atria\Async\EventLoop;
use Atria\Http\AbstractClasses\Controller;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Http\Router;
use Atria\Http\Session;
use Atria\System\App;
use Atria\System\Contracts\Resettable;
use Atria\System\Contracts\WorkerRuntime;
use Atria\System\Config;
use Atria\System\Container;

final class WorkerLifecyclePayload
{
    public function __construct(public string $contents) {}
}

final class WorkerLifecycleController extends Controller
{
    public static ?WeakReference $payloadReference = null;

    public function render(): Response
    {
        $payload = new WorkerLifecyclePayload(str_repeat('x', 1_000_000));
        self::$payloadReference = WeakReference::create($payload);

        return $this->renderView('payload', ['payload' => $payload]);
    }

    public function renderThenFail(): Response
    {
        $payload = new WorkerLifecyclePayload(str_repeat('x', 1_000_000));
        self::$payloadReference = WeakReference::create($payload);
        $this->view->render('payload', ['payload' => $payload]);

        throw new RuntimeException('Expected lifecycle failure.');
    }
}

final class WorkerLifecycleProbe
{
    /** @var list<array{path: string, session_active: bool, session: array<mixed>, pending_async: bool}> */
    public static array $observed = [];

    public static function observe(string $path): void
    {
        self::$observed[] = [
            'path' => $path,
            'session_active' => session_status() === PHP_SESSION_ACTIVE,
            'session' => $_SESSION ?? [],
            'pending_async' => EventLoop::instance()->hasPendingWork(),
        ];
    }
}

final class WorkerLifecycleRoutes
{
    public static function register(Router $router): void
    {
        $router->get('/session-write', static function (Request $request, Response $response): Response {
            new Session()->put('user', 'previous');

            return $response->json(['ok' => true]);
        });
        $router->get('/probe', static function (Request $request, Response $response): Response {
            WorkerLifecycleProbe::observe('/probe');

            return $response->json(['ok' => true]);
        });
        $router->get('/async-fail', static function (): never {
            $loop = EventLoop::instance();
            $loop->async(static function () use ($loop): void {
                $suspension = $loop->getSuspension();
                $loop->delay(60, static fn() => $suspension->resume());
                $suspension->suspend();
            });
            $loop->delay(0.001, static fn() => null);
            $loop->tick();

            throw new RuntimeException('Expected failure with a pending async task.');
        });
        $router->get('/render', [WorkerLifecycleController::class, 'render']);
        $router->get('/fail', [WorkerLifecycleController::class, 'renderThenFail']);
        $router->get('/json', static fn(Request $request, Response $response): Response => $response->json(['ok' => true]));
    }
}

final class WorkerLifecycleFakeRuntime implements WorkerRuntime
{
    /** @var list<string> */
    private array $paths;

    /** @param list<string> $paths */
    public function __construct(array $paths)
    {
        $this->paths = $paths;
    }

    public function handle(callable $handler): bool
    {
        $path = array_shift($this->paths);

        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
        ];

        $handler();

        return $this->paths !== [];
    }

    public function sendEarlyHints(array $links): void {}
}

final class WorkerLifecycleResettable implements Resettable
{
    public int $resetCalls = 0;

    public function reset(): void
    {
        ++$this->resetCalls;
    }
}

function workerLifecycleConfigPath(): string
{
    return dirname(__DIR__, 3) . '/Fixtures/worker-lifecycle/config';
}

beforeEach(function () {
    putenv('AUTH_DRIVER=off');
    putenv('DB_CONNECTION=pgsql');
    putenv('MERCURE_ENABLED=0');
    WorkerLifecycleController::$payloadReference = null;
    WorkerLifecycleProbe::$observed = [];
});

afterEach(function () {
    putenv('AUTH_DRIVER');
    putenv('DB_CONNECTION');
    putenv('MERCURE_ENABLED');
    WorkerLifecycleController::$payloadReference = null;
    $_GET = [];
    $_POST = [];
    $_COOKIE = [];
    $_SERVER = [];
});

test('flushRequestScope releases scoped instances and resets resettable services', function () {
    $container = new Container();
    $container->scoped(WorkerLifecyclePayload::class, static fn(): WorkerLifecyclePayload => new WorkerLifecyclePayload('request'));
    $container->singleton(WorkerLifecycleResettable::class);

    $payload = $container->make(WorkerLifecyclePayload::class);
    $resettable = $container->make(WorkerLifecycleResettable::class);

    expect($payload)->toBeInstanceOf(WorkerLifecyclePayload::class);
    expect($resettable)->toBeInstanceOf(WorkerLifecycleResettable::class);

    $reference = WeakReference::create($payload);
    unset($payload);

    $container->flushRequestScope();
    gc_collect_cycles();

    expect($reference->get())->toBeNull();
    expect($resettable->resetCalls)->toBe(1);
    expect($container->make(WorkerLifecyclePayload::class))->toBeInstanceOf(WorkerLifecyclePayload::class);
});

test('config registers custom scoped services', function () {
    $container = new Container();
    $config = new Config(workerLifecycleConfigPath());

    $config->configureCli($container);
    $first = $container->make(stdClass::class);
    $container->flushRequestScope();
    $second = $container->make(stdClass::class);

    expect($first)->toBeInstanceOf(stdClass::class);
    expect($second)->toBeInstanceOf(stdClass::class);
    expect($second)->not->toBe($first);
});

test('worker releases view payloads between requests', function () {
    $app = new App(
        workerLifecycleConfigPath(),
        new WorkerLifecycleFakeRuntime(['/render', '/json']),
    );

    ob_start();
    $app->run();
    ob_end_clean();

    gc_collect_cycles();

    expect(WorkerLifecycleController::$payloadReference)->not->toBeNull();
    expect(WorkerLifecycleController::$payloadReference?->get())->toBeNull();
});

test('worker releases view payloads after an exception', function () {
    $app = new App(
        workerLifecycleConfigPath(),
        new WorkerLifecycleFakeRuntime(['/fail', '/json']),
    );

    ob_start();
    $app->run();
    ob_end_clean();

    gc_collect_cycles();

    expect(WorkerLifecycleController::$payloadReference)->not->toBeNull();
    expect(WorkerLifecycleController::$payloadReference?->get())->toBeNull();
});

test('requests that do not use the session never start one', function () {
    $app = new App(workerLifecycleConfigPath(), new WorkerLifecycleFakeRuntime(['/probe']));

    ob_start();
    $app->run();
    ob_end_clean();

    expect(WorkerLifecycleProbe::$observed[0]['session_active'])->toBeFalse();
});

test('session data does not leak into the next request of the worker', function () {
    $app = new App(workerLifecycleConfigPath(), new WorkerLifecycleFakeRuntime(['/session-write', '/probe']));

    ob_start();
    $app->run();
    ob_end_clean();

    expect(WorkerLifecycleProbe::$observed[0]['session_active'])->toBeFalse()
        ->and(WorkerLifecycleProbe::$observed[0]['session'])->toBe([]);
});

test('a failed request does not leave async work for the next one', function () {
    $app = new App(workerLifecycleConfigPath(), new WorkerLifecycleFakeRuntime(['/async-fail', '/probe']));

    ob_start();
    $app->run();
    ob_end_clean();

    expect(WorkerLifecycleProbe::$observed[0]['pending_async'])->toBeFalse();
});
