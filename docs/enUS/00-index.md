# Atria Core Developer Documentation

This documentation explains how Atria Core is structured, how its runtime works, and
how to contribute changes safely.

It is also available in [Brazilian Portuguese](../ptBR/00-index.md).

| Document | Purpose |
| --- | --- |
| [01. Architecture](01-architecture.md) | Package boundaries, source layout, dependencies, and extension points. |
| [02. Runtime Lifecycle](02-runtime-lifecycle.md) | Application bootstrap, request handling, container lifetimes, and worker mode. |
| [03. Decisions](03-decisions.md) | What was decided in the Core, why, and what was rejected. |
| [04. Contributing](04-contributing.md) | Local setup, testing, quality checks, and contribution expectations. |
| [05. Configuration](05-configuration.md) | Every key of the files in `config/`: type, default, effect, and refused values. |

## Modules

| Module | Purpose |
| --- | --- |
| [HTTP](modules/http.md) | Requests, file uploads, what the server must provide, the HTTP client, and CSRF checks. |
| [Database and Migrations](modules/database.md) | Drivers, queries, migrations, the connection pool, and concurrent queries. |
| [Async](modules/async.md) | The event loop, concurrent tasks, and what happens when one fails. |
| [Authentication](modules/auth.md) | Logins, passwords, and limits of attempts. |
| [Views](modules/views.md) | PHP templates and the default front end. |
| [Vite](modules/vite.md) | The optional Vite integration. |
| [Mercure](modules/mercure.md) | Keys and authorization of the Mercure hub. |
| [CLI](modules/cli.md) | The `atria` commands and how an application adds its own. |
| [FrankenPHP](modules/frankenphp.md) | What the application provides to run on FrankenPHP. |

## Upgrading

| Guide | Purpose |
| --- | --- |
| [Upgrading to 2.0](upgrading/00-index.md) | Start here: every step from 1.x to 2.0, in order, with the deploy at the end. |
| [Upgrading to 2.0: Security](upgrading/2.0-security.md) | Steps to take the auth, CSRF, and configuration of an application from 1.x to 2.0. |
| [Upgrading to 2.0: Classes and Extension Points](upgrading/2.0-classes.md) | New names, closed classes, and the container rule for the code of an application from 1.x. |

## Scope

`moraisz/atria-core` is the reusable runtime package. It exposes the `Atria\` namespace
and must not depend on application-specific classes.

The [`Atria`](https://github.com/moraisz/Atria) repository is the reference application and integration
surface for the Core. It owns application code, project-level Docker setup, and examples
under the `App\` namespace.

For application installation and end-user usage, start with the Atria project. These
documents are intentionally focused on framework maintainers and contributors.
