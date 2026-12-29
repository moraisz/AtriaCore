<p align="center">
  <img src="docs/assets/AtriaLogo.png" alt="Atria PHP Framework" width="720">
</p>

# Atria Core

Atria Core is the PHP runtime behind the Atria framework. It provides HTTP routing,
dependency injection, configuration, SQL database drivers (PostgreSQL, SQLite, MySQL/MariaDB) with portable migrations, auth, CSRF, views,
Mercure, an optional Vite integration, and FrankenPHP worker mode.

## Developer Documentation

Technical documentation for framework contributors is available in [`docs/00-index.md`](docs/00-index.md):

- [Architecture](docs/01-architecture.md)
- [Runtime Lifecycle](docs/02-runtime-lifecycle.md)
- [Built-in Modules](docs/03-modules.md)
- [Contributing](docs/04-contributing.md)
- [Upgrading to 2.0: Security](docs/05-upgrading-security-2.0.md)
- [Upgrading to 2.0: Classes and Extension Points](docs/06-upgrading-classes-2.0.md)

## Requirements

- PHP 8.4 or newer

## Development

See the [contribution guide](docs/04-contributing.md) for the complete development workflow,
including integration validation with the sibling Atria application.
