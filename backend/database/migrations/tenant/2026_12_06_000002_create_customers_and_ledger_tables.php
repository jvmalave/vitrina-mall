<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customers')) {
            Schema::create('customers', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('full_name', 150);
                $table->string('id_number', 30)->nullable();
                $table->string('phone', 30)->nullable();
                $table->string('email', 150)->nullable();
                $table->text('address')->nullable();
                $table->decimal('credit_limit', 12, 4)->default('0.0000');
                $table->decimal('current_balance', 12, 4)->default('0.0000');
                $table->text('notes')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();

                $table->index('full_name', 'idx_customers_full_name');
                $table->index('id_number', 'idx_customers_id_number');
                $table->index('current_balance', 'idx_customers_balance');
            });
        }

        if (! Schema::hasTable('customer_ledger_entries')) {
            Schema::create('customer_ledger_entries', function (Blueprint $table) {
                $table->id();
                $table->uuid('customer_id');
                $table->uuid('order_id')->nullable();
                $table->string('type', 20); // 'charge' (cargo crédito) | 'payment' (abono)
                $table->decimal('amount', 12, 4);
                $table->decimal('balance_after', 12, 4);
                $table->string('payment_method', 40)->nullable();
                $table->string('reference', 80)->nullable();
                $table->text('notes')->nullable();
                $table->string('created_by', 100)->nullable();
                $table->timestampsTz();

                $table->foreign('customer_id')
                    ->references('id')
                    ->on('customers')
                    ->onDelete('cascade');

                $table->index(['customer_id', 'created_at'], 'idx_ledger_customer_created');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_ledger_entries');
        Schema::dropIfExists('customers');
    }
};
