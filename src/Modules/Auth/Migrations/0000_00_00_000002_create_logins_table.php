<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Migrations;

use Atria\Database\Schema\Blueprint;
use Atria\Modules\Auth\AuthMigration;

return new class extends AuthMigration {
    public function checkUp(): void
    {
        $this->checkUsers();
        $this->checkRefreshTokens();
        $this->checkOwnTable('logins', [
            'id', 'user_id', 'token_hash', 'user_agent', 'last_used_at', 'expires_at', 'created_at',
        ]);
    }

    public function checkDown(): void
    {
        $this->checkRefreshTokens();
    }

    public function up(): void
    {
        $this->schema->create('logins', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->references('users')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('user_agent')->nullable();
            // Written by AuthManager in UTC, never by the clock of the database
            $table->timestamp('last_used_at');
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->index(['user_id'], 'idx_logins_user_id');
            $table->index(['expires_at'], 'idx_logins_expires_at');
        });

        $this->schema->drop('refresh_tokens');
    }

    /** Restores the 1.x table empty: its tokens are gone. */
    public function down(): void
    {
        $this->schema->create('refresh_tokens', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->references('users')->cascadeOnDelete();
            $table->string('token_hash')->unique();
            $table->string('device_info')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->index(['user_id'], 'idx_refresh_tokens_user_id');
        });

        $this->schema->drop('logins');
    }
};
