<?php

declare(strict_types=1);

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\DTOs\WhatsAppDeliveryResultDTO;
use App\Jobs\Commerce\SendPrivateMessageCustomerJob;
use App\Jobs\Commerce\SendPrivateMessageMerchantJob;
use App\Mail\Commerce\PrivateMessageReceivedMail;
use App\Models\Order;
use App\Models\PrivateConversation;
use App\Models\PrivateMessage;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\QuickReplyTemplate;
use App\Services\Commerce\PrivateMessageNotificationService;
use App\Services\Notifications\WebPushService;
use App\Services\Security\RouteThresholdResolver;
use App\Services\Tenancy\TenantMigratorService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Emite un JWT firmado con el guard real `api` para validar criptográficamente
 * las cookies HttpOnly vitrina_customer_jwt y vitrina_admin_jwt sin mocks de autenticación.
 */
if (! function_exists('issuePmTestJwt')) {
    function issuePmTestJwt(string $sub, string $role, ?string $tenantUuid = null): string
    {
        $claims = [
            'sub'  => $sub,
            'role' => $role,
        ];

        if ($tenantUuid !== null) {
            $claims['tenant_id'] = $tenantUuid;
        }

        $guard = auth()->guard('api');
        $payload = $guard->factory()->customClaims($claims)->make();

        return $guard->manager()->encode($payload)->get();
    }
}

beforeEach(function (): void {
    $migrator = app(TenantMigratorService::class);
    $suffix = Str::lower(Str::random(6));
    $now = now('UTC');

    $this->trackedConversationIds = [];

    // 1. Comunidad territorial aislada para la ejecución de la prueba
    $this->communitySlug = "comunidad-pm-{$suffix}";
    $this->communityDomain = "{$this->communitySlug}.mall.local";
    $this->communityId = DB::table('tenancy.communities')->insertGetId([
        'uuid'       => (string) Str::uuid(),
        'name'       => 'Comunidad Pruebas Mensajería Privada',
        'slug'       => $this->communitySlug,
        'domain'     => $this->communityDomain,
        'status'     => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // 2. Tenant A (Plan Crecimiento nivel 2) y Tenant B (Plan Emprendedor nivel 1)
    $this->tenantAUuid = (string) Str::uuid();
    $this->tenantASchema = "tenant_{$this->tenantAUuid}";
    $this->tenantASlug = "tienda-pma-{$suffix}";
    $this->tenantAHost = "{$this->tenantASlug}.{$this->communityDomain}";

    $this->tenantBUuid = (string) Str::uuid();
    $this->tenantBSchema = "tenant_{$this->tenantBUuid}";
    $this->tenantBSlug = "tienda-pmb-{$suffix}";
    $this->tenantBHost = "{$this->tenantBSlug}.{$this->communityDomain}";

    $tenantSpecs = [
        [
            'uuid'   => $this->tenantAUuid,
            'schema' => $this->tenantASchema,
            'slug'   => $this->tenantASlug,
            'host'   => $this->tenantAHost,
            'name'   => 'Calzados PM El Encantado',
            'level'  => 2,
            'phone'  => '+584121112233',
        ],
        [
            'uuid'   => $this->tenantBUuid,
            'schema' => $this->tenantBSchema,
            'slug'   => $this->tenantBSlug,
            'host'   => $this->tenantBHost,
            'name'   => 'Dulcería Emprendedora B',
            'level'  => 1,
            'phone'  => '+584149998877',
        ],
    ];

    $this->tenantIds = [];

    foreach ($tenantSpecs as $idx => $spec) {
        $migrator->createSchema($spec['schema']);
        $migrator->migrate($spec['schema']);

        $tenantId = DB::table('tenancy.tenants')->insertGetId([
            'uuid'         => $spec['uuid'],
            'community_id' => $this->communityId,
            'name'         => $spec['name'],
            'slug'         => $spec['slug'],
            'tax_id'       => 'J-40123456-7',
            'status'       => 'active',
            'settings'     => json_encode([
                'contact' => [
                    'email'          => "admin@{$spec['host']}",
                    'whatsapp_phone' => $spec['phone'],
                    'address'        => 'El Encantado, Caracas',
                ],
                'communications' => [
                    'public_qa_enabled'         => true,
                    'private_messaging_enabled' => $spec['level'] >= 2,
                    'ai_assistant_enabled'      => $spec['level'] >= 3,
                ],
            ], JSON_UNESCAPED_UNICODE),
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        $this->tenantIds[] = $tenantId;
        if ($idx === 0) {
            $this->tenantAId = $tenantId;
        } else {
            $this->tenantBId = $tenantId;
        }

        DB::table('tenancy.domains')->insert([
            'tenant_id'  => $tenantId,
            'domain'     => $spec['host'],
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('tenancy.subscriptions')->insert([
            'tenant_id'  => $tenantId,
            'plan_level' => $spec['level'],
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    // 3. Dos compradores globales en public.users (identidad SSO compartida)
    $this->customerAId = (string) Str::uuid();
    $this->customerBId = (string) Str::uuid();
    $this->customerAEmail = "maria.pm.{$suffix}@vecinos.test";
    $this->customerBEmail = "carlos.pm.{$suffix}@vecinos.test";

    DB::table('public.users')->insert([
        [
            'id'         => $this->customerAId,
            'name'       => 'María Eugenia Lobo',
            'email'      => $this->customerAEmail,
            'phone'      => '+584125556677',
            'password'   => Hash::make('Secret123!'),
            'role'       => 'customer',
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'id'         => $this->customerBId,
            'name'       => 'Carlos Ramírez',
            'email'      => $this->customerBEmail,
            'phone'      => '+584145551122',
            'password'   => Hash::make('Secret123!'),
            'role'       => 'customer',
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    $this->customerAJwt = issuePmTestJwt($this->customerAId, 'customer');
    $this->customerBJwt = issuePmTestJwt($this->customerBId, 'customer');

    // 4. Operadores (owner y staff), producto y pedidos en Tenant A
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));

    $this->ownerAId = (string) Str::uuid();
    $this->staffAId = (string) Str::uuid();

    DB::table('users')->insert([
        [
            'id'                   => $this->ownerAId,
            'name'                 => 'Dueño Tienda A',
            'email'                => "owner@{$this->tenantAHost}",
            'password'             => Hash::make('Owner123!'),
            'role'                 => 'owner',
            'is_active'            => true,
            'must_change_password' => false,
            'created_at'           => $now,
            'updated_at'           => $now,
        ],
        [
            'id'                   => $this->staffAId,
            'name'                 => 'Vendedor Staff A',
            'email'                => "staff@{$this->tenantAHost}",
            'password'             => Hash::make('Staff123!'),
            'role'                 => 'staff',
            'is_active'            => true,
            'must_change_password' => false,
            'created_at'           => $now,
            'updated_at'           => $now,
        ],
    ]);

    $this->productA = Product::create([
        'name'            => 'Calzado Runner Alpha',
        'slug'            => "calzado-runner-{$suffix}",
        'description'     => 'Calzado liviano de alto rendimiento.',
        'base_price'      => '65.0000',
        'base_cost_price' => '35.0000',
        'is_active'       => true,
    ]);

    $this->orderCustomerA = Order::create([
        'user_id'        => $this->customerAId,
        'order_number'   => 'VM-A-' . strtoupper($suffix),
        'status'         => 'paid',
        'payment_method' => 'pago_movil',
        'payment_tier'   => 'single',
        'subtotal'       => '65.0000',
        'discount_amount'=> '0.0000',
        'tax_amount'     => '0.0000',
        'grand_total'    => '65.0000',
        'currency'       => 'USD',
        'customer_name'  => 'María Eugenia Lobo',
        'customer_email' => $this->customerAEmail,
        'customer_phone' => '+584125556677',
    ]);

    $this->orderCustomerB = Order::create([
        'user_id'        => $this->customerBId,
        'order_number'   => 'VM-B-' . strtoupper($suffix),
        'status'         => 'pending',
        'payment_method' => 'cash_usd',
        'payment_tier'   => 'single',
        'subtotal'       => '40.0000',
        'discount_amount'=> '0.0000',
        'tax_amount'     => '0.0000',
        'grand_total'    => '40.0000',
        'currency'       => 'USD',
        'customer_name'  => 'Carlos Ramírez',
        'customer_email' => $this->customerBEmail,
        'customer_phone' => '+584145551122',
    ]);

    // 5. Operador y producto en Tenant B
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantBSchema));

    $this->ownerBId = (string) Str::uuid();
    DB::table('users')->insert([
        'id'                   => $this->ownerBId,
        'name'                 => 'Dueño Tienda B',
        'email'                => "owner@{$this->tenantBHost}",
        'password'             => Hash::make('Owner123!'),
        'role'                 => 'owner',
        'is_active'            => true,
        'must_change_password' => false,
        'created_at'           => $now,
        'updated_at'           => $now,
    ]);

    $this->productB = Product::create([
        'name'            => 'Torta Tres Leches Artesanal',
        'slug'            => "torta-artesanal-{$suffix}",
        'description'     => 'Elaborada bajo pedido.',
        'base_price'      => '18.0000',
        'base_cost_price' => '9.0000',
        'is_active'       => true,
    ]);

    DB::statement('SET search_path TO public;');

    $this->ownerAJwt = issuePmTestJwt($this->ownerAId, 'owner', $this->tenantAUuid);
    $this->staffAJwt = issuePmTestJwt($this->staffAId, 'staff', $this->tenantAUuid);
    $this->ownerBJwt = issuePmTestJwt($this->ownerBId, 'owner', $this->tenantBUuid);

    Redis::del("rate_limit:{$this->tenantAUuid}:127.0.0.1");
    Redis::del("rate_limit:{$this->tenantBUuid}:127.0.0.1");
    Redis::del("tenant_domain:{$this->tenantAHost}");
    Redis::del("tenant_domain:{$this->tenantBHost}");
});

afterEach(function (): void {
    DB::statement('SET search_path TO public;');

    // Limpiar claves de cooldown Redis registradas durante los escenarios
    $notifSvc = app(PrivateMessageNotificationService::class);
    foreach ($this->trackedConversationIds as $convId) {
        $notifSvc->clearCooldown($this->tenantAUuid, $convId, PrivateMessageNotificationService::RECIPIENT_MERCHANT);
        $notifSvc->clearCooldown($this->tenantAUuid, $convId, PrivateMessageNotificationService::RECIPIENT_CUSTOMER);
        $notifSvc->clearCooldown($this->tenantBUuid, $convId, PrivateMessageNotificationService::RECIPIENT_MERCHANT);
        $notifSvc->clearCooldown($this->tenantBUuid, $convId, PrivateMessageNotificationService::RECIPIENT_CUSTOMER);
    }

    // Limpiar archivos físicos privados generados por pruebas de adjuntos
    Storage::disk('local')->deleteDirectory("tenants/{$this->tenantAUuid}");
    Storage::disk('local')->deleteDirectory("tenants/{$this->tenantBUuid}");

    $migrator = app(TenantMigratorService::class);
    $migrator->dropSchema($this->tenantASchema);
    $migrator->dropSchema($this->tenantBSchema);

    if (! empty($this->tenantIds)) {
        DB::table('tenancy.domains')->whereIn('tenant_id', $this->tenantIds)->delete();
        DB::table('tenancy.subscriptions')->whereIn('tenant_id', $this->tenantIds)->delete();
        DB::table('tenancy.tenants')->whereIn('id', $this->tenantIds)->delete();
    }

    DB::table('tenancy.communities')->where('id', $this->communityId)->delete();
    DB::table('public.users')->whereIn('id', [$this->customerAId, $this->customerBId])->delete();

    Redis::del("rate_limit:{$this->tenantAUuid}:127.0.0.1");
    Redis::del("rate_limit:{$this->tenantBUuid}:127.0.0.1");
    Redis::del("tenant_domain:{$this->tenantAHost}");
    Redis::del("tenant_domain:{$this->tenantBHost}");
});

it('escenario 1: bloquea mensajería privada y respuestas rápidas en Plan Emprendedor y respeta la doble compuerta en Plan Crecimiento', function (): void {
    Queue::fake();

    // 1. Tienda B (Plan Emprendedor - nivel 1): bloqueada con HTTP 403 en endpoints de Etapa 2
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->getJson('/api/v1/conversations')
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productB->id,
            'body'         => '¿Hacen entregas mañana?',
        ])
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerBJwt)
        ->getJson('/api/v1/admin/conversations')
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerBJwt)
        ->getJson('/api/v1/admin/quick-replies')
        ->assertStatus(403);

    // El resumen del badge en App Shell siempre responde 200 sin 403 en Plan Emprendedor
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerBJwt)
        ->getJson('/api/v1/admin/conversations/unread-summary')
        ->assertStatus(200)
        ->assertJsonPath('data.unread_conversations_count', 0);

    // 2. Tienda A (Plan Crecimiento): crea un hilo estando activa y luego pausa private_messaging_enabled
    $startRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->id,
            'body'         => 'Consulta antes de pausar el canal privado.',
        ]);

    $startRes->assertStatus(201);
    $convId = (string) $startRes->json('data.conversation.id');
    $this->trackedConversationIds[] = $convId;

    // Owner pausa la mensajería privada desde ajustes
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->putJson('/api/v1/admin/settings', [
            'name'    => 'Calzados PM El Encantado',
            'tax_id'  => 'J-40123456-7',
            'contact' => [
                'email'          => "admin@{$this->tenantAHost}",
                'whatsapp_phone' => '+584121112233',
                'address'        => 'El Encantado, Caracas',
            ],
            'branding' => [
                'primary_color'   => '#0F172A',
                'secondary_color' => '#3B82F6',
            ],
            'financial' => [
                'currency' => 'USD',
                'tax_rate' => 16.00,
            ],
            'payment_methods' => [
                'pago_movil' => [
                    'enabled'      => true,
                    'bank_code'    => '0102',
                    'phone_number' => '+584121112233',
                    'id_number'    => 'J-40123456-7',
                ],
            ],
            'communications' => [
                'public_qa_enabled'         => true,
                'private_messaging_enabled' => false,
            ],
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.communications.private_messaging', false);

    // Nuevas escrituras del comprador quedan bloqueadas con HTTP 403
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'general',
            'body'         => 'Intento con canal privado pausado.',
        ])
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", [
            'body' => 'Intento de réplica con canal pausado.',
        ])
        ->assertStatus(403);

    // El histórico sigue siendo legible tanto por el comprador como por el backoffice
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->getJson('/api/v1/conversations')
        ->assertStatus(200)
        ->assertJsonPath('capabilities.private_messaging_enabled', false)
        ->assertJsonCount(1, 'data');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson('/api/v1/admin/conversations')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data');
});

it('escenario 2: crea hilos contextuales (producto y pedido), congela snapshot inmutable, sanitiza XSS y aplica regla antifragmentación', function (): void {
    Queue::fake();

    // 1. Primer mensaje sobre producto con carga XSS
    $firstRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->slug,
            'body'         => '  <script>alert("xss")</script>¿Tienen talla 41   para hoy?  ',
        ]);

    $firstRes->assertStatus(201)
        ->assertJsonPath('data.is_new_conversation', true)
        ->assertJsonPath('data.conversation.context_type', 'product')
        ->assertJsonPath('data.conversation.context_snapshot.title', 'Calzado Runner Alpha')
        ->assertJsonPath('data.conversation.unread_merchant_count', 1)
        ->assertJsonPath('data.message.sender_display_name', 'María L.')
        ->assertJsonPath('data.message.body', 'alert("xss")¿Tienen talla 41 para hoy?');

    $productConvId = (string) $firstRes->json('data.conversation.id');
    $this->trackedConversationIds[] = $productConvId;
    expect($firstRes->json('data.message.body'))->not->toContain('<script>');

    // 2. Segundo envío desde la misma ficha de producto: reutiliza el hilo abierto (antifragmentación)
    $secondRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->id,
            'body'         => 'También quisiera saber si aceptan Pago Móvil.',
        ]);

    $secondRes->assertStatus(201)
        ->assertJsonPath('data.is_new_conversation', false)
        ->assertJsonPath('data.conversation.id', $productConvId)
        ->assertJsonPath('data.conversation.unread_merchant_count', 2);

    // 3. Hilo contextual separado sobre un pedido propio del comprador
    $orderRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'order',
            'order_id'     => $this->orderCustomerA->id,
            'body'         => '¿A qué hora despachan mi pedido?',
        ]);

    $orderRes->assertStatus(201)
        ->assertJsonPath('data.is_new_conversation', true)
        ->assertJsonPath('data.conversation.context_type', 'order')
        ->assertJsonPath('data.conversation.context_snapshot.order_number', $this->orderCustomerA->order_number);

    $this->trackedConversationIds[] = (string) $orderRes->json('data.conversation.id');

    // En BD deben existir exactamente 2 hilos abiertos (producto + pedido), no 3
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $totalConversations = PrivateConversation::query()->count();
    DB::statement('SET search_path TO public;');

    expect($totalConversations)->toBe(2);
});

it('escenario 3: aplica protección anti-IDOR estricta sobre hilos, pedidos y descarga de adjuntos privados', function (): void {
    Queue::fake();

    // 1. Visitante no autenticado recibe 401 CUSTOMER_AUTH_REQUIRED
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->getJson('/api/v1/conversations')
        ->assertStatus(401)
        ->assertJsonPath('code', 'CUSTOMER_AUTH_REQUIRED');

    // 2. María crea una conversación con imagen adjunta
    $img = UploadedFile::fake()->image('privada.png', 180, 180);
    $startRes = $this->withHeaders([
        'X-Tenant-Domain' => $this->tenantAHost,
        'Accept'          => 'application/json',
    ])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->post('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->id,
            'body'         => 'Te envío foto de referencia.',
            'attachment'   => $img,
        ]);

    $startRes->assertStatus(201);
    $convAId = (string) $startRes->json('data.conversation.id');
    $msgAId = (string) $startRes->json('data.message.id');
    $this->trackedConversationIds[] = $convAId;

    // 3. Carlos (segundo comprador) NO puede ver, leer, responder, marcar ni descargar adjunto del hilo de María
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerBJwt)
        ->getJson('/api/v1/conversations')
        ->assertStatus(200)
        ->assertJsonCount(0, 'data');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerBJwt)
        ->getJson("/api/v1/conversations/{$convAId}/messages")
        ->assertStatus(404);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerBJwt)
        ->postJson("/api/v1/conversations/{$convAId}/messages", ['body' => 'Intento IDOR'])
        ->assertStatus(404);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerBJwt)
        ->patchJson("/api/v1/conversations/{$convAId}/read")
        ->assertStatus(404);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerBJwt)
        ->get("/api/v1/conversations/{$convAId}/messages/{$msgAId}/attachment")
        ->assertStatus(404);

    // 4. María NO puede iniciar un hilo vinculando el pedido de Carlos (HTTP 403)
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'order',
            'order_id'     => $this->orderCustomerB->id,
            'body'         => 'Intento acceder a pedido ajeno.',
        ])
        ->assertStatus(403);
});

it('escenario 4: almacena adjunto de imagen privado en WebP (máx 3 MB), entrega por streaming autenticado y rechaza archivos inválidos', function (): void {
    Queue::fake();

    // 1. Mensaje completamente vacío (sin texto ni imagen) rechazado con HTTP 422
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'general',
            'body'         => '   ',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['body']);

    // 2. Archivo mayor a 3 MB (3200 KB) rechazado con HTTP 422
    $oversizedFile = UploadedFile::fake()->create('demasiado_grande.png', 3200, 'image/png');
    $this->withHeaders([
        'X-Tenant-Domain' => $this->tenantAHost,
        'Accept'          => 'application/json',
    ])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->post('/api/v1/conversations/start', [
            'context_type' => 'general',
            'body'         => 'Adjunto sobredimensionado',
            'attachment'   => $oversizedFile,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attachment']);

    // 3. Archivo no permitido (texto plano) rechazado con HTTP 422
    $invalidFile = UploadedFile::fake()->create('script.txt', 10, 'text/plain');
    $this->withHeaders([
        'X-Tenant-Domain' => $this->tenantAHost,
        'Accept'          => 'application/json',
    ])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->post('/api/v1/conversations/start', [
            'context_type' => 'general',
            'body'         => 'Adjunto inválido',
            'attachment'   => $invalidFile,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attachment']);

    // 4. Envío válido solo con imagen PNG -> re-codificada a WebP en disco privado `local`
    $validPng = UploadedFile::fake()->image('modelo.png', 320, 240);
    $okRes = $this->withHeaders([
        'X-Tenant-Domain' => $this->tenantAHost,
        'Accept'          => 'application/json',
    ])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->post('/api/v1/conversations/start', [
            'context_type' => 'general',
            'attachment'   => $validPng,
        ]);

    $okRes->assertStatus(201)
        ->assertJsonPath('data.message.has_attachment', true)
        ->assertJsonPath('data.message.attachment_mime', 'image/webp')
        ->assertJsonPath('data.conversation.last_message_preview', 'Imagen adjunta');

    $convId = (string) $okRes->json('data.conversation.id');
    $msgId = (string) $okRes->json('data.message.id');
    $this->trackedConversationIds[] = $convId;

    // Verificar persistencia física en disco privado `local` (nunca en `public`)
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $storedPath = (string) PrivateMessage::query()->findOrFail($msgId)->attachment_path;
    DB::statement('SET search_path TO public;');

    expect($storedPath)->toStartWith("tenants/{$this->tenantAUuid}/communications/{$convId}/")
        ->and($storedPath)->toEndWith('.webp');
    expect(Storage::disk('local')->exists($storedPath))->toBeTrue();
    expect(Storage::disk('public')->exists($storedPath))->toBeFalse();

    // 5. Streaming autenticado válido para compradora propietaria y para comercio (encabezado WebP RIFF)
    $customerStream = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->get("/api/v1/conversations/{$convId}/messages/{$msgId}/attachment");

    $customerStream->assertStatus(200)
        ->assertHeader('Content-Type', 'image/webp');
    $customerBytes = $customerStream->streamedContent();
    expect(substr($customerBytes, 0, 4))->toBe('RIFF')
        ->and(substr($customerBytes, 8, 4))->toBe('WEBP');

    $adminStream = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->get("/api/v1/admin/conversations/{$convId}/messages/{$msgId}/attachment");

    $adminStream->assertStatus(200)
        ->assertHeader('Content-Type', 'image/webp');
});

it('escenario 5: gestiona catálogo configurable de respuestas rápidas y aplica segregación RBAC entre owner y staff', function (): void {
    Queue::fake();

    // 1. Primera lectura inicializa automáticamente las 4 plantillas semilla editables (permitido a staff)
    $staffList = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->getJson('/api/v1/admin/quick-replies');

    $staffList->assertStatus(200)
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('meta.max_allowed', 20);

    // 2. Staff NO puede crear, editar ni eliminar plantillas (HTTP 403)
    $firstStarterId = (string) $staffList->json('data.0.id');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->postJson('/api/v1/admin/quick-replies', [
            'title'         => 'Horario especial',
            'body'          => 'Atendemos hasta las 7 PM.',
            'channel_scope' => 'all',
        ])
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->putJson("/api/v1/admin/quick-replies/{$firstStarterId}", ['title' => 'Editada por staff'])
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->deleteJson("/api/v1/admin/quick-replies/{$firstStarterId}")
        ->assertStatus(403);

    // 3. Owner crea, edita y elimina (borrado lógico) una plantilla personalizada con sanitización anti-XSS
    $createdRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->postJson('/api/v1/admin/quick-replies', [
            'title'         => '<b>Tallas disponibles</b>',
            'body'          => '<script>x()</script>Manejamos tallas del 36 al 44.',
            'channel_scope' => 'private_chat',
        ]);

    $createdRes->assertStatus(201)
        ->assertJsonPath('data.title', 'Tallas disponibles')
        ->assertJsonPath('data.channel_scope', 'private_chat');
    expect($createdRes->json('data.body'))->not->toContain('<script>');

    $customId = (string) $createdRes->json('data.id');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->putJson("/api/v1/admin/quick-replies/{$customId}", [
            'title' => 'Guía de tallas',
            'body'  => 'Manejamos tallas del 35 al 45 con cambio sin costo.',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.title', 'Guía de tallas');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->deleteJson("/api/v1/admin/quick-replies/{$customId}")
        ->assertStatus(200);

    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $deletedTpl = QuickReplyTemplate::withTrashed()->find($customId);
    DB::statement('SET search_path TO public;');
    expect($deletedTpl)->not->toBeNull()->and($deletedTpl->deleted_at)->not->toBeNull();

    // 4. RBAC sobre conversaciones: staff SÍ puede responder (201), pero NO puede resolver ni archivar (403)
    $startRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->id,
            'body'         => '¿Tienen color azul marino?',
        ]);
    $convId = (string) $startRes->json('data.conversation.id');
    $this->trackedConversationIds[] = $convId;

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->postJson("/api/v1/admin/conversations/{$convId}/messages", [
            'body' => '¡Hola! Sí tenemos azul marino disponible.',
        ])
        ->assertStatus(201);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->patchJson("/api/v1/admin/conversations/{$convId}/status", ['status' => 'resolved'])
        ->assertStatus(403);

    // Owner sí puede resolver y archivar; un hilo archivado bloquea nuevas respuestas del comercio (422)
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->patchJson("/api/v1/admin/conversations/{$convId}/status", ['status' => 'archived'])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'archived');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->postJson("/api/v1/admin/conversations/{$convId}/messages", [
            'body' => 'Respuesta sobre hilo archivado.',
        ])
        ->assertStatus(422);
});

it('escenario 6: sincroniza contadores de lectura, sondeo incremental por cursor after_id y resumen consolidado de bandeja', function (): void {
    Queue::fake();

    // Sembrar 1 pregunta pública pendiente para validar consolidación del badge en App Shell
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerBId,
        'customer_display_name' => 'Carlos R.',
        'question_text'         => '¿Tienen envío a la Etapa II?',
        'status'                => ProductQuestion::STATUS_PENDING,
    ]);
    DB::statement('SET search_path TO public;');

    // Compradora envía mensaje 1 y mensaje 2
    $m1Res = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->id,
            'body'         => 'Mensaje inicial 1.',
        ]);
    $convId = (string) $m1Res->json('data.conversation.id');
    $this->trackedConversationIds[] = $convId;

    $m2Res = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", [
            'body' => 'Mensaje consecutivo 2.',
        ]);
    $msg2Id = (string) $m2Res->json('data.message.id');

    // Resumen consolidado: 1 Q&A pendiente + 1 conversación privada sin leer = 2 atenciones pendientes
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson('/api/v1/admin/conversations/unread-summary')
        ->assertStatus(200)
        ->assertJsonPath('data.pending_questions_count', 1)
        ->assertJsonPath('data.unread_conversations_count', 1)
        ->assertJsonPath('data.unread_messages_count', 2)
        ->assertJsonPath('data.total_attention_count', 2);

    // Comercio abre el hilo -> marca read_at y reinicia unread_merchant_count a 0
    $adminRead = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson("/api/v1/admin/conversations/{$convId}/messages");

    $adminRead->assertStatus(200)
        ->assertJsonPath('data.conversation.unread_merchant_count', 0)
        ->assertJsonCount(2, 'data.messages');
    expect($adminRead->json('data.messages.0.read_at'))->not->toBeNull();

    // Sondeo incremental sin novedades retorna lista vacía
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson("/api/v1/admin/conversations/{$convId}/messages?after_id={$msg2Id}")
        ->assertStatus(200)
        ->assertJsonCount(0, 'data.messages');

    // Llega mensaje 3 del comprador -> sondeo ?after_id=msg2 retorna exclusivamente mensaje 3
    $m3Res = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", [
            'body' => 'Mensaje incremental 3.',
        ]);
    $msg3Id = (string) $m3Res->json('data.message.id');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson("/api/v1/admin/conversations/{$convId}/messages?after_id={$msg2Id}")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data.messages')
        ->assertJsonPath('data.messages.0.id', $msg3Id);

    // Comercio responde (mensaje 4) -> sube unread_customer_count a 1; al abrir cliente vuelve a 0
    $m4Res = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->postJson("/api/v1/admin/conversations/{$convId}/messages", [
            'body' => 'Respuesta del comercio 4.',
        ]);
    $msg4Id = (string) $m4Res->json('data.message.id');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->getJson('/api/v1/conversations/unread-count')
        ->assertStatus(200)
        ->assertJsonPath('data.unread_count', 1);

    $customerIncremental = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->getJson("/api/v1/conversations/{$convId}/messages?after_id={$msg3Id}");

    $customerIncremental->assertStatus(200)
        ->assertJsonCount(1, 'data.messages')
        ->assertJsonPath('data.messages.0.id', $msg4Id)
        ->assertJsonPath('data.conversation.unread_customer_count', 0);
});

it('escenario 7: suprime ráfagas con cooldown Redis de 5 min y ejecuta workers Push PWA, WhatsApp y correo con enlaces directos', function (): void {
    Queue::fake();
    Mail::fake();

    // 1. Ráfaga de 3 mensajes consecutivos del comprador -> debe encolar exactamente 1 job al comercio
    $r1 = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'product',
            'product_id'   => $this->productA->id,
            'body'         => 'Hola, buen día.',
        ]);

    $convId = (string) $r1->json('data.conversation.id');
    $msg1Id = (string) $r1->json('data.message.id');
    $this->trackedConversationIds[] = $convId;

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", ['body' => '¿Tienen talla 40?'])
        ->assertStatus(201);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", ['body' => 'Para retiro hoy en la tarde.'])
        ->assertStatus(201);

    Queue::assertPushed(SendPrivateMessageMerchantJob::class, 1);
    Queue::assertPushedOn('notifications', SendPrivateMessageMerchantJob::class);

    // 2. Ejecutar worker hacia el comerciante (Push PWA + WhatsApp con enlace /communications?tab=private&thread={id})
    $expectedAdminLink = "/communications?tab=private&thread={$convId}";

    $pushMock = Mockery::mock(WebPushService::class);
    $pushMock->shouldReceive('isConfigured')->once()->andReturn(true);
    $pushMock->shouldReceive('sendToTenantAdmins')
        ->once()
        ->withArgs(fn (array $payload): bool => ($payload['url'] ?? '') === $expectedAdminLink
            && str_contains((string) ($payload['title'] ?? ''), 'María L.'));

    $waMerchantMock = Mockery::mock(WhatsAppProviderInterface::class);
    $waMerchantMock->shouldReceive('sendTextMessage')
        ->once()
        ->withArgs(fn (string $phone, string $body): bool => $phone === '+584121112233'
            && str_contains($body, 'Calzados PM El Encantado')
            && str_contains($body, $expectedAdminLink))
        ->andReturn(new WhatsAppDeliveryResultDTO(
            success: true,
            driver: 'evolution',
            externalMessageId: 'wamid.pm.merchant.001',
            recipientE164: '+584121112233',
        ));

    (new SendPrivateMessageMerchantJob($convId, $msg1Id, $this->tenantAUuid))
        ->handle($pushMock, $waMerchantMock);

    // 3. El comercio responde dos veces seguidas: solo encola 1 job al comprador (cooldown) y libera cooldown del comercio
    $reply1 = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->postJson("/api/v1/admin/conversations/{$convId}/messages", [
            'body' => '¡Hola María! Sí tenemos talla 40 disponible hoy.',
        ]);
    $reply1->assertStatus(201);
    $reply1Id = (string) $reply1->json('data.message.id');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->postJson("/api/v1/admin/conversations/{$convId}/messages", [
            'body' => 'Te lo podemos apartar hasta las 5 PM.',
        ])
        ->assertStatus(201);

    Queue::assertPushed(SendPrivateMessageCustomerJob::class, 1);
    Queue::assertPushedOn('notifications', SendPrivateMessageCustomerJob::class);

    // 4. Ejecutar worker hacia el comprador (WhatsApp + PrivateMessageReceivedMail con enlace /messages/{id})
    $expectedCustomerLink = "/messages/{$convId}";

    $waCustomerMock = Mockery::mock(WhatsAppProviderInterface::class);
    $waCustomerMock->shouldReceive('sendTextMessage')
        ->once()
        ->withArgs(fn (string $phone, string $body): bool => $phone === '+584125556677'
            && str_contains($body, $expectedCustomerLink))
        ->andReturn(new WhatsAppDeliveryResultDTO(
            success: true,
            driver: 'evolution',
            externalMessageId: 'wamid.pm.customer.001',
            recipientE164: '+584125556677',
        ));

    (new SendPrivateMessageCustomerJob($convId, $reply1Id, $this->tenantAUuid))
        ->handle($waCustomerMock);

    Mail::assertSent(PrivateMessageReceivedMail::class, function (PrivateMessageReceivedMail $mail) use ($expectedCustomerLink): bool {
        return $mail->hasTo($this->customerAEmail)
            && $mail->storeName === 'Calzados PM El Encantado'
            && str_contains($mail->conversationUrl, $expectedCustomerLink);
    });

    // 5. Nueva réplica del comprador tras la respuesta del comercio vuelve a adquirir el cooldown (2do job al comercio)
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", ['body' => 'Perfecto, paso a las 4 PM.'])
        ->assertStatus(201);

    Queue::assertPushed(SendPrivateMessageMerchantJob::class, 2);
});

it('escenario 8: impone cuota antispam de 15 req/min en escritura privada y garantiza aislamiento estricto entre esquemas tenant', function (): void {
    Queue::fake();

    // 1. Verificar umbrales de RouteThresholdResolver (15 req/min para POST vs 60 req/min para GET)
    $resolver = new RouteThresholdResolver();
    $startReq = Request::create('/api/v1/conversations/start', 'POST');
    $msgPostReq = Request::create('/api/v1/conversations/01900000-0000-7000-8000-000000000001/messages', 'POST');
    $msgGetReq = Request::create('/api/v1/conversations/01900000-0000-7000-8000-000000000001/messages', 'GET');

    expect($resolver->resolveFor($startReq)->maxRequests)->toBe(15);
    expect($resolver->resolveFor($msgPostReq)->maxRequests)->toBe(15);
    expect($resolver->resolveFor($msgGetReq)->maxRequests)->toBe(60);

    // 2. Enviar 15 mensajes consecutivos válidos (1 start + 14 réplicas) y comprobar bloqueo 429 en el #16
    Redis::del("rate_limit:{$this->tenantAUuid}:127.0.0.1");

    $startRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson('/api/v1/conversations/start', [
            'context_type' => 'general',
            'body'         => 'Mensaje de prueba antispam #1',
        ]);
    $startRes->assertStatus(201);
    $convId = (string) $startRes->json('data.conversation.id');
    $this->trackedConversationIds[] = $convId;

    for ($i = 2; $i <= 15; $i++) {
        $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
            ->withCredentials()
            ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
            ->postJson("/api/v1/conversations/{$convId}/messages", [
                'body' => "Mensaje de prueba antispam #{$i}",
            ])
            ->assertStatus(201);
    }

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/conversations/{$convId}/messages", [
            'body' => 'Mensaje #16 que debe ser bloqueado por cuota antispam',
        ])
        ->assertStatus(429)
        ->assertHeader('Retry-After');

    // 3. Elevar temporalmente Tenant B a Plan Crecimiento para verificar aislamiento total entre esquemas
    DB::table('tenancy.subscriptions')
        ->where('tenant_id', $this->tenantBId)
        ->update(['plan_level' => 2]);
    DB::table('tenancy.tenants')
        ->where('id', $this->tenantBId)
        ->update([
            'settings' => json_encode([
                'contact' => [
                    'email'          => "admin@{$this->tenantBHost}",
                    'whatsapp_phone' => '+584149998877',
                    'address'        => 'El Encantado, Caracas',
                ],
                'communications' => [
                    'public_qa_enabled'         => true,
                    'private_messaging_enabled' => true,
                    'ai_assistant_enabled'      => false,
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    Redis::del("tenant_domain:{$this->tenantBHost}");

    // Tenant B no ve la conversación de Tenant A ni puede acceder a sus mensajes por UUID directo
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerBJwt)
        ->getJson('/api/v1/admin/conversations')
        ->assertStatus(200)
        ->assertJsonPath('counts.total', 0)
        ->assertJsonCount(0, 'data');

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerBJwt)
        ->getJson("/api/v1/admin/conversations/{$convId}/messages")
        ->assertStatus(404);

    // La compradora autenticada en Tenant B tampoco ve su conversación perteneciente a Tenant A
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->getJson('/api/v1/conversations')
        ->assertStatus(200)
        ->assertJsonCount(0, 'data');
});
