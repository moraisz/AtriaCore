# Configuration

Every key that the Core reads from the `config/` directory of an application. The application
passes the directory to `Atria\System\App`, and each file returns a PHP array.

| File | Required | What it does |
| --- | --- | --- |
| [`container.php`](#configcontainerphp) | Yes | Registers the services of the application. |
| [`database.php`](#configdatabasephp) | Yes | Chooses the database and the directories of migrations. |
| [`franken.php`](#configfrankenphp) | HTTP only | Sets worker mode and Early Hints. |
| [`mercure.php`](#configmercurephp) | Yes | Configures Mercure, which its `enabled` key turns on. |
| [`routes.php`](#configroutesphp) | HTTP only | Lists the classes that register routes. |
| [`view.php`](#configviewphp) | Yes | Sets the directory of the views. |
| [`auth.php`](#configauthphp) | No | Its existence turns on the Auth module, in HTTP and in the CLI. |
| [`vite.php`](#configvitephp) | No | Its existence turns on the Vite module. |
| [`commands.php`](#configcommandsphp) | No | Adds commands to `atria`. HTTP does not read it. |

Without a required file, the application does not start. `atria` does not read `franken.php` or
`routes.php`, so it runs without them and does not find their mistakes.

In the tables below:

- **Default** is what the Core uses when the key is missing. "Required" means that it has none.
- **Refused** lists the values that stop the boot, unless the text says that they fail later.
- The Core ignores the keys that are not on this page. The exception is the options from 1.x in
  `auth.php`, which it refuses.

The files are read once per boot. In worker mode, a change takes effect only when the workers
restart.

## Environment Variables

The Core reads the keys, never the variables: the file of the application reads the environment,
usually with [`Atria\Helpers\Env`](02-runtime-lifecycle.md#environment-variables-in-configuration).
The names on this page are only the conventional ones. A variable has no effect if the file does
not read it, and its default is the one that the file gives.

Use `Env::int()` and `Env::bool()` for numbers and booleans. `Env::get()` returns a string, which
the integer keys of `auth.php` and `mercure.php` and `enabled` of `mercure.php` refuse, and
`cookies.secure` of `auth.php` misreads.

## `config/container.php`

Registers services in the container. In each section, the key is the name of the service,
usually an interface or a class, and the value is the class to create, or a callable that receives
the container and returns the service. `null` creates the class in the key.

| Key | Type | Default | Effect |
| --- | --- | --- | --- |
| `singletons` | `array<string, string\|callable>` | Required, can be empty | One instance for the life of the container, which in worker mode serves many requests. |
| `bindings` | `array<string, string\|callable>` | Required, can be empty | A new instance on every resolution. |
| `scoped` | `array<string, string\|callable>` | `[]` | One instance per request. |

- A missing `singletons` or `bindings` does not stop the boot, but PHP raises warnings.
- A service in more than one section keeps the last registration, in this order: `singletons`,
  `bindings`, `scoped`.

Refused: a key that is not a string, as in a plain list of classes; a value that is not
a string, a callable or `null`; and a service of the Core, except the four that an application can replace
([Replacing Core services](02-runtime-lifecycle.md#replacing-core-services)). A class that does
not exist or cannot be created fails only when the service is resolved.

## `config/database.php`

| Key | Type | Default | Effect | Refused |
| --- | --- | --- | --- | --- |
| `default` | `string` | Required | The driver: `pgsql`, `mysql`, `mariadb` or `sqlite`. | Any other value. |
| `connections` | `array<string, array>` | `[]` | The options of each driver, by the name of the driver. Only the entry named in `default` is read. | Nothing at boot. Without the entry, the first query fails. |
| `migrations_paths` | `list<string>` | None | The directories of the migrations. | Nothing: items that are not strings are ignored. |
| `migrations_path` | `string` | None | A single directory, read only when `migrations_paths` is missing or is not an array. | Nothing: a value that is not a string is ignored. |

Conventional variable: `DB_CONNECTION` for `default`.

Only the CLI reads the directories of migrations. It takes the `.php` files directly inside each
one, and a directory that does not exist counts as empty. When `config/auth.php` exists, the
migrations of Auth are added. Two files with the same name in different directories are an error of
the `migrate:*` commands.

When the application registers its own `DatabaseConnection`, `connections` is not read, but
`default` is still required, because it chooses the SQL dialect.

### Connection options

The options are read when the connection opens, not at boot. A mistake therefore appears in the
first query, as a `QueryException`. The PHP extension of the driver is also checked only when the
connection is created.

`pgsql`, `mysql` and `mariadb`:

| Key | Type | Default | Effect | Refused |
| --- | --- | --- | --- | --- |
| `host` | `string` | Required | The address of the server. | Empty. |
| `port` | `int` or `string` | Required | The port of the server. | Empty. |
| `database` | `string` | Required | The name of the database. | Empty. |
| `username` | `string` | Required | The user. | Empty. |
| `password` | `string` | Required | The password. | Empty: a user without a password cannot connect. |
| `charset` | `string` | `utf8mb4` | The charset of the connection. Only `mysql` and `mariadb` read it, and an empty value gives the default. | One that the server or the extension does not know. |
| `pool_size` | `int` | `4` | The most connections that each worker opens for [concurrent queries](modules/database.md#concurrent-queries). | Nothing: below 1 counts as 1, and a value that is not a number gives the default. |
| `max_lifetime` | `int` | `0` | The age, in seconds, from which a connection is closed at the end of a request. `0` keeps it open. | Nothing: a negative value or one that is not a number counts as `0`. |

`sqlite`:

| Key | Type | Default | Effect | Refused |
| --- | --- | --- | --- | --- |
| `database` | `string` | Required | The path of the file, or `:memory:`. | Empty, or a file that cannot be opened. |
| `max_lifetime` | `int` | `0` | The same as above. | Nothing, as above. |

The error for a missing or empty option, `Missing required database connection parameters`, does
not say which one it is.

Conventional variables: `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`,
`DB_CHARSET` and `DB_MAX_LIFETIME`.

## `config/franken.php`

| Key | Type | Default | Effect | Refused |
| --- | --- | --- | --- | --- |
| `worker_mode` | `bool` | Required | Answers many requests with the same application ([Worker Mode](02-runtime-lifecycle.md#frankenphp-worker-mode)). | Nothing: a value that `FILTER_VALIDATE_BOOL` does not take as true turns it off. |
| `max_requests` | `int` | Required in worker mode | How many requests a worker answers before it ends. `0` means no limit. Not read outside worker mode. | Nothing: the value is converted to an integer, so a text that is not a number becomes `0`. |
| `early_hints` | `array` | `[]` | The options of [Early Hints](02-runtime-lifecycle.md#early-hints). | A value that is not an array, such as the boolean of 1.x. |
| `early_hints.enabled` | `bool` | `false` | Sends the hints. | Nothing: read like `worker_mode`. |
| `early_hints.assets` | `array<string, string>` | `[]` | The assets that every page loads: path or URL => `style`, `script`, `font` or `module`. | A path that does not start with `/`, `http://` or `https://` or has characters that a URL must encode, and any other type. Checked even when `enabled` is off. |

- Without `worker_mode`, or without `max_requests` in worker mode, the application starts with a PHP
  warning, and the missing key counts as off or as `0`.
- Do not use a negative `max_requests`: the worker ends without answering any request.

Conventional variables: `WORKER_MODE`, `MAX_REQUESTS` and `EARLY_HINTS` (for
`early_hints.enabled`).

## `config/mercure.php`

All the keys are required and must have the exact type, even when Mercure is off.

| Key | Type | Effect | Refused |
| --- | --- | --- | --- |
| `enabled` | `bool` | Turns [Mercure](modules/mercure.md) on. When it is off, using it throws an exception. | Any other type. |
| `hub_url` | `string` | The address of the hub for browsers, which can be only a path. The authorization cookie takes its path from it, and is `Secure` when it starts with `https`. Without a scheme, the cookie is `Secure` when the request is HTTPS. | Any other type. Empty fails only when the address is used. |
| `subscribe_jwt_key` | `string` | The key that signs the tokens of subscribers. It must be the one that the hub checks. | Any other type. With Mercure on, a key with less than 32 bytes or that contains `CHANGE-ME`, in any case. |
| `subscribe_jwt_ttl` | `int` | How long a token is valid, in seconds. | Any other type, and less than 1. |
| `authorization_cookie_domain` | `string` | The `Domain` of the authorization cookie, without the spaces around it. Empty leaves the attribute out, so the browser sends the cookie only to the host that created it. | Any other type. |

The CLI does not check the size or the content of `subscribe_jwt_key`, because `atria key:generate`
is what creates it.

Conventional variables: `MERCURE_ENABLED`, `MERCURE_HUB_URL`, `MERCURE_SUBSCRIBER_JWT_KEY`,
`MERCURE_SUBSCRIBE_JWT_TTL` and `MERCURE_AUTHORIZATION_COOKIE_DOMAIN`.

## `config/routes.php`

A list of class names, without keys. At boot, the Core calls the static method
`register(Router $router)` of each one, defined by `Atria\Http\Contracts\Routes`. The first route
that matches a request wins, so the order of the list matters. The list can be empty.

Refused: a class that does not exist or has no static `register()` method.

## `config/view.php`

| Key | Type | Default | Effect | Refused |
| --- | --- | --- | --- | --- |
| `views` | `string` | Required | The directory of the [views](modules/views.md). A view outside it is never rendered. | Any other type, and empty. A directory that does not exist fails only when a view is rendered. |

## `config/auth.php`

Turns on the [Auth module](modules/auth.md). Every key has a default, so the file can return an
empty array.

| Key | Type | Default | Effect | Refused |
| --- | --- | --- | --- | --- |
| `redirect_guest_to` | `string` | `/login` | Where `AuthMiddleware` sends a visitor without a login. | Nothing: any other type gives the default. |
| `redirect_authenticated_to` | `string` | `/` | Where `GuestMiddleware` sends a user who has a login. | Nothing: any other type gives the default. |
| `cookies.login` | `string` | `login_token` | The name of the cookie that identifies the login. | Empty. Any other type gives the default. |
| `cookies.secure` | `bool` | `true` | Sends the cookie only over HTTPS. | Nothing: the value is converted as PHP does, so the text `'false'` is true. |
| `cookies.same_site` | `string` | `Lax` | The `SameSite` of the cookie: `Lax`, `Strict` or `None`, in any case. | Any other text. Any other type gives the default. |
| `login.idle_seconds` | `int` | `604800` (7 days) | How long a login lasts without use, in seconds. | Less than 600, or more than `login.max_seconds`. |
| `login.max_seconds` | `int` | `2592000` (30 days) | How long a login lasts at most, in seconds. | Less than `login.idle_seconds`. |
| `password.min_length` | `int` | `12` | The fewest characters of a new password. | Less than 1 or more than 72. |
| `attempts.per_email` | `int` | `5` | The failures accepted for the same email and IP within the window. | Less than 1. |
| `attempts.per_ip` | `int` | `50` | The failures accepted for the same IP within the window. | Less than 1. |
| `attempts.window` | `int` | `900` (15 minutes) | The window of the limits, in seconds. | Less than 1. |

- The keys of `login`, `password` and `attempts` also refuse any value that is not an integer,
  including `null` and a number in a string.
- `cookies`, `login`, `password` and `attempts` must be arrays.
- To make `login.max_seconds` shorter than 7 days, set `login.idle_seconds` too.
- The options from 1.x are refused: `driver`, `secret`, `tables`, `access_ttl`, `refresh_ttl`,
  `cookies.access` and `cookies.refresh`
  ([Upgrading to 2.0: Security](upgrading/2.0-security.md#1-replace-configauthphp)).

Conventional variables: `AUTH_REDIRECT_GUEST_TO`, `AUTH_REDIRECT_AUTHENTICATED_TO`,
`AUTH_LOGIN_COOKIE`, `AUTH_COOKIE_SECURE` and `AUTH_COOKIE_SAME_SITE`.

## `config/vite.php`

Turns on the [Vite module](modules/vite.md). When the file exists, all its keys are required.

| Key | Type | Effect | Refused |
| --- | --- | --- | --- |
| `entry_path` | `list<string>` | The entries that `viteTags()` prints, as in the manifest. The list can be empty. | Any other type, and an empty item. |
| `base_path` | `string` | The start of the URLs, written right before the path of each file: start and end it with `/`. | Any other type, and empty. |
| `build_dir` | `string` | The directory of the build, with the `hot` file or `.vite/manifest.json`. | Any other type, and empty. A missing manifest fails only when the tags are printed. |

## `config/commands.php`

A list of class names, without keys, added to the commands of the Core
([CLI](modules/cli.md)). A command with the name of a Core command replaces it.

Refused: a class that does not exist or does not extend `Atria\Cli\AbstractClasses\Command`. No
`atria` command runs until it is fixed.
