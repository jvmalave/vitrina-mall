<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers')) {
            Schema::create('suppliers', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('tax_id', 32)->unique();
                $table->string('business_name', 160);
                $table->string('contact_name', 120)->nullable();
                $table->string('email', 160)->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('address', 255)->nullable();
                $table->string('payment_terms', 20)->default('cash'); // cash | credit
                $table->unsignedInteger('credit_days')->default(0);
                $table->jsonb('bank_info')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
            });
        }

        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('order_number', 32)->unique();
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                $table->string('status', 30)->default('draft'); // draft | ordered | partially_received | received | cancelled
                $table->string('currency', 10)->default('USD');
                $table->decimal('bcv_rate', 16, 4)->default(1);
                $table->decimal('subtotal', 14, 4)->default(0);
                $table->decimal('tax_amount', 14, 4)->default(0);
                $table->decimal('total_amount', 14, 4)->default(0);
                $table->string('supplier_invoice_number', 60)->nullable();
                $table->text('notes')->nullable();
                $table->uuid('created_by')->nullable();
                $table->timestampTz('ordered_at')->nullable();
                $table->timestampTz('received_at')->nullable();
                $table->timestampsTz();

                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('purchase_order_items')) {
            Schema::create('purchase_order_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
                $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
                $table->unsignedInteger('quantity_ordered');
                $table->unsignedInteger('quantity_received')->default(0);
                $table->decimal('unit_cost', 12, 4);
                $table->decimal('tax_rate', 5, 2)->default(16.00);
                $table->decimal('line_subtotal', 14, 4);
                $table->decimal('line_tax', 14, 4);
                $table->decimal('line_total', 14, 4);
                $table->timestampsTz();
            });
        }

        if (! Schema::hasTable('supplier_ledger_entries')) {
            Schema::create('supplier_ledger_entries', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
                $table->string('entry_type', 20); // invoice | payment | credit_note
                $table->string('reference_number', 80)->nullable();
                $table->string('payment_method', 40)->nullable();
                $table->decimal('amount', 14, 4);
                $table->decimal('balance_after', 14, 4);
                $table->date('due_date')->nullable();
                $table->text('notes')->nullable();
                $table->uuid('created_by')->nullable();
                $table->timestampTz('created_at')->useCurrent();

                $table->index(['supplier_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_ledger_entries');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
    }
};
