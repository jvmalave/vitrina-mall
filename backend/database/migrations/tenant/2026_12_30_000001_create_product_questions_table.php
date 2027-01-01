<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de preguntas y respuestas públicas (Q&A) dentro de cada esquema tenant_{uuid}.
     * Por qué: mantiene aislamiento estricto por inquilino, auditoría con SoftDeletes,
     * marcas temporales en UTC (TIMESTAMPTZ) y desacoplamiento inter-dominio vía UUID lógico.
     */
    public function up(): void
    {
        if (Schema::hasTable('product_questions')) {
            return;
        }

        Schema::create('product_questions', function (Blueprint $table) {
            // Llave primaria UUIDv7 generada por HasUuids en el modelo Eloquent
            $table->uuid('id')->primary();

            // Relación intra-esquema con la raíz de agregado Product (UUID)
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();

            // Referencia lógica al comprador global en public.users (sin FK cruzada entre esquemas)
            $table->uuid('customer_user_id');

            // Nombre abreviado expuesto en vitrina (ej. "María L.") para proteger la privacidad vecinal
            $table->string('customer_display_name', 80);

            // Datos de contacto de respaldo para notificaciones asíncronas (nunca retornados en público)
            $table->string('customer_email', 160)->nullable();
            $table->string('customer_phone', 30)->nullable();

            // Contenido sanitizado de pregunta y respuesta
            $table->text('question_text');
            $table->text('answer_text')->nullable();

            // Trazabilidad del operador y métrica de tiempo de respuesta (SLA en segundos)
            $table->uuid('answered_by')->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->unsignedInteger('response_time_seconds')->nullable();

            // Ciclo de vida: pending | answered | hidden
            $table->string('status', 20)->default('pending');
            $table->boolean('is_pinned')->default(false);

            // Tiempos absolutos en UTC y borrado lógico para integridad histórica
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
            $table->softDeletesTz('deleted_at');

            // Índices compuestos para ficha pública, bandeja administrativa y consultas propias
            $table->index(
                ['product_id', 'status', 'is_pinned', 'created_at'],
                'idx_pq_product_status_pin_created'
            );
            $table->index(['status', 'created_at'], 'idx_pq_status_created');
            $table->index(['product_id', 'customer_user_id'], 'idx_pq_product_customer');
        });
    }

    /**
     * Revierte la tabla de consultas de productos.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_questions');
    }
};
