# Contributing to Atria Core

## Local Setup

Use PHP 8.4 or newer. Install the Core dependencies from this repository:

```bash
composer install
```

Core unit and feature tests run independently. The sibling `Atria` repository is not
required to run this suite, but it is required to validate that a Core change works in a
real application.

The Atria application installs a released Core from Packagist. To try an unreleased change
in an application, point its `composer.json` to this checkout with a Composer path
repository. Composer links the directory, so later changes here are visible there at once.

## Change Workflow

1. Define the reusable API and its configuration or compatibility impact.
2. Add or update focused tests in `tests/` before changing runtime behavior.
3. Implement the smallest change in `src/` that satisfies the contract.
4. Update this documentation, in [both languages](#documentation), when architecture,
   lifecycle, configuration, or public API behavior changes.
5. Add or update the smallest real usage example in the sibling Atria application.
6. Run the quality checks in both repositories.

Keep Core independent of `App\`. If behavior only makes sense for the reference
application, implement it in Atria instead.

## Tests

Tests use Pest. Place isolated behavior in `tests/Unit/` and interactions between runtime
components in `tests/Feature/`. Reuse or add focused fixtures under `tests/Fixtures/`.

`tests/Integration/Database/` runs against real databases. SQLite always runs in memory.
PostgreSQL and MySQL run only when `DB_TEST_PGSQL_HOST` / `DB_TEST_MYSQL_HOST` are set,
together with the matching `_PORT`, `_DATABASE`, `_USERNAME` and `_PASSWORD` variables.
They also need the `pgsql` and `mysqli` extensions. CI provides both services, and
`composer ci` (below) provides them locally.

Avoid requiring Docker or FrankenPHP when a fake runtime, mock, or fixture can verify the
Core contract. View tests need no Vite setup unless they invoke the Vite helpers. Those
tests must configure a `ViteManager` and choose the fixture mode explicitly:

- Create a `hot` file for development-mode tags.
- Create a valid manifest for production-mode tags.

Run a focused test while developing:

```bash
./vendor/bin/pest tests/Unit/Atria/System/ContainerTest.php
```

## Required Checks

Every change must pass `composer ci` before it is submitted:

```bash
composer ci        # the full CI pipeline, in Docker
composer ci-down   # remove its containers afterwards
```

`composer ci` runs `.github/workflows/quality.yml` locally through `docker-compose.ci.yml`:
PHP 8.4 with `pgsql`, `mysqli`, `sqlite3` and `curl`, PostgreSQL 17 and MySQL 8.4 with
the workflow's credentials, and the same steps in the same order:

```bash
composer validate --no-check-publish
composer install --prefer-dist --no-progress --no-interaction
composer audit
composer cs-check
composer phpstan
composer test -- --fail-on-skipped
```

It stops at the first failing step. Tests run with `--fail-on-skipped`: with the
databases available nothing may be skipped, so a skipped suite fails the run instead of
passing untested. The container runs as your user, so `vendor/` and caches written
through the mounted checkout stay yours. `composer test` on the host is fine while
iterating, but it skips the database suites.

Use `composer cs-fix` to apply formatting. Do not manually imitate formatter output.
PHPStan runs at its maximum configured level against `src/`.

GitHub Actions runs the same checks for pushes and pull requests, including `composer audit`
for known dependency vulnerabilities.

For a change affecting bootstrapping, configuration, views and Vite, migrations,
FrankenPHP, or Mercure, also run the relevant checks from the sibling
Atria repository. Use its Docker environment when the runtime integration cannot be
covered by Core fixtures.

## API and Documentation Expectations

Public Core APIs are consumed outside this repository. Before moving namespaces or
changing a public signature, search the Core, Atria, tests, and docs for consumers.

New classes follow [Inheritance and Internal API](01-architecture.md#inheritance-and-internal-api):
concrete ones are `final`, what is not public API has `@internal`, and `AbstractClasses`
has only base classes for applications.

Every reusable feature should include:

- A clear public contract or extension point.
- Automated coverage for normal behavior and meaningful edge cases.
- A small integration use in Atria.
- Documentation for configuration, lifecycle implications, and known limits.

Keep pull requests focused. Separate unrelated refactors from behavior changes so that
reviewers can verify the contract and its integration usage clearly.

## Documentation

`docs/enUS/` and `docs/ptBR/` are mirrors: the same files with the same sequence of
sections. English is the source and prevails when they differ. A change in one language
requires the same change in the other, in the same pull request. Code blocks are identical
in both, with comments in English. The README exists only in English.

### Docblocks

Every class, interface, trait and enum in `src/`, and every public or protected method, has
a docblock in English. It says what the element does and what the signature does not show:
effects, errors, units, when to use it.

- These need none: a method that implements a contract or overrides the parent's (the
  description stays in the original), a constructor with an empty body, and anonymous classes.
- A private method has one only when it is not obvious.
- Write `@param` and `@return` only to give PHPStan a type (`array<string, mixed>`,
  `class-string<T>`) or to explain something. Leave out those that repeat the signature.
- `@internal` has one line that says who uses the element. That line does not replace the
  description, which comes before any tag.

### Architecture Tests

Three tests in `tests/Unit/Atria/Architecture/` check these rules in CI:

| Test | What it requires |
| --- | --- |
| `DocumentationMirrorTest` | Both languages have the same files and, in each pair, the same sequence of heading levels |
| `DocumentationLinksTest` | Every relative link in `docs/` and in the README points to an existing file inside the repository, and every anchor to an existing heading |
| `DocblocksTest` | Every element that needs a docblock has a description before the first tag |

They do not compare the text of the two languages, nor judge what a description says: check
both in review. Run them while you write:

```bash
./vendor/bin/pest tests/Unit/Atria/Architecture
```

## Releases

Releases are managed by the `Release Please` GitHub Actions workflow when commits are
merged into `main`. It creates or updates a release pull request with the next version
and generated changelog. Merging that release pull request creates the Git tag and the
GitHub Release.

Use Conventional Commits for every change that should appear in a release:

```text
fix(router): preserve query parameters
feat(auth): add token revocation endpoint
feat!: replace the route registration contract
```

The versioning policy is:

- `fix:` creates a PATCH release (`0.1.0` to `0.1.1`).
- `feat:` creates a MINOR release (`0.1.0` to `0.2.0`).
- `feat!:` or a `BREAKING CHANGE:` footer denotes an incompatible public change.
- Before `1.0.0`, incompatible changes create the next MINOR release (`0.1.0` to
  `0.2.0`). From `1.0.0` onward, they create the next MAJOR release.
- `docs:`, `test:`, `refactor:`, `style:`, and `chore:` do not create a release unless
  they are paired with a releasable change.

Composer derives the installed package version from Git tags; do not add a `version`
field to `composer.json`.

### Packagist

After registering `moraisz/atria-core` on Packagist, connect its GitHub service hook or
GitHub App integration in Packagist. Every tag created by the release workflow will then
be imported automatically. This authorization is configured in the Packagist account and
is intentionally not stored in this repository.
