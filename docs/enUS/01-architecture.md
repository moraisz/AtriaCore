# Architecture

## Package Boundary

Atria is split into two Composer packages:

- **Atria Core** (`moraisz/atria-core`) is the reusable runtime library. Its public
  PHP namespace is `Atria\` and its source lives in `src/`.
- **Atria** (`moraisz/atria`) is the reference application and integration project.
  Its application code uses the `App\` namespace.

Core code must never import `App\` classes or depend on application files. A feature
belongs in the Core only when it is reusable, has a clear API, and can be tested without
application-specific behavior. Application wiring, example routes, Docker configuration,
and user-facing recipes belong in Atria.

## Repository Layout

```text
AtriaCore/
├── bin/          Composer CLI entry point
├── docs/         Contributor documentation (enUS/, ptBR/) and its images (assets/)
├── resources/    Package resources and stubs
├── src/          Atria\ runtime source code
└── tests/        Pest unit and feature tests
```

The main namespaces in `src/` are:

| Namespace | Responsibility |
| --- | --- |
| `Atria\System` | Application bootstrap, configuration, service container, and worker runtime. |
| `Atria\Http` | Requests, responses, sessions, routes, controllers, middleware, CSRF checks, exception handling, and the outgoing HTTP client (`Atria\Http\Client`). |
| `Atria\Cli` | The `atria` command line: commands, argument parsing, styled output, prompts and Ctrl+C handling. |
| `Atria\Async` | Fiber event loop, `Task::run()` and `Task::concurrently()` for I/O inside a request. |
| `Atria\Database` | Database contracts, PostgreSQL/MySQL (pooled, non-blocking) and SQLite drivers on the native extensions, models, query builders, schema builder, and migrations. |
| `Atria\Modules` | Optional framework services such as Auth, Mercure, View, and Vite. |
| `Atria\Helpers` | Small shared utilities. |

Within a subsystem, `Contracts` contains interfaces. The public ones are the contracts that
an application may implement ([Extension Points](#extension-points)). The others, such as
`ConnectionLink` and `WorkerRuntime`, have `@internal` and only the framework implements them.
`AbstractClasses` contains only the base classes that applications extend: `Controller` and `Middleware` in `Atria\Http`,
`Model` and `Migration` in `Atria\Database`, and `Command` in `Atria\Cli`. An abstract class
that only the framework extends stays next to its subclasses, such as `PooledConnection` in
`Atria\Database\Connections` and `SqlQueryBuilder` in `Atria\Database\QueryBuilders`. Keep
this distinction when adding new APIs.

## Inheritance and Internal API

Every concrete class in `src/` is `final`. Applications extend the framework by inheriting
from a base class of `AbstractClasses` or by implementing a public contract. The exceptions are
`Atria\Http\Exceptions\HttpException` and
`Atria\Modules\Auth\Exceptions\AuthenticationException`, which exist to be specialized. A
class can be opened later without breaking anyone, but closing one is a breaking change.

What is accessible but is not public API has `@internal` and one line that says who uses it,
on the class or on the method. It can change in any version. In a base class, the public
methods that only the framework calls, such as `Controller::setRequest()`, are also `final`.

`tests/Unit/Atria/Architecture/FinalClassesTest.php` fails when a concrete class in
`src/` is not `final`, except the two above.

## Dependency Direction

The runtime is assembled from the outside in:

```text
Application config
        |
        v
System\App -> System\Config -> System\Container
        |                         |
        v                         v
HTTP router ----------------> Modules and database services
```

`App` creates the `Container`, `Router`, and `Config`. `Config` reads application-owned
configuration files and registers framework services. The router resolves controllers and
middleware through the container at dispatch time.

Framework modules may depend on lower-level System, HTTP, or Database abstractions. The
System layer must not depend on an application. Avoid circular dependencies between
modules; inject a contract or a focused service instead.

## Extension Points

Applications extend Core by inheriting from a base class, by replacing a contract, and
through configuration.

| Base class | Extend it to write |
| --- | --- |
| `Atria\Http\AbstractClasses\Controller` | The controllers of the routes. |
| `Atria\Http\AbstractClasses\Middleware` | Code that runs around a route. |
| `Atria\Database\AbstractClasses\Model` | Classes that query the database. |
| `Atria\Database\AbstractClasses\Migration` | Migrations. |
| `Atria\Cli\AbstractClasses\Command` | Commands of `atria`, listed in `config/commands.php`. |

Only these four services of the Core can be replaced, by registering an implementation of
the contract in `config/container.php`
([Replacing Core services](02-runtime-lifecycle.md#replacing-core-services)):

| Contract | Implement it to change |
| --- | --- |
| `Atria\Http\Contracts\ExceptionHandler` | The error responses and what is logged. |
| `Atria\Modules\Auth\Contracts\PasswordHasher` | How passwords are hashed. |
| `Atria\Database\Contracts\DatabaseConnection` | How SQL reaches the database. |
| `Atria\Database\Contracts\QueryBuilder` | How models, Auth and migrations build queries. |

Applications also:

- Register their own bindings, singletons, and request-scoped services in
  `config/container.php`.
- Register route classes in `config/routes.php`.
- Depend on database interfaces such as `DatabaseConnection` and `QueryBuilder` rather
  than a concrete driver when the abstraction is sufficient.
- Implement `Atria\System\Contracts\Resettable` for long-lived services that retain
  request-specific state.

When a new extension point is needed, define the contract in Core, cover it with tests,
and demonstrate its use in Atria. Do not add an application-specific convenience API to
the reusable runtime.

## Public API Changes

Changes to classes under `src/` can affect downstream applications. Before changing a
public constructor, method, configuration key, or namespace, identify every consumer in
Core, Atria, tests, and documentation. Prefer additive changes when possible. Breaking
changes require explicit migration guidance and an appropriate release version.
