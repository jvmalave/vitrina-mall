<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * La migración se ejecuta dinámicamente sobre el esquema tenant_{uuid}.
     * Se implementa cláusula de guarda estricta para garantizar idempotencia
     * y erradicar la excepción SQLSTATE[42P07] ante reintentos.
     */
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                // Identificador universal primario para referencias inter-dominio
                $table->uuid('id')->primary()->default(DB::raw('public.uuid_generate_v4()'));
                $table->string('name');
                
                // Unicidad del correo electrónico acotada al perímetro del tenant (RN-E01-04.1)
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                
                // Contraseña protegida mediante algoritmo Bcrypt o Argon2id
                $table->string('password');
                
                // Roles del esquema comercial: owner, manager, staff, customer
                $table->string('role', 30)->default('customer');
                
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};