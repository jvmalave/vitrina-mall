<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (! Schema::hasColumn('customers', 'credit_blocked')) {
                    $table->boolean('credit_blocked')->default(false)->after('credit_limit');
                }
                if (! Schema::hasColumn('customers', 'credit_blocked_reason')) {
                    $table->string('credit_blocked_reason', 255)->nullable()->after('credit_blocked');
                }
            });
        }

        if (Schema::hasTable('customer_ledger_entries')) {
            Schema::table('customer_ledger_entries', function (Blueprint $table) {
                if (! Schema::hasColumn('customer_ledger_entries', 'due_date')) {
                    $table->date('due_date')->nullable()->after('reference');
                }
                if (! Schema::hasColumn('customer_ledger_entries', 'installments_count')) {
                    $table->integer('installments_count')->default(1)->after('due_date');
                }
                if (! Schema::hasColumn('customer_ledger_entries', 'installment_frequency')) {
                    $table->string('installment_frequency', 20)->default('weekly')->after('installments_count');
                }
                if (! Schema::hasColumn('customer_ledger_entries', 'status')) {
                    $table->string('status', 20)->default('open')->after('installment_frequency');
                }
                if (! Schema::hasColumn('customer_ledger_entries', 'last_reminded_at')) {
                    $table->date('last_reminded_at')->nullable()->after('status');
                }
            });
        }
    }

    public function down(): void
    {
        // Idempotente
    }
};
