<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Atria\Database\AbstractClasses\Migration;

/**
 * Checks the tables that already exist, because creating one that exists does nothing:
 * the module would use, and later delete, a table of the application.
 *
 * @internal Extended by the migrations of the Auth module.
 */
abstract class AuthMigration extends Migration
{
    private const array USER_COLUMNS = ['id', 'name', 'email', 'password_hash'];

    /**
     * An application may have its own `users`, as long as the module can use it.
     */
    protected function checkUsers(): void
    {
        $columns = $this->columns('users');
        $missing = array_diff(self::USER_COLUMNS, $columns);

        if ($columns !== [] && $missing !== []) {
            throw new \RuntimeException(sprintf(
                'The table "users" has no %s, which the Auth module needs. Nothing was changed. '
                . 'Rename the table or add what is missing, and run the command again.',
                implode(', ', $missing),
            ));
        }
    }

    /**
     * The other tables belong to the module. Its own ones, recognized by their columns, may
     * exist after an interrupted command.
     *
     * @param list<string> $columns
     */
    protected function checkOwnTable(string $table, array $columns): void
    {
        $existing = $this->columns($table);

        if ($existing !== [] && (array_diff($existing, $columns) !== [] || array_diff($columns, $existing) !== [])) {
            throw new \RuntimeException(sprintf(
                'The table "%s" was not created by Atria, or its columns were changed. Nothing was changed. '
                . 'The Auth module needs this name: rename the table and run the command again.',
                $table,
            ));
        }
    }

    /**
     * Fails when `refresh_tokens` exists and its columns are not exactly those of the 1.x table,
     * so the migrations never delete one of the application.
     */
    protected function checkRefreshTokens(): void
    {
        $this->checkOwnTable('refresh_tokens', [
            'id', 'user_id', 'token_hash', 'device_info', 'expires_at', 'revoked_at', 'created_at',
        ]);
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        return array_map(strtolower(...), $this->schema->columns($table));
    }
}
