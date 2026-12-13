<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'can_operate_pos')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_operate_pos')->default(false)->after('is_active');
            });

            DB::table('users')
                ->whereIn('role', ['owner', 'manager'])
                ->update(['can_operate_pos' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'can_operate_pos')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_operate_pos');
            });
        }
    }
};
