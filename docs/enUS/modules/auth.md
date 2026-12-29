# Authentication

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
[what the server provides](http.md#what-the-server-must-provide). To show the message in another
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

To come from 1.x, follow [Upgrading to 2.0: Security](../upgrading/2.0-security.md).
