# Database and Migrations

`Atria\Database` contains the database contracts, query-builder abstractions, the schema
builder, models, and migrator. The `Drivers` registry maps each driver name to a
connection, a query builder and a schema grammar:

| Driver | Connection | PHP extension |
| --- | --- | --- |
| `pgsql` | `PgSqlConnection` (non-blocking, pooled) | `pgsql` |
| `mysql`, `mariadb` | `MySqlConnection` (non-blocking queries, pooled; `charset` defaults to `utf8mb4`) | `mysqli` |
| `sqlite` | `SqliteConnection` (`database` is a file path or `:memory:`; enables foreign keys) | `sqlite3` (bundled with PHP images) |

The set of drivers is closed. Applications use `DatabaseConnection`, `QueryBuilder`, `Schema`,
`Model` and `Migration`; the classes behind them, such as the connections of the table,
`SqlQueryBuilder` and `SchemaGrammar`, are `@internal` and can change in any version. An
application can still register its own `DatabaseConnection` or `QueryBuilder`, written against
the contract ([Replacing Core services](../02-runtime-lifecycle.md#replacing-core-services)).

Atria Core does not use PDO. Each driver talks to its database through the native PHP
extension and fails at construction with a clear message when the extension is missing.

Dialect differences stay inside the drivers. MySQL has no `RETURNING`: a single-row
insert is read back through `lastInsertId()` and assumes an `id` primary key, a
multi-row insert returns no rows, and an explicit `returning()` throws. MySQL also needs
the table name in `dropIndex()`. `affected()` returns matched rows on every driver, and
`transaction()` commits, rolls back on any exception, or joins an open transaction.
Bindings are sent with their PHP type, so `false`, `null` and integers reach the database
as booleans, NULL and integers.

Only values are bound. Table and column names enter the SQL unescaped and are not
validated, because expressions such as `COUNT(*) AS total` are legitimate, so they must
never come from user input. To sort by a column chosen in the URL, map the request value
to a fixed list of columns:

```php
$columns = ['name' => 'name', 'date' => 'created_at'];
$query->orderBy($columns[$sort] ?? 'name', $direction);
```

`orderBy()` accepts only `ASC` and `DESC`, in any case, and `join()` and `leftJoin()`
accept only `=`, `!=`, `<>`, `<`, `>`, `<=` and `>=`. Anything else, including `LIKE` in a
join and `DESC NULLS LAST` as a direction, throws an `InvalidArgumentException`.

Migrations describe tables with `$this->schema` instead of dialect SQL:

```php
$this->schema->create('posts', static function (Blueprint $table): void {
    $table->id();
    $table->foreignId('user_id')->references('users')->cascadeOnDelete();
    $table->string('title', 120);
    $table->boolean('published')->default(false);
    $table->timestamps();
    $table->index(['user_id']);
});
```

Columns are `NOT NULL` unless `nullable()`. `$this->queryBuilder->createTable()` still
accepts raw column definitions for dialect-specific needs.

A migration can check the database before the command changes anything. `checkUp()` of every
pending migration runs before the first `up()`, and `checkDown()` of every migration to revert
before the first `down()`; an exception stops the command. `$this->schema->columns('posts')` lists
the columns of a table, or nothing when it does not exist.

Database configuration defines the default connection, connection details, model path,
and migration path or paths. For CLI migrations, `Config` registers `Migrator` and adds
the built-in Auth migrations when the application has a `config/auth.php`.

The connection is a singleton that stays open across worker requests and is `Resettable`:
after every request, including failed ones, it rolls back any transaction left open and
closes connections once the optional `max_lifetime` (seconds, `0` = never) has passed. A
statement run outside a transaction is retried once on a fresh connection when the server
dropped the old one; inside a transaction the error is rethrown.

`DatabaseConnection::execute()` returns an `Atria\Database\Result` with `rows` and
`affectedRows`. Every driver raises `Atria\Database\Exceptions\QueryException`, a
`RuntimeException` whose `sqlState()` holds the SQLSTATE of the failure (class `08` means
the connection failed) and whose `isUniqueViolation()` recognizes a repeated unique value.
PostgreSQL messages leave out DETAIL and CONTEXT, which quote the values of the row. The main
message of a database can still quote one, as in MySQL's `Duplicate entry 'ana@example.com'`,
and an exception that becomes a 500 is logged: catch unique violations on personal data.
Results keep PHP types: integers, floats, booleans (PostgreSQL)
and NULL come back as such, while `numeric`/`DECIMAL` values stay strings to keep their
precision. Queries always use `?` placeholders.

## Concurrent queries

PostgreSQL and MySQL connections extend `PooledConnection`. Outside `Task::concurrently()` they
behave like one persistent connection. Inside `Task::concurrently()` each task borrows its own
connection from a per-worker pool of up to `pool_size` connections (default 4), opened on
demand and kept across requests, so independent queries run at the same time
([Async](async.md) explains the tasks and what happens when one fails):

```php
use Atria\Async\Task;

[$orders, $stats] = Task::concurrently(
    fn() => Order::forUser($id),
    fn() => Stats::forUser($id),
);
```

A transaction pins its connection to the task, or the main flow, that opened it, and
`lastInsertId()` reads the connection that ran the caller's last statement. Starting
concurrent queries while the main flow holds a transaction throws a `LogicException`,
since the other connections would not see its uncommitted changes. After each request the
pool rolls back a leaked transaction and closes connections left mid-query.

Size the database for the worst case: `worker threads x pool_size` connections.

- PostgreSQL (`ext-pgsql`) connects and queries without blocking the thread. Queries go
  through `pg_send_query_params` with unnamed statements, which also works behind
  PgBouncer in transaction mode. `?` is rewritten to `$1..$n` outside literals,
  identifiers and comments; `??` is a literal `?`, e.g. for the jsonb `?` operator.
  The only exception is the query that identifies the login of each request: the server
  keeps it prepared on each connection, because planning it costs several times more than
  running it. Behind PgBouncer in transaction mode, this uses its support for prepared
  statements (`max_prepared_statements`). Where the server does not find the prepared query
  (without that support, or after `DISCARD ALL`) or a migration changed its columns, the
  request repeats it the common way and the connection stops preparing it until it is
  opened again. There is nothing to configure; the PostgreSQL log shows an error the first
  time on each connection.
- MySQL (`ext-mysqli`) uses native prepared statements outside `Task::run()` tasks. Inside a
  task, mysqli only supports plain-text asynchronous queries, so values are escaped into
  the SQL with `real_escape_string()` on the connection charset, and a 1 ms timer polls
  the pending connections with `mysqli::poll()`. Connecting is blocking in mysqli; the
  pool keeps connections open across requests to pay that cost once.
- SQLite (`ext-sqlite3`) works on a local file without an asynchronous API: tasks inside
  `Task::concurrently()` run their queries one after another. Writes with `RETURNING` run inside
  a savepoint, because ext-sqlite3 would otherwise apply them twice. Only one connection
  writes at a time: the others wait up to 5 seconds, and then fail with a `QueryException`.

## Upgrading to 2.0

- PDO is gone. Install the `pgsql`, `mysqli` or `sqlite3` extension instead of the
  `pdo_*` one. The `options` connection entry (PDO attributes) no longer exists.
- `DatabaseConnection::execute()` returns `Result` instead of `PDOStatement|bool`: read
  `->rows` and `->affectedRows` instead of calling `fetchAll()` or `rowCount()`.
- Database errors are `QueryException` (a `RuntimeException`) instead of `PDOException`;
  update `catch` blocks and read the SQLSTATE with `sqlState()`.
- `getConnection()` no longer returns `PDO`: PostgreSQL and MySQL return the
  `ConnectionLink` of the caller's open transaction (or null), SQLite its `SQLite3` object.
- `PdoConnection` was removed, and applications can no longer extend the connections, query
  builders and schema grammars of the Core. A custom connection implements
  `DatabaseConnection`, and a custom query builder implements `QueryBuilder`
  ([all the closed classes](../upgrading/2.0-classes.md#2-stop-extending-closed-classes)).
- `Migrator::run()` and `rollback()` return the migrations they handled instead of printing them.
- The PHP session starts lazily: code reading `$_SESSION` directly must go through
  `Atria\Http\Session` ([Sessions](../02-runtime-lifecycle.md#sessions)).

Upgrading from the PostgreSQL-only layer: `DatabaseConnection` gained `inTransaction()`
and `lastInsertId()`, `QueryBuilder` gained `affected()` and `transaction()`, and
`Migrator` now takes a `Schema` as its second constructor argument. Migrations that have
already run are not affected.

## Adding a Driver

A new driver is added in the Core itself. It needs a connection (a `PooledConnection` with its
`ConnectionLink` when the database supports asynchronous queries), a `SqlQueryBuilder` and a
`SchemaGrammar`, an entry in `Drivers`, and a place in the `drivers` dataset in
`tests/Integration/Database/DriverTest.php` (and in `ConcurrencyTest` when pooled).
