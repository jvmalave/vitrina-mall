<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'bcv_rate_at_sale')) {
                    $table->decimal('bcv_rate_at_sale', 16, 4)->nullable()->after('grand_total');
                }
                if (! Schema::hasColumn('orders', 'exempt_subtotal_ves')) {
                    $table->decimal('exempt_subtotal_ves', 16, 2)->nullable()->after('bcv_rate_at_sale');
                }
                if (! Schema::hasColumn('orders', 'taxable_subtotal_ves')) {
                    $table->decimal('taxable_subtotal_ves', 16, 2)->nullable()->after('exempt_subtotal_ves');
                }
                if (! Schema::hasColumn('orders', 'tax_amount_ves')) {
                    $table->decimal('tax_amount_ves', 16, 2)->nullable()->after('taxable_subtotal_ves');
                }
                if (! Schema::hasColumn('orders', 'grand_total_ves')) {
                    $table->decimal('grand_total_ves', 16, 2)->nullable()->after('tax_amount_ves');
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_orders', 'supplier_control_number')) {
                    $table->string('supplier_control_number', 60)->nullable()->after('supplier_invoice_number');
                }
                if (! Schema::hasColumn('purchase_orders', 'invoice_date')) {
                    $table->date('invoice_date')->nullable()->after('supplier_control_number');
                }
                if (! Schema::hasColumn('purchase_orders', 'subtotal_ves')) {
                    $table->decimal('subtotal_ves', 16, 2)->default(0)->after('total_amount');
                }
                if (! Schema::hasColumn('purchase_orders', 'tax_amount_ves')) {
                    $table->decimal('tax_amount_ves', 16, 2)->default(0)->after('subtotal_ves');
                }
                if (! Schema::hasColumn('purchase_orders', 'total_amount_ves')) {
                    $table->decimal('total_amount_ves', 16, 2)->default(0)->after('tax_amount_ves');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                foreach (['grand_total_ves', 'tax_amount_ves', 'taxable_subtotal_ves', 'exempt_subtotal_ves', 'bcv_rate_at_sale'] as $col) {
                    if (Schema::hasColumn('orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                foreach (['total_amount_ves', 'tax_amount_ves', 'subtotal_ves', 'invoice_date', 'supplier_control_number'] as $col) {
                    if (Schema::hasColumn('purchase_orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
