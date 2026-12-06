<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las transformaciones DDL dentro del esquema del inquilino activo.
     */
    public function up(): void
    {
        // 1. Agregar columna de umbral de stock dinámico en product_variants
        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'low_stock_threshold')) {
                $table->unsignedInteger('low_stock_threshold')->default(5)->after('stock');
            }
        });

        // 2. Crear tabla de trazabilidad de movimientos manuales y masivos de inventario
        if (!Schema::hasTable('inventory_logs')) {
            Schema::create('inventory_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('variant_id');
                $table->integer('previous_stock');
                $table->integer('new_stock');
                $table->integer('delta'); // Diferencial (+/- unidades)
                $table->uuid('user_id')->nullable();
                $table->string('reason', 150)->default('BATCH_MANUAL_ADJUSTMENT');
                $table->timestampTz('created_at')->useCurrent();

                $table->foreign('variant_id')
                    ->references('id')
                    ->on('product_variants')
                    ->onDelete('cascade');

                $table->index(['variant_id', 'created_at']);
            });
        }
    }

    /**
     * Revierte las operaciones DDL.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_logs');

        Schema::table('product_variants', function (Blueprint $table) {
            if (Schema::hasColumn('product_variants', 'low_stock_threshold')) {
                $table->dropColumn('low_stock_threshold');
            }
        });
    }
};