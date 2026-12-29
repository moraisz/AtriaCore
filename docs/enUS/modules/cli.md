# CLI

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

Applications add commands by listing their classes in
[`config/commands.php`](../05-configuration.md#configcommandsphp):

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

## Upgrading to 2.0

The old space-separated names (`migrate run`, `migrate rollback 2`,
`app_key generate`) became `migrate:run`, `migrate:rollback --steps=2` and
`key:generate`; typing an old name suggests the new one.
