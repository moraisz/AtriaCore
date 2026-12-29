<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Migrations;

use Atria\Database\Schema\Blueprint;
use Atria\Modules\Auth\AuthMigration;

return new class extends AuthMigration {
    public function checkUp(): void
    {
        $this->checkUsers();
    }

    public function up(): void
    {
        $this->schema->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->nullable();
            $table->string('email', 100)->unique();
            $table->string('password_hash');
            $table->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    /**
     * Keeps the table, with the accounts: up() may have found it already there, and nothing
     * tells whose it is.
     */
    public function down(): void {}
};
