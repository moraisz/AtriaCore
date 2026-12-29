# Upgrading to 2.0: Classes and Extension Points

How to take the code of an application from 1.x to the class names, the closed classes and the
container rule of 2.0. The steps change only code, and none of them touches the database.

2.0 has other breaking changes, each with its own instructions:

- [Security](05-upgrading-security-2.0.md): auth, the CSRF token, Mercure keys, the server and the
  deploy. Its deploy step puts the whole upgrade in production, so do it after everything else.
- [Database](03-modules.md#database-and-migrations): PDO was removed. See its "Upgrading to 2.0"
  list.
- [CLI](03-modules.md#cli): the commands have new names, at the end of that section.
- [Early Hints](02-runtime-lifecycle.md#early-hints): the new format of `config/franken.php`, at the
  end of that section.
- The package no longer has the `extensions/` directory. In a `Dockerfile` that copies it, remove
  the stage that compiles FrankenPHP with it and the lines that copy that binary: the official
  `dunglas/frankenphp` image is enough. The function `repeat_this()` no longer exists. The
  database also needs another PHP extension, such as `pgsql` instead of `pdo_pgsql`.

An application that already ran an unreleased 2.0 also needs
[the last section](#from-an-unreleased-20).

## 1. Update the names

There are no aliases for the old names:

| 1.x | 2.0 |
| --- | --- |
| `Atria\Helpers\EnvHelper::env()` | `Atria\Helpers\Env::get()`, with the same behavior |
| `Atria\Database\AbstractClasses\PdoConnection` | Removed: implement `Atria\Database\Contracts\DatabaseConnection` |
| `Atria\Database\AbstractClasses\SqlQueryBuilder` | Internal now: use or implement `Atria\Database\Contracts\QueryBuilder` |

The names of auth and CSRF that changed, such as `JWT`, are in
[Security](05-upgrading-security-2.0.md#3-update-the-code-that-uses-auth).

From the root of the application, this replaces `EnvHelper` (with GNU `sed`; on macOS, use `gsed`):

```bash
grep -rl --include='*.php' --exclude-dir=vendor 'EnvHelper' . \
  | xargs sed -i 's/\bEnvHelper::env(/Env::get(/g; s/\bEnvHelper\b/Env/g'
```

`Env` also has `int()` and `bool()`, which return typed values. They are optional, and stricter
than a cast: an invalid value stops the boot, and so does an empty one with `int()`. A variable
that is set but empty does not use the default. See
[Environment variables](02-runtime-lifecycle.md#environment-variables-in-configuration).

## 2. Stop extending closed classes

Every concrete class of the Core is `final`, except `HttpException` and `AuthenticationException`.
These could be extended in 1.x, and PHP now refuses it with
`Class App\X cannot extend final class`:

| Closed class | What to do instead |
| --- | --- |
| `App`, `Config` and `Container` of `Atria\System` | Use the files of `config/`, and put code that runs before the application in `public/index.php`. |
| `Http\Router` | Group routes in the classes of `config/routes.php`. A function that receives the `Router` can add the same middleware to several routes. |
| `Http\Request` | Store what the application adds with `setAttribute()`, in a middleware, and read it with `getAttribute()`. |
| `Http\Response` | Write a function that returns a configured `Response` ([example](#a-response-of-the-application)). |
| `Modules\Mercure\MercurePublisher` | Receive it in the constructor of a class of the application. In tests, give a function as its second argument ([example](#tests)). |
| `Modules\Auth\JWT` | Call the static methods of `Modules\Mercure\JWT`. |
| `Schema`, `Blueprint` and `ColumnDefinition` of `Database\Schema` | Write a function that receives the `Blueprint` and adds columns. For SQL that the builder does not have, use `$this->queryBuilder->statement()` in the migration. |
| `Database\Migrator` | Run the `migrate:*` commands. |
| `Database\Drivers`, and the connections and query builders of each driver | Implement `DatabaseConnection` or `QueryBuilder` from the beginning and [register it](#3-review-configcontainerphp). |
| The schema grammars | Nothing: the set of drivers is closed. |

The base classes are still open: `Controller` and `Middleware` of `Atria\Http\AbstractClasses`, and
`Model` and `Migration` of `Atria\Database\AbstractClasses`. These methods of them are now `final`,
because only the framework calls them, and a class that overrides one stops with a fatal error:

- `Controller::setRequest()`, `setResponse()` and `setView()`. Read `$this->request` in the action
  instead. Code common to many actions goes in a middleware or in a protected method of a base
  controller of the application.
- `Migration::setQueryBuilder()` and `setSchema()`.
- `Model::setResolver()`. To change the query builder of the models, register a `QueryBuilder`.

### A response of the application

```php
// 1.x
class CsvResponse extends Response
{
    public function __construct(string $csv)
    {
        $this->setHeader('Content-Type', 'text/csv; charset=utf-8')->setContent($csv);
    }
}

// 2.0
final class CsvResponse
{
    public static function from(string $csv): Response
    {
        return new Response()
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setContent($csv);
    }
}
```

Replace `return new CsvResponse($csv)` with `return CsvResponse::from($csv)`.

### Tests

A test can no longer replace a closed class with a subclass, and neither can mock libraries that
create one. Use the real object, which most of these classes allow without a server, or put the
service behind an interface of the application. `MercurePublisher` takes the function that sends:

```php
$sent = [];

$publisher = new MercurePublisher(
    MercureConfig::fromArray([
        'enabled' => true,
        'hub_url' => 'https://localhost/.well-known/mercure',
        'subscribe_jwt_key' => str_repeat('k', 32),
        'subscribe_jwt_ttl' => 60,
        'authorization_cookie_domain' => '',
    ]),
    function (array|string $topics, string $data) use (&$sent): string {
        $sent[] = [$topics, $data];

        return 'id';
    },
);
```

For the database, use the `sqlite` driver with `:memory:`, or a class that implements
`DatabaseConnection`.

## 3. Review `config/container.php`

The application can replace four contracts of the Core. Its own services are registered as before:

| Contract | In 1.x |
| --- | --- |
| `Atria\Http\Contracts\ExceptionHandler` | Did not exist: the error responses could not be changed |
| `Atria\Modules\Auth\Contracts\PasswordHasher` | Did not exist |
| `Atria\Database\Contracts\DatabaseConnection` | The registration was ignored |
| `Atria\Database\Contracts\QueryBuilder` | The registration was ignored |

1. Look for `DatabaseConnection` and `QueryBuilder` in the file. A registration that 1.x ignored
   **takes effect now**. Remove it, or check that it does what you want.
2. Remove every other service of the Core. Registering one stops the boot, in HTTP and in the CLI,
   with an error that names it. In 1.x, most of these registrations were ignored too. The ones that
   worked have another place now:

   | Registered in 1.x | 2.0 |
   | --- | --- |
   | `AuthConfig` | The options of `config/auth.php` |
   | `AuthManager` | `config/auth.php`, and `PasswordHasher` for the hashes. For more, write a service that receives `AuthManager` |
   | `AuthTokenService` | Remove it: the class no longer exists |
   | `AuthMiddleware` and `GuestMiddleware` | A middleware of the application, listed in the routes |

[Replacing Core services](02-runtime-lifecycle.md#replacing-core-services) says in which section of
the file each contract goes, and [Exception Handler](02-runtime-lifecycle.md#exception-handler)
has a complete example.

## 4. Leave the internal API

What has `@internal` in its documentation is not public API and can change in any version, without
a guide like this one. It still works in 2.0, so nothing fails if you leave it for later. What an
application of 1.x may use:

| Internal in 2.0 | Use |
| --- | --- |
| `Migrator` | The `migrate:*` commands |
| The connections and query builders of each driver, as the type of a parameter | `DatabaseConnection` and `QueryBuilder` |
| `System\Config` | The files of `config/`, or a service of the application |
| The constructors of `AuthManager`, `ViewManager` and `ViteManager` | The service that the container gives |
| The constructor of `Router` | The `Router` that the classes of `config/routes.php` receive |
| `Request::setParams()` | `setAttribute()` |
| `Container::flushRequestScope()` | Nothing: the framework calls it after each request |

## 5. Check

These should find nothing in the application. The second one matters only in controllers,
migrations and models:

```bash
grep -rnE --include='*.php' --exclude-dir=vendor 'EnvHelper|PdoConnection|SqlQueryBuilder|Auth\\JWT' .
grep -rnE --include='*.php' --exclude-dir=vendor 'function (setRequest|setResponse|setView|setQueryBuilder|setSchema|setResolver)\(' .
```

- PHPStan, with the code of the application in its paths, finds the names that do not exist, the
  classes that extend a `final` one and the methods that override a `final` one.
- `vendor/bin/atria list` loads `config/container.php`, so it fails when the file registers a
  service that the application cannot replace.
- Open a page of the application. Only the HTTP boot checks `config/franken.php` and the Mercure
  key, so `atria list` works with the old format of `early_hints`. The page does not open then,
  and the error is in the log of the server.

## From an unreleased 2.0

These names existed only while 2.0 was in development. No 1.x application uses them:

| Development version | 2.0 |
| --- | --- |
| `Atria\Async\Async::run()` and `concurrently()` | `Atria\Async\Task::run()` and `concurrently()` |
| `Atria\Cli\Command` | `Atria\Cli\AbstractClasses\Command` |
| `Atria\Database\AbstractClasses\PooledConnection` | `Atria\Database\Connections\PooledConnection`, internal |
| `Atria\Modules\Auth\PasswordHasher`, the class | `Atria\Modules\Auth\NativePasswordHasher`; `Atria\Modules\Auth\Contracts\PasswordHasher` is the contract |
| `PasswordHasher::verifyAtFullCost()` | `verify()`, which does the same work |
| `PasswordHasher::UNKNOWN_USER_HASH` | `unknownUserHash()` |

- A file that already uses a class named `Task` needs an alias:
  `use Atria\Async\Task as AsyncTask;`.
- `PooledConnection`, `QueryException`, `HttpClientException` and `InvalidInputException` can no
  longer be extended by the application: the first is internal and the others are `final`.
- `Command::bind()` can no longer be overridden.
- `Session`, `HttpClient`, `EventLoop` and the services of the CLI cannot be registered in
  `config/container.php`. The [rule of step 3](#3-review-configcontainerphp) covers them.
