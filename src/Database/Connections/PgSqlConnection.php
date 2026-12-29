<?php

declare(strict_types=1);

namespace Atria\Database\Connections;

use Atria\Database\Contracts\ConnectionLink;
use Atria\Database\Contracts\PreparesQueries;
use Atria\Database\Result;

/**
 * PostgreSQL through ext-pgsql. Connecting and waiting for results never
 * block the thread, so queries inside Task::concurrently() run at the same time.
 *
 * @internal Created by Config for the driver of config/database.php.
 */
final class PgSqlConnection extends PooledConnection implements PreparesQueries
{
    protected function requiredExtension(): string
    {
        return 'pgsql';
    }

    public function executePrepared(string $query, array $bindings): Result
    {
        $sql = $this->prepareSql($query);

        return $this->withLink(static fn(ConnectionLink $link): Result => $link instanceof PgSqlLink
            ? $link->queryPrepared($sql, $bindings)
            : $link->query($sql, $bindings));
    }

    protected function openLink(): ConnectionLink
    {
        return PgSqlLink::open($this->dsn(), $this->loop, $this->now());
    }

    protected function prepareSql(string $query): string
    {
        return PgSqlPlaceholders::convert($query);
    }

    private function dsn(): string
    {
        $config = $this->requireConfig(['host', 'port', 'database', 'username', 'password']);
        $names = ['host' => 'host', 'port' => 'port', 'database' => 'dbname', 'username' => 'user', 'password' => 'password'];

        $parts = [];
        foreach ($names as $key => $name) {
            $parts[] = $name . "='" . addcslashes($config[$key], "'\\") . "'";
        }

        return implode(' ', $parts);
    }
}
