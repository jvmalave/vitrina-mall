<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

it('bloquea el acceso cruzado si el tenant_id del token no coincide con el inquilino resuelto', function () {
    // 1. Simular la configuración de dos inquilinos distintos (Bi-Nivel)
    $tenantA = (object) ['uuid' => 'uuid-tienda-a-1234', 'domain' => 'tienda-a.mall.local'];
    $tenantB = (object) ['uuid' => 'uuid-tienda-b-5678', 'domain' => 'tienda-b.mall.local'];

    // 2. Crear una instancia de usuario en memoria asignando el ID de forma explícita
    $user = new User();
    $user->id = 'user-uuid-9999';
    $user->role = 'owner';

    // 3. Emitir un token legítimo pero anclado criptográficamente al Tenant A (RN-E01-04.2)
    $tokenForTenantA = auth()->guard('api')->claims([
        'tenant_id' => $tenantA->uuid,
        'role'      => $user->role,
    ])->login($user);

    // 4. Registrar una ruta de prueba protegida por el guardia
    Route::middleware(['tenant.auth'])->get('/api/v1/protected-test', function () {
        return response()->json(['message' => 'Acceso concedido']);
    });

    // 5. Simular que el TenantResolverMiddleware detectó que estamos visitando la Tienda B
    app()->instance('currentTenant', $tenantB);

    // 6. Intentar consumir la ruta de la Tienda B usando el token emitido para la Tienda A
    $response = $this->withToken($tokenForTenantA)->getJson('/api/v1/protected-test');

    // 7. Afirmar que el sistema bloquea la brecha de seguridad con un 403 Forbidden
    $response->assertStatus(403)
            ->assertJson(['error' => 'Cross-tenant access prohibited']);
});