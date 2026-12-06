<?php

declare(strict_types=1);

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Events\Commerce\OrderCreatedEvent;
use App\Jobs\Commerce\SendOrderCreatedCustomerWhatsAppJob;
use App\Jobs\Commerce\SendOrderCreatedMerchantWhatsAppJob;
use App\Jobs\Commerce\SendWhatsAppConfirmationJob;
use App\Models\Order;
use App\Services\Commerce\NotificationLogger;
use App\Services\Commerce\Notifications\Drivers\EvolutionApiWhatsAppDriver;
use App\Services\Commerce\Notifications\Drivers\MetaCloudWhatsAppDriver;
use App\Services\Commerce\Notifications\WhatsAppProviderFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

const TEST_TENANT_UUID_WA = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA_WA = 'tenant_' . TEST_TENANT_UUID_WA;

it('resuelve dinámicamente el driver de WhatsApp mediante WhatsAppProviderFactory (RN-E08-03)', function (): void {
    $factory = app(WhatsAppProviderFactory::class);

    config(['services.whatsapp.driver' => 'evolution']);
    $evolutionDriver = $factory->make();
    expect($evolutionDriver)->toBeInstanceOf(EvolutionApiWhatsAppDriver::class)
        ->and($evolutionDriver->getDriverName())->toBe('evolution');

    config(['services.whatsapp.driver' => 'meta']);
    $metaDriver = $factory->make();
    expect($metaDriver)->toBeInstanceOf(MetaCloudWhatsAppDriver::class)
        ->and($metaDriver->getDriverName())->toBe('meta');
});

it('normaliza teléfonos locales venezolanos e internacionales al estándar E.164', function (): void {
    $driver = new EvolutionApiWhatsAppDriver();

    expect($driver->normalizeToE164('04122722086'))->toBe('+584122722086')
        ->and($driver->normalizeToE164('584122722086'))->toBe('+584122722086')
        ->and($driver->normalizeToE164('+58 412-2722086'))->toBe('+584122722086');
});

it('encola notificaciones para comprador y comerciante al disparar OrderCreatedEvent (RN-E08-03.1)', function (): void {
    Queue::fake();

    $orderId = (string) Str::uuid();

    OrderCreatedEvent::dispatch($orderId, TEST_TENANT_UUID_WA);

    Queue::assertPushedOn('notifications', SendOrderCreatedCustomerWhatsAppJob::class);
    Queue::assertPushedOn('notifications', SendOrderCreatedMerchantWhatsAppJob::class);
});

it('ejecuta envío mediante EvolutionApiWhatsAppDriver y registra trazabilidad en notification_logs sobre tenant sandbox aislado (RN-E08-03.2)', function (): void {
    config([
        'services.whatsapp.driver' => 'evolution',
        'services.whatsapp.evolution.base_url' => 'http://evolution_api:8080',
        'services.whatsapp.evolution.api_key' => 'TestKey2026!',
        'services.whatsapp.evolution.instance' => 'vitrina_mall_main',
    ]);

    Http::fake([
        'http://evolution_api:8080/message/sendText/vitrina_mall_main' => Http::response([
            'key' => [
                'remoteJid' => '584122722086@s.whatsapp.net',
                'fromMe' => true,
                'id' => 'BAE5EVO9988776655',
            ],
            'status' => 'PENDING',
        ], 201),
    ]);

    DB::statement('DROP SCHEMA IF EXISTS "' . TEST_SCHEMA_WA . '" CASCADE;');
    DB::statement('CREATE SCHEMA "' . TEST_SCHEMA_WA . '";');
    DB::statement('SET search_path TO "' . TEST_SCHEMA_WA . '", public;');

    Artisan::call('migrate', [
        '--path' => 'database/migrations/tenant',
        '--force' => true,
    ]);

    $communityId = DB::table('tenancy.communities')->value('id');
    if (! $communityId) {
        $communityId = DB::table('tenancy.communities')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Comunidad Sandbox WA',
            'slug' => 'comunidad-sandbox-wa',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    DB::table('tenancy.tenants')->updateOrInsert(
        ['uuid' => TEST_TENANT_UUID_WA],
        [
            'community_id' => $communityId,
            'name' => 'Sandbox Test Store',
            'slug' => 'sandbox-test-store',
            'status' => 'active',
            'settings' => json_encode(['contact' => ['whatsapp_phone' => '+584122722086']]),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]
    );

    $orderId = (string) Str::uuid();

    try {
        DB::statement('SET search_path TO "' . TEST_SCHEMA_WA . '", public;');

        Order::create([
            'id' => $orderId,
            'order_number' => 'VM-TEST-EVO01',
            'status' => 'pending',
            'payment_method' => 'pago_movil',
            'payment_tier' => 'single',
            'subtotal' => '50.0000',
            'discount_amount' => '0.0000',
            'tax_amount' => '8.0000',
            'grand_total' => '58.0000',
            'currency' => 'USD',
            'customer_name' => 'José Vicente Prueba',
            'customer_email' => 'malavemjv@gmail.com',
            'customer_phone' => '04122722086',
        ]);

        $provider = app(WhatsAppProviderInterface::class);
        $logger = app(NotificationLogger::class);

        (new SendOrderCreatedCustomerWhatsAppJob($orderId, TEST_TENANT_UUID_WA))->handle($provider, $logger);
        (new SendOrderCreatedMerchantWhatsAppJob($orderId, TEST_TENANT_UUID_WA))->handle($provider, $logger);
        (new SendWhatsAppConfirmationJob($orderId, TEST_TENANT_UUID_WA))->handle($provider, $logger);

        DB::statement('SET search_path TO "' . TEST_SCHEMA_WA . '", public;');
        $logs = DB::table('notification_logs')->where('order_id', $orderId)->get();

        expect($logs)->toHaveCount(3)
            ->and($logs->pluck('external_message_id')->unique()->all())->toBe(['BAE5EVO9988776655'])
            ->and($logs->pluck('channel')->all())->toContain('whatsapp', 'whatsapp_merchant');
    } finally {
        DB::statement('SET search_path TO public;');
        DB::statement('DROP SCHEMA IF EXISTS "' . TEST_SCHEMA_WA . '" CASCADE;');
        DB::table('tenancy.tenants')->where('uuid', TEST_TENANT_UUID_WA)->delete();
    }
});