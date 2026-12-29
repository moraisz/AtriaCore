<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Migrations;

use Atria\Database\Schema\Blueprint;
use Atria\Modules\Auth\AuthMigration;

return new class extends AuthMigration {
    public function checkUp(): void
    {
        $this->checkOwnTable('login_attempts', ['id', 'key_hash', 'attempted_at']);
    }

    public function up(): void
    {
        $this->schema->create('login_attempts', static function (Blueprint $table): void {
            $table->id();
            $table->string('key_hash', 64);
            // Written by AttemptLimiter in UTC, never by the clock of the database
            $table->timestamp('attempted_at');
            $table->index(['key_hash', 'attempted_at'], 'idx_login_attempts_key_hash');
            $table->index(['attempted_at'], 'idx_login_attempts_attempted_at');
        });
    }

    public function down(): void
    {
        $this->schema->drop('login_attempts');
    }
};
