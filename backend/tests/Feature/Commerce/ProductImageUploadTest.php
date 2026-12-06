<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Función auxiliar para codificar Base64Url según el estándar RFC 7515.
 */
function base64UrlEncodeImageTest(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Generador nativo de JWT firmado con HMAC-SHA256 (HS256).
 *
 * @param array<string, mixed> $payload
 * @param string $secret
 * @return string
 */
function generateTestJwtForImage(array $payload, string $secret): string
{
    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $encodedHeader = base64UrlEncodeImageTest((string) json_encode($header));
    $encodedPayload = base64UrlEncodeImageTest((string) json_encode($payload));

    $signature = hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $secret, true);
    $encodedSignature = base64UrlEncodeImageTest($signature);

    return "{$encodedHeader}.{$encodedPayload}.{$encodedSignature}";
}

beforeEach(function () {
    /** @var TestCase $this */

    // Contexto de inquilino de prueba aislado (Sandbox)
    $this->tenantUuid = '00000000-0000-0000-0000-000000000099';
    $this->schemaName = "tenant_{$this->tenantUuid}";
    $this->domain = 'sandbox.test.mall.local';

    $this->jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));

    // Simular el disco público para aislar pruebas físicas de almacenamiento
    Storage::fake('public');

    // Conmutación determinista de search_path al esquema del tenant de pruebas
    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    // Saneamiento de tablas de catálogo e imágenes calificado estrictamente al esquema Sandbox
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".product_images CASCADE;");
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".variant_attribute_values CASCADE;");
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".product_variants CASCADE;");
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".products CASCADE;");
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".categories CASCADE;");
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".users CASCADE;");

    // Creación del usuario autenticado en el esquema del inquilino
    $this->userUuid = (string) Str::uuid();
    User::create([
        'id' => $this->userUuid,
        'name' => 'Admin Comercio',
        'email' => 'admin@sandbox.test.mall.local',
        'password' => Hash::make('Secret123!'),
        'role' => 'owner',
    ]);

    // Categoría y producto maestro base para las pruebas de carga
    $this->category = Category::create([
        'name' => 'Calzado Deportivo',
        'slug' => 'calzado-deportivo',
        'description' => 'Categoría de calzado',
    ]);

    $this->productId = (string) Str::uuid();
    $this->product = Product::create([
        'id' => $this->productId,
        'category_id' => $this->category->id,
        'name' => 'Calzado Runner Alpha',
        'slug' => 'calzado-runner-alpha',
        'base_price' => 150.00,
        'base_cost_price' => 80.00,
    ]);

    // Generación de token JWT válido con claims de tenencia
    $payload = [
        'iss' => 'https://api.mall.local',
        'sub' => $this->userUuid,
        'tenant_id' => $this->tenantUuid,
        'community_id' => 1,
        'role' => 'owner',
        'iat' => time(),
        'exp' => time() + 3600,
    ];

    $this->validToken = generateTestJwtForImage($payload, $this->jwtSecret);

    $this->headers = [
        'X-Tenant-Domain' => $this->domain,
        'Authorization' => 'Bearer ' . $this->validToken,
        'Accept' => 'application/json',
    ];
});

afterEach(function () {
    // Saneamiento simétrico de la conexión relacional (RN-E01-03.1)
    DB::statement('SET search_path TO public;');
});

test('sube, optimiza y almacena la primera imagen marcándola automáticamente como portada (is_default = true)', function () {
    /** @var TestCase $this */

    // Generar imagen simulada de 800x600 px en JPEG
    $file = UploadedFile::fake()->image('portada.jpg', 800, 600);

    // Se despacha con post() para soportar multipart/form-data
    $response = $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", [
            'image' => $file,
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Imagen procesada y almacenada en WebP exitosamente.')
        ->assertJsonPath('data.is_default', true)
        ->assertJsonPath('data.product_id', $this->productId);

    // Conmutamos nuevamente el search_path porque terminate() lo restableció a public (RN-E01-03.1)
    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    $productImage = ProductImage::where('product_id', $this->productId)->first();
    expect($productImage)->not->toBeNull();
    expect($productImage->is_default)->toBeTrue();
    expect($productImage->sort_order)->toBe(1);

    // Verificar que los archivos físicos existan en el disco público bajo la ruta aislada (RN-E04-03.1)
    Storage::disk('public')->assertExists($productImage->image_path);
    Storage::disk('public')->assertExists($productImage->thumbnail_path);

    // Verificar que las rutas terminen en .webp (RN-E04-03.2)
    expect($productImage->image_path)->toEndWith('.webp');
    expect($productImage->thumbnail_path)->toEndWith('_thumb.webp');
    expect($productImage->image_path)->toStartWith("tenants/{$this->tenantUuid}/products/{$this->productId}/");
});

test('sube una segunda imagen marcándola como no predeterminada (is_default = false)', function () {
    /** @var TestCase $this */

    $file1 = UploadedFile::fake()->image('portada.jpg', 600, 600);
    $file2 = UploadedFile::fake()->image('galeria.png', 500, 500);

    // Primera subida (portada)
    $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", ['image' => $file1])
        ->assertStatus(201);

    // Segunda subida (galería complementaria)
    $response2 = $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", ['image' => $file2]);

    $response2->assertStatus(201)
        ->assertJsonPath('data.is_default', false)
        ->assertJsonPath('data.sort_order', 2);

    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    expect(ProductImage::where('product_id', $this->productId)->count())->toBe(2);
    expect(ProductImage::where('product_id', $this->productId)->where('is_default', true)->count())->toBe(1);
});

test('rechaza la carga si el archivo no es una imagen válida o excede los 2048 KB', function () {
    /** @var TestCase $this */

    // Archivo no soportado (PDF)
    $invalidFile = UploadedFile::fake()->create('documento.pdf', 300, 'application/pdf');

    $response = $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", [
            'image' => $invalidFile,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['image']);

    // Archivo que excede el límite de 2048 KB
    $oversizedFile = UploadedFile::fake()->image('pesada.jpg')->size(3000);

    $responseOversized = $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", [
            'image' => $oversizedFile,
        ]);

    $responseOversized->assertStatus(422)
        ->assertJsonValidationErrors(['image']);
});

test('elimina una imagen física y reasigna la portada si se eliminó la principal', function () {
    /** @var TestCase $this */

    $file1 = UploadedFile::fake()->image('img1.jpg', 400, 400);
    $file2 = UploadedFile::fake()->image('img2.jpg', 400, 400);

    $res1 = $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", ['image' => $file1]);
    $res2 = $this->withHeaders($this->headers)
        ->post("/api/v1/products/{$this->productId}/images", ['image' => $file2]);

    $img1Id = $res1->json('data.id');
    $img2Id = $res2->json('data.id');

    // Eliminar la imagen principal (is_default = true)
    $deleteRes = $this->withHeaders($this->headers)
        ->deleteJson("/api/v1/products/{$this->productId}/images/{$img1Id}");

    $deleteRes->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Imagen eliminada exitosamente.');

    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    // Verificar que la imagen 1 fue eliminada
    expect(ProductImage::find($img1Id))->toBeNull();

    // Verificar que la imagen 2 fue reasignada automáticamente como portada
    $img2 = ProductImage::find($img2Id);
    expect($img2)->not->toBeNull();
    expect($img2->is_default)->toBeTrue();
});