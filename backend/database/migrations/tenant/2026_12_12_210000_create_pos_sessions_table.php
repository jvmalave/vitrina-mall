<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_sessions')) {
            return;
        }

        Schema::create('pos_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('user_name', 150);
            $table->string('register_label', 100)->default('Caja Principal');
            $table->string('status', 20)->default('open')->index(); // open | closed
            $table->decimal('opening_cash_usd', 12, 2)->default(0);
            $table->decimal('opening_cash_ves', 14, 2)->default(0);
            $table->decimal('closing_cash_usd', 12, 2)->nullable();
            $table->decimal('closing_cash_ves', 14, 2)->nullable();
            $table->unsignedInteger('sales_count')->default(0);
            $table->decimal('total_sales_usd', 12, 2)->default(0);
            $table->jsonb('payment_breakdown')->nullable();
            $table->text('closing_notes')->nullable();
            $table->timestampTz('opened_at');
            $table->timestampTz('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sessions');
    }
};
