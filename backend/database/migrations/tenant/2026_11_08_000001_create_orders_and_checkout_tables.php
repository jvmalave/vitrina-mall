<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las migraciones en el esquema dinámico tenant_{uuid}.
     */
    public function up(): void
    {
        // 1. Tabla de Órdenes Transaccionales
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary(); // UUIDv7 secuencial
            $table->uuid('user_id')->nullable(); // Opcional para compras anónimas o clientes invitados
            $table->string('order_number', 32)->unique();
            $table->string('status', 30)->default('pending'); // 'pending', 'paid', 'processing', 'completed', 'cancelled'
            $table->string('payment_method', 30); // 'stripe', 'mercadopago', 'paypal', 'pago_movil'
            $table->string('payment_tier', 20)->default('single'); // 'pro', 'single'
            $table->string('payment_intent_id')->nullable(); // Identificador externo (Pro) o referencia interna (Single)
            
            // Regla Financiera RN-E07-02.1: Precisión numérica obligatoria numeric(12, 4)
            $table->decimal('subtotal', 12, 4)->default('0.0000');
            $table->decimal('discount_amount', 12, 4)->default('0.0000');
            $table->decimal('tax_amount', 12, 4)->default('0.0000');
            $table->decimal('grand_total', 12, 4)->default('0.0000');
            $table->string('currency', 3)->default('USD');
            
            // Cupón de descuento aplicado (si hubo)
            $table->unsignedBigInteger('coupon_id')->nullable();
            $table->string('coupon_code', 50)->nullable();
            
            // Snapshot inmutable de los datos de contacto y facturación del cliente
            $table->string('customer_name', 150);
            $table->string('customer_email', 150);
            $table->string('customer_phone', 30);
            $table->jsonb('shipping_address')->nullable();
            $table->jsonb('billing_address')->nullable();
            
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->foreign('coupon_id')
                ->references('id')
                ->on('coupons')
                ->onDelete('set null');

            $table->index(['status', 'created_at'], 'idx_orders_status_created');
            $table->index('payment_intent_id', 'idx_orders_payment_intent');
        });

        // 2. Tabla de Ítems de la Orden (Snapshot Inmutable - RN-E08-01.2)
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('order_id');
            $table->uuid('product_id')->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('product_name', 200);
            $table->string('sku', 100);
            
            // Precios inmutables al momento exacto de compra
            $table->decimal('unit_price', 12, 4);
            $table->integer('quantity')->default(1);
            $table->decimal('line_subtotal', 12, 4);
            $table->jsonb('variant_attributes')->nullable(); // Captura atributos como Talla, Color, etc.
            
            $table->timestampsTz();

            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->onDelete('cascade');

            $table->foreign('variant_id')
                ->references('id')
                ->on('product_variants')
                ->onDelete('set null');

            $table->index('order_id', 'idx_order_items_order_id');
        });

        // 3. Tabla de Comprobantes de Pago Móvil con Soporte de Capture (Modalidad Single)
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('order_id');
            $table->string('bank_code', 10); // Código o abreviatura del banco emisor (ej: '0102')
            $table->string('id_number', 20); // Cédula o RIF del titular (ej: 'V-12345678')
            $table->string('phone_number', 25); // Teléfono móvil emisor afiliado
            $table->string('reference', 50); // Número de referencia o confirmación bancaria
            $table->decimal('amount', 12, 4); // Monto exacto reportado
            $table->date('payment_date'); // Fecha en que se emitió el pago
            $table->string('receipt_image_path', 255)->nullable(); // Ruta del capture optimizado en storage
            $table->string('status', 20)->default('pending_verification'); // 'pending_verification', 'verified', 'rejected'
            $table->uuid('verified_by')->nullable(); // UUID del operador administrativo que validó
            $table->timestampTz('verified_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();

            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->onDelete('cascade');

            $table->unique(['bank_code', 'reference', 'payment_date'], 'uq_payment_receipt_ref');
            $table->index('order_id', 'idx_payment_receipts_order_id');
        });
    }

    /**
     * Revierte las migraciones en el esquema dinámico.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_receipts');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};