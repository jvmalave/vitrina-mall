<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Jobs\Commerce\SendOrderCreatedCustomerWhatsAppJob;
use App\Jobs\Commerce\SendOrderCreatedMerchantWhatsAppJob;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Tenant\BcvExchangeRateService;
use App\Services\Tenant\TenantSettingsService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Pruebas de Integración: Gobernanza Central de Tasa Oficial BCV (Fecha Valor)
 * y Checkout Multimoneda (USD -> VES / Bs.) con precisión BCMath.
 */
beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake([
        SendOrderCreatedCustomerWhatsAppJob::class,
        SendOrderCreatedMerchantWhatsAppJob::class,
    ]);

    $this->tenantUuid = (string) Str::uuid();
    $this->schemaName = "tenant_{$this->tenantUuid}";
    $this->domain = "bcv-test-{$this->tenantUuid}.elencantado.mall.local";
    $communitySlug = 'comunidad-bcv-' . Str::lower(Str::random(6));

    // 1. Asegurar comunidad (con columna domain obligatoria) y plan base en el esquema central tenancy
    $this->communityId = DB::table('tenancy.communities')->insertGetId([
        'uuid'       => (string) Str::uuid(),
        'name'       => 'Comunidad BCV Test',
        'slug'       => $communitySlug,
        'domain'     => "{$communitySlug}.mall.local",
        'status'     => 'active',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::table('tenancy.plans')->updateOrInsert(
        ['level' => 2],
        [
            'name'               => 'Plan Crecimiento',
            'slug'               => 'crecimiento',
            'monthly_price'      => '12.0000',
            'max_products'       => 200,
            'commission_rate'    => '0.00',
            'has_academy_access' => true,
            'is_active'          => true,
            'created_at'         => now('UTC'),
            'updated_at'         => now('UTC'),
        ]
    );

    // 2. Registrar tenant de prueba con Plan Crecimiento (Pago Móvil + Stripe habilitados)
    $this->tenantId = DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => $this->tenantUuid,
        'community_id' => $this->communityId,
        'name'         => 'Tienda BCV Multimoneda',
        'slug'         => 'tienda-bcv-' . Str::lower(Str::random(5)),
        'tax_id'       => 'J-40998877-1',
        'status'       => 'active',
        'settings'     => json_encode([
            'contact' => [
                'email'          => 'pagos@tiendabcv.mall.local',
                'whatsapp_phone' => '+584141234567',
                'address'        => 'El Encantado, Caracas',
            ],
            'branding' => [
                'primary_color'   => '#0F172A',
                'secondary_color' => '#3B82F6',
                'logo_url'        => null,
            ],
            'financial' => [
                'currency' => 'USD',
                'tax_rate' => '16.00', 'prices_include_tax' => false,
            ],
            'payment_methods' => [
                'pago_movil' => [
                    'enabled'      => true,
                    'bank_code'    => '0134',
                    'bank_name'    => 'Banesco Banco Universal',
                    'phone_number' => '04141234567',
                    'id_number'    => 'J-40998877-1',
                ],
                'gateways' => [
                    'stripe' => [
                        'enabled'    => true,
                        'public_key' => 'pk_test_bcv',
                        'secret_key' => 'sk_test_bcv',
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE),
        'created_at'   => now('UTC'),
        'updated_at'   => now('UTC'),
    ]);

    DB::table('tenancy.domains')->insert([
        'tenant_id'  => $this->tenantId,
        'domain'     => $this->domain,
        'is_primary' => true,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::table('tenancy.subscriptions')->insert([
        'tenant_id'              => $this->tenantId,
        'plan_level'             => 2,
        'plan_price'             => '79.0000',
        'status'                 => 'active',
        'current_period_ends_at' => now('UTC')->addDays(30),
        'grace_period_ends_at'   => now('UTC')->addDays(35),
        'created_at'             => now('UTC'),
        'updated_at'             => now('UTC'),
    ]);

    // 3. Aprovisionar esquema aislado tenant_{uuid} mediante Artisan migrate
    DB::statement("CREATE SCHEMA IF NOT EXISTS \"{$this->schemaName}\";");
    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");
    Artisan::call('migrate', [
        '--path'  => 'database/migrations/tenant',
        '--force' => true,
    ]);

    try {
        Redis::del("tenant_domain:{$this->domain}");
    } catch (\Throwable) {
        // Ignorar si Redis está desconectado
    }

    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");
});

afterEach(function (): void {
    Carbon::setTestNow();
    DB::statement('SET search_path TO public;');
    DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE;");
    DB::table('tenancy.tenants')->where('uuid', $this->tenantUuid)->delete();
    if (! empty($this->communityId)) {
        DB::table('tenancy.communities')->where('id', $this->communityId)->delete();
    }
    try {
        Redis::del("tenant_domain:{$this->domain}");
    } catch (\Throwable) {
        // Ignorar
    }
});

it('resuelve la tasa oficial BCV vigente respetando la Fecha Valor bancaria en fin de semana y lunes y registra auditoria WORM', function (): void {
    /** @var BcvExchangeRateService $bcvService */
    $bcvService = app(BcvExchangeRateService::class);

    // Registrar tasa del jueves 12/11/2026 con Fecha Valor viernes 13/11/2026
    $bcvService->upsertRate(
        rateVes: '910.5000',
        operationDate: '2026-11-12',
        valueDate: '2026-11-13',
        source: 'BCV_JUEVES'
    );

    // Registrar tasa publicada el viernes 13/11/2026 a las 18:00 con Fecha Valor lunes 16/11/2026
    $bcvService->upsertRate(
        rateVes: '914.0218',
        operationDate: '2026-11-13',
        valueDate: '2026-11-16',
        source: 'BCV_VIERNES_SMC'
    );

    // Consultar el domingo 15/11/2026: debe regir la tasa con value_date <= 2026-11-15 (910.5000)
    $sundayRate = $bcvService->getCurrentRate('2026-11-15');
    expect($sundayRate['rate_ves'])->toBe('910.5000')
        ->and($sundayRate['value_date'])->toBe('2026-11-13');

    // Consultar el lunes 16/11/2026: entra en vigor la tasa con value_date = 2026-11-16 (914.0218)
    $mondayRate = $bcvService->getCurrentRate('2026-11-16');
    expect($mondayRate['rate_ves'])->toBe('914.0218')
        ->and($mondayRate['rate_ves_formatted'])->toBe('914.02')
        ->and($mondayRate['value_date'])->toBe('2026-11-16');

    // Verificar registro en bitácora forense WORM (audit.trail_logs)
    $auditExists = DB::table('audit.trail_logs')
        ->where('action', 'BCV_EXCHANGE_RATE_SYNCED')
        ->where('entity_id', 'USD_VES:2026-11-16')
        ->exists();

    expect($auditExists)->toBeTrue();
});

it('extrae correctamente la tasa USD y la Fecha Valor del HTML oficial del BCV', function (): void {
    /** @var BcvExchangeRateService $bcvService */
    $bcvService = app(BcvExchangeRateService::class);

    $sampleHtml = <<<'HTML'
    <div id="dolar" class="recuadrotsmc">
        <div class="col-sm-6 col-xs-6 centrado"><strong> 914,02180000 </strong></div>
    </div>
    <div class="pull-right dinpro center">
        <span class="date-display-single" content="2026-11-16T00:00:00-04:00">Lunes, 16 Noviembre 2026</span>
        <span>Fecha Valor:</span>
        <span class="date-display-single" content="2026-11-16T00:00:00-04:00">Lunes, 16 Noviembre 2026</span>
    </div>
    HTML;

    $parsed = $bcvService->parseBcvHtml($sampleHtml);

    expect($parsed)->not->toBeNull()
        ->and($parsed['rate_ves'])->toBe('914.0218')
        ->and($parsed['value_date'])->toBe('2026-11-16');
});

it('expone la tasa oficial BCV vigente en la configuracion de tienda e impide que un comerciante la modifique', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-11-16 10:00:00', 'America/Caracas'));

    /** @var BcvExchangeRateService $bcvService */
    $bcvService = app(BcvExchangeRateService::class);
    $bcvService->upsertRate('914.0218', '2026-11-13', '2026-11-16', 'BCV_OFFICIAL');

    /** @var TenantSettingsService $settingsService */
    $settingsService = app(TenantSettingsService::class);

    $publicSettings = $settingsService->getPublicSettingsByUuid($this->tenantUuid);
    expect($publicSettings)->not->toBeNull()
        ->and($publicSettings['financial']['exchange_rate']['rate_ves'])->toBe('914.0218')
        ->and($publicSettings['financial']['exchange_rate']['value_date'])->toBe('2026-11-16')
        ->and($publicSettings['payment_methods']['pago_movil']['bank_code'])->toBe('0134')
        ->and($publicSettings['payment_methods']['pago_movil']['phone_number'])->toBe('04141234567');

    // Intentar inyectar una tasa arbitraria desde la actualización administrativa de la tienda
    $updated = $settingsService->updateAdminSettings($this->tenantUuid, [
        'name'      => 'Tienda BCV Multimoneda',
        'tax_id'    => 'J-40998877-1',
        'contact'   => [
            'email'          => 'pagos@tiendabcv.mall.local',
            'whatsapp_phone' => '+584141234567',
            'address'        => 'El Encantado, Caracas',
        ],
        'branding'  => [
            'primary_color'   => '#0F172A',
            'secondary_color' => '#3B82F6',
            'logo_url'        => null,
        ],
        'financial' => [
            'currency'      => 'USD',
            'tax_rate'      => 16.00,
            'exchange_rate' => ['rate_ves' => '50.0000'], // Intento de alteración local
        ],
        'payment_methods' => [
            'pago_movil' => [
                'enabled'      => true,
                'bank_code'    => '0134',
                'bank_name'    => 'Banesco Banco Universal',
                'phone_number' => '04141234567',
                'id_number'    => 'J-40998877-1',
            ],
        ],
    ]);

    expect($updated['financial']['exchange_rate']['rate_ves'])->toBe('914.0218');
});

it('calcula con BCMath el monto exacto en Bolivares (Bs.) para Pago Movil en el Checkout y rechaza discrepancias', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-11-16 14:00:00', 'America/Caracas'));

    /** @var BcvExchangeRateService $bcvService */
    $bcvService = app(BcvExchangeRateService::class);
    $bcvService->upsertRate('914.0218', '2026-11-13', '2026-11-16', 'BCV_OFFICIAL');

    // Crear producto de $20.00 USD -> con IVA 16% el grand_total es $23.2000 USD
    // En Bolívares a tasa 914.0218: 23.2000 * 914.0218 = 21205.30576 -> Bs. 21205.31
    $category = Category::create([
        'name' => 'Confitería Venezolana',
        'slug' => 'confiteria-venezolana',
    ]);

    $product = Product::create([
        'id'          => (string) Str::uuid(),
        'category_id' => $category->id,
        'name'        => 'Caja Degustación Dulces Criollos',
        'slug'        => 'caja-degustacion-dulces-criollos',
        'base_price'  => '20.0000',
        'status'      => 'active',
    ]);

    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'sku'        => 'CONF-CAJA-001',
        'price'      => '20.0000',
        'stock'      => 15,
    ]);

    $expectedVes = $bcvService->convertUsdToVes('23.2000', '914.0218', 2);
    expect($expectedVes)->toBe('21205.31');

    // 1. Intento con monto en Bolívares incorrecto (ej. Bs. 19000.00) debe ser rechazado con HTTP 422
    $badResponse = $this->withHeaders([
        'X-Tenant-Domain' => $this->domain,
    ])->postJson('/api/v1/checkout/orders', [
        'payment_tier'   => 'pro',
        'payment_method' => 'pago_movil',
        'customer_name'  => 'José Vicente Malavé',
        'customer_email' => 'jvim@example.com',
        'customer_phone' => '+584121234567',
        'cart_items'     => [
            ['variant_id' => $variant->id, 'quantity' => 1],
        ],
        'pago_movil'     => [
            'bank_code'     => '0102',
            'id_number'     => 'V-15618001',
            'phone_number'  => '04121234567',
            'reference'     => '998877',
            'amount'        => 19000.00,
            'currency'      => 'VES',
            'payment_date'  => '2026-11-16',
            'receipt_image' => UploadedFile::fake()->image('capture_err.jpg', 600, 800),
        ],
    ]);

    $badResponse->assertStatus(422)
        ->assertJsonValidationErrors(['pago_movil.amount']);

    // 2. Re-conmutar search_path tras el ciclo terminate() del middleware y enviar monto exacto (Bs. 21205.31)
    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    $okResponse = $this->withHeaders([
        'X-Tenant-Domain' => $this->domain,
    ])->postJson('/api/v1/checkout/orders', [
        'payment_tier'   => 'pro',
        'payment_method' => 'pago_movil',
        'customer_name'  => 'José Vicente Malavé',
        'customer_email' => 'jvim@example.com',
        'customer_phone' => '+584121234567',
        'cart_items'     => [
            ['variant_id' => $variant->id, 'quantity' => 1],
        ],
        'pago_movil'     => [
            'bank_code'     => '0102',
            'id_number'     => 'V-15618001',
            'phone_number'  => '04121234567',
            'reference'     => '554433',
            'amount'        => 21205.31,
            'currency'      => 'VES',
            'payment_date'  => '2026-11-16',
            'receipt_image' => UploadedFile::fake()->image('capture_ok.jpg', 600, 800),
        ],
    ]);

    $okResponse->assertStatus(201)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.grand_total', '23.20')
        ->assertJsonPath('data.payment_method', 'pago_movil')
        ->assertJsonPath('data.payment_session.metadata.amount_usd', '23.20')
        ->assertJsonPath('data.payment_session.metadata.amount_ves', '21205.31')
        ->assertJsonPath('data.payment_session.metadata.exchange_rate_ves', '914.0218')
        ->assertJsonPath('data.payment_session.metadata.value_date', '2026-11-16');
});
