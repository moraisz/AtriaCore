<?php

declare(strict_types=1);

use Atria\Database\AbstractClasses\Migration;
use Atria\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        $this->schema->create('authors', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }

    public function down(): void
    {
        $this->schema->drop('authors');
    }
};
