<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('categories') && ! Schema::hasColumn('categories', 'tax_rate')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->decimal('tax_rate', 5, 2)->nullable()->after('description');
            });
        }

        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'tax_rate')) {
            Schema::table('products', function (Blueprint $table) {
                $table->decimal('tax_rate', 5, 2)->nullable()->after('base_cost_price');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'exempt_subtotal')) {
                    $table->decimal('exempt_subtotal', 12, 4)->default('0.0000')->after('subtotal');
                }
                if (! Schema::hasColumn('orders', 'taxable_subtotal')) {
                    $table->decimal('taxable_subtotal', 12, 4)->default('0.0000')->after('exempt_subtotal');
                }
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                if (! Schema::hasColumn('order_items', 'tax_rate')) {
                    $table->decimal('tax_rate', 5, 2)->default('0.00')->after('line_subtotal');
                }
                if (! Schema::hasColumn('order_items', 'tax_amount')) {
                    $table->decimal('tax_amount', 12, 4)->default('0.0000')->after('tax_rate');
                }
            });
        }
    }

    public function down(): void
    {
        // Idempotente
    }
};
