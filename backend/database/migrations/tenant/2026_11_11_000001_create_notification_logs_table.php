<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la bitácora de trazabilidad de notificaciones multicanal en el esquema tenant_{uuid}.
     * Cumple con RN-E08-03.2 para auditoría de identificadores externos (wamid de Meta).
     */
    public function up(): void
    {
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id')->index();
            $table->string('channel', 30)->index(); // 'email' | 'whatsapp'
            $table->string('recipient', 150);
            $table->string('external_message_id', 191)->nullable()->index(); // Token wamid o Message-ID SMTP
            $table->string('status', 30)->default('sent'); // 'sent' | 'failed'
            $table->text('error_message')->nullable();
            $table->timestampTz('sent_at')->useCurrent();
            $table->timestampsTz();

            // Integridad referencial local dentro del esquema tenant_{uuid}
            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->onDelete('cascade');
        });
    }

    /**
     * Revierte la creación de la tabla.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
    }
};