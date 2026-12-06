<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta la migración relacional en el esquema del inquilino (tenant_{uuid}).
     *
     * Cumple con las especificaciones técnicas de la historia US-E07-01 (CU-E07-01):
     * - Restricción de unicidad de código por inquilino (RN-E07-01.1).
     * - Fechas normalizadas con zona horaria en UTC (RN-E07-01.2).
     * - Valores monetarios en precisión fija numeric(12, 4) (RN-E07-02.1).
     */
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            
            // Código alfanumérico normalizado en mayúsculas, único por esquema de inquilino
            $table->string('code', 50)->unique();
            
            // Tipo de descuento: 'percentage' o 'fixed_amount'
            $table->string('type', 20);
            
            // Valor numérico del beneficio: porcentaje (1.0000 - 100.0000) o monto fijo en centavos/moneda base
            $table->decimal('value', 12, 4);
            
            // Umbral mínimo de compra requerido para aplicar el cupón
            $table->decimal('min_purchase_amount', 12, 4)->default(0.0000);
            
            // Límites cuantitativos de canjes
            $table->unsignedInteger('usage_limit_global')->nullable();
            $table->unsignedInteger('usage_limit_per_user')->nullable()->default(1);
            $table->unsignedInteger('times_used')->default(0);
            
            // Estado operativo del cupón: 'active', 'inactive', 'expired', 'exhausted'
            $table->string('status', 20)->default('active');
            
            // Ventanas de vigencia temporal normalizadas en UTC
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('expires_at');
            
            $table->timestamps();

            // Índices para optimización de consultas en checkout y motor financiero
            $table->index(['status', 'expires_at']);
        });
    }

    /**
     * Revierte la migración en el esquema correspondiente.
     */
    public function down(): void
    {
        Schema::dropIfExists('coupons');
    }
};