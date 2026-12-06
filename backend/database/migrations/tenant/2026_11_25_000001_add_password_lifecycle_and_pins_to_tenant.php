<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega control de ciclo de vida de contraseñas a tenant_{uuid}.users
     * y crea la tabla aislada tenant_{uuid}.password_reset_pins en UTC absoluto.
     */
    public function up(): void
    {
        // 1. Extender tabla users del inquilino con indicadores de cambio obligatorio y enfriamiento de 24h
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')
                    ->default(false)
                    ->after('is_active')
                    ->comment('Exige cambio de contraseña genérica en el primer inicio de sesión');
            }

            if (!Schema::hasColumn('users', 'password_changed_at')) {
                $table->timestampTz('password_changed_at')
                    ->nullable()
                    ->after('must_change_password')
                    ->comment('Marca de tiempo UTC del último cambio de contraseña para ventana de enfriamiento de 24h');
            }
        });

        // 2. Crear tabla de PINs de verificación de identidad dentro del esquema tenant_{uuid}
        if (!Schema::hasTable('password_reset_pins')) {
            Schema::create('password_reset_pins', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('user_id');
                $table->string('pin_hash', 255)->comment('Hash criptográfico del PIN numérico de 6 dígitos');
                $table->smallInteger('attempts')->default(0)->comment('Contador de intentos fallidos para mitigación de fuerza bruta');
                $table->timestampTz('expires_at')->comment('Expiración estricta de 15 minutos en UTC absoluto');
                $table->timestampTz('used_at')->nullable()->comment('Marca UTC cuando el PIN fue consumido exitosamente');
                $table->timestampTz('created_at')->useCurrent();

                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->onDelete('cascade');

                $table->index(['user_id', 'used_at', 'expires_at'], 'idx_password_reset_pins_active_lookup');
            });
        }
    }

    /**
     * Revierte de forma segura las estructuras de ciclo de vida de contraseñas.
     */
    public function down(): void
    {
        Schema::dropIfExists('password_reset_pins');

        Schema::table('users', function (Blueprint $table) {
            $columns = array_filter(
                ['must_change_password', 'password_changed_at'],
                fn (string $col) => Schema::hasColumn('users', $col)
            );

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
