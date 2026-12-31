<?php

declare(strict_types=1);

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\DTOs\WhatsAppDeliveryResultDTO;
use App\Jobs\Commerce\SendProductQuestionAnsweredCustomerJob;
use App\Jobs\Commerce\SendProductQuestionCreatedMerchantJob;
use App\Mail\Commerce\ProductQuestionAnsweredMail;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\Notifications\WebPushService;
use App\Services\Security\RouteThresholdResolver;
use App\Services\Tenancy\TenantMigratorService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Emite un JWT firmado con el guard real `api` para validar criptográficamente
 * CustomerSessionResolver (vitrina_customer_jwt) y JwtTenantGuard (vitrina_admin_jwt).
 */
if (! function_exists('issuePqTestJwt')) {
    function issuePqTestJwt(string $sub, string $role, ?string $tenantUuid = null): string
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

    // 1. Comunidad temporal aislada
    $this->communitySlug = "comunidad-pq-{$suffix}";
    $this->communityDomain = "{$this->communitySlug}.mall.local";
    $this->communityId = DB::table('tenancy.communities')->insertGetId([
        'uuid'       => (string) Str::uuid(),
        'name'       => 'Comunidad Pruebas Q&A',
        'slug'       => $this->communitySlug,
        'domain'     => $this->communityDomain,
        'status'     => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // 2. Tenant A (Plan Crecimiento - nivel 2) y Tenant B (aislamiento cross-tenant - nivel 1)
    $this->tenantAUuid = (string) Str::uuid();
    $this->tenantASchema = "tenant_{$this->tenantAUuid}";
    $this->tenantASlug = "tienda-a-{$suffix}";
    $this->tenantAHost = "{$this->tenantASlug}.{$this->communityDomain}";

    $this->tenantBUuid = (string) Str::uuid();
    $this->tenantBSchema = "tenant_{$this->tenantBUuid}";
    $this->tenantBSlug = "tienda-b-{$suffix}";
    $this->tenantBHost = "{$this->tenantBSlug}.{$this->communityDomain}";

    $tenantSpecs = [
        [
            'uuid'   => $this->tenantAUuid,
            'schema' => $this->tenantASchema,
            'slug'   => $this->tenantASlug,
            'host'   => $this->tenantAHost,
            'name'   => 'Calzados QA El Encantado',
            'level'  => 2,
            'phone'  => '+584121112233',
        ],
        [
            'uuid'   => $this->tenantBUuid,
            'schema' => $this->tenantBSchema,
            'slug'   => $this->tenantBSlug,
            'host'   => $this->tenantBHost,
            'name'   => 'Artesanías Vecinas B',
            'level'  => 1,
            'phone'  => '+584149998877',
        ],
    ];

    $this->tenantIds = [];

    foreach ($tenantSpecs as $spec) {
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

    DB::table('public.users')->insert([
        [
            'id'         => $this->customerAId,
            'name'       => 'María Eugenia Lobo',
            'email'      => "maria.{$suffix}@vecinos.test",
            'phone'      => '+584125556677',
            'password'   => Hash::make('Secret123!'),
            'role'       => 'customer',
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'id'         => $this->customerBId,
            'name'       => 'Carlos Ramírez',
            'email'      => "carlos.{$suffix}@vecinos.test",
            'phone'      => '+584145551122',
            'password'   => Hash::make('Secret123!'),
            'role'       => 'customer',
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    $this->customerAJwt = issuePqTestJwt($this->customerAId, 'customer');
    $this->customerBJwt = issuePqTestJwt($this->customerBId, 'customer');

    // 4. Operadores y producto en Tenant A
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
        'name'            => 'Zapato Deportivo Urbano',
        'slug'            => "zapato-urbano-{$suffix}",
        'description'     => 'Calzado liviano de uso diario.',
        'base_price'      => '45.0000',
        'base_cost_price' => '25.0000',
        'is_active'       => true,
    ]);

    // 5. Operador y producto en Tenant B para pruebas de aislamiento cross-tenant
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
        'name'            => 'Taza Artesanal Cerámica',
        'slug'            => "taza-ceramica-{$suffix}",
        'description'     => 'Cerámica pintada a mano.',
        'base_price'      => '12.0000',
        'base_cost_price' => '6.0000',
        'is_active'       => true,
    ]);

    DB::statement('SET search_path TO public;');

    $this->ownerAJwt = issuePqTestJwt($this->ownerAId, 'owner', $this->tenantAUuid);
    $this->staffAJwt = issuePqTestJwt($this->staffAId, 'staff', $this->tenantAUuid);
    $this->ownerBJwt = issuePqTestJwt($this->ownerBId, 'owner', $this->tenantBUuid);

    // Limpiar cualquier cuota residual en Redis para las IPs de prueba
    Redis::del("rate_limit:{$this->tenantAUuid}:127.0.0.1");
    Redis::del("rate_limit:{$this->tenantBUuid}:127.0.0.1");
    Redis::del("tenant_domain:{$this->tenantAHost}");
    Redis::del("tenant_domain:{$this->tenantBHost}");
});

afterEach(function (): void {
    DB::statement('SET search_path TO public;');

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

it('escenario 1: muestra preguntas respondidas con prioridad de fijadas, protege privacidad vecinal y solo expone pendientes a su autor', function (): void {
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $baseTime = CarbonImmutable::now('UTC');

    // Pregunta respondida más reciente pero NO fijada
    $recentAnswered = ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerBId,
        'customer_display_name' => 'Carlos R.',
        'customer_email'        => 'carlos@privado.test',
        'customer_phone'        => '+584140000000',
        'question_text'         => '¿Tienen talla 42 en color negro?',
        'answer_text'           => 'Sí, tenemos disponible en talla 42.',
        'answered_by'           => $this->ownerAId,
        'answered_at'           => $baseTime->subMinutes(10),
        'response_time_seconds' => 600,
        'status'                => ProductQuestion::STATUS_ANSWERED,
        'is_pinned'             => false,
    ]);

    // Pregunta respondida más antigua pero FIJADA (debe aparecer de primera)
    $pinnedAnswered = ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerAId,
        'customer_display_name' => 'María L.',
        'customer_email'        => 'maria@privado.test',
        'customer_phone'        => '+584120000000',
        'question_text'         => '¿Hacen entregas dentro de la urbanización?',
        'answer_text'           => 'Sí, entregas gratuitas en todas las torres.',
        'answered_by'           => $this->ownerAId,
        'answered_at'           => $baseTime->subHours(5),
        'response_time_seconds' => 900,
        'status'                => ProductQuestion::STATUS_ANSWERED,
        'is_pinned'             => true,
    ]);

    // Pregunta pendiente de María (invisible a anónimos y a Carlos, visible solo para María)
    $ownPending = ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerAId,
        'customer_display_name' => 'María L.',
        'question_text'         => '¿La horma viene exacta o pequeña?',
        'status'                => ProductQuestion::STATUS_PENDING,
        'is_pinned'             => false,
    ]);

    // Pregunta oculta (nunca visible en vitrina)
    ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerBId,
        'customer_display_name' => 'Carlos R.',
        'question_text'         => 'Contenido spam ocultado por moderación',
        'status'                => ProductQuestion::STATUS_HIDDEN,
        'is_pinned'             => false,
    ]);

    DB::statement('SET search_path TO public;');

    // 1. Visitante anónimo: ve 2 respondidas (primero fijada), cero PII, sin badge SLA aún (< 3 respuestas)
    $anonRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->getJson("/api/v1/products/{$this->productA->slug}/questions");

    $anonRes->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.sla.show_badge', false)
        ->assertJsonPath('data.sla.answered_count', 2)
        ->assertJsonCount(2, 'data.questions')
        ->assertJsonPath('data.questions.0.id', (string) $pinnedAnswered->id)
        ->assertJsonPath('data.questions.0.is_pinned', true)
        ->assertJsonPath('data.questions.0.customer_display_name', 'María L.')
        ->assertJsonPath('data.questions.1.id', (string) $recentAnswered->id);

    $firstItem = $anonRes->json('data.questions.0');
    expect($firstItem)->not->toHaveKeys(['customer_email', 'customer_phone', 'customer_user_id']);

    // 2. Compradora autenticada María: ve las 2 respondidas + su propia pregunta pendiente (is_mine = true)
    $mariaRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->getJson("/api/v1/products/{$this->productA->slug}/questions");

    $mariaRes->assertStatus(200)
        ->assertJsonCount(3, 'data.questions');

    $idsVisibleToMaria = collect($mariaRes->json('data.questions'))->pluck('id')->all();
    expect($idsVisibleToMaria)->toContain((string) $ownPending->id);

    // 3. Otro comprador autenticado (Carlos): NO ve la pregunta pendiente de María
    $carlosRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerBJwt)
        ->getJson("/api/v1/products/{$this->productA->slug}/questions");

    $carlosRes->assertStatus(200)
        ->assertJsonCount(2, 'data.questions');
});

it('escenario 2: exige sesión HttpOnly vitrina_customer_jwt, sanitiza XSS, bloquea duplicados y encola alerta al comerciante', function (): void {
    Queue::fake();

    // 1. Intento anónimo rechazado con 401 antes de validar cuerpo
    $unauthRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->postJson("/api/v1/products/{$this->productA->slug}/questions", [
            'question_text' => '¿Tienen disponibilidad inmediata en tienda?',
        ]);

    $unauthRes->assertStatus(401)
        ->assertJsonPath('code', 'CUSTOMER_AUTH_REQUIRED');

    // 2. Creación válida con cookie HttpOnly + carga XSS que debe quedar sanitizada
    $createRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/products/{$this->productA->slug}/questions", [
            'question_text' => '  <script>alert("xss")</script>¿Incluye   garantía por costura?  ',
        ]);

    $createRes->assertStatus(201)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.customer_display_name', 'María L.')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.is_mine', true)
        ->assertJsonPath('data.question_text', 'alert("xss")¿Incluye garantía por costura?');

    expect($createRes->json('data.question_text'))->not->toContain('<script>');
    expect($createRes->json('data'))->not->toHaveKeys(['customer_email', 'customer_phone']);

    $createdId = (string) $createRes->json('data.id');

    Queue::assertPushedOn('notifications', SendProductQuestionCreatedMerchantJob::class, function ($job) use ($createdId): bool {
        return $job->questionId === $createdId && $job->tenantUuid === $this->tenantAUuid;
    });

    // 3. Reenvío duplicado inmediato debe fallar con HTTP 422
    $dupRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/products/{$this->productA->slug}/questions", [
            'question_text' => 'alert("xss")¿Incluye garantía por costura?',
        ]);

    $dupRes->assertStatus(422)
        ->assertJsonValidationErrors(['question_text']);
});

it('escenario 3: respeta la doble compuerta pausando nuevas preguntas con HTTP 403 cuando el comerciante desactiva public_qa_enabled', function (): void {
    Queue::fake();

    // 1. El owner pausa la recepción de preguntas públicas desde ajustes administrativos
    $settingsRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->putJson('/api/v1/admin/settings', [
            'name'    => 'Calzados QA El Encantado',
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
                'public_qa_enabled'         => false,
                'private_messaging_enabled' => true,
            ],
        ]);

    $settingsRes->assertStatus(200)
        ->assertJsonPath('data.communications.public_qa_enabled', false)
        ->assertJsonPath('data.communications.public_qa', false);

    // 2. El endpoint GET refleja public_qa_enabled = false para ocultar el formulario en Storefront
    $listRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->getJson("/api/v1/products/{$this->productA->slug}/questions");

    $listRes->assertStatus(200)
        ->assertJsonPath('data.capabilities.public_qa_enabled', false);

    // 3. Cualquier POST directo es bloqueado por backend con HTTP 403
    $blockedRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/products/{$this->productA->slug}/questions", [
            'question_text' => '¿Puedo preguntar aunque el comercio lo haya pausado?',
        ]);

    $blockedRes->assertStatus(403);
    Queue::assertNothingPushed();
});

it('escenario 4: permite responder, calcula SLA al superar el umbral de 3 respuestas y encola alerta al comprador una sola vez', function (): void {
    Queue::fake();

    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $createdAt = CarbonImmutable::now('UTC')->subMinutes(30);

    $qIds = [];
    for ($i = 1; $i <= 3; $i++) {
        $q = ProductQuestion::create([
            'product_id'            => $this->productA->id,
            'customer_user_id'      => $this->customerAId,
            'customer_display_name' => 'María L.',
            'customer_email'        => 'maria@vecinos.test',
            'customer_phone'        => '+584125556677',
            'question_text'         => "¿Consulta número {$i} sobre disponibilidad del zapato?",
            'status'                => ProductQuestion::STATUS_PENDING,
        ]);
        DB::table('product_questions')
            ->where('id', $q->id)
            ->update([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        $qIds[] = (string) $q->id;
    }
    DB::statement('SET search_path TO public;');

    // Verificar badge de pendientes en navegación administrativa
    $pendingRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson('/api/v1/admin/questions/pending-count');

    $pendingRes->assertStatus(200)
        ->assertJsonPath('data.pending_count', 3);

    // Responder las 3 preguntas (las dos primeras por owner, la tercera por staff)
    foreach ($qIds as $idx => $qId) {
        $jwt = $idx === 2 ? $this->staffAJwt : $this->ownerAJwt;
        $ansRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
            ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $jwt)
            ->patchJson("/api/v1/admin/questions/{$qId}/answer", [
                'answer_text' => "<b>Respuesta #{$idx}:</b> Sí tenemos stock disponible hoy.",
            ]);

        $ansRes->assertStatus(200)
            ->assertJsonPath('data.status', 'answered');

        expect($ansRes->json('data.answer_text'))->not->toContain('<b>');
        expect($ansRes->json('data.response_time_seconds'))->toBeGreaterThanOrEqual(1700);
    }

    // Deben haberse despachado exactamente 3 jobs al comprador
    Queue::assertPushed(SendProductQuestionAnsweredCustomerJob::class, 3);
    Queue::assertPushedOn('notifications', SendProductQuestionAnsweredCustomerJob::class);

    // Editar una respuesta ya publicada NO debe volver a despachar el job ni alterar el tiempo original
    $originalSlaSeconds = null;
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $originalSlaSeconds = ProductQuestion::find($qIds[0])?->response_time_seconds;
    DB::statement('SET search_path TO public;');

    $editRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->patchJson("/api/v1/admin/questions/{$qIds[0]}/answer", [
            'answer_text' => 'Respuesta actualizada con horario de entrega.',
        ]);

    $editRes->assertStatus(200)
        ->assertJsonPath('data.response_time_seconds', $originalSlaSeconds);

    Queue::assertPushed(SendProductQuestionAnsweredCustomerJob::class, 3);
    Queue::assertPushedOn('notifications', SendProductQuestionAnsweredCustomerJob::class);

    // Con 3 preguntas respondidas la insignia SLA ya debe mostrarse en el Storefront
    $publicRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->getJson("/api/v1/products/{$this->productA->slug}/questions");

    $publicRes->assertStatus(200)
        ->assertJsonPath('data.sla.show_badge', true)
        ->assertJsonPath('data.sla.answered_count', 3);

    expect($publicRes->json('data.sla.label'))->toStartWith('Responde en ~');
});

it('escenario 5: aplica control RBAC en moderación (staff bloqueado con 403) y borrado lógico preservando trazabilidad', function (): void {
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));

    $pendingQ = ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerAId,
        'customer_display_name' => 'María L.',
        'question_text'         => '¿Cuándo reponen la talla 38 en blanco?',
        'status'                => ProductQuestion::STATUS_PENDING,
    ]);

    $answeredQ = ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerBId,
        'customer_display_name' => 'Carlos R.',
        'question_text'         => '¿Aceptan Pago Móvil al cambio BCV?',
        'answer_text'           => 'Sí, trabajamos a tasa oficial BCV del día.',
        'answered_by'           => $this->ownerAId,
        'answered_at'           => CarbonImmutable::now('UTC'),
        'response_time_seconds' => 120,
        'status'                => ProductQuestion::STATUS_ANSWERED,
    ]);

    DB::statement('SET search_path TO public;');

    // 1. Staff NO puede fijar, ocultar ni eliminar (HTTP 403)
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->patchJson("/api/v1/admin/questions/{$answeredQ->id}/pin")
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->patchJson("/api/v1/admin/questions/{$answeredQ->id}/visibility", ['hidden' => true])
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->staffAJwt)
        ->deleteJson("/api/v1/admin/questions/{$answeredQ->id}")
        ->assertStatus(403);

    // 2. Owner no puede fijar una pregunta pendiente (HTTP 422), pero sí una respondida (HTTP 200)
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->patchJson("/api/v1/admin/questions/{$pendingQ->id}/pin")
        ->assertStatus(422);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->patchJson("/api/v1/admin/questions/{$answeredQ->id}/pin")
        ->assertStatus(200)
        ->assertJsonPath('data.is_pinned', true);

    // 3. Ocultar pregunta desfija automáticamente y la retira de vitrina; restaurarla la vuelve a answered
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->patchJson("/api/v1/admin/questions/{$answeredQ->id}/visibility", ['hidden' => true])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'hidden')
        ->assertJsonPath('data.is_pinned', false);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->patchJson("/api/v1/admin/questions/{$answeredQ->id}/visibility", ['hidden' => false])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'answered');

    // 4. Borrado lógico: desaparece de consultas activas pero persiste con deleted_at en BD
    $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->deleteJson("/api/v1/admin/questions/{$answeredQ->id}")
        ->assertStatus(200);

    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $deletedRow = ProductQuestion::withTrashed()->find($answeredQ->id);
    $activeRow = ProductQuestion::find($answeredQ->id);
    DB::statement('SET search_path TO public;');

    expect($activeRow)->toBeNull();
    expect($deletedRow)->not->toBeNull();
    expect($deletedRow->deleted_at)->not->toBeNull();
});

it('escenario 6: ejecuta workers asíncronos enviando Push PWA y WhatsApp al comerciante, y WhatsApp + Mail con enlace /p/{slug} al comprador', function (): void {
    Mail::fake();

    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $question = ProductQuestion::create([
        'product_id'            => $this->productA->id,
        'customer_user_id'      => $this->customerAId,
        'customer_display_name' => 'María L.',
        'customer_email'        => 'maria.cliente@vecinos.test',
        'customer_phone'        => '+584125556677',
        'question_text'         => '¿Tienen entregas hoy en la tarde?',
        'status'                => ProductQuestion::STATUS_PENDING,
    ]);
    DB::statement('SET search_path TO public;');

    // 1. Worker de alerta al comerciante (Web Push PWA + WhatsApp)
    $pushMock = Mockery::mock(WebPushService::class);
    $pushMock->shouldReceive('isConfigured')->once()->andReturn(true);
    $pushMock->shouldReceive('sendToTenantAdmins')
        ->once()
        ->withArgs(function (array $payload): bool {
            return str_contains((string) ($payload['title'] ?? ''), 'Zapato Deportivo Urbano')
                && ($payload['url'] ?? '') === '/communications';
        });

    $waMerchantMock = Mockery::mock(WhatsAppProviderInterface::class);
    $waMerchantMock->shouldReceive('sendTextMessage')
        ->once()
        ->withArgs(function (string $phone, string $body): bool {
            return $phone === '+584121112233'
                && str_contains($body, 'Nueva pregunta en Calzados QA El Encantado')
                && str_contains($body, 'María L.');
        })
        ->andReturn(new WhatsAppDeliveryResultDTO(
            success: true,
            externalMessageId: 'wamid.merchant.001',
            recipientE164: '+584121112233',
            driver: 'evolution',
        ));

    (new SendProductQuestionCreatedMerchantJob((string) $question->id, $this->tenantAUuid))
        ->handle($pushMock, $waMerchantMock);

    // 2. Actualizar a respondida y ejecutar worker de notificación al comprador
    DB::statement(sprintf('SET search_path TO "%s", public;', $this->tenantASchema));
    $question->update([
        'answer_text'           => 'Sí, repartimos entre 3:00 PM y 6:00 PM.',
        'answered_by'           => $this->ownerAId,
        'answered_at'           => CarbonImmutable::now('UTC'),
        'response_time_seconds' => 180,
        'status'                => ProductQuestion::STATUS_ANSWERED,
    ]);
    DB::statement('SET search_path TO public;');

    $expectedPathFragment = "/p/{$this->productA->slug}#preguntas";

    $waCustomerMock = Mockery::mock(WhatsAppProviderInterface::class);
    $waCustomerMock->shouldReceive('sendTextMessage')
        ->once()
        ->withArgs(function (string $phone, string $body) use ($expectedPathFragment): bool {
            return $phone === '+584125556677'
                && str_contains($body, 'respondió tu pregunta')
                && str_contains($body, $expectedPathFragment);
        })
        ->andReturn(new WhatsAppDeliveryResultDTO(
            success: true,
            externalMessageId: 'wamid.customer.001',
            recipientE164: '+584125556677',
            driver: 'evolution',
        ));

    (new SendProductQuestionAnsweredCustomerJob((string) $question->id, $this->tenantAUuid))
        ->handle($waCustomerMock);

    Mail::assertSent(ProductQuestionAnsweredMail::class, function (ProductQuestionAnsweredMail $mail) use ($expectedPathFragment): bool {
        return $mail->hasTo('maria.cliente@vecinos.test')
            && $mail->storeName === 'Calzados QA El Encantado'
            && str_contains($mail->productUrl, $expectedPathFragment);
    });
});

it('escenario 7: impone cuota antispam de 5 req/min y garantiza aislamiento estricto entre esquemas tenant', function (): void {
    Queue::fake();

    // 1. Verificar umbral resuelto para POST vs GET
    $resolver = new RouteThresholdResolver();
    $postReq = Request::create("/api/v1/products/{$this->productA->slug}/questions", 'POST');
    $getReq = Request::create("/api/v1/products/{$this->productA->slug}/questions", 'GET');

    expect($resolver->resolveFor($postReq)->maxRequests)->toBe(5);
    expect($resolver->resolveFor($getReq)->maxRequests)->toBe(60);

    // 2. Enviar 5 preguntas válidas distintas (permitidas) y comprobar bloqueo 429 en la 6ta
    for ($i = 1; $i <= 5; $i++) {
        $res = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
            ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
            ->postJson("/api/v1/products/{$this->productA->slug}/questions", [
                'question_text' => "¿Consulta antispam número {$i} sobre disponibilidad de tallas?",
            ]);

        $res->assertStatus(201);
    }

    $throttledRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_customer_jwt', $this->customerAJwt)
        ->postJson("/api/v1/products/{$this->productA->slug}/questions", [
            'question_text' => '¿Sexta consulta consecutiva que debe recibir HTTP 429?',
        ]);

    $throttledRes->assertStatus(429)
        ->assertHeader('Retry-After');

    // 3. Aislamiento cross-tenant: la bandeja administrativa de Tenant B no debe ver las 5 preguntas de Tenant A
    $tenantBInbox = $this->withHeaders(['X-Tenant-Domain' => $this->tenantBHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerBJwt)
        ->getJson('/api/v1/admin/questions');

    $tenantBInbox->assertStatus(200)
        ->assertJsonPath('counts.total', 0)
        ->assertJsonCount(0, 'data');

    // Y Tenant A sí ve sus 5 preguntas en estado pendiente
    $tenantAInbox = $this->withHeaders(['X-Tenant-Domain' => $this->tenantAHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $this->ownerAJwt)
        ->getJson('/api/v1/admin/questions');

    $tenantAInbox->assertStatus(200)
        ->assertJsonPath('counts.pending', 5)
        ->assertJsonCount(5, 'data');
});
