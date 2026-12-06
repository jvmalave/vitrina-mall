<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las migraciones transaccionales en el esquema tenant_{uuid}.
     */
    public function up(): void
    {
        // 1. Tabla Maestra de Productos Base
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary(); // Llave primaria UUIDv7
            $table->string('name', 150);
            $table->string('slug', 160)->unique();
            $table->text('description')->nullable();
            
            // Regla financiera estricta: numeric(12,4) sin flotantes
            $table->decimal('base_price', 12, 4); 
            $table->decimal('base_cost_price', 12, 4)->default(0.0000); // Costo base para cálculo de márgenes
            
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('category_id');
            $table->index('is_active');
        });

        // 2. Tabla de Variantes de Producto (Matriz Combinatoria)
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('sku', 60)->unique(); // RN-E04-02.1: SKU unívoco por tenant
            
            // Precios efectivos y costo por variante
            $table->decimal('price', 12, 4); // Precio efectivo (heredado o específico)
            $table->decimal('cost_price', 12, 4)->default(0.0000); // Costo específico de la variante
            
            $table->integer('stock')->default(0); // RN-E04-02.3: Stock entero no negativo
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['product_id', 'is_active']);
        });

        // 3. Tabla Pivote de Variantes y Valores de Atributo (M:N)
        Schema::create('variant_attribute_values', function (Blueprint $table) {
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('attribute_value_id')->constrained('attribute_values')->cascadeOnDelete();

            $table->primary(['variant_id', 'attribute_value_id']);
        });
    }

    /**
     * Revierte las migraciones.
     */
    public function down(): void
    {
        Schema::dropIfExists('variant_attribute_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
    }
};