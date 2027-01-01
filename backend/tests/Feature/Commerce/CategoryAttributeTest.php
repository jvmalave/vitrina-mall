<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\CyclicHierarchyException;
use App\Http\Middleware\TenantResolverMiddleware;
use App\Models\User;
use App\Services\CategoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CategoryAttributeTest extends TestCase
{
    protected object $testTenant;
    protected string $testToken;
    private const TEST_OWNER_EMAIL = 'owner@boutique.local';

    protected function setUp(): void
    {
        parent::setUp();

        // Garantizar que las tablas efímeras y el usuario de prueba se gestionen sobre el esquema public
        DB::statement('SET search_path TO public;');

        // 1. Deshabilitar el middleware de resolución central para pruebas de integración de dominio
        $this->withoutMiddleware([
            'tenant',
            TenantResolverMiddleware::class,
        ]);

        // 2. Simular el contexto resuelto de inquilino y comunidad en el contenedor
        $this->testTenant = (object) [
            'id'             => 1,
            'uuid'           => 'uuid-comercio-test-001',
            'domain'         => 'boutique.elencantado.mall.local',
            'community_slug' => 'el-encantado',
            'is_active'      => true,
        ];

        app()->instance('currentTenant', $this->testTenant);
        app()->instance('current_tenant', $this->testTenant);

        // 3. Recrear únicamente las tablas efímeras de catálogo sin destruir public.users (referenciada por FKs centrales)
        $this->dropEphemeralCatalogTables();

        Schema::create('categories', function ($table) {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 160)->unique();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('attributes', function ($table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('attribute_values', function ($table) {
            $table->id();
            $table->unsignedBigInteger('attribute_id');
            $table->string('value', 100);
            $table->string('hex_color', 7)->nullable();
            $table->timestamps();
            $table->unique(['attribute_id', 'value']);
        });

        Schema::create('product_variants', function ($table) {
            $table->id();
            $table->string('sku', 100)->unique();
            $table->integer('stock')->default(0);
            $table->decimal('price', 12, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('variant_attribute_values', function ($table) {
            $table->id();
            $table->unsignedBigInteger('variant_id');
            $table->unsignedBigInteger('attribute_value_id');
        });

        // 4. Purgar cualquier residuo previo del correo fijo y crear usuario autenticado sobre public.users real
        DB::table('public.users')->where('email', self::TEST_OWNER_EMAIL)->delete();

        $user = new User();
        $ownerId = (string) Str::uuid();
        $user->id = $ownerId;
        $user->name = 'Owner User';
        $user->email = self::TEST_OWNER_EMAIL;
        $user->password = bcrypt('secret123');
        $user->role = 'owner';
        $user->save();

        // 5. Emitir token JWT anclado al inquilino y rol del usuario
        $this->testToken = auth()->guard('api')->claims([
            'tenant_id' => $this->testTenant->uuid,
            'role'      => $user->role,
        ])->login($user);
    }

    protected function tearDown(): void
    {
        // Limpiar tablas efímeras y usuario de prueba para no contaminar public hacia otras suites Pest
        DB::statement('SET search_path TO public;');
        $this->dropEphemeralCatalogTables();
        DB::table('public.users')->where('email', self::TEST_OWNER_EMAIL)->delete();

        parent::tearDown();
    }

    private function dropEphemeralCatalogTables(): void
    {
        Schema::dropIfExists('variant_attribute_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('attribute_values');
        Schema::dropIfExists('attributes');
        Schema::dropIfExists('categories');
    }

    public function test_crea_una_categoria_jerarquica_con_slug_normalizado_e_incremental_ante_colisiones(): void
    {
        // Categoría padre
        $responseParent = $this->withToken($this->testToken)
            ->postJson('/api/v1/categories', [
                'name'        => 'Calzados',
                'description' => 'Categoría principal de calzados',
            ]);

        $responseParent->assertStatus(201)
                       ->assertJsonPath('data.slug', 'calzados');

        $parentId = $responseParent->json('data.id');

        // Subcategoría hija vinculada
        $responseChild = $this->withToken($this->testToken)
            ->postJson('/api/v1/categories', [
                'name'      => 'Calzados Deportivos',
                'parent_id' => $parentId,
            ]);

        $responseChild->assertStatus(201)
                      ->assertJsonPath('data.slug', 'calzados-deportivos')
                      ->assertJsonPath('data.parent_id', $parentId);

        // Intento de colisión de slug (debe añadir sufijo numérico incremental)
        $responseDuplicate = $this->withToken($this->testToken)
            ->postJson('/api/v1/categories', [
                'name' => 'Calzados',
            ]);

        $responseDuplicate->assertStatus(201)
                          ->assertJsonPath('data.slug', 'calzados-1');
    }

    public function test_previene_jerarquias_circulares_en_el_grafo_de_categorias(): void
    {
        $service = new CategoryService();

        // 1. Crear categoría raíz (A)
        $catA = $service->createCategory(['name' => 'Ropa']);

        // 2. Crear subcategoría hija (B con parent_id = A)
        $catB = $service->createCategory(['name' => 'Camisas', 'parent_id' => $catA->id]);

        // 3. Validar detección de ciclo directo (A asignándose a sí misma)
        $this->expectException(CyclicHierarchyException::class);
        $service->assertNoCyclicHierarchy($catA->id, $catA->id);
    }

    public function test_crea_un_atributo_junto_con_sus_valores_de_forma_atomica(): void
    {
        $response = $this->withToken($this->testToken)
            ->postJson('/api/v1/attributes', [
                'name'   => 'Talla',
                'values' => ['S', 'M', 'L', 'XL'],
            ]);

        $response->assertStatus(201)
                 ->assertJsonPath('data.name', 'Talla')
                 ->assertJsonCount(4, 'data.values');

        $this->assertDatabaseHas('attributes', ['name' => 'Talla']);
        $this->assertDatabaseHas('attribute_values', ['value' => 'M']);
    }

    public function test_bloquea_la_eliminacion_de_un_atributo_vinculado_a_variantes_con_inventario_activo(): void
    {
        // 1. Crear atributo y valor
        $attributeId = DB::table('attributes')->insertGetId([
            'name'       => 'Color',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $valueId = DB::table('attribute_values')->insertGetId([
            'attribute_id' => $attributeId,
            'value'        => 'Azul',
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        // 2. Crear variante con existencias vivas (stock = 15)
        $variantId = DB::table('product_variants')->insertGetId([
            'sku'        => 'ZAP-AZUL-42',
            'stock'      => 15,
            'price'      => 85.0000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Vincular variante con el valor de atributo
        DB::table('variant_attribute_values')->insert([
            'variant_id'         => $variantId,
            'attribute_value_id' => $valueId,
        ]);

        // 4. Intentar eliminar el atributo (debe arrojar 422)
        $response = $this->withToken($this->testToken)
            ->deleteJson("/api/v1/attributes/{$attributeId}");

        $response->assertStatus(422)
                 ->assertJson(['error' => 'Atributo vinculado a inventario activo']);
    }
}
