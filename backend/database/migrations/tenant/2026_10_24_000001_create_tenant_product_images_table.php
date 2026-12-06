<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las operaciones DDL dentro del esquema tenant activo.
     */
    public function up(): void
    {
        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->uuid('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('image_path');
            $table->string('thumbnail_path');
            $table->boolean('is_default')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            // Integridad referencial en cascada dentro del esquema del comercio
            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->onDelete('cascade');

            $table->foreign('variant_id')
                ->references('id')
                ->on('product_variants')
                ->onDelete('cascade');

            $table->index(['product_id', 'is_default']);
            $table->index(['variant_id']);
        });
    }

    /**
     * Revierte las operaciones DDL.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_images');
    }
};
