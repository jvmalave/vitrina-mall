<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'custom_initial_percent')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->unsignedSmallInteger('custom_initial_percent')
                    ->nullable()
                    ->after('credit_limit')
                    ->comment('Porcentaje de inicial personalizado (0 = beneficio sin inicial; null = usa política general de tienda)');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'credit_public_token')) {
                    $table->string('credit_public_token', 64)->nullable()->unique()->after('order_number');
                }
                if (! Schema::hasColumn('orders', 'credit_down_payment_amount')) {
                    $table->decimal('credit_down_payment_amount', 12, 2)->nullable()->after('grand_total');
                }
                if (! Schema::hasColumn('orders', 'credit_financed_amount')) {
                    $table->decimal('credit_financed_amount', 12, 2)->nullable()->after('credit_down_payment_amount');
                }
                if (! Schema::hasColumn('orders', 'credit_installments_count')) {
                    $table->unsignedSmallInteger('credit_installments_count')->nullable()->after('credit_financed_amount');
                }
                if (! Schema::hasColumn('orders', 'credit_approved_by')) {
                    $table->uuid('credit_approved_by')->nullable()->after('credit_installments_count');
                }
                if (! Schema::hasColumn('orders', 'credit_approved_at')) {
                    $table->timestamp('credit_approved_at')->nullable()->after('credit_approved_by');
                }
                if (! Schema::hasColumn('orders', 'credit_approval_expires_at')) {
                    $table->timestamp('credit_approval_expires_at')->nullable()->after('credit_approved_at');
                }
                if (! Schema::hasColumn('orders', 'credit_terms_accepted_at')) {
                    $table->timestamp('credit_terms_accepted_at')->nullable()->after('credit_approval_expires_at');
                }
                if (! Schema::hasColumn('orders', 'credit_rejection_reason')) {
                    $table->text('credit_rejection_reason')->nullable()->after('credit_terms_accepted_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $cols = [
                    'credit_public_token',
                    'credit_down_payment_amount',
                    'credit_financed_amount',
                    'credit_installments_count',
                    'credit_approved_by',
                    'credit_approved_at',
                    'credit_approval_expires_at',
                    'credit_terms_accepted_at',
                    'credit_rejection_reason',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'custom_initial_percent')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('custom_initial_percent');
            });
        }
    }
};
