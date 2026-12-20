<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Tablas aprovisionadas exclusivamente en tenant_{uuid}.
     */
    public function up(): void
    {
        // 1. Tabla de Atributos Dinámicos (ej: Color, Talla, Material)
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamps();
            $table->softDeletes();
        });

        // 2. Tabla de Valores de Atributos (ej: Rojo, Azul, XL, Cuero)
        Schema::create('attribute_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('attribute_id');
            $table->string('value', 100);
            $table->string('hex_color', 7)->nullable();
            $table->timestamps();

            // Integridad referencial interna al esquema del tenant
            $table->foreign('attribute_id')
                  ->references('id')
                  ->on('attributes')
                  ->onDelete('cascade');

            // Unicidad del valor por cada atributo en este inquilino
            $table->unique(['attribute_id', 'value']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attribute_values');
        Schema::dropIfExists('attributes');
    }
};