<?php

declare(strict_types=1);

use Atria\Http\AbstractClasses\Middleware;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Http\Router;
use Atria\System\App;
use Atria\System\Container;
use Atria\System\Contracts\WorkerRuntime;

final class EarlyHintsFixture
{
    /** @var array<string, mixed> Returned by the fixture's config/franken.php. */
    public static array $franken = [];

    /** @var array<mixed>|null The earlyHints of the /own-hints route. */
    public static ?array $routeHints = null;

    /** @var list<string> What happened, in order: hints sent, middleware and route run. */
    public static array $events = [];
}

final class EarlyHintsMiddleware extends Middleware
{
    public function handle(Request $request, Response $response, callable $next): Response
    {
        EarlyHintsFixture::$events[] = 'middleware';

        return $next($request, $response);
    }
}

final class EarlyHintsRoutes
{
    public static function register(Router $router): void
    {
        $page = static function (Request $request, Response $response): Response {
            EarlyHintsFixture::$events[] = 'route';

            return $response->html('page');
        };

        $router->get('/page', $page, [EarlyHintsMiddleware::class]);
        $router->post('/page', $page);
        $router->get('/own-hints', $page, earlyHints: EarlyHintsFixture::$routeHints);
    }
}

/** Serves one request per entry of $requests, each given as $_SERVER overrides. */
final class EarlyHintsFakeRuntime implements WorkerRuntime
{
    /** @var list<list<string>> The Link values of each 103 sent, by request. */
    public array $sent = [];

    private int $current = -1;

    /** @param list<array<string, string>> $requests */
    public function __construct(private array $requests) {}

    public function handle(callable $handler): bool
    {
        $this->serve(++$this->current);
        $handler();

        return isset($this->requests[$this->current + 1]);
    }

    /** Sets the globals, as the server does before a request outside worker mode. */
    public function serve(int $index): void
    {
        $_SERVER = $this->requests[$index] + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/page',
            'SERVER_PROTOCOL' => 'HTTP/2.0',
            'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,*/*;q=0.8',
        ];
        $this->sent[$index] = [];
    }

    public function sendEarlyHints(array $links): void
    {
        EarlyHintsFixture::$events[] = 'hints';
        $this->sent[max($this->current, 0)] = $links;
    }
}

/**
 * Runs the application for the given requests and returns the hints of each one.
 *
 * @param list<array<string, string>> $requests
 * @return list<list<string>>
 */
function earlyHintsSent(array $requests = [[]]): array
{
    $runtime = new EarlyHintsFakeRuntime($requests);
    $app = new App(dirname(__DIR__, 3) . '/Fixtures/early-hints/config', $runtime);

    if (EarlyHintsFixture::$franken['worker_mode'] === false) {
        $runtime->serve(0);
    }

    ob_start();

    try {
        $app->run();
    } finally {
        ob_end_clean();
    }

    return $runtime->sent;
}

/** @param array<mixed> $assets */
function configureEarlyHints(array $assets, mixed $enabled = true, bool $workerMode = true): void
{
    EarlyHintsFixture::$franken = [
        'worker_mode' => $workerMode,
        'early_hints' => ['enabled' => $enabled, 'assets' => $assets],
        'max_requests' => 0,
    ];
}

beforeEach(function () {
    putenv('AUTH_DRIVER=off');
    putenv('DB_CONNECTION=pgsql');
    putenv('MERCURE_ENABLED=0');
    EarlyHintsFixture::$events = [];
    EarlyHintsFixture::$routeHints = null;
    configureEarlyHints(['/assets/style.css' => 'style']);
});

afterEach(function () {
    putenv('AUTH_DRIVER');
    putenv('DB_CONNECTION');
    putenv('MERCURE_ENABLED');
    $_SERVER = [];
});

test('the hints leave before the middleware and the route run', function () {
    expect(earlyHintsSent())->toBe([['</assets/style.css>; rel=preload; as=style']])
        ->and(EarlyHintsFixture::$events)->toBe(['hints', 'middleware', 'route']);
});

test('each asset type has its own link', function (string $type, string $link) {
    configureEarlyHints(['/assets/file' => $type]);

    expect(earlyHintsSent())->toBe([[$link]]);
})->with([
    'style' => ['style', '</assets/file>; rel=preload; as=style'],
    'script' => ['script', '</assets/file>; rel=preload; as=script'],
    'font' => ['font', '</assets/file>; rel=preload; as=font; crossorigin'],
    'module' => ['module', '</assets/file>; rel=modulepreload'],
]);

test('every asset of the list is sent in its order', function () {
    configureEarlyHints(['/assets/style.css' => 'style', 'https://cdn.example.com/app.js?v=2' => 'module']);

    expect(earlyHintsSent())->toBe([[
        '</assets/style.css>; rel=preload; as=style',
        '<https://cdn.example.com/app.js?v=2>; rel=modulepreload',
    ]]);
});

test('an invalid asset stops the boot, even with the feature off', function (array $assets, string $message) {
    configureEarlyHints($assets, enabled: false);

    expect(fn() => earlyHintsSent())->toThrow(InvalidArgumentException::class, $message)
        ->and(EarlyHintsFixture::$events)->toBe([]);
})->with([
    'unknown type' => [['/a.png' => 'image'], 'Invalid early hint type "image" for "/a.png": use style, script, font or module.'],
    'type that is not a string' => [['/a.css' => true], 'Invalid early hint type "bool" for "/a.css"'],
    'list without types' => [['/a.css'], 'Invalid early hint path "0"'],
    'empty path' => [['' => 'style'], 'Invalid early hint path ""'],
    'relative path' => [['assets/a.css' => 'style'], 'Invalid early hint path "assets/a.css"'],
    'closing the link' => [['/a.css>; rel=preload, </b.css' => 'style'], 'Invalid early hint path'],
    'header injection' => [["/a.css\r\nSet-Cookie: a=b" => 'style'], 'Invalid early hint path'],
    'trailing line break' => [["/a.css\n" => 'style'], 'Invalid early hint path'],
]);

test('a configuration in the old format stops the boot', function (mixed $config) {
    EarlyHintsFixture::$franken['early_hints'] = $config;

    expect(fn() => earlyHintsSent())->toThrow(InvalidArgumentException::class, 'early_hints');
})->with(['boolean' => [false], 'assets that are not a map' => [['enabled' => true, 'assets' => '/a.css']]]);

test('nothing is sent while the feature is off', function (mixed $enabled) {
    configureEarlyHints(['/assets/style.css' => 'style'], $enabled);

    expect(earlyHintsSent())->toBe([[]])
        ->and(EarlyHintsFixture::$events)->toBe(['middleware', 'route']);
})->with(['false' => [false], 'environment value' => ['false'], 'zero' => ['0'], 'null' => [null]]);

test('the environment value turns the feature on', function () {
    configureEarlyHints(['/assets/style.css' => 'style'], 'true');

    expect(earlyHintsSent()[0])->toHaveCount(1);
});

test('a missing early_hints key keeps the feature off', function () {
    unset(EarlyHintsFixture::$franken['early_hints']);

    expect(earlyHintsSent())->toBe([[]]);
});

test('nothing is sent when the list is empty', function () {
    configureEarlyHints([]);
    earlyHintsSent();

    expect(EarlyHintsFixture::$events)->toBe(['middleware', 'route']);
});

test('hints depend on the request', function (array $server, bool $sent) {
    expect(earlyHintsSent([$server])[0])->toHaveCount($sent ? 1 : 0);
})->with([
    'HTTP/2' => [['SERVER_PROTOCOL' => 'HTTP/2.0'], true],
    'HTTP/3' => [['SERVER_PROTOCOL' => 'HTTP/3.0'], true],
    'HTTP/1.1' => [['SERVER_PROTOCOL' => 'HTTP/1.1'], false],
    'HTTP/1.0' => [['SERVER_PROTOCOL' => 'HTTP/1.0'], false],
    'unknown protocol' => [['SERVER_PROTOCOL' => ''], false],
    'POST' => [['REQUEST_METHOD' => 'POST'], false],
    'JSON client' => [['HTTP_ACCEPT' => 'application/json'], false],
    'client that accepts anything' => [['HTTP_ACCEPT' => '*/*'], false],
    'client without Accept' => [['HTTP_ACCEPT' => ''], false],
    'accept in another case' => [['HTTP_ACCEPT' => 'Text/HTML'], true],
    'route not found' => [['REQUEST_URI' => '/missing'], false],
]);

test('one request does not affect the hints of the next one', function () {
    $link = '</assets/style.css>; rel=preload; as=style';

    expect(earlyHintsSent([
        [],
        ['SERVER_PROTOCOL' => 'HTTP/1.1'],
        [],
        ['HTTP_ACCEPT' => 'application/json'],
        [],
    ]))->toBe([[$link], [], [$link], [], [$link]]);
});

test('hints are sent without worker mode too', function () {
    configureEarlyHints(['/assets/style.css' => 'style'], workerMode: false);

    expect(earlyHintsSent())->toBe([['</assets/style.css>; rel=preload; as=style']]);
});

test('the application answers normally where the 103 does not exist', function () {
    configureEarlyHints(['/assets/style.css' => 'style'], workerMode: false);
    new EarlyHintsFakeRuntime([[]])->serve(0);

    ob_start();
    new App(dirname(__DIR__, 3) . '/Fixtures/early-hints/config')->run();

    expect(ob_get_clean())->toBe('page');
});

test('the hints of a route join the global ones', function (?array $routeHints, array $links) {
    configureEarlyHints(['/assets/style.css' => 'style', '/assets/main.js' => 'script']);
    EarlyHintsFixture::$routeHints = $routeHints;

    expect(earlyHintsSent([['REQUEST_URI' => '/own-hints']]))->toBe([$links]);
})->with([
    'not given' => [null, [
        '</assets/style.css>; rel=preload; as=style',
        '</assets/main.js>; rel=preload; as=script',
    ]],
    'another asset' => [['/assets/chart.js' => 'module'], [
        '</assets/style.css>; rel=preload; as=style',
        '</assets/main.js>; rel=preload; as=script',
        '</assets/chart.js>; rel=modulepreload',
    ]],
    'asset of the global list, with another type' => [['/assets/main.js' => 'module'], [
        '</assets/style.css>; rel=preload; as=style',
        '</assets/main.js>; rel=modulepreload',
    ]],
    'empty list' => [[], []],
]);

test('the hints of a route are sent when the global list is empty', function () {
    configureEarlyHints([]);
    EarlyHintsFixture::$routeHints = ['/assets/chart.js' => 'module'];

    expect(earlyHintsSent([['REQUEST_URI' => '/own-hints']]))->toBe([['</assets/chart.js>; rel=modulepreload']]);
});

test('the hints of a route do not reach the other routes', function (array $routeHints, array $links) {
    EarlyHintsFixture::$routeHints = $routeHints;
    $global = '</assets/style.css>; rel=preload; as=style';

    expect(earlyHintsSent([[], ['REQUEST_URI' => '/own-hints'], []]))->toBe([[$global], $links, [$global]]);
})->with([
    'another asset' => [['/assets/chart.js' => 'module'], [
        '</assets/style.css>; rel=preload; as=style',
        '</assets/chart.js>; rel=modulepreload',
    ]],
    'empty list' => [[], []],
]);

test('a route sends no hints while the feature is off', function () {
    configureEarlyHints(['/assets/style.css' => 'style'], enabled: false);
    EarlyHintsFixture::$routeHints = ['/assets/chart.js' => 'module'];

    expect(earlyHintsSent([['REQUEST_URI' => '/own-hints']]))->toBe([[]])
        ->and(EarlyHintsFixture::$events)->toBe(['route']);
});

test('an invalid asset in a route stops the boot, even with the feature off', function () {
    configureEarlyHints([], enabled: false);
    EarlyHintsFixture::$routeHints = ['/a.png' => 'image'];

    expect(fn() => earlyHintsSent())->toThrow(
        InvalidArgumentException::class,
        'Invalid early hint type "image" for "/a.png": use style, script, font or module.',
    )->and(EarlyHintsFixture::$events)->toBe([]);
});

test('every route method accepts early hints', function (string $method) {
    $router = new Router(new Container());
    $register = [$router, $method](...);
    $callback = static fn(Request $request, Response $response): Response => $response;

    $register('/page', $callback, [], ['/a.css' => 'style']);

    expect(fn() => $register('/page', $callback, earlyHints: ['/a.png' => 'image']))
        ->toThrow(InvalidArgumentException::class, 'Invalid early hint type "image"');
})->with(['get', 'post', 'put', 'delete']);
