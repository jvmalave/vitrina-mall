<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las migraciones en el esquema dinámico tenant_{uuid}.
     */
    public function up(): void
    {
        // 1. Ampliar la tabla coupons con el ámbito y la regla de no acumulación flash
        Schema::table('coupons', function (Blueprint $table) {
            $table->string('scope', 20)->default('ALL')->after('type'); // 'ALL', 'CATEGORIES', 'PRODUCTS'
            $table->boolean('exclude_flash_items')->default(true)->after('scope');
        });

        // 2. Tabla pivote para cupones segmentados por categorías
        Schema::create('coupon_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coupon_id');
            $table->unsignedBigInteger('category_id');
            $table->timestamps();

            $table->foreign('coupon_id')
                ->references('id')
                ->on('coupons')
                ->onDelete('cascade');

            $table->foreign('category_id')
                ->references('id')
                ->on('categories')
                ->onDelete('cascade');

            $table->unique(['coupon_id', 'category_id'], 'uq_coupon_category');
        });

        // 3. Tabla pivote para cupones segmentados por productos maestros
        Schema::create('coupon_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coupon_id');
            $table->uuid('product_id');
            $table->timestamps();

            $table->foreign('coupon_id')
                ->references('id')
                ->on('coupons')
                ->onDelete('cascade');

            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->onDelete('cascade');

            $table->unique(['coupon_id', 'product_id'], 'uq_coupon_product');
        });
    }

    /**
     * Revierte las migraciones.
     */
    public function down(): void
    {
        Schema::dropIfExists('coupon_products');
        Schema::dropIfExists('coupon_categories');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn(['scope', 'exclude_flash_items']);
        });
    }
};