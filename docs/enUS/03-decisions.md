# Decisions

Why the Core is the way it is: for each choice, what was decided, the reasons, and what was
rejected. How each part works is in the guide linked at the end of its section.

The measurements come from the work on each decision, and the benchmarks are not in this
repository. Read them as comparisons between two options, not as what an application will
reach.

## Vite Is Optional

**Decision.** The default front end has no build step: PHP templates, plain CSS and native ES
modules. Vite is a module of the Core that is active only when the application has a
`config/vite.php`.

**Why.** Vite used to be required even to start an application. Bundling and hot module
replacement were given up by default, in exchange for an application that runs without Node
or any build.

**Rejected.**

- Removing Vite from the Core, or moving it to another package. It stays as an optional
  module.
- Rendering the page without the tags when Vite is not configured. `viteTags()` throws an
  exception instead, because the page would have no CSS or JS.

Guides: [Views](modules/views.md) and [Vite](modules/vite.md).

## No Base Image

**Decision.** The Core publishes no container image. The application starts from the official
FrankenPHP image, in its own `Dockerfile`, and recompiles the server only when it uses other
Caddy modules.

**Why.** A base image was justified only to distribute the Go extensions of the Core, which
were removed. Without them, it would be one more image to publish and maintain in every
release. If the Core has Go extensions again, this decision must be reviewed.

**Rejected.**

- A base image published by the Core: two architectures, with development and production
  variants, and nothing of its own to distribute.
- A fixed set of precompiled Caddy modules: applications could not use any other module.

Guide: [FrankenPHP](modules/frankenphp.md).

## Logins Use an Opaque Token, Not a JWT

**Decision.** One cookie holds a random token, and the `logins` table stores only its hash.
Every authenticated request looks the login up by a unique index.

**Why.** Version 1.x used a pair of JWTs, access and refresh. The same application issues and
checks the token, so all that the JWT saved was this lookup. In exchange, it brought late
revocation, a race between parallel requests that renew the token, and a secret able to forge
any login. With the table, a login that is ended stops working on the next request, and there
is no secret to protect. The Core still uses JWT for Mercure, which requires it.

**The cost.** Routes that require a login, or that redirect who already has one, pay one query
per request; the others pay nothing. On PostgreSQL with 100,000 logins, an authenticated route
that does nothing else serves 45% to 49% fewer requests per second than the same public route.
Without the login query prepared once per connection, which the Core does only on PostgreSQL,
it was 54% to 59%. The first estimate, about 20%, was wrong; the decision was kept because
revocation is immediate.

**Rejected.**

- Fixing the JWT with refresh: it needs a tolerance window for parallel requests and detection
  of reused tokens, and a revocation would still wait for the access token to expire.
- The native PHP session: its files are local, which does not serve several servers, and they
  cannot list or revoke the logins of a user.

Guide: [Authentication](modules/auth.md).

## CSRF Is Checked by Header

**Decision.** The router checks every request that changes state (any method except GET, HEAD
and OPTIONS) by the `Sec-Fetch-Site` header or, without it, by comparing `Origin` with the
host. A route is left out only when it asks for it, with `csrf: false`.

**Why.** Each route used to list a middleware, and forgetting it left the route unprotected
without any warning.

**The cost.** Without both headers, the request is accepted: it does not come from a current
browser, and CSRF depends on a browser that sends the victim's cookies. Behind a proxy that
terminates HTTPS, browsers that do not send `Sec-Fetch-Site` get a 403 unless the application
receives the public `Host` and knows that the connection was HTTPS.

**Rejected.**

- A token in the session, on by default: it needs the session and its lock in every POST
  (17.7 µs against 0.03 µs for the headers) and a field in every form.
- A middleware per route: it could still be forgotten.

Guide: [CSRF](modules/http.md#csrf).

## Concrete Classes Are Final

**Decision.** Every concrete class is `final`, except `HttpException` and
`AuthenticationException`, which exist to be specialized. An application extends the framework
by inheriting from a base class of `AbstractClasses` or by implementing a contract registered
in the container.

**Why.** About 30 concrete classes were open, almost all with only `private` members, so
inheriting from them changed nothing useful. Closing them after 2.0.0 would be a breaking
change, while opening a final class breaks no one.

**The cost.** Replacing a service requires a contract, and there are four: `ExceptionHandler`,
`PasswordHasher`, `DatabaseConnection` and `QueryBuilder`. Registering anything over another
service of the Core is an error when the application starts. The tests of an application cannot
replace a final service, such as `HttpClient`, with a subclass; if this becomes a problem, the
answer is a new contract, not removing `final`.

**Rejected.**

- Open classes with `protected` members, as in Laravel: any internal change could break the
  subclasses of an application.
- `final` only on what is internal: `Request`, `Container` and `Router` would stay open and
  offer nothing to who inherits from them.
- An `Internal` namespace: it would separate classes that work together. `@internal` marks them
  instead.
- Database drivers registered by the application, for now: the `protected` members of the
  connection, query builder and schema bases would become stable API.

Guides: [Inheritance and Internal API](01-architecture.md#inheritance-and-internal-api) and
[Extension Points](01-architecture.md#extension-points).

## Native Database Drivers, Not PDO

**Decision.** Each driver uses the native extension of its database: `pgsql`, `mysqli` or
`sqlite3`. The Core does not use PDO.

**Why.** With `pgsql` and `mysqli`, a task that waits for the server suspends instead of
blocking the thread, so independent queries of one request can run at the same time. On
PostgreSQL, three independent queries in `Task::concurrently()` have a median latency 60% lower
and serve three times the requests per second. Queries in sequence perform the same as with
PDO. SQLite has no asynchronous API, so its queries do not overlap.

**The cost.** It is a breaking change of 2.0.0: `DatabaseConnection::execute()` returns a
`Result`, and errors are a `QueryException` instead of a `PDOException`.

**Rejected.**

- A driver written as a Go extension, on the connection pool of pgx: the throughput was the
  same as with PDO. It only halved the number of connections, and the effect on the 99th
  percentile of latency was inconclusive.

Guide: [Database and Migrations](modules/database.md), with the steps to
[leave PDO](modules/database.md#upgrading-to-20).

## An Event Loop of Its Own, with Fibers

**Decision.** `Atria\Async` has its own event loop, made of Fibers and `stream_select()`, with
no external dependency. Applications use it through `Task`.

**Why.** It reduces the latency of independent I/O inside one request. Besides the queries
above, the HTTP client uses it: a request that makes three calls of 20 ms went from 64 to 174
requests per second, and its median latency from 130 to 57 ms. Code outside a task still blocks
as synchronous code, so existing code does not change.

**The limit.** Fibers do not increase the throughput between requests. That depends on the
number of threads: routes that wait on I/O served four times the requests per second with four
times the workers.

**Rejected.**

- A parallel method of the HTTP client, such as `Http::parallel`: `Task::concurrently()`
  overlaps its calls.

Guides: [Async](modules/async.md) and
[Threads and Concurrency](02-runtime-lifecycle.md#threads-and-concurrency).
