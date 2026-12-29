# Upgrading to 2.0: Security

How to take an application from 1.x to the authentication, CSRF protection and safe defaults of
2.0. Do the steps in order: 1 to 7 change the code and the configuration, and step 8 puts them in
production. The application starts again only after the other changes below, so finish them before
step 8.

Plan for two effects on the users:

- **Everyone has to enter again.** Logins of 1.x are not converted. Accounts and passwords stay.
- **The application stops during the migrations.** They drop a table that 1.x uses, and 2.0
  needs the tables they create, so the two versions cannot share the database.

Update the package first:

```bash
composer require moraisz/atria-core:^2.0
```

2.0 has other breaking changes. The code also needs
[Classes and Extension Points](06-upgrading-classes-2.0.md), which covers the new names and the
classes that can no longer be extended. Do
[its step 1](06-upgrading-classes-2.0.md#1-update-the-names) now: while a file of `config/` uses
`EnvHelper`, no `atria` command runs. See too the "Upgrading to 2.0" lists of
[database](03-modules.md#database-and-migrations), [CLI](03-modules.md#cli) (the commands have new
names) and [Early Hints](02-runtime-lifecycle.md#early-hints).

## 1. Replace `config/auth.php`

Auth is on when the file exists, and there is no driver or secret. Every option has a default:

```php
return [
    'redirect_guest_to' => '/login',
    'redirect_authenticated_to' => '/',
    'cookies' => [
        'login' => 'login_token',
        'secure' => true,
        'same_site' => 'Lax',
    ],
];
```

The remaining options (`login`, `password` and `attempts`) are in
[Authentication](03-modules.md#authentication). The numbers must be integers, so convert the ones
read from the environment.

- **Remove** `driver`, `secret`, `tables`, `access_ttl`, `refresh_ttl`, `cookies.access` and
  `cookies.refresh`. While one of them is in the file, neither the application nor the CLI starts.
- **With `driver` set to `off`**, delete the file. The `AUTH_DRIVER=off` variable no longer
  turns auth off.
- **With `driver` set to `custom`, or another users table**, also prepare
  [the move to `users`](#users-in-another-table).

## 2. Clean the environment

Remove these variables from `.env` and from the server. Nothing warns about the ones left behind:

- `AUTH_DRIVER`, `AUTH_SECRET` and `APP_KEY` (unless your own code uses it)
- `AUTH_ACCESS_TTL`, `AUTH_REFRESH_TTL`, `AUTH_ACCESS_COOKIE` and `AUTH_REFRESH_COOKIE`
- `AUTH_USERS_TABLE` and `AUTH_REFRESH_TOKENS_TABLE`

Change `AUTH_COOKIE_SAME_SITE=Strict`, the value of the 1.x example, to `Lax`. With `Strict`, a visitor who
arrives from a link in another site looks logged out. Keep a copy of the old values until you no
longer need to [go back](#going-back-to-1x).

## 3. Update the code that uses auth

| 1.x | 2.0 |
| --- | --- |
| `attempt($email, $password, $device)` and `attachCookies()` | `attempt($request, $response, $email, $password)` |
| `issuePairForUser($user, $device)` and `attachCookies()` | `login($user, $request, $response)` |
| Inserting the user in the application | `register($name, $email, $password)`, which does not enter |
| `logout($refreshToken)` and `clearCookies()` | `logout($request, $response)` |
| `decodeAccessToken()` and `authenticatedUserFromPayload()` | `authenticate($request)`, which returns `null` without a login |
| `accessCookieName()` and `refreshCookieName()` | The `loginCookie` property of `AuthConfig` |
| `refresh()` and a `POST /refresh` route | Nothing: remove the route and the scripts that call it |
| `InvalidAccessTokenException`, `InvalidRefreshTokenException`, `RefreshTokenExpiredException`, `AuthTokenService` | Removed |
| `Atria\Modules\Auth\JWT` | `Atria\Modules\Mercure\JWT` |
| `Config::getAuthConfig()`, `AuthConfig::isEnabled()` and `usesStandardMigrations()` | The `AuthConfig` service, which exists only with `config/auth.php` |

Constructors changed too. This matters only to code that creates these objects itself, such as
tests, instead of receiving them from the container:

| Class | Constructor in 2.0 |
| --- | --- |
| `AuthManager` | `($queryBuilderResolver, $config, $passwordHasher, $clock)`, without `AuthTokenService`; the last two are optional |
| `AuthConfig` | Other options, all with a default: use named arguments, or `AuthConfig::fromArray()` |
| `HttpExceptionHandler` | `(?Session $session = null)`, without `CsrfManager` |
| `ViewManager` | `($config, ?ViteManager $viteManager = null)`, without `CsrfManager` |
| `HttpException` and `AuthenticationException` | A new last argument, `array $headers = []` |

Behavior that changed:

- `AuthMiddleware` redirects only clients that accept HTML. The others receive a 401 in JSON, so
  scripts must handle that status.
- The middlewares no longer clear the cookie of a login that ended. It does no harm, and the next
  login replaces it.
- An `AuthenticationException` thrown by a controller no longer ends the login.
- Password checks are limited, and `attempt()` can throw `TooManyAttemptsException` (429). A form
  returns to its page with the message, like with a wrong password.
- New passwords need 12 characters by default and at most 72 bytes. Existing passwords still
  work, whatever their length.
- Do not call `attempt()` or `changePassword()` inside a transaction.
- Columns that the application adds to `users` must be nullable or have a default, because
  `register()` does not fill them.

## 4. Remove the CSRF token

The router checks every `POST`, `PUT` and `DELETE` route by the headers of the browser (see
[CSRF](03-modules.md#csrf)).

1. Remove `CsrfMiddleware` from the routes. The `Atria\Modules\Csrf` namespace no longer exists,
   so a route that still lists it fails.
2. Remove the `csrf_token` field from the forms. `$this->csrfToken()` no longer exists, and a view
   that calls it fails.
3. Remove the `X-CSRF-Token` header from the scripts, sent or read.
4. Add `csrf: false` to the routes that other sites or other subdomains call from a browser, and
   do not trust cookies in them. Servers that send webhooks do not send the headers that are
   checked, and work without it.

From the root of the application, these should find nothing:

```bash
grep -rniE --include='*.php' --include='*.js' --exclude-dir={vendor,node_modules,build} 'csrf_?token|x-csrf-token|CsrfMiddleware|CsrfManager' .
grep -rnE --include='*.php' --exclude-dir=vendor 'issuePairForUser|attachCookies|clearCookies|decodeAccessToken|refreshCookieName|Auth\\JWT' .
```

## 5. Replace weak Mercure keys

With Mercure enabled, the application does not start when `subscribe_jwt_key` has less than 32
bytes or contains `CHANGE-ME`, as in the 1.x example. Generate two keys, one for the publisher and
one for the subscriber, and give the hub the same values:

```bash
vendor/bin/atria key:generate
```

The command needs the `config/auth.php` of step 1 and the new name of `EnvHelper`. The Core never
sees the publisher key: check that one yourself, because whoever knows it can publish to any
topic. Pages opened before the change must be reloaded to receive messages again.

Call `$response->clearMercureAuthorization()` where the user leaves, next to `logout()`, which does
not touch the cookie of Mercure. See [its limits](03-modules.md#mercure).

## 6. Review queries, errors and sessions

- **Queries.** `orderBy()` accepts only `ASC` and `DESC` as the direction, so `DESC NULLS LAST` is
  refused. `join()` and `leftJoin()` accept only `=`, `!=`, `<>`, `<`, `>`, `<=` and `>=`, so
  `LIKE`, `IN` and operators of one database are refused. For another condition, use `where()` or
  write the query with `statement()`. Column names are still not checked: never take
  them from the request.
- **Errors.** Every 5xx sends a generic message and goes to the log, with its original message. A
  form that ends in a 5xx receives that status instead of returning to its page. For a message
  that the visitor must read, throw an `HttpException` with a 4xx status. Do not put personal
  data in the messages of exceptions.
- **Sessions.** Read and write through `Atria\Http\Session`, not `$_SESSION`: the message of a
  refused form is `$session->pull('error')`. The session cookie is at least `SameSite=Lax`, so an
  application shown inside another site cannot use the session there.

## 7. Prepare the server

The limits of password checks use `REMOTE_ADDR`, and the application believes
`X-Forwarded-Proto`. The server must give the first and filter the second. It also sends the
security headers. In the Caddyfile, for an application behind a proxy at `203.0.113.10`:

```caddyfile
{
    servers {
        trusted_proxies static 203.0.113.10
        trusted_proxies_strict
    }
}

app.example.com {
    # Only the proxy may send these headers. PHP reads a dot in a name as "_"
    @untrusted not remote_ip 203.0.113.10
    request_header @untrusted -*forwarded*
    request_header -*forwarded.*
    request_header -*.forwarded*

    # "?" keeps the value that the application sets
    header ?X-Content-Type-Options nosniff
    header ?Referrer-Policy strict-origin-when-cross-origin
    header ?Content-Security-Policy "default-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'"
    header ?Strict-Transport-Security max-age=31536000

    php_server {
        env SERVER_PORT {http.request.local.port}
        env REMOTE_ADDR {client_ip}
    }
}
```

- **Without a proxy**, remove the `servers` block and the `@untrusted` line, and write
  `request_header -*forwarded*`.
- **With a proxy**, list only proxies. Without its address, all the visitors share the limits of
  one IP; with a range that has clients, those choose their own address. If the proxy ends the
  TLS connection, it must pass the public `Host` and set `X-Forwarded-Proto`, or browsers that do
  not send `Sec-Fetch-Site` have their forms refused.
- **The Content-Security-Policy blocks** inline scripts, `<style>`, `style=` and `onclick=`
  attributes, `data:` images and every other origin. Move them to files, or allow what each page
  needs. A Mercure hub at another origin needs `connect-src`. The Vite dev server is another
  origin too, and `vite build` turns small assets into `data:` URLs. To find what breaks first,
  send the policy as `Content-Security-Policy-Report-Only`.
- **Strict-Transport-Security** makes browsers refuse plain HTTP on the domain for a year. Do not
  send it on `localhost` or before HTTPS is definitive.

In the `php.ini` of production, keep errors out of the pages and in the log:

```ini
display_errors = 0
log_errors = 1
zend.exception_ignore_args = 1
expose_php = 0
```

## 8. Deploy

Run the migrations with the code of 2.0, while no version answers requests:

1. Build the new version, without starting it.
2. Stop 1.x on every server.
3. Back up the database, and check that the backup can be restored. It is the way to
   [go back](#going-back-to-1x), and the next steps delete data.
4. Rename the tables named `refresh_tokens`, `logins` or `login_attempts` that your application
   uses for something other than the auth of 1.x. The migrations recognize their own tables by the
   columns and stop, before any change, when they find another one. A `refresh_tokens` of 1.x with
   columns that the application added stops them too: delete it, because its logins are not
   converted. A `users` table of your own is in [Users in another table](#users-in-another-table).
5. Check what will run. `create_logins_table` and `create_login_attempts_table` must be pending:

   ```bash
   vendor/bin/atria migrate:status
   ```

6. Run the migrations, once:

   ```bash
   vendor/bin/atria migrate:run
   ```

7. If the users were in another table, [move them](#users-in-another-table).
8. Start 2.0.

`create_logins_table` also drops `refresh_tokens`. If 1.x is still running, its logins fail from
then on. If 2.0 starts before the migrations, pages without auth work and every login is a 500.

With Docker, a one-off container runs the commands before the application starts:

```bash
docker compose run --rm app vendor/bin/atria migrate:run
```

## 9. Check

- `vendor/bin/atria migrate:status` ends with `0 pending`.
- An existing user enters, leaves and enters again.
- A request from another site is refused with 403 and `Cross-site request refused`:

  ```bash
  curl -i -X POST -H 'Sec-Fetch-Site: cross-site' https://app.example.com/login
  ```

- The pages open without Content-Security-Policy errors in the browser's console.
- Behind a proxy, `Request::getClientIp()` returns the address of the visitor.

## Users in another table

The module uses only `users`, with the columns `id`, `name`, `email` (unique, up to 100
characters) and `password_hash`. Hashes of `password_hash()` keep working. The migration creates
the table only if it does not exist. When it exists without one of these columns,
`migrate:run` stops with an error before any change. Change these tables only after
the backup of step 8:

- **Users in a table with another name**: run the migrations and copy the users before starting
  2.0. Keep the ids if other tables refer to them.
- **A `users` table of your own, with other columns**: rename it before the migrations, then copy
  the users.
- **A `users` table of your own, with these columns**: it is used as it is, and
  `migrate:rollback` never deletes it. Only the names of the columns are checked: `email` must be
  unique, and `id` must have a type that a `BIGINT` foreign key (`BIGINT UNSIGNED` on MySQL) can
  refer to.

With the users in `accounts`, for example:

```sql
INSERT INTO users (id, name, email, password_hash)
SELECT id, name, email, password FROM accounts;

-- PostgreSQL only: the next id comes after the copied ones
SELECT setval(pg_get_serial_sequence('users', 'id'), (SELECT MAX(id) FROM users));
```

Then point the foreign keys of the application to `users`, and add its other columns with a
migration of its own.

## Going back to 1.x

**Restore the backup of step 8.** It works in every case. What was written after the backup, such
as new accounts and changed passwords, is lost.

1. Stop 2.0.
2. Restore the backup into an empty database. Restoring over the current one leaves the tables of
   2.0 behind, or fails because of them.
3. Start 1.x with its old environment. Everyone who entered in 2.0 has to enter once more.

### Without losing what 2.0 wrote

`migrate:rollback` keeps the `users` table with all the accounts, also the new ones, whoever
created the table. It deletes `logins` and `login_attempts`, and reverts every other migration
that ran with them.

Make another backup and read the Batch column of `migrate:status`, with the code of 2.0. The
rollback reverts every migration with the highest number:

```text
| 0000_00_00_000000_create_users_table          | 1 | Ran |
| 0000_00_00_000001_create_refresh_tokens_table | 1 | Ran |
| 0000_00_00_000002_create_logins_table         | 2 | Ran |
| 0000_00_00_000003_create_login_attempts_table | 2 | Ran |
```

Roll back only when all of this is true. Otherwise, restore the backup:

- `create_logins_table` and `create_login_attempts_table` have the highest number of the table.
- `create_users_table` and `create_refresh_tokens_table` have a lower number, as above, or 1.x ran
  with `driver` set to `off`. With any other `driver`, `custom` included, 1.x needs
  `refresh_tokens`, which does not exist after a rollback that reverts the four.
- Any other migration with the highest number can be reverted too: its tables and columns are
  deleted with their data.

Then, with 2.0 stopped, run it **once**, because a second run reverts the batch of 1.x:

```bash
vendor/bin/atria migrate:rollback
```

Before it reverts anything, the command stops if there is a `refresh_tokens` table that is not the
one of 1.x. In the example, `refresh_tokens` exists again, empty, and 1.x can start with its old
environment. Everyone has to enter once more.
