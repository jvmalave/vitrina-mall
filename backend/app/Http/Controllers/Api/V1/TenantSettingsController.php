<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\TenantSettingsRequest;
use App\Http\Requests\Tenant\UpdateTenantSettingsRequest;
use App\Services\Tenant\TenantSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantSettingsController extends Controller
{
    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService
    ) {}

    /**
     * Retorna la configuración pública, identidad de marca y branding del inquilino resuelto.
     */
    public function show(TenantSettingsRequest $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid($request);

        if (! $tenantUuid) {
            return response()->json([
                'success' => false,
                'error'   => 'No se pudo resolver el contexto del inquilino activo.',
            ], Response::HTTP_NOT_FOUND);
        }

        $settings = $this->tenantSettingsService->getPublicSettingsByUuid($tenantUuid);

        if (! $settings) {
            return response()->json([
                'success' => false,
                'error'   => 'Inquilino no encontrado en la gobernanza central.',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'success' => true,
            'data'    => $settings,
        ], Response::HTTP_OK);
    }

    /**
     * Retorna la configuración administrativa completa de la tienda incluyendo nivel de plan y pasarelas (Backoffice).
     */
    public function adminShow(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = $user?->role ?? $request->attributes->get('jwt_role');

        if (! in_array($role, ['owner', 'manager'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso restringido exclusivamente para Propietarios (Owner) y Administradores (Manager).',
            ], Response::HTTP_FORBIDDEN);
        }

        $tenantUuid = $this->resolveTenantUuid($request);
        if (! $tenantUuid) {
            return response()->json([
                'success' => false,
                'error'   => 'No se pudo resolver el contexto del inquilino activo.',
            ], Response::HTTP_NOT_FOUND);
        }

        $settings = $this->tenantSettingsService->getAdminSettingsByUuid($tenantUuid);

        return response()->json([
            'success' => true,
            'data'    => $settings,
        ], Response::HTTP_OK);
    }

    /**
     * Actualiza la configuración de la tienda validando el nivel de plan de suscripción,
     * registrando pista WORM e invalidando la caché en Redis (US-S3-03 / CU-11).
     */
    public function update(UpdateTenantSettingsRequest $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid($request);
        if (! $tenantUuid) {
            return response()->json([
                'success' => false,
                'error'   => 'No se pudo resolver el contexto del inquilino activo.',
            ], Response::HTTP_NOT_FOUND);
        }

        $userId = (string) ($request->user()?->id ?? $request->attributes->get('jwt_sub') ?? '');

        $updated = $this->tenantSettingsService->updateAdminSettings(
            $tenantUuid,
            $request->validated(),
            $userId !== '' ? $userId : null
        );

        return response()->json([
            'success' => true,
            'message' => 'Configuración comercial, fiscal y de pagos actualizada exitosamente.',
            'data'    => $updated,
        ], Response::HTTP_OK);
    }

    /**
     * Sube y almacena el logotipo o banner hero de la tienda en el directorio aislado del inquilino
     * (POST /api/v1/admin/settings/media).
     */
    public function uploadMedia(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = $user?->role ?? $request->attributes->get('jwt_role');

        if (! in_array($role, ['owner', 'manager'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso restringido exclusivamente para Propietarios (Owner) y Administradores (Manager).',
            ], Response::HTTP_FORBIDDEN);
        }

        $tenantUuid = $this->resolveTenantUuid($request);
        if (! $tenantUuid) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo resolver el contexto del inquilino activo.',
            ], Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:logo,banner'],
            'file' => ['required', 'image', 'mimes:jpeg,jpg,png,webp,svg', 'max:4096'],
        ]);

        $type = (string) $validated['type'];
        $uploadedFile = $request->file('file');
        $ext = strtolower($uploadedFile->getClientOriginalExtension() ?: 'webp');
        $filename = $type . '_' . now('UTC')->format('YmdHis') . '.' . $ext;
        $directory = "tenants/{$tenantUuid}/branding";

        $path = $uploadedFile->storeAs($directory, $filename, 'public');
        $publicUrl = '/storage/' . ltrim((string) $path, '/');

        $updated = $this->tenantSettingsService->updateBrandingMediaUrl(
            tenantUuid: $tenantUuid,
            type: $type,
            publicUrl: $publicUrl,
            userId: (string) ($user?->id ?? $request->attributes->get('jwt_sub') ?? '') ?: null,
        );

        return response()->json([
            'success' => true,
            'message' => $type === 'logo'
                ? 'Logotipo actualizado y sincronizado con la vitrina.'
                : 'Banner promocional actualizado y sincronizado con la vitrina.',
            'data'    => [
                'type'     => $type,
                'url'      => $publicUrl,
                'settings' => $updated,
            ],
        ], Response::HTTP_OK);
    }

    private function resolveTenantUuid(Request $request): ?string
    {
        $tenantContext = (app()->bound('current_tenant') ? app('current_tenant') : null)
            ?? (app()->bound('currentTenant') ? app('currentTenant') : null);

        return $tenantContext?->uuid ?? $request->attributes->get('tenant_uuid');
    }
}
