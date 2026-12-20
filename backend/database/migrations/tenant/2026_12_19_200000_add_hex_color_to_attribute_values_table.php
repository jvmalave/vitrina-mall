<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attribute_values') && !Schema::hasColumn('attribute_values', 'hex_color')) {
            Schema::table('attribute_values', function (Blueprint $table) {
                $table->string('hex_color', 7)->nullable()->after('value');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attribute_values') && Schema::hasColumn('attribute_values', 'hex_color')) {
            Schema::table('attribute_values', function (Blueprint $table) {
                $table->dropColumn('hex_color');
            });
        }
    }
};
