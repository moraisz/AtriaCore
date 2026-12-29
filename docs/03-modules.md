# Built-in Modules

## HTTP

`Atria\Http` provides `Request`, `Response`, `Router`, controller and middleware base
classes, and exception handling. Routes are registered through classes listed in
`config/routes.php`. The router obtains controllers and middleware from the container,
which allows their constructor dependencies to be resolved consistently.

`Request` exposes query-string helpers (`queryString()`, `queryOptionalString()`,
`queryBool()`, `queryInt()`, and `queryStringList()`) alongside `getQuery()`.

For `multipart/form-data`, use `file()` for one file and `files()` or `allFiles()`
for repeated or nested fields. Each `UploadedFile` exposes client metadata, its upload
error and size, plus `isValid()`, `moveTo()` and `openStream()`. The framework never
selects a storage location: the application must validate the file and choose a safe,
generated destination name before calling `moveTo()`.

### What the Server Must Provide

The Core reads two facts about the connection as the server gives them, and cannot tell
when they are wrong:

- **The client address.** `Request::getClientIp()` returns `REMOTE_ADDR` and never reads
  `X-Forwarded-For`. Behind a proxy, the server must put the visitor's address there, and
  accept it only from trusted proxies. Otherwise all the visitors have the proxy's address
  and share the [limits of password checks](#authentication).
- **HTTPS.** `Request::isSecure()` believes `X-Forwarded-Proto`, whoever sent it. The server
  must remove `X-Forwarded-*` from every client that is not a trusted proxy.

The security headers of the pages, such as `Content-Security-Policy`, also come from the server.
There is a Caddyfile that does all this in
[Upgrading to 2.0: Security](05-upgrading-security-2.0.md#7-prepare-the-server).

### HTTP Client

`Atria\Http\Client\HttpClient` calls other services over HTTP through `ext-curl`. It is a
singleton, so each worker keeps its connections (keep-alive, TLS sessions) and DNS
results across requests. Inject it where needed:

```php
$response = $http->post('https://api.example.com/orders', [
    'json' => ['sku' => 'A1'],
    'headers' => ['Authorization' => "Bearer {$token}"],
    'timeout' => 5,
]);

if (!$response->ok()) {
    // $response->status, $response->body, $response->header('Retry-After')
}

$order = $response->json();
```

Options are `headers`, `query`, `json`, `form`, `body`, `timeout` (seconds, default 30),
`connect_timeout` (default 10) and `follow_redirects` (default `false`, at most five).
Error statuses (4xx/5xx) are regular responses; only transport failures (DNS,
connection, TLS, timeout) raise `Atria\Http\Client\Exceptions\HttpClientException`,
whose code is the curl error. Only `http` and `https` URLs are accepted, on redirects
too, and header values containing line breaks are rejected.

Outside `Task::run()` tasks a request blocks like any synchronous call. Inside
`Task::concurrently()` requests overlap, so independent calls take as long as the
slowest one:

```php
[$user, $repos] = Task::concurrently(
    fn() => $http->get("https://api.example.com/users/{$id}")->json(),
    fn() => $http->get("https://api.example.com/users/{$id}/repos")->json(),
);
```

## Database and Migrations

`Atria\Database` contains the database contracts, query-builder abstractions, the schema
builder, models, and migrator. The `Drivers` registry maps each driver name to a
connection, a query builder and a schema grammar:

| Driver | Connection | PHP extension |
| --- | --- | --- |
| `pgsql` | `PgSqlConnection` (non-blocking, pooled) | `pgsql` |
| `mysql`, `mariadb` | `MySqlConnection` (non-blocking queries, pooled; `charset` defaults to `utf8mb4`) | `mysqli` |
| `sqlite` | `SqliteConnection` (`database` is a file path or `:memory:`; enables foreign keys) | `sqlite3` (bundled with PHP images) |

The set of drivers is closed. Applications use `DatabaseConnection`, `QueryBuilder`, `Schema`,
`Model` and `Migration`; the classes behind them, such as the connections of the table,
`SqlQueryBuilder` and `SchemaGrammar`, are `@internal` and can change in any version. An
application can still register its own `DatabaseConnection` or `QueryBuilder`, written against
the contract ([Replacing Core services](02-runtime-lifecycle.md#replacing-core-services)).

Atria Core does not use PDO. Each driver talks to its database through the native PHP
extension and fails at construction with a clear message when the extension is missing.

Dialect differences stay inside the drivers. MySQL has no `RETURNING`: a single-row
insert is read back through `lastInsertId()` and assumes an `id` primary key, a
multi-row insert returns no rows, and an explicit `returning()` throws. MySQL also needs
the table name in `dropIndex()`. `affected()` returns matched rows on every driver, and
`transaction()` commits, rolls back on any exception, or joins an open transaction.
Bindings are sent with their PHP type, so `false`, `null` and integers reach the database
as booleans, NULL and integers.

Only values are bound. Table and column names enter the SQL unescaped and are not
validated, because expressions such as `COUNT(*) AS total` are legitimate, so they must
never come from user input. To sort by a column chosen in the URL, map the request value
to a fixed list of columns:

```php
$columns = ['name' => 'name', 'date' => 'created_at'];
$query->orderBy($columns[$sort] ?? 'name', $direction);
```

`orderBy()` accepts only `ASC` and `DESC`, in any case, and `join()` and `leftJoin()`
accept only `=`, `!=`, `<>`, `<`, `>`, `<=` and `>=`. Anything else, including `LIKE` in a
join and `DESC NULLS LAST` as a direction, throws an `InvalidArgumentException`.

Migrations describe tables with `$this->schema` instead of dialect SQL:

```php
$this->schema->create('posts', static function (Blueprint $table): void {
    $table->id();
    $table->foreignId('user_id')->references('users')->cascadeOnDelete();
    $table->string('title', 120);
    $table->boolean('published')->default(false);
    $table->timestamps();
    $table->index(['user_id']);
});
```

Columns are `NOT NULL` unless `nullable()`. `$this->queryBuilder->createTable()` still
accepts raw column definitions for dialect-specific needs.

A migration can check the database before the command changes anything. `checkUp()` of every
pending migration runs before the first `up()`, and `checkDown()` of every migration to revert
before the first `down()`; an exception stops the command. `$this->schema->columns('posts')` lists
the columns of a table, or nothing when it does not exist.

Database configuration defines the default connection, connection details, model path,
and migration path or paths. For CLI migrations, `Config` registers `Migrator` and adds
the built-in Auth migrations when the application has a `config/auth.php`.

The connection is a singleton that stays open across worker requests and is `Resettable`:
after every request, including failed ones, it rolls back any transaction left open and
closes connections once the optional `max_lifetime` (seconds, `0` = never) has passed. A
statement run outside a transaction is retried once on a fresh connection when the server
dropped the old one; inside a transaction the error is rethrown.

`DatabaseConnection::execute()` returns an `Atria\Database\Result` with `rows` and
`affectedRows`. Every driver raises `Atria\Database\Exceptions\QueryException`, a
`RuntimeException` whose `sqlState()` holds the SQLSTATE of the failure (class `08` means
the connection failed) and whose `isUniqueViolation()` recognizes a repeated unique value.
PostgreSQL messages leave out DETAIL and CONTEXT, which quote the values of the row. The main
message of a database can still quote one, as in MySQL's `Duplicate entry 'ana@example.com'`,
and an exception that becomes a 500 is logged: catch unique violations on personal data.
Results keep PHP types: integers, floats, booleans (PostgreSQL)
and NULL come back as such, while `numeric`/`DECIMAL` values stay strings to keep their
precision. Queries always use `?` placeholders.

### Concurrent queries

PostgreSQL and MySQL connections extend `PooledConnection`. Outside `Task::concurrently()` they
behave like one persistent connection. Inside `Task::concurrently()` each task borrows its own
connection from a per-worker pool of up to `pool_size` connections (default 4), opened on
demand and kept across requests, so independent queries run at the same time:

```php
use Atria\Async\Task;

[$orders, $stats] = Task::concurrently(
    fn() => Order::forUser($id),
    fn() => Stats::forUser($id),
);
```

A transaction pins its connection to the task, or the main flow, that opened it, and
`lastInsertId()` reads the connection that ran the caller's last statement. Starting
concurrent queries while the main flow holds a transaction throws a `LogicException`,
since the other connections would not see its uncommitted changes. After each request the
pool rolls back a leaked transaction and closes connections left mid-query.

Size the database for the worst case: `worker threads x pool_size` connections.

- PostgreSQL (`ext-pgsql`) connects and queries without blocking the thread. Queries go
  through `pg_send_query_params` with unnamed statements, which also works behind
  PgBouncer in transaction mode. `?` is rewritten to `$1..$n` outside literals,
  identifiers and comments; `??` is a literal `?`, e.g. for the jsonb `?` operator.
  The only exception is the query that identifies the login of each request: the server
  keeps it prepared on each connection, because planning it costs several times more than
  running it. Behind PgBouncer in transaction mode, this uses its support for prepared
  statements (`max_prepared_statements`). Where the server does not find the prepared query
  (without that support, or after `DISCARD ALL`) or a migration changed its columns, the
  request repeats it the common way and the connection stops preparing it until it is
  opened again. There is nothing to configure; the PostgreSQL log shows an error the first
  time on each connection.
- MySQL (`ext-mysqli`) uses native prepared statements outside `Task::run()` tasks. Inside a
  task, mysqli only supports plain-text asynchronous queries, so values are escaped into
  the SQL with `real_escape_string()` on the connection charset, and a 1 ms timer polls
  the pending connections with `mysqli::poll()`. Connecting is blocking in mysqli; the
  pool keeps connections open across requests to pay that cost once.
- SQLite (`ext-sqlite3`) works on a local file without an asynchronous API: tasks inside
  `Task::concurrently()` run their queries one after another. Writes with `RETURNING` run inside
  a savepoint, because ext-sqlite3 would otherwise apply them twice. Only one connection
  writes at a time: the others wait up to 5 seconds, and then fail with a `QueryException`.

Upgrading to 2.0:

- PDO is gone. Install the `pgsql`, `mysqli` or `sqlite3` extension instead of the
  `pdo_*` one. The `options` connection entry (PDO attributes) no longer exists.
- `DatabaseConnection::execute()` returns `Result` instead of `PDOStatement|bool`: read
  `->rows` and `->affectedRows` instead of calling `fetchAll()` or `rowCount()`.
- Database errors are `QueryException` (a `RuntimeException`) instead of `PDOException`;
  update `catch` blocks and read the SQLSTATE with `sqlState()`.
- `getConnection()` no longer returns `PDO`: PostgreSQL and MySQL return the
  `ConnectionLink` of the caller's open transaction (or null), SQLite its `SQLite3` object.
- `PdoConnection` was removed, and applications can no longer extend the connections, query
  builders and schema grammars of the Core. A custom connection implements
  `DatabaseConnection`, and a custom query builder implements `QueryBuilder`
  ([all the closed classes](06-upgrading-classes-2.0.md#2-stop-extending-closed-classes)).
- `Migrator::run()` and `rollback()` return the migrations they handled instead of printing them.
- The PHP session starts lazily: code reading `$_SESSION` directly must go through
  `Atria\Http\Session` (see the runtime lifecycle).

A new driver is added in the Core itself. It needs a connection (a `PooledConnection` with its
`ConnectionLink` when the database supports asynchronous queries), a `SqlQueryBuilder` and a
`SchemaGrammar`, an entry in `Drivers`, and a place in the `drivers` dataset in
`tests/Integration/Database/DriverTest.php` (and in `ConcurrencyTest` when pooled).

Upgrading from the PostgreSQL-only layer: `DatabaseConnection` gained `inTransaction()`
and `lastInsertId()`, `QueryBuilder` gained `affected()` and `transaction()`, and
`Migrator` now takes a `Schema` as its second constructor argument. Migrations that have
already run are not affected.

## Authentication

The Auth module is active only when the application has a `config/auth.php`. Core then
registers `AuthConfig`, `AuthManager` and `PasswordHasher` as services and adds the Auth
migrations. Every option has a default, so the file can return an empty array; there is no
secret:

```php
return [
    'redirect_guest_to' => '/login',
    'redirect_authenticated_to' => '/',
    'cookies' => [
        'login' => 'login_token',
        'secure' => true,
        'same_site' => 'Lax',
    ],
    'login' => [
        'idle_seconds' => 7 * 86400,
        'max_seconds' => 30 * 86400,
    ],
    'password' => [
        'min_length' => 12,
    ],
    'attempts' => [
        'per_email' => 5, // per email and IP
        'per_ip' => 50,
        'window' => 900,  // seconds
    ],
];
```

Without the file, a route with `AuthMiddleware` or `GuestMiddleware` throws
`AuthNotConfiguredException`.

A login is a row in the `logins` table, identified by a random token in one cookie. The
database stores only the hash of the token, and deleting the row ends the login from the
next request on. A login expires after `idle_seconds` without use and after `max_seconds`
at most. Both are integers, `idle_seconds` is at least 600 (the last use is recorded at most
every 5 minutes) and not greater than `max_seconds`; otherwise the application does not
start. A new `idle_seconds` also applies to existing logins, a new `max_seconds` only to new
ones. All its dates are in UTC, whatever the time zone of PHP or of the database.

| `AuthManager` method | Purpose |
| --- | --- |
| `attempt($request, $response, $email, $password)` | Checks the credentials and creates a login; throws `InvalidCredentialsException` or `TooManyAttemptsException`. |
| `register($name, $email, $password)` | Creates a user, without a login, and returns its principal; throws an `HttpException` 422 with a message for the visitor. |
| `login($principal, $request, $response)` | Creates a login for a user the application already verified, such as after a registration. |
| `authenticate($request)` | Returns the `AuthenticatedPrincipal` of the request, or `null`. |
| `logout($request, $response)` | Ends the login of the request and clears its cookie. |
| `changePassword($request, $current, $new)` | Changes the password of the request's user, keeps the login of the request and ends the others. |
| `logoutOthers($request)` | Ends the other logins of the request's user. |
| `logoutEverywhere($userId)` | Ends all the logins of a user. |

`changePassword()` changes the password and ends the other logins in one transaction, so
both happen or neither does. It throws `InvalidPasswordException` (422) when the new password
does not satisfy the rule below, `InvalidCredentialsException` when the current one is wrong
and `TooManyAttemptsException` above the limit, which it shares with `attempt()`. Of two
changes at the same time, the second is refused with `InvalidCredentialsException`, because
its current password is no longer the current one, and its login ends if it is another one.
In the same way, someone entering with the old password during a change is either refused
or has the login ended by it. `changePassword()` and `logoutOthers()` throw an
`AuthenticationException` (401) when the request has no valid login.

A new password needs at least `password.min_length` characters, an integer from 1 to 72,
and at most 72 bytes, because bcrypt ignores the rest; there is no rule about its composition.
Without `mbstring`, the minimum counts bytes. `PasswordRule::check()` applies the same limits
elsewhere. Passwords that already exist are not checked against the rule.

An email that already has an account is recognized by the unique index of `users`, so
simultaneous registrations are safe. `register()` fills only the columns of the module: the ones
an application adds must be nullable or have a default, and a violation of another unique index
is also reported as a repeated email.

`AuthMiddleware` puts the user in the `auth_user`, `auth_user_id` and `auth_email` request
attributes. Without a valid login it redirects clients that accept HTML and answers 401 in
JSON to the others, without clearing the cookie: a late response to an old token would delete
the cookie of a newer login. `GuestMiddleware` redirects users who already have a login. Only routes
with one of these middlewares query the database for the login.

Password checks are limited to 5 failures per email and IP and 50 per IP in 15 minutes.
Above that the password is not checked: `TooManyAttemptsException` answers 429 with
`Retry-After`, and a form returns to its page with a message that says how long to wait.
Entering clears the failures of the email and IP. The `attempts` options change the limits;
all of them are integers above zero.

Every spelling of an email that the database matches to the same account, such as one without
accents in MySQL, shares one limit. An IPv6 client is counted by its /64 prefix, because it
usually owns all those addresses; an IPv4-mapped IPv6 address counts as its IPv4.
`Request::getClientIp()` still returns the full address.

The `login_attempts` table stores the SHA-256 of the email with the IP (or prefix), and of the
IP alone, and later attempts delete the expired rows. The hashes are not anonymous: someone
with the table can find an IPv4 address by trying them all. Do not call `attempt()` or
`changePassword()` inside a transaction: parallel attempts would not see it, and a rollback
would forget it. Behind a proxy, the limits depend on
[what the server provides](#what-the-server-must-provide). To show the message in another
language, catch the exception and throw a new one with the same `retryAfter`; `minutes()` has
the wait rounded up.

A wrong password costs the same work for an unknown email and for an account with a bcrypt hash of
the current cost or a lower one, so the response time does not tell whether the account exists.
This does not cover bcrypt hashes of a higher cost nor Argon2 ones, which accounts imported from
another system may have: a wrong password takes a different time with them, which reveals that the
account exists. The first entry of each account replaces any hash that does not have the current
algorithm and cost, so this lasts until its next login.

Passwords are hashed by the `Atria\Modules\Auth\Contracts\PasswordHasher` service, which is
`NativePasswordHasher` (`password_hash()` with `PASSWORD_DEFAULT`) unless the application
registers its own in `config/container.php`:

```php
'singletons' => [
    PasswordHasher::class => Argon2PasswordHasher::class,
],
```

| `PasswordHasher` method | What it must do |
| --- | --- |
| `hash($password)` | Return the hash to store, with at most 255 characters. |
| `verify($password, $hash)` | Tell whether the password matches. A refusal must take the same time with every hash it accepts and with `unknownUserHash()`, or the response time tells whether an email has an account. The default one has the limit described above. |
| `needsRehash($hash)` | Tell whether the next entry must replace the hash. |
| `unknownUserHash()` | Return a hash that no known password matches, checked when the email has no account. It must be ready, not created on demand. |

Accounts that already exist keep their hashes, so the new hasher must also accept those of the
previous one, refuse them in the same time, and answer `true` for them in `needsRehash()`.

The tables are always `users`, `logins` and `login_attempts`. The migrations use a `users` table that
already exists if it has `id`, `name`, `email` and `password_hash`, and never delete it: a rollback
leaves it with the accounts. They stop before any change when it lacks one of these columns, or
when another table with the name of `logins`, `login_attempts` or the `refresh_tokens` of 1.x is
not theirs. An application adds columns to `users` with its own migrations. Run the migrations before
the first login: without `login_attempts`, every password check is a 500.

To come from 1.x, follow [Upgrading to 2.0: Security](05-upgrading-security-2.0.md).

## CSRF

The router refuses requests that change state (any method except GET, HEAD and OPTIONS)
when they come from another site. Routes and forms need no configuration, and there is no
token. After the route matches and before its middleware:

1. With `Sec-Fetch-Site`, only `same-origin` and `none` are accepted. Another subdomain of
   the same site is refused too.
2. Otherwise, with `Origin`, its host and port must be those of the request. Behind a proxy,
   the application must receive the public `Host` and know whether the connection was HTTPS
   (`X-Forwarded-Proto`), or this check refuses its own forms.
3. Without both headers, the request is accepted: it does not come from a current browser.

A refusal is a JSON 403. It runs no middleware or controller, starts no session and does
not redirect.

A route that other sites must call, such as a webhook, opts out with `csrf: false` in
`post()`, `put()` or `delete()`. It must not trust the visitor's cookies:

```php
$router->post('/webhooks/payment', [WebhookController::class, 'payment'], csrf: false);
```

`GET` routes are never checked, so they must not change state.

## Views

`ViewManager` renders PHP views, layouts, sections, and components. It is scoped because
rendering state is request-specific. It also exposes a helper for escaping.

The default front end is PHP templates, plain CSS, and native ES modules, with no build
step and no Node. Put the files in the application's `public/assets/` and link them from
the layout:

```php
<link rel="stylesheet" href="/assets/style.css">
<script type="module" src="/assets/main.js"></script>
```

## Vite (optional)

The Vite module is active only when the application has a `config/vite.php`:

```php
return [
    'entry_path' => ['app/Views/static/main.js', 'app/Views/static/style.css'],
    'base_path' => '/build/',
    'build_dir' => __DIR__ . '/../public/build',
];
```

Views then print the tags with `$this->viteTags()` (every entry) or
`$this->viteTagsFor('path/to/entry.js')`. Without `config/vite.php`, both throw
`ViteNotConfiguredException` instead of rendering a page without its CSS and JS.

The package ships the matching Vite plugin. Import it in the application's
`vite.config.js`:

```js
import { defineConfig } from "vite";
import atriaPhp from "./vendor/moraisz/atria-core/resources/vite/atriaPhpPlugin.js";

export default defineConfig({
  plugins: [
    atriaPhp({ input: ["app/Views/static/main.js", "app/Views/static/style.css"] }),
  ],
});
```

While the Vite dev server runs, the plugin keeps a `hot` file in the build directory.
`ViteManager` chooses development mode only when that file exists. Otherwise it requires
the manifest generated by `vite build`. Tests rendering Vite tags must create a `hot` file
or a valid manifest fixture explicitly.

## Mercure

`MercureConfig`, `MercureManager`, and `MercurePublisher` are registered from
`config/mercure.php`. `Response` can receive the manager from the router to support
Mercure response behavior. Transport failures use the module's dedicated exception.

When Mercure is enabled, `subscribe_jwt_key` must have at least 32 bytes and must not contain
`CHANGE-ME`; otherwise the HTTP application does not start. `atria key:generate` prints a valid
key, and the CLI runs without one. The hub's publisher key never reaches the Core: the
application that configures the hub must check it.

`$response->mercureAuthorization($topics)` gives the browser a cookie with a token for the hub, valid
for `subscribe_jwt_ttl` seconds. The hub checks only that token, not the login. When the user leaves,
call `$response->clearMercureAuthorization()`, because `AuthManager::logout()` knows nothing of
Mercure. This removes the cookie from that browser, but a token already issued cannot be revoked:
a copy of it, or a device whose login was ended by a password change, `logoutOthers()` or
`logoutEverywhere()`, can receive the messages of its topics until the token expires. A shorter
`subscribe_jwt_ttl` reduces that time, and pages must then renew the cookie more often.

## CLI

`bin/atria` runs commands through `Atria\Cli\CommandRunner`. Composer installs it as
`vendor/bin/atria` in every application:

```bash
vendor/bin/atria list                         # from the app root or any subdirectory
frankenphp php-cli vendor/bin/atria list      # FrankenPHP's embedded PHP
```

It loads the application's Composer autoloader and walks up from the current directory
to the first one containing `config/` and `composer.json`, which it treats as the
application root. Outside an application it exits with code 1 and says so. Applications
may also ship their own short script, like Atria's `./atria`, that requires
`vendor/autoload.php` and calls `App::handleCommand()`.

| Command | Purpose |
| --- | --- |
| `list` (default) | Commands grouped by prefix |
| `migrate:run` | Run pending migrations; Ctrl+C stops after the current one |
| `migrate:rollback [--steps=N] [--all]` | Roll back the last batches, without confirmation; deletes their tables and data, except `users` |
| `migrate:status` | Table of migrations, batches and Ran/Pending |
| `migrate:fresh [--force]` | Drop every table of the database, also those that no migration created, and migrate again; asks for confirmation, and without a terminal (or with `-n`) runs only with `--force` |
| `key:generate` | Print a new random key, such as the Mercure ones (only the key goes to stdout) |
| `tls:trust [--address=URL]` | Save the root certificate of Caddy's local CA and print how to trust it |

Every command accepts `-h/--help`, `-v/--verbose` (stack traces), `-n/--no-interaction`,
`--ansi` and `--no-ansi`. Exit codes are 0 (success), 1 (failure), 2 (invalid usage or
unknown command, with a "Did you mean" suggestion) and 130 (stopped by Ctrl+C).
Configuration errors are reported as a message instead of a PHP fatal error.

`tls:trust` asks Caddy's admin API (`http://127.0.0.1:2019` by default) for the local CA
that signs the HTTPS certificate of `localhost`, saves it to `storage/tls/local-ca.crt` in
the application and prints the commands for Linux, macOS and Windows. It never runs them
or changes the system. It fails, and keeps any file saved before, when the API does not
answer or the answer is not a certificate. Applications should keep `storage/` out of Git
and of their image. Like every command it loads the application's configuration, so run it
where the environment is set, usually the container:

```bash
docker compose exec app ./atria tls:trust
```

Applications add commands by listing their classes in `config/commands.php`:

```php
use Atria\Cli\AbstractClasses\Command;

final class ReportCommand extends Command
{
    public function __construct(private readonly Mailer $mailer) {}   // resolved by the container

    public static function name(): string { return 'report:send'; }
    public static function description(): string { return 'Email the daily report'; }

    public static function definition(): Definition
    {
        return new Definition(
            [new Argument('date', 'Report day', default: 'today')],
            [new Option('dry-run', 'Only print the report')],
        );
    }

    public function handle(Input $input, Output $output): int
    {
        if ($input->hasOption('dry-run') || $this->prompt->confirm('Send it?', true)) {
            $output->success('Report sent.');
        }

        return self::SUCCESS;
    }
}
```

Name, description and definition are static, so `list` and `--help` never build the
command or its dependencies (no database connection just to print help). `Output` writes
styled lines (`info`, `success`, `warning`, `error` to stderr) and tables; `Prompt` asks
questions; `Signals` reports Ctrl+C through `$this->signals->interrupted()` so long
commands can stop between steps.

The CLI uses PHP extensions only when present, and works without them:

| Extension | Used for |
| --- | --- |
| `readline` | Line editing and history in prompts (falls back to reading STDIN) |
| `pcntl` | Ctrl+C handling: the first one asks the command to stop, a second one exits with 130 |
| `mbstring` | Display width of accented and wide characters when aligning tables |
| `openssl` | Full check of the certificate in `tls:trust` (falls back to checking its structure) |

Colors are used only when stdout is a terminal (`stream_isatty()`) and `NO_COLOR` is
unset; prompts are skipped (defaults used) when STDIN is not a terminal.

Rolling back a migration that creates a table drops the table with its rows, even if it existed
before: `create()` does nothing when the table exists, but the migration is recorded all the same.
The Auth migrations are the exception: they never delete `users`, so a column that the application
added stays too, unless its own migration removes it. Check the batches in `migrate:status` and make
a backup first. To start from an empty database, use `migrate:fresh`.

Migrations behind the commands: `Migrator::run()` and `rollback()` accept a progress
callback and a stop check and return the migrations they handled; `status()` lists every
migration with its batch; `fresh()` drops every table through `Schema::dropAllTables()`
(PostgreSQL `DROP ... CASCADE`, MySQL with `FOREIGN_KEY_CHECKS` off, SQLite with foreign
keys off) and migrates again. `Migrator` no longer prints anything itself.

Upgrading to 2.0: the old space-separated names (`migrate run`, `migrate rollback 2`,
`app_key generate`) became `migrate:run`, `migrate:rollback --steps=2` and
`key:generate`; typing an old name suggests the new one.

## FrankenPHP Runtime and Caddy Modules

The Core ships no container image, server binary, or Go code. The application owns its
`Dockerfile`, built on the official FrankenPHP image, and `resources/` only provides PHP
stubs and Vite assets. Validate changes that depend on the server through the
application's Docker runtime in addition to the Core test suite.

Caddy modules are also up to the application. The Atria application lists them in
`config/modules.php` and compiles them into the server while its image is built; see "Caddy
modules" in its `README.md`.
