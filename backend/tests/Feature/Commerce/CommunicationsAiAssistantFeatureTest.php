<?php

declare(strict_types=1);

use App\Models\PrivateConversation;
use App\Models\PrivateMessage;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\AI\VitrinaAiStudioService;
use App\Services\Security\RouteThresholdResolver;
use App\Services\Tenancy\TenantMigratorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

if (! function_exists('issueAiCommTestJwt')) {
    function issueAiCommTestJwt(string $sub, string $role, ?string $tenantUuid = null): string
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
    Queue::fake();

    // Asegurar motor local determinista durante pruebas automatizadas (sin llamadas externas a Gemini)
    config()->set('services.gemini.api_key', '');

    $migrator = app(TenantMigratorService::class);
    $suffix = Str::lower(Str::random(6));
    $now = now('UTC');

    $this->communitySlug = "comunidad-ai3-{$suffix}";
    $this->communityDomain = "{$this->communitySlug}.mall.local";
    $this->communityId = DB::table('tenancy.communities')->insertGetId([
        'uuid'       => (string) Str::uuid(),
        'name'       => 'Comunidad Pruebas IA Etapa 3',
        'slug'       => $this->communitySlug,
        'domain'     => $this->communityDomain,
        'status'     => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // Tenant Consolidado (nivel 3) y Tenant Crecimiento (nivel 2)
    $this->tenantConsUuid = (string) Str::uuid();
    $this->tenantConsSchema = "tenant_{$this->tenantConsUuid}";
    $this->tenantConsSlug = "tienda-cons-{$suffix}";
    $this->tenantConsHost = "{$this->tenantConsSlug}.{$this->communityDomain}";

    $this->tenantCrecUuid = (string) Str::uuid();
    $this->tenantCrecSchema = "tenant_{$this->tenantCrecUuid}";
    $this->tenantCrecSlug = "tienda-crec-{$suffix}";
    $this->tenantCrecHost = "{$this->tenantCrecSlug}.{$this->communityDomain}";

    $specs = [
        [
            'key'    => 'cons',
            'uuid'   => $this->tenantConsUuid,
            'schema' => $this->tenantConsSchema,
            'slug'   => $this->tenantConsSlug,
            'host'   => $this->tenantConsHost,
            'name'   => 'Calzados Consolidado IA',
            'level'  => 3,
            'ai_on'  => true,
        ],
        [
            'key'    => 'crec',
            'uuid'   => $this->tenantCrecUuid,
            'schema' => $this->tenantCrecSchema,
            'slug'   => $this->tenantCrecSlug,
            'host'   => $this->tenantCrecHost,
            'name'   => 'Tienda Crecimiento Sin IA',
            'level'  => 2,
            'ai_on'  => false,
        ],
    ];

    $this->tenantIds = [];
    $this->ownerIds = [];
    $this->staffIds = [];

    foreach ($specs as $spec) {
        $migrator->createSchema($spec['schema']);
        $migrator->migrate($spec['schema']);

        $tenantId = DB::table('tenancy.tenants')->insertGetId([
            'uuid'         => $spec['uuid'],
            'community_id' => $this->communityId,
            'name'         => $spec['name'],
            'slug'         => $spec['slug'],
            'tax_id'       => 'J-40998877-1',
            'status'       => 'active',
            'settings'     => json_encode([
                'communications' => [
                    'public_qa_enabled'         => true,
                    'private_messaging_enabled' => true,
                    'ai_assistant_enabled'      => $spec['ai_on'],
                ],
            ]),
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        $this->tenantIds[$spec['key']] = $tenantId;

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

        // Crear usuarios owner y staff dentro del esquema del tenant
        DB::statement('SET search_path TO "' . $spec['schema'] . '", public');

        $ownerId = (string) Str::uuid();
        $staffId = (string) Str::uuid();

        DB::table('users')->insert([
            [
                'id'            => $ownerId,
                'name'          => 'Propietario ' . $spec['key'],
                'email'         => "owner.{$spec['key']}@{$spec['slug']}.test",
                'password'      => Hash::make('Clave*123'),
                'role'          => 'owner',
                'is_active'     => true,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
            [
                'id'            => $staffId,
                'name'          => 'Staff ' . $spec['key'],
                'email'         => "staff.{$spec['key']}@{$spec['slug']}.test",
                'password'      => Hash::make('Clave*123'),
                'role'          => 'staff',
                'is_active'     => true,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
        ]);

        $this->ownerIds[$spec['key']] = $ownerId;
        $this->staffIds[$spec['key']] = $staffId;

        // Limpiar contadores Redis del periodo
        $period = now('UTC')->format('Y-m');
        Redis::del("ai:quota:{$spec['uuid']}");
        Redis::del("ai:used:{$spec['uuid']}:{$period}");
    }

    // Sembrar producto, variante, pregunta pública y conversación privada en ambos esquemas
    $this->seedIds = [];
    foreach (['cons' => $this->tenantConsSchema, 'crec' => $this->tenantCrecSchema] as $key => $schema) {
        DB::statement('SET search_path TO "' . $schema . '", public');

        $productId = (string) Str::uuid();
        DB::table('products')->insert([
            'id'          => $productId,
            'name'        => 'Zapato Runner Pro',
            'slug'        => 'zapato-runner-pro',
            'description' => 'Calzado deportivo ligero ideal para caminar y correr.',
            'base_price'  => 45.00,
            'is_active'   => true,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        DB::table('product_variants')->insert([
            'product_id' => $productId,
            'sku'        => 'RUN-PRO-42',
            'price'      => 45.00,
            'cost_price' => 22.00,
            'stock'      => 8,
            'is_active'  => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $questionId = (string) Str::uuid();
        DB::table('product_questions')->insert([
            'id'                    => $questionId,
            'product_id'            => $productId,
            'customer_user_id'      => (string) Str::uuid(),
            'customer_display_name' => 'María L.',
            'customer_email'        => 'maria@vecinos.test',
            'question_text'         => '¿Aceptan Pago Móvil BCV y tienen disponible en talla 42?',
            'status'                => 'pending',
            'is_pinned'             => false,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);

        $convId = (string) Str::uuid();
        DB::table('private_conversations')->insert([
            'id'                    => $convId,
            'customer_user_id'      => (string) Str::uuid(),
            'customer_display_name' => 'Carlos R.',
            'customer_email'        => 'carlos@vecinos.test',
            'context_type'          => 'product',
            'product_id'            => $productId,
            'context_snapshot'      => json_encode([
                'type'  => 'product',
                'title' => 'Zapato Runner Pro',
            ]),
            'status'                => 'open',
            'unread_merchant_count' => 1,
            'unread_customer_count' => 0,
            'last_message_at'       => $now,
            'last_message_preview'  => '¿Hacen entrega hoy en la urbanización?',
            'last_sender_type'      => 'customer',
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);

        DB::table('private_messages')->insert([
            'id'                  => (string) Str::uuid(),
            'conversation_id'     => $convId,
            'sender_type'         => 'customer',
            'sender_display_name' => 'Carlos R.',
            'body'                => '¿Hacen entrega hoy en la urbanización?',
            'is_ai_assisted'      => false,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        $this->seedIds[$key] = [
            'product_id'      => $productId,
            'question_id'     => $questionId,
            'conversation_id' => $convId,
        ];
    }

    DB::statement('SET search_path TO public');
});

afterEach(function (): void {
    DB::statement('SET search_path TO public');

    foreach ([$this->tenantConsSchema, $this->tenantCrecSchema] as $schema) {
        DB::statement('DROP SCHEMA IF EXISTS "' . $schema . '" CASCADE');
    }

    foreach ($this->tenantIds as $tenantId) {
        DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->delete();
        DB::table('tenancy.domains')->where('tenant_id', $tenantId)->delete();
        DB::table('tenancy.tenants')->where('id', $tenantId)->delete();
    }

    DB::table('tenancy.communities')->where('id', $this->communityId)->delete();

    $period = now('UTC')->format('Y-m');
    foreach ([$this->tenantConsUuid, $this->tenantCrecUuid] as $uuid) {
        Redis::del("ai:quota:{$uuid}");
        Redis::del("ai:used:{$uuid}:{$period}");
    }
});

it('bloquea con HTTP 403 el Asistente IA en Plan Crecimiento (nivel 2) y reporta available=false en ai-credits', function (): void {
    $jwt = issueAiCommTestJwt($this->ownerIds['crec'], 'owner', $this->tenantCrecUuid);
    $qId = $this->seedIds['crec']['question_id'];
    $cId = $this->seedIds['crec']['conversation_id'];

    $statusRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantCrecHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $jwt)
        ->getJson('/api/v1/admin/communications/ai-credits');

    $statusRes->assertOk()
        ->assertJsonPath('data.allowed_by_plan', false)
        ->assertJsonPath('data.available', false);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantCrecHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $jwt)
        ->postJson("/api/v1/admin/questions/{$qId}/ai-suggest", ['tone' => 'friendly'])
        ->assertStatus(403);

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantCrecHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $jwt)
        ->postJson("/api/v1/admin/conversations/{$cId}/ai-suggest", ['tone' => 'direct'])
        ->assertStatus(403);
});

it('bloquea con HTTP 403 en Plan Consolidado cuando el interruptor ai_assistant_enabled está desactivado', function (): void {
    DB::table('tenancy.tenants')
        ->where('id', $this->tenantIds['cons'])
        ->update([
            'settings' => json_encode([
                'communications' => [
                    'public_qa_enabled'         => true,
                    'private_messaging_enabled' => true,
                    'ai_assistant_enabled'      => false,
                ],
            ]),
        ]);

    $jwt = issueAiCommTestJwt($this->ownerIds['cons'], 'owner', $this->tenantConsUuid);
    $qId = $this->seedIds['cons']['question_id'];

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantConsHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $jwt)
        ->postJson("/api/v1/admin/questions/{$qId}/ai-suggest", ['tone' => 'friendly'])
        ->assertStatus(403);
});

it('genera borrador contextualizado para Pregunta Pública en Plan Consolidado (también para staff) y descuenta 1 Crédito IA', function (): void {
    app(VitrinaAiStudioService::class)->setTenantMonthlyQuota($this->tenantConsUuid, 10);

    $staffJwt = issueAiCommTestJwt($this->staffIds['cons'], 'staff', $this->tenantConsUuid);
    $qId = $this->seedIds['cons']['question_id'];

    $res = $this->withHeaders(['X-Tenant-Domain' => $this->tenantConsHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $staffJwt)
        ->postJson("/api/v1/admin/questions/{$qId}/ai-suggest", ['tone' => 'persuasive']);

    $res->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.channel', 'public_qa')
        ->assertJsonPath('data.suggestion.tone_applied', 'persuasive')
        ->assertJsonPath('data.credits.used_credits', 1)
        ->assertJsonPath('data.credits.remaining_credits', 9);

    $suggested = (string) $res->json('data.suggestion.suggested_reply');
    expect($suggested)->toContain('Zapato Runner Pro')
        ->and($suggested)->toContain('45.00');
});

it('genera borrador para Conversación Privada y persiste is_ai_assisted=true al enviar la respuesta del comercio', function (): void {
    app(VitrinaAiStudioService::class)->setTenantMonthlyQuota($this->tenantConsUuid, 5);

    $ownerJwt = issueAiCommTestJwt($this->ownerIds['cons'], 'owner', $this->tenantConsUuid);
    $cId = $this->seedIds['cons']['conversation_id'];

    $suggestRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantConsHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $ownerJwt)
        ->postJson("/api/v1/admin/conversations/{$cId}/ai-suggest", ['tone' => 'direct']);

    $suggestRes->assertOk()
        ->assertJsonPath('data.channel', 'private_chat')
        ->assertJsonPath('data.suggestion.tone_applied', 'direct')
        ->assertJsonPath('data.credits.remaining_credits', 4);

    $draft = (string) $suggestRes->json('data.suggestion.suggested_reply');
    expect($draft)->not->toBeEmpty();

    // Enviar la respuesta revisada por el comerciante marcando is_ai_assisted = true
    $sendRes = $this->withHeaders(['X-Tenant-Domain' => $this->tenantConsHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $ownerJwt)
        ->postJson("/api/v1/admin/conversations/{$cId}/messages", [
            'body'           => $draft,
            'is_ai_assisted' => true,
        ]);

    $sendRes->assertStatus(201)
        ->assertJsonPath('data.message.is_ai_assisted', true);
});

it('retorna HTTP 402 cuando el comercio agota sus Créditos IA mensuales', function (): void {
    app(VitrinaAiStudioService::class)->setTenantMonthlyQuota($this->tenantConsUuid, 0);

    $ownerJwt = issueAiCommTestJwt($this->ownerIds['cons'], 'owner', $this->tenantConsUuid);
    $qId = $this->seedIds['cons']['question_id'];

    $this->withHeaders(['X-Tenant-Domain' => $this->tenantConsHost])
        ->withCredentials()
        ->withUnencryptedCookie('vitrina_admin_jwt', $ownerJwt)
        ->postJson("/api/v1/admin/questions/{$qId}/ai-suggest", ['tone' => 'friendly'])
        ->assertStatus(402);
});

it('aplica cuota antispam dedicada de 12 req/min a los endpoints ai-suggest', function (): void {
    $resolver = app(RouteThresholdResolver::class);

    $reqQ = Request::create('/api/v1/admin/questions/01950000-0000-7000-8000-000000000001/ai-suggest', 'POST');
    $reqC = Request::create('/api/v1/admin/conversations/01950000-0000-7000-8000-000000000002/ai-suggest', 'POST');

    expect($resolver->resolveFor($reqQ)->maxRequests)->toBe(12)
        ->and($resolver->resolveFor($reqC)->maxRequests)->toBe(12);
});
