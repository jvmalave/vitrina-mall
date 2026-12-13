<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreTenantUserRequest;
use App\Http\Requests\Admin\UpdateTenantUserRequest;
use App\Services\Admin\TenantTeamManagementService;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * Controlador Delgado para administración de usuarios y roles del equipo (owner, manager, staff)
 * dentro de la configuración de la tienda (RN-E05-01.1).
 */
class TenantUserController extends Controller
{
    public function __construct(
        private readonly TenantTeamManagementService $teamService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actorRole = $this->resolveActorRole($request);
        if (! in_array($actorRole, ['owner', 'manager'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No tienes permisos para consultar los usuarios administrativos de esta tienda.',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->teamService->listTeamMembers(),
        ]);
    }

    public function store(StoreTenantUserRequest $request): JsonResponse
    {
        try {
            app(PlanFeatureGuardService::class)->assertCanAddCollaborator((string) ($request->input('role', 'staff')));
            $member = $this->teamService->createTeamMember(
                data: $request->validated(),
                actorRole: $this->resolveActorRole($request),
                actorUserId: $this->resolveActorUserId($request),
                tenantUuid: $this->resolveTenantUuid($request)
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Colaborador registrado exitosamente en el equipo de la tienda.',
                'data' => $member,
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function update(UpdateTenantUserRequest $request, string $userId): JsonResponse
    {
        try {
            $member = $this->teamService->updateTeamMember(
                targetUserId: $userId,
                data: $request->validated(),
                actorRole: $this->resolveActorRole($request),
                actorUserId: $this->resolveActorUserId($request),
                tenantUuid: $this->resolveTenantUuid($request)
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Datos y rol del colaborador actualizados correctamente.',
                'data' => $member,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }


    public function toggleStatus(Request $request, string $userId): JsonResponse
    {
        try {
            $member = $this->teamService->toggleMemberStatus(
                targetUserId: $userId,
                actorRole: $this->resolveActorRole($request),
                actorUserId: $this->resolveActorUserId($request),
                tenantUuid: $this->resolveTenantUuid($request)
            );

            $label = $member['is_active'] ? 'activado' : 'desactivado temporalmente';

            return response()->json([
                'status' => 'success',
                'message' => "Colaborador {$label} correctamente.",
                'data' => $member,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function destroy(Request $request, string $userId): JsonResponse
    {
        try {
            $this->teamService->removeTeamMember(
                targetUserId: $userId,
                actorRole: $this->resolveActorRole($request),
                actorUserId: $this->resolveActorUserId($request),
                tenantUuid: $this->resolveTenantUuid($request)
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Acceso del colaborador revocado correctamente.',
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function resolveActorRole(Request $request): string
    {
        $role = $request->attributes->get('jwt_role');
        if (is_string($role) && $role !== '') {
            return $role;
        }

        $user = $request->user();
        if ($user && isset($user->role) && is_string($user->role)) {
            return $user->role;
        }

        return 'staff';
    }

    private function resolveActorUserId(Request $request): ?string
    {
        $sub = $request->attributes->get('jwt_sub');
        if (is_string($sub) && $sub !== '') {
            return $sub;
        }

        $user = $request->user();
        if ($user && isset($user->id)) {
            return (string) $user->id;
        }

        return null;
    }

    private function resolveTenantUuid(Request $request): ?string
    {
        $tenantId = $request->attributes->get('jwt_tenant_id');
        if (is_string($tenantId) && $tenantId !== '') {
            return $tenantId;
        }

        if (app()->bound('currentTenant')) {
            $tenant = app('currentTenant');
            if (is_object($tenant) && isset($tenant->uuid)) {
                return (string) $tenant->uuid;
            }
        }

        return null;
    }
}
