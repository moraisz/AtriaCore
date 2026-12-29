# Upgrading to 2.0

How to take an application from 1.x to 2.0. Do the steps in this order, up to step 9, before the
new version answers any request: between them the application may not start. Only the last step
changes the database of production.

Two guides have the largest parts, and the steps below say when to do each of their steps:

- [Security](2.0-security.md): auth, the CSRF token, Mercure keys, the server and the deploy.
- [Classes and Extension Points](2.0-classes.md): new names, closed classes and the container.

## 1. Update the package and the names

```bash
composer require moraisz/atria-core:^2.0
```

Then [update the names](2.0-classes.md#1-update-the-names). Do it first: while a file of `config/`
uses `EnvHelper`, no `atria` command runs.

## 2. Change the PHP extensions and the image

PDO is no longer used. Install the extension of your driver in the image, and on every machine
that runs `atria` or the tests:

| Driver | 1.x | 2.0 |
| --- | --- | --- |
| `pgsql` | `pdo_pgsql` | `pgsql` |
| `mysql`, `mariadb` | `pdo_mysql` | `mysqli` |
| `sqlite` | `pdo_sqlite` | `sqlite3` |

`php -m` lists the installed ones. The error of a missing extension appears only when the
application first uses the database. Keep `pdo_*` only if your own code uses PDO.

The package no longer has the `extensions/` directory, and the function `repeat_this()` no longer
exists. In a `Dockerfile` that copies the directory, remove the stage that compiles FrankenPHP with
it and the lines that copy that binary: the official `dunglas/frankenphp` image is enough.

## 3. Update the classes and the container

Do steps [2](2.0-classes.md#2-stop-extending-closed-classes),
[3](2.0-classes.md#3-review-configcontainerphp) and
[4](2.0-classes.md#4-leave-the-internal-api) of the classes guide. The third one comes before the
auth because a service that cannot be registered in `config/container.php` stops `atria` too.

Some classes that applications extend have new methods. Rename a method of yours that has one of
these names for another purpose:

- `getHeaders()` in a class that extends `HttpException` or `AuthenticationException`.
- `checkUp()` and `checkDown()` in a migration. They run
  [before the migrations](../modules/database.md#database-and-migrations).

## 4. Update auth, CSRF and Mercure

Do steps 1 to 5 of the security guide, starting at
[Replace `config/auth.php`](2.0-security.md#1-replace-configauthphp).

## 5. Update `config/franken.php`

`early_hints` is no longer a boolean, and the old format stops the HTTP boot, even with the feature
off. Without assets to send, this is enough:

```php
'early_hints' => ['enabled' => false],
```

The other formats and the methods that were removed are in
[Early Hints](../02-runtime-lifecycle.md#early-hints).

## 6. Update the code that uses the database, errors and the session

- **Database.** Follow [the list of the module](../modules/database.md#upgrading-to-20): results,
  exceptions, connections and the `options` entry. Three changes give no error:
  - The `options` entry of a connection is ignored.
  - On PostgreSQL, a `bytea` column was a stream and now is a string such as `\x4142`. Read it
    with `pg_unescape_bytea()` instead of `stream_get_contents()`.
  - On SQLite, a write waits up to 5 seconds for another one, not 60, and then fails.
- **Queries, errors and sessions.** Do
  [step 6 of the security guide](2.0-security.md#6-review-queries-errors-and-sessions).
- **Session.** It no longer starts on every request. Without `Atria\Http\Session`, what the code
  writes to `$_SESSION` is lost without an error, and what it reads is empty. Before a PHP function
  that needs an open session, such as `session_regenerate_id()` or `session_destroy()`, call
  `$session->start()`. See [Sessions](../02-runtime-lifecycle.md#sessions).

This finds the places to review:

```bash
grep -rnE --include='*.php' --exclude-dir=vendor '\$_SESSION|session_[a-z_]+\(|PDO|fetchAll|rowCount|stream_get_contents' .
```

## 7. Update the commands

Change the names in deploy scripts, images, CI and scheduled tasks:

| 1.x | 2.0 |
| --- | --- |
| `migrate run` | `migrate:run` |
| `migrate rollback` | `migrate:rollback` |
| `migrate rollback 2` | `migrate:rollback --steps=2` |
| `migrate rollback 0` | `migrate:rollback --all` |
| `app_key generate` | `key:generate`, which prints only the key |

- An old name ends with exit code 2 and changes nothing.
- `vendor/bin/atria` finds the application by its `config/` directory and its `composer.json`, so
  an image must have both.
- The messages of the commands changed. A script must check the exit code instead of the text.

The new commands and options are in [CLI](../modules/cli.md).

## 8. Prepare the server

Do [step 7 of the security guide](2.0-security.md#7-prepare-the-server): the client address,
forwarded headers, security headers and `php.ini`.

## 9. Check before the deploy

Do [step 5 of the classes guide](2.0-classes.md#5-check) and run the tests of the application, in
the new image and with a copy of the database.

## 10. Deploy

Do steps [8](2.0-security.md#8-deploy) and [9](2.0-security.md#9-check) of the security guide. The
application stops during the migrations and every user has to enter again. The same guide says how
to [go back to 1.x](2.0-security.md#going-back-to-1x).
