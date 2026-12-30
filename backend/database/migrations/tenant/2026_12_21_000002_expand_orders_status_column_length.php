<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'status')) {
            DB::statement('ALTER TABLE orders ALTER COLUMN status TYPE VARCHAR(60)');
        }
    }

    public function down(): void
    {
        // No se reduce para evitar truncamiento de estados largos
    }
};
