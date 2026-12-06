<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Events\Commerce\OrderPaidEvent;
use App\Jobs\Commerce\SendInvoiceEmailJob;
use App\Jobs\Commerce\SendWhatsAppConfirmationJob;
use App\Mail\Commerce\OrderInvoiceMail;
use App\Models\NotificationLog;
use App\Services\Commerce\InvoiceGeneratorService;
use App\Services\Commerce\NotificationLogger;
use App\Services\Commerce\Notifications\Drivers\MetaCloudWhatsAppDriver;
use App\Services\Commerce\WhatsAppCloudService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

uses(TestCase::class);

const TEST_NOTIF_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_NOTIF_SCHEMA      = 'tenant_' . TEST_NOTIF_TENANT_UUID;

/**
 * Helper para conmutar el search_path al esquema aislado del tenant de pruebas
 * y limpiar las tablas transaccionales de notificaciones y órdenes.
 */
function prepareNotificationTestSchema(): string
{
    $exists = DB::selectOne("SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?", [TEST_NOTIF_SCHEMA]);
    if (! $exists) {
        DB::statement('CREATE SCHEMA IF NOT EXISTS "' . TEST_NOTIF_SCHEMA . '";');
        DB::statement('SET search_path TO "' . TEST_NOTIF_SCHEMA . '", public;');
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/tenant', '--force' => true]);
    }
    DB::statement('SET search_path TO "' . TEST_NOTIF_SCHEMA . '", public;');

    DB::table('notification_logs')->delete();
    DB::table('order_items')->delete();
    DB::table('orders')->delete();

    $orderId = (string) Str::uuid();

    DB::table('orders')->insert([
        'id'                => $orderId,
        'order_number'      => 'VM-20261111-TEST03',
        'customer_name'     => 'Carlos Mendoza',
        'customer_email'    => 'carlos.mendoza@example.com',
        'customer_phone'    => '04122722086', // Formato local para validar normalización E.164
        'payment_method'    => 'stripe',
        'payment_tier'      => 'pro',
        'payment_intent_id' => 'pi_test_e08_03_999',
        'status'            => 'paid',
        'subtotal'          => '100.0000',
        'discount_amount'   => '15.0000',
        'tax_amount'        => '13.6000',
        'grand_total'       => '98.6000',
        'currency'          => 'USD',
        'coupon_code'       => 'PROMO15',
        'paid_at'           => now('UTC'),
        'created_at'        => now('UTC'),
        'updated_at'        => now('UTC'),
    ]);

    DB::table('order_items')->insert([
        'order_id'      => $orderId,
        'product_name'  => 'Zapatilla Urbana Classic',
        'sku'           => 'ZAP-URB-NEG-42',
        'unit_price'    => '100.0000',
        'quantity'      => 1,
        'line_subtotal' => '100.0000',
        'created_at'    => now('UTC'),
        'updated_at'    => now('UTC'),
    ]);

    return $orderId;
}

afterEach(function () {
    DB::statement('SET search_path TO public;');
});

it('encola en Redis ambos trabajos asíncronos al disparar OrderPaidEvent sin bloquear el hilo HTTP (RN-E08-03.1)', function () {
    $orderId = prepareNotificationTestSchema();
    Queue::fake();

    event(new OrderPaidEvent($orderId, TEST_NOTIF_TENANT_UUID));

    Queue::assertPushedOn('notifications', SendInvoiceEmailJob::class, function (SendInvoiceEmailJob $job) use ($orderId) {
        return $job->orderId === $orderId && $job->tenantUuid === TEST_NOTIF_TENANT_UUID;
    });

    Queue::assertPushedOn('notifications', SendWhatsAppConfirmationJob::class, function (SendWhatsAppConfirmationJob $job) use ($orderId) {
        return $job->orderId === $orderId && $job->tenantUuid === TEST_NOTIF_TENANT_UUID;
    });
});

it('compila la factura tributaria en PDF binario y envía correo con adjunto registrando auditoría (US-E08-03)', function () {
    $orderId = prepareNotificationTestSchema();
    Mail::fake();

    $job = new SendInvoiceEmailJob($orderId, TEST_NOTIF_TENANT_UUID);
    $job->handle(
        app(InvoiceGeneratorService::class),
        app(NotificationLogger::class)
    );

    Mail::assertSent(OrderInvoiceMail::class, function (OrderInvoiceMail $mail) {
        $attachments = $mail->attachments();

        return $mail->hasTo('carlos.mendoza@example.com')
            && count($attachments) === 1
            && $attachments[0]->as === 'factura_VM-20261111-TEST03.pdf'
            && $attachments[0]->mime === 'application/pdf';
    });

    // Re-conmutar esquema tras ejecución del job para inspeccionar bitácora del tenant
    DB::statement('SET search_path TO "' . TEST_NOTIF_SCHEMA . '", public;');
    $log = NotificationLog::where('order_id', $orderId)
        ->where('channel', 'email')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->recipient)->toBe('carlos.mendoza@example.com')
        ->and($log->status)->toBe('sent');
});

it('normaliza el teléfono a E.164, envía plantilla homologada a Meta Graph API v20.0 y persiste el token wamid (RN-E08-03.2)', function () {
    $orderId = prepareNotificationTestSchema();

    config([
        'services.whatsapp.api_version'     => 'v20.0',
        'services.whatsapp.phone_number_id' => '109876543210',
        'services.whatsapp.access_token'    => 'EAAB_MOCK_META_TOKEN',
        'services.whatsapp.template_name'   => 'order_confirmation_v1',
        'services.whatsapp.template_lang'   => 'es',
    ]);

    $expectedWamid = 'wamid.HBgMNTg0MTIyNzIyMDg2FQIAERgSNjM4QzA1RDk4RTU5';

    Http::fake([
        'https://graph.facebook.com/v20.0/109876543210/messages' => Http::response([
            'messaging_product' => 'whatsapp',
            'contacts'          => [['input' => '+584122722086', 'wa_id' => '584122722086']],
            'messages'          => [['id' => $expectedWamid]],
        ], 200),
    ]);

    config(['services.whatsapp.driver' => 'meta']);
    $job = new SendWhatsAppConfirmationJob($orderId, TEST_NOTIF_TENANT_UUID);
    $job->handle(
        new MetaCloudWhatsAppDriver(),
        app(NotificationLogger::class)
    );

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $request->url() === 'https://graph.facebook.com/v20.0/109876543210/messages'
            && $data['messaging_product'] === 'whatsapp'
            && $data['to'] === '+584122722086'
            && $data['type'] === 'template'
            && $data['template']['name'] === 'order_confirmation_v1';
    });

    // Verificar persistencia del token wamid en notification_logs del inquilino
    DB::statement('SET search_path TO "' . TEST_NOTIF_SCHEMA . '", public;');
    $log = NotificationLog::where('order_id', $orderId)
        ->where('channel', 'whatsapp')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->recipient)->toBe('+584122722086')
        ->and($log->external_message_id)->toBe($expectedWamid)
        ->and($log->status)->toBe('sent');
});

it('configura retroceso exponencial y propaga excepción ante fallo 503 de Meta Graph API sin registrar falso positivo (Flujo 4a)', function () {
    $orderId = prepareNotificationTestSchema();

    config([
        'services.whatsapp.api_version'     => 'v20.0',
        'services.whatsapp.phone_number_id' => '109876543210',
        'services.whatsapp.access_token'    => 'EAAB_MOCK_META_TOKEN',
        'services.whatsapp.template_name'   => 'order_confirmation_v1',
        'services.whatsapp.template_lang'   => 'es',
    ]);

    Http::fake([
        'https://graph.facebook.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
    ]);

    config(['services.whatsapp.driver' => 'meta']);
    $job = new SendWhatsAppConfirmationJob($orderId, TEST_NOTIF_TENANT_UUID);

    expect($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([30, 60, 120]);

    expect(fn () => $job->handle(
        new MetaCloudWhatsAppDriver(),
        app(NotificationLogger::class)
    ))->toThrow(RuntimeException::class, 'Meta Graph API error (503)');

    // Confirmar que no se registró un envío exitoso falso en notification_logs
    DB::statement('SET search_path TO "' . TEST_NOTIF_SCHEMA . '", public;');
    $count = NotificationLog::where('order_id', $orderId)
        ->where('channel', 'whatsapp')
        ->count();

    expect($count)->toBe(0);
});