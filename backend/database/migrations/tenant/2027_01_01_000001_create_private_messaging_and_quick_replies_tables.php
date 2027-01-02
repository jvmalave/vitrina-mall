<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea las tablas de mensajería privada contextual y respuestas rápidas configurables
     * dentro de cada esquema privado tenant_{uuid}.
     *
     * Por qué:
     * - Mantiene aislamiento físico por comercio (schema-per-tenant) sin FKs hacia public.users.
     * - Usa UUIDv7, TIMESTAMPTZ en UTC y SoftDeletes para trazabilidad histórica.
     * - Aplica índices únicos parciales en PostgreSQL para evitar hilos abiertos duplicados
     *   por un mismo comprador y contexto (regla antifragmentación).
     */
    public function up(): void
    {
        if (! Schema::hasTable('private_conversations')) {
            Schema::create('private_conversations', function (Blueprint $table): void {
                // Llave primaria UUIDv7 generada por HasUuids en el modelo Eloquent
                $table->uuid('id')->primary();

                // Referencia lógica al comprador global en public.users (sin FK inter-esquema)
                $table->uuid('customer_user_id');

                // Nombre abreviado (ej. "María L.") y snapshot de contacto para notificaciones asíncronas
                $table->string('customer_display_name', 80);
                $table->string('customer_email', 160)->nullable();
                $table->string('customer_phone', 30)->nullable();

                // Contexto transaccional del hilo: product | order | general
                $table->string('context_type', 20)->default('general');

                // FKs intra-esquema con SET NULL para no destruir conversaciones si el catálogo se depura
                $table->foreignUuid('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();

                // Fotografía inmutable del producto o pedido (título, precio/total, miniatura, número de orden)
                $table->jsonb('context_snapshot')->nullable();

                // Ciclo de vida del hilo: open | resolved | archived
                $table->string('status', 20)->default('open');

                // Contadores desnormalizados de lectura para evitar COUNT(*) costosos en la bandeja
                $table->unsignedInteger('unread_merchant_count')->default(0);
                $table->unsignedInteger('unread_customer_count')->default(0);

                // Metadatos del último intercambio para ordenamiento instantáneo y vista previa en lista
                $table->timestampTz('last_message_at')->nullable();
                $table->string('last_message_preview', 160)->nullable();
                $table->string('last_sender_type', 20)->nullable();

                // Trazabilidad administrativa de cierre o archivo
                $table->uuid('closed_by')->nullable();
                $table->timestampTz('closed_at')->nullable();

                // Tiempos absolutos en UTC y borrado lógico
                $table->timestampTz('created_at')->nullable();
                $table->timestampTz('updated_at')->nullable();
                $table->softDeletesTz('deleted_at');

                // Índices operativos para bandeja admin y lista del comprador
                $table->index(['status', 'last_message_at'], 'idx_pc_status_last_msg');
                $table->index(['customer_user_id', 'last_message_at'], 'idx_pc_customer_last_msg');
                $table->index(['status', 'unread_merchant_count', 'last_message_at'], 'idx_pc_unread_merchant');
            });

            // Regla antifragmentación: a lo sumo un hilo abierto por comprador y producto
            DB::statement("
                CREATE UNIQUE INDEX IF NOT EXISTS uq_pc_open_product
                ON private_conversations (customer_user_id, product_id)
                WHERE context_type = 'product'
                  AND product_id IS NOT NULL
                  AND status = 'open'
                  AND deleted_at IS NULL
            ");

            // Regla antifragmentación: a lo sumo un hilo abierto por comprador y pedido
            DB::statement("
                CREATE UNIQUE INDEX IF NOT EXISTS uq_pc_open_order
                ON private_conversations (customer_user_id, order_id)
                WHERE context_type = 'order'
                  AND order_id IS NOT NULL
                  AND status = 'open'
                  AND deleted_at IS NULL
            ");

            // Regla antifragmentación: a lo sumo un hilo abierto general por comprador
            DB::statement("
                CREATE UNIQUE INDEX IF NOT EXISTS uq_pc_open_general
                ON private_conversations (customer_user_id)
                WHERE context_type = 'general'
                  AND status = 'open'
                  AND deleted_at IS NULL
            ");
        }

        if (! Schema::hasTable('private_messages')) {
            Schema::create('private_messages', function (Blueprint $table): void {
                // Llave primaria UUIDv7 (el orden temporal intrínseco facilita cursores incrementales)
                $table->uuid('id')->primary();

                // Relación intra-esquema hacia la conversación contenedora
                $table->foreignUuid('conversation_id')
                    ->constrained('private_conversations')
                    ->cascadeOnDelete();

                // Emisor del mensaje: customer | merchant | system
                $table->string('sender_type', 20);

                // Referencia lógica al usuario emisor (public.users o tenant.users)
                $table->uuid('sender_user_id')->nullable();
                $table->string('sender_display_name', 80);

                // Texto sanitizado anti-XSS (nullable únicamente cuando el mensaje envía solo imagen)
                $table->text('body')->nullable();

                // Metadatos del adjunto opcional (máx. 3 MB, almacenado en disco privado local como WebP)
                $table->string('attachment_path', 255)->nullable();
                $table->string('attachment_mime', 60)->nullable();
                $table->unsignedInteger('attachment_size_bytes')->nullable();

                // Campo pasivo reservado para trazabilidad de Etapa 3 (Asistente IA en Plan Consolidado)
                $table->boolean('is_ai_assisted')->default(false);

                // Marca UTC en que la contraparte leyó el mensaje
                $table->timestampTz('read_at')->nullable();

                // Tiempos absolutos en UTC y borrado lógico
                $table->timestampTz('created_at')->nullable();
                $table->timestampTz('updated_at')->nullable();
                $table->softDeletesTz('deleted_at');

                // Índice óptimo para sondeo incremental (?after_id) y paginación cronológica del hilo
                $table->index(['conversation_id', 'created_at', 'id'], 'idx_pm_conv_created_id');

                // Índice para marcado masivo de lectura por emisor contraparte
                $table->index(['conversation_id', 'sender_type', 'read_at'], 'idx_pm_conv_sender_read');
            });
        }

        if (! Schema::hasTable('quick_reply_templates')) {
            Schema::create('quick_reply_templates', function (Blueprint $table): void {
                // Llave primaria UUIDv7
                $table->uuid('id')->primary();

                // Título corto visible en el chip (ej. "Disponible hoy", "Entrega comunitaria")
                $table->string('title', 60);

                // Texto reutilizable sanitizado que se inserta en el editor de respuesta
                $table->text('body');

                // Ámbito de aplicación: all | public_qa | private_chat
                $table->string('channel_scope', 20)->default('all');

                // Orden visual en la bandeja y bandera de activación
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);

                // Trazabilidad del operador (owner/manager) que crea o modifica la plantilla
                $table->uuid('created_by')->nullable();
                $table->uuid('updated_by')->nullable();

                // Tiempos absolutos en UTC y borrado lógico
                $table->timestampTz('created_at')->nullable();
                $table->timestampTz('updated_at')->nullable();
                $table->softDeletesTz('deleted_at');

                // Índice compuesto para carga rápida filtrada por canal en la bandeja
                $table->index(['is_active', 'channel_scope', 'sort_order'], 'idx_qrt_active_scope_order');
            });
        }
    }

    /**
     * Revierte las tablas de mensajería privada y plantillas rápidas en orden de dependencias.
     */
    public function down(): void
    {
        Schema::dropIfExists('private_messages');
        Schema::dropIfExists('private_conversations');
        Schema::dropIfExists('quick_reply_templates');
    }
};
