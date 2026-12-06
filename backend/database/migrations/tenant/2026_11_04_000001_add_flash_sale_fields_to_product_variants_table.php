<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            // Precio promocional flash: numeric(12, 4) para evitar comas flotantes
            $table->decimal('flash_price', 12, 4)->nullable()->after('price');
            
            // Ventana de vigencia en UTC estricto
            $table->timestampTz('flash_starts_at')->nullable()->after('flash_price');
            $table->timestampTz('flash_ends_at')->nullable()->after('flash_starts_at');

            // Índice compuesto para optimizar la consulta de promociones activas
            $table->index(['flash_ends_at', 'flash_starts_at'], 'idx_product_variants_flash_window');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropIndex('idx_product_variants_flash_window');
            $table->dropColumn(['flash_price', 'flash_starts_at', 'flash_ends_at']);
        });
    }
};