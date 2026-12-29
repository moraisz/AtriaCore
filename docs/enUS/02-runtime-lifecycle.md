# Runtime Lifecycle

## Bootstrap

An HTTP application starts with `Atria\System\App` and the application's configuration
directory:

```php
$app = new Atria\System\App(__DIR__ . '/../config');
$app->run();
```

`App::run()` creates a `Container` and `Router`, then asks `Config` to configure them.
The configuration loader reads application-owned PHP files for the container, database,
FrankenPHP, Mercure, routes, and views. `config/auth.php` and `config/vite.php` are
optional: the Auth and Vite modules are registered only when their file exists.
[Configuration](05-configuration.md) lists every key of every file.

The CLI entry point follows the same configuration model. `bin/atria` creates an `App`
using the current project's `config/` directory and calls `App::handleCommand()`, which
configures the container for the CLI and hands the arguments to `Atria\Cli\CommandRunner`
(see [CLI](modules/cli.md)).

### Environment variables in configuration

Configuration files read the environment with `Atria\Helpers\Env`:

```php
'worker_mode' => Env::bool('WORKER_MODE', true),
'max_requests' => Env::int('MAX_REQUESTS', 1000),
```

- `get()` returns the variable as a string, without checking it.
- `int()` and `bool()` return a typed value. An invalid one stops the boot with an error that
  names the variable and never shows its value.
- `bool()` accepts what PHP's `FILTER_VALIDATE_BOOL` accepts: `1`, `true`, `on` and `yes`, or
  `0`, `false`, `off`, `no` and an empty string.
- All three return the default, `null` when omitted, only when the variable is not set. An
  empty variable is set: `get()` returns `''`, `bool()` returns `false` and `int()` fails.

## HTTP Request Flow

For each request, the runtime follows this sequence:

1. Build an `Atria\Http\Request` from PHP globals.
2. Match the request method and path against registered routes.
3. Answer 403 when the request changes state and comes from another site
   (see [CSRF](modules/http.md#csrf)).
4. Send the Early Hints, when they are on and the request qualifies.
5. Resolve route middleware and the controller through the container.
6. Execute middleware around the route callback.
7. Send the resulting `Atria\Http\Response`.
8. Route any exception through the [exception handler](#exception-handler). With the default
   one, `HttpExceptionHandler`, a 5xx is written with `error_log()` (class, message, file,
   line, trace without arguments, and causes) and the client receives only a generic
   message, even after a form; a 4xx is not logged and its message is sent, or stored in the
   session when a form is sent back to its page. The log has the message as it is, so
   exceptions must not carry personal data or secrets.
9. Close the session, if the request opened one, and release request-scoped state in a
   `finally` block.

## Exception Handler

An application controls its error responses, such as a 500 page or a report to an external
service, with its own `Atria\Http\Contracts\ExceptionHandler`. It can receive
`Atria\Http\HttpExceptionHandler`, the default one, in the constructor and delegate what it
does not want to change:

```php
namespace App\Exceptions;

use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Request;
use Atria\Http\Response;

final class AppExceptionHandler implements ExceptionHandler
{
    public function __construct(private readonly HttpExceptionHandler $default) {}

    public function handle(\Throwable $exception, ?Request $request): Response
    {
        // Logs a 5xx and builds the usual response
        $response = $this->default->handle($exception, $request);

        if ($exception instanceof HttpException || !$request?->acceptsHtml()) {
            return $response;
        }

        return new Response()->html('<h1>Something went wrong</h1>', $response->getStatusCode());
    }
}
```

Register it in `config/container.php`:

```php
'singletons' => [
    ExceptionHandler::class => AppExceptionHandler::class,
],
```

- Type the constructor parameter as `HttpExceptionHandler`. `ExceptionHandler` is the
  application's own handler, which would need itself to be built.
- `$request` is null when the request itself could not be read.
- An application handler that does not delegate also decides what is logged. The trace
  returned by `getTraceAsString()` can include call arguments, such as passwords and tokens:
  do not log it or send it to another service. The default handler omits the arguments.
- If the handler throws or cannot be built, the default one answers the original exception,
  and both exceptions are logged, even when the original is a 4xx. If the default one fails too,
  for example because it cannot store the message of a refused form in the session, the client
  receives a generic 500 in JSON and that failure is also logged. The worker continues with the
  next request.
- A session that cannot be saved at the end of the request is only logged, because the response
  was already sent.

## Sessions

The PHP session starts lazily. `Atria\Http\Session` opens it on the first `get()`,
`put()`, `pull()` or `forget()`; the exception handler's flash message goes through it.
Requests that never touch the session create no session file, send no
cookie and take no session lock. Starting the session on every request made each
cookie-less request (APIs, health checks, first visits, and every request over plain HTTP
while `session.cookie_secure` is on) write a new file, and PHP's session GC then scanned
the growing directory: removing it multiplied throughput by 4 to 12 in Atria's
benchmarks.

Reads never hold the session lock. `get()`, and `pull()` of a missing key, return the
default without creating a session when the visitor sends no session cookie (with
`session.use_cookies` on, PHP's default). With a cookie, they load the session with
`read_and_close`, which releases the lock at once, so requests of the same user that only
read run in parallel instead of queueing behind each other. `put()`, `forget()` and
`pull()` of an existing key open the session for writing, re-read the stored data and
hold the lock until the end of the request.

An application without its own `php.ini` settings gets safe sessions: strict mode, and a
cookie that is `HttpOnly`, `SameSite=Lax` and, when the request arrives over HTTPS
(`Request::isSecure()`), `Secure`. `session.cookie_samesite = "Strict"` and
`session.cookie_secure = 1` in `php.ini` are respected; weaker values are not. That includes
`SameSite=None`, so an application shown inside another site cannot use the session there.
With `cookie_secure = 1`, browsers do not keep the session over plain HTTP.

With PHP's `files` handler, a session cookie whose file no longer exists reads as an empty
session: it creates no file and no new cookie. With other handlers, strict mode may answer
that read with a new cookie.

Code must use `Session` instead of reading `$_SESSION` directly: after every request
`Session::close()` writes the session and empties `$_SESSION`, so a worker never exposes
one user's session to the next request.

Route parameters use named placeholders such as `/users/{id}`. A route callback can be a
callable or a `[ControllerClass::class, 'method']` pair. Middleware is executed in the
order declared by the route. The optional `earlyHints` parameter changes the
[Early Hints](#early-hints) of the route.

When no route matches, the router returns a JSON 404 response for JSON requests. For
other requests, it renders `pages/errors/404` through `ViewManager`.

## Container Lifetimes

`Atria\System\Container` resolves constructor dependencies through reflection. It supports
three lifetimes:

| Registration | Behavior |
| --- | --- |
| `bind()` | Builds a new instance on every resolution. |
| `singleton()` | Creates one instance for the life of the application container. |
| `scoped()` | Shares an instance during one request, then discards it. |

Use `scoped()` for request state. `ViewManager` uses this lifetime because it stores data,
layout, and section state while rendering. Use `singleton()` only for services that are
safe to keep for the full worker lifetime.

### Replacing Core services

The application registers its own services in `config/container.php`. For these contracts of
the Core, its registration wins over the default, in HTTP and in the CLI:

| Contract | Register in | Used by |
| --- | --- | --- |
| `Atria\Http\Contracts\ExceptionHandler` | `singletons` | Error responses ([Exception Handler](#exception-handler)). |
| `Atria\Modules\Auth\Contracts\PasswordHasher` | `singletons` | The Auth module. |
| `Atria\Database\Contracts\DatabaseConnection` | `singletons`, or each query would open another connection | The default query builder, the schema builder and migrations. |
| `Atria\Database\Contracts\QueryBuilder` | `bindings`, because a builder holds the state of one query | Models, the Auth module and migrations. |

`config/database.php` is still required: its `default` driver chooses the SQL dialect of the
schema builder, and of the query builder when the application registers none.

Registering any other service that the Core registers, such as `Session`, `HttpClient` or
`AuthManager`, stops the boot with an error that names the service and lists the contracts.
The rule does not depend on what is active: `AuthManager` is refused without `config/auth.php`
too. An `Output` is passed to `App::handleCommand()` instead.

With its own `QueryBuilder`, an application does not get the prepared query that identifies the
login on PostgreSQL ([Concurrent queries](modules/database.md#concurrent-queries)). The Auth module
then runs that query the common way, with the same results.

Inside the Core, `Atria\System\CoreServices` holds both lists. A service that `App` or `Config`
starts to register must be added there, and `ContainerPrecedenceTest` fails until it is.

## FrankenPHP Worker Mode

When `config/franken.php` enables `worker_mode`, the same application container handles
multiple requests. `App` delegates the request loop to the internal `WorkerRuntime`, whose
production implementation calls `frankenphp_handle_request()`.

After every request, including an exception path, the container calls
`flushRequestScope()`:

- All request-scoped instances are removed.
- Each resolved singleton or scoped service implementing `Resettable` receives one
  `reset()` call.
- The session is closed and `$_SESSION` emptied.
- PHP cycle collection runs before the next request. Its cost was within benchmark noise,
  so it stays on every request.

Any persistent service that holds request data must either be registered as scoped or
implement `Atria\System\Contracts\Resettable`. This is required to prevent state and
memory from leaking across requests in worker mode.

## Early Hints

The Core can send the assets that every page loads in a `103 Early Hints` response, so the
browser starts downloading them while the application still builds the page. List them in
`config/franken.php`:

```php
'early_hints' => [
    'enabled' => Env::bool('EARLY_HINTS', false),
    'assets' => [
        '/assets/style.css' => 'style',
        '/assets/main.js' => 'module',
    ],
],
```

- `assets` maps a path, starting with `/`, or an `http(s)` URL to `style`, `script`, `font`
  or `module`. `module` is sent as `modulepreload` and fonts include `crossorigin`. An
  invalid path or type stops the boot, even while the feature is off.
- The path must be the one used by the page, including its query string. Otherwise the
  browser downloads the asset twice.
- The 103 is sent after the route matches and before its middleware, so it can precede a
  redirect or an error. A request without a route gets no hints.
- Only `GET` requests over HTTP/2 or HTTP/3, from clients whose `Accept` header names
  `text/html`, receive it.
- It works with and without worker mode. Outside FrankenPHP it does nothing.
- The final response keeps its status and its own `Link` headers, without the hints.

A route can add its own assets with the `earlyHints` parameter of `get()`, `post()`, `put()`
and `delete()`, or turn the hints off with an empty list:

```php
$router->get('/', [HomeController::class, 'index']);

$router->get('/reports', [ReportController::class, 'index'], earlyHints: [
    '/assets/chart.js' => 'module',
]);

$router->get('/feed', [FeedController::class, 'index'], earlyHints: []);
```

- Without `earlyHints`, the route sends only the assets of `config/franken.php`.
- With a list, the route sends the global assets and its own. An asset in both lists is sent
  once, with the type given in the route.
- The list follows the rules above: an invalid path or type stops the boot, and nothing is
  sent while the feature is off or when the request is not a `GET`.

FrankenPHP discards, along with the 103, the headers that the Caddyfile set before PHP ran:
they are missing from the final response. Set them with the `>` prefix, which applies them
when the final response is written:

```caddyfile
header >Strict-Transport-Security "max-age=31536000"
```

Caddy's own `Server` and `Alt-Svc` (which announces HTTP/3) are lost in the same way. The
Atria application puts them back with the `keep_server_headers` snippet of its
`docker/caddy/common.caddy`.

Upgrading to 2.0:

- `early_hints` is no longer a boolean: use the array above. The old format stops the boot.
- `Request::startEarlyHints()` and the `earlyHints` parameter of
  `Request::createFromGlobals()` were removed, along with their fixed asset paths.
- `WorkerRuntime` is now internal to the Core: an application no longer implements it or passes
  one to `App`.

## Threads and Concurrency

FrankenPHP runs each request on one PHP thread from start to finish; a worker thread only
takes the next request after the handler returns. Throughput across requests therefore
depends on the number of threads, not on Fibers. Atria's Caddyfiles read the thread
settings from the environment (`FRANKENPHP_NUM_THREADS`, `FRANKENPHP_WORKERS`,
`FRANKENPHP_MAX_THREADS`, `FRANKENPHP_MAX_WAIT_TIME`; `0` keeps FrankenPHP's automatic
sizing of two threads per CPU). Requests that wait on I/O scale with more worker threads
than CPUs; CPU-bound requests do not. Every worker thread keeps its own database
connections, so size `FRANKENPHP_WORKERS` against the database's `max_connections`.

Inside one request, independent I/O can overlap with `Atria\Async`:

```php
use Atria\Async\Task;

[$user, $orders] = Task::concurrently(
    fn() => User::findById($id),
    fn() => Order::forUser($id),
);
```

`Atria\Async\EventLoop` is a small loop of Fibers over `stream_select()`, with no
external dependency. There is one loop per PHP thread, registered in the container as a
`Resettable` singleton: after every request, including failed ones, pending callbacks,
timers, stream watchers and suspended tasks are dropped. Code outside `Task::run()` blocks
while waiting, exactly like synchronous code, so the loop is invisible until a request
opts into `Task::concurrently()` or `Task::run()`. Only non-blocking I/O overlaps: the PostgreSQL
and MySQL drivers suspend while waiting for the server, while SQLite runs the tasks one
after another. [Async](modules/async.md) explains the loop, the tasks and their failures.

## Testing Lifecycle Behavior

The Core tests worker behavior without requiring FrankenPHP. Its feature tests supply a fake
`WorkerRuntime`, set request globals, and invoke the handler repeatedly. Follow this
pattern when adding behavior that differs between a single request and a persistent
worker.
