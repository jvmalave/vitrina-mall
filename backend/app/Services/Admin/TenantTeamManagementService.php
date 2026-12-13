<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\Audit\ForensicAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Servicio de Dominio para la gestión de miembros del equipo administrativo
 * (owner, manager, staff) con ciclo de vida Activo / Inactivo / Revocado.
 */
class TenantTeamManagementService
{
    public const ADMIN_ROLES = ['owner', 'manager', 'staff'];

    public function __construct(
        private readonly ForensicAuditService $auditService
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTeamMembers(): array
    {
        $rows = DB::table('users')
            ->whereIn('role', self::ADMIN_ROLES)
            ->whereNull('deleted_at')
            ->orderByRaw("CASE role WHEN 'owner' THEN 1 WHEN 'manager' THEN 2 WHEN 'staff' THEN 3 ELSE 4 END")
            ->orderBy('created_at')
            ->get(['id', 'name', 'email', 'role', 'is_active', 'can_operate_pos', 'created_at', 'updated_at']);

        return $rows->map(fn (object $u): array => [
            'id' => (string) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            'role' => (string) $u->role,
            'is_active' => (bool) ($u->is_active ?? true),
            'can_operate_pos' => in_array((string) $u->role, ['owner', 'manager'], true) ? true : (bool) ($u->can_operate_pos ?? false),
            'created_at' => $u->created_at ? (string) $u->created_at : null,
            'updated_at' => $u->updated_at ? (string) $u->updated_at : null,
        ])->toArray();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createTeamMember(
        array $data,
        string $actorRole,
        ?string $actorUserId,
        ?string $tenantUuid
    ): array {
        $this->assertCanManageTeam($actorRole);

        $targetRole = (string) $data['role'];
        if ($targetRole === 'owner' && $actorRole !== 'owner') {
            throw new RuntimeException('Solo un propietario (owner) puede asignar el rol owner a otro usuario.');
        }

        $userId = (string) Str::uuid();
        $nowUtc = now('UTC')->format('Y-m-d H:i:s');

        DB::transaction(function () use ($userId, $data, $targetRole, $nowUtc, $actorUserId, $tenantUuid): void {
            DB::table('users')->insert([
                'id' => $userId,
                'name' => (string) $data['name'],
                'email' => (string) $data['email'],
                'password' => Hash::make((string) $data['password']),
                'role' => $targetRole,
                'is_active' => true,
                'can_operate_pos' => in_array($targetRole, ['owner', 'manager'], true) ? true : (bool) ($data['can_operate_pos'] ?? false),
                'must_change_password' => true,
                'password_changed_at' => null,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            $this->auditService->recordEvent(
                action: 'TENANT_TEAM_MEMBER_CREATED',
                entityType: 'Tenant\User',
                entityId: $userId,
                beforeState: [],
                afterState: [
                    'id' => $userId,
                    'name' => (string) $data['name'],
                    'email' => (string) $data['email'],
                    'role' => $targetRole,
                    'is_active' => true,
                'can_operate_pos' => in_array($targetRole, ['owner', 'manager'], true) ? true : (bool) ($data['can_operate_pos'] ?? false),
                'must_change_password' => true,
                'password_changed_at' => null,
                ],
                tenantId: $tenantUuid,
                userId: $actorUserId
            );
        });

        return [
            'id' => $userId,
            'name' => (string) $data['name'],
            'email' => (string) $data['email'],
            'role' => $targetRole,
            'is_active' => true,
                'can_operate_pos' => in_array($targetRole, ['owner', 'manager'], true) ? true : (bool) ($data['can_operate_pos'] ?? false),
                'must_change_password' => true,
                'password_changed_at' => null,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateTeamMember(
        string $targetUserId,
        array $data,
        string $actorRole,
        ?string $actorUserId,
        ?string $tenantUuid
    ): array {
        $this->assertCanManageTeam($actorRole);

        $existing = DB::table('users')
            ->where('id', $targetUserId)
            ->whereIn('role', self::ADMIN_ROLES)
            ->whereNull('deleted_at')
            ->first();

        if (! $existing) {
            throw new InvalidArgumentException('El colaborador solicitado no existe en esta tienda.');
        }

        $newRole = (string) $data['role'];

        if (($existing->role === 'owner' || $newRole === 'owner') && $actorRole !== 'owner') {
            throw new RuntimeException('Solo un propietario (owner) puede modificar o promover cuentas con rol owner.');
        }


        if ($existing->role === 'owner' && $newRole !== 'owner') {
            $ownersCount = (int) DB::table('users')
                ->where('role', 'owner')
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->count();

            if ($ownersCount <= 1) {
                throw new InvalidArgumentException('No es posible cambiar el rol del último propietario (owner) activo de la tienda.');
            }
        }

        $nowUtc = now('UTC')->format('Y-m-d H:i:s');
        $updatePayload = [
            'name' => (string) $data['name'],
            'email' => (string) $data['email'],
            'role' => $newRole,
            'can_operate_pos' => in_array($newRole, ['owner', 'manager'], true) ? true : (bool) ($data['can_operate_pos'] ?? $existing->can_operate_pos ?? false),
            'updated_at' => $nowUtc,
        ];

        $passwordChanged = false;
        if (! empty($data['password'])) {
            $updatePayload['password'] = Hash::make((string) $data['password']);
            $passwordChanged = true;
        }

        DB::transaction(function () use ($targetUserId, $existing, $updatePayload, $passwordChanged, $actorUserId, $tenantUuid): void {
            DB::table('users')
                ->where('id', $targetUserId)
                ->update($updatePayload);

            $this->auditService->recordEvent(
                action: 'TENANT_TEAM_MEMBER_UPDATED',
                entityType: 'Tenant\User',
                entityId: $targetUserId,
                beforeState: [
                    'name' => (string) $existing->name,
                    'email' => (string) $existing->email,
                    'role' => (string) $existing->role,
                ],
                afterState: [
                    'name' => $updatePayload['name'],
                    'email' => $updatePayload['email'],
                    'role' => $updatePayload['role'],
                    'password_changed' => $passwordChanged,
                ],
                tenantId: $tenantUuid,
                userId: $actorUserId
            );
        });

        return [
            'id' => $targetUserId,
            'name' => $updatePayload['name'],
            'email' => $updatePayload['email'],
            'role' => $updatePayload['role'],
            'is_active' => (bool) ($existing->is_active ?? true),
            'can_operate_pos' => (bool) $updatePayload['can_operate_pos'],
            'created_at' => $existing->created_at ? (string) $existing->created_at : null,
            'updated_at' => $nowUtc,
        ];
    }

    /**
     * Activa o desactiva temporalmente un colaborador sin revocar definitivamente su cuenta.
     *
     * @return array<string, mixed>
     */
    public function toggleMemberStatus(
        string $targetUserId,
        string $actorRole,
        ?string $actorUserId,
        ?string $tenantUuid
    ): array {
        $this->assertCanManageTeam($actorRole);

        if ($actorUserId !== null && $actorUserId === $targetUserId) {
            throw new InvalidArgumentException('No puedes desactivar tu propia cuenta de usuario activa.');
        }

        $existing = DB::table('users')
            ->where('id', $targetUserId)
            ->whereIn('role', self::ADMIN_ROLES)
            ->whereNull('deleted_at')
            ->first();

        if (! $existing) {
            throw new InvalidArgumentException('El colaborador solicitado no existe o ya fue revocado.');
        }

        if ($existing->role === 'owner' && $actorRole !== 'owner') {
            throw new RuntimeException('Solo un propietario (owner) puede suspender o reactivar a otro propietario.');
        }

        $currentActive = (bool) ($existing->is_active ?? true);
        $nextActive = ! $currentActive;

        if ($nextActive) {
            app(\App\Services\Tenant\PlanFeatureGuardService::class)->assertCanAddCollaborator((string) $existing->role);
        }

        if ($existing->role === 'owner' && ! $nextActive) {
            $ownersCount = (int) DB::table('users')
                ->where('role', 'owner')
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->count();

            if ($ownersCount <= 1) {
                throw new InvalidArgumentException('No es posible desactivar al último propietario (owner) activo de la tienda.');
            }
        }

        $nowUtc = now('UTC')->format('Y-m-d H:i:s');

        DB::transaction(function () use ($targetUserId, $existing, $currentActive, $nextActive, $nowUtc, $actorUserId, $tenantUuid): void {
            DB::table('users')
                ->where('id', $targetUserId)
                ->update([
                    'is_active' => $nextActive,
                    'updated_at' => $nowUtc,
                ]);

            $this->auditService->recordEvent(
                action: $nextActive ? 'TENANT_TEAM_MEMBER_ACTIVATED' : 'TENANT_TEAM_MEMBER_DEACTIVATED',
                entityType: 'Tenant\User',
                entityId: $targetUserId,
                beforeState: ['is_active' => $currentActive],
                afterState: ['is_active' => $nextActive],
                tenantId: $tenantUuid,
                userId: $actorUserId
            );
        });

        return [
            'id' => $targetUserId,
            'name' => (string) $existing->name,
            'email' => (string) $existing->email,
            'role' => (string) $existing->role,
            'is_active' => $nextActive,
            'can_operate_pos' => in_array((string) $existing->role, ['owner', 'manager'], true) ? true : (bool) ($existing->can_operate_pos ?? false),
            'created_at' => $existing->created_at ? (string) $existing->created_at : null,
            'updated_at' => $nowUtc,
        ];
    }

    /**
     * Revoca definitivamente el acceso de un colaborador mediante soft-delete auditado.
     */
    public function removeTeamMember(
        string $targetUserId,
        string $actorRole,
        ?string $actorUserId,
        ?string $tenantUuid
    ): void {
        $this->assertCanManageTeam($actorRole);

        if ($actorUserId !== null && $actorUserId === $targetUserId) {
            throw new InvalidArgumentException('No puedes revocar tu propia cuenta de usuario activa.');
        }

        $existing = DB::table('users')
            ->where('id', $targetUserId)
            ->whereIn('role', self::ADMIN_ROLES)
            ->whereNull('deleted_at')
            ->first();

        if (! $existing) {
            throw new InvalidArgumentException('El colaborador solicitado no existe o ya fue revocado.');
        }

        if ($existing->role === 'owner') {
            if ($actorRole !== 'owner') {
                throw new RuntimeException('Solo un propietario (owner) puede revocar el acceso de otro propietario.');
            }

            $ownersCount = (int) DB::table('users')
                ->where('role', 'owner')
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->count();

            if ($ownersCount <= 1) {
                throw new InvalidArgumentException('No se puede revocar al último propietario (owner) activo de la tienda.');
            }
        }

        $nowUtc = now('UTC')->format('Y-m-d H:i:s');

        DB::transaction(function () use ($targetUserId, $existing, $nowUtc, $actorUserId, $tenantUuid): void {
            DB::table('users')
                ->where('id', $targetUserId)
                ->update([
                    'is_active' => false,
                    'deleted_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ]);

            $this->auditService->recordEvent(
                action: 'TENANT_TEAM_MEMBER_REVOKED',
                entityType: 'Tenant\User',
                entityId: $targetUserId,
                beforeState: [
                    'name' => (string) $existing->name,
                    'email' => (string) $existing->email,
                    'role' => (string) $existing->role,
                    'is_active' => (bool) ($existing->is_active ?? true),
                ],
                afterState: [
                    'is_active' => false,
                    'deleted_at' => $nowUtc,
                ],
                tenantId: $tenantUuid,
                userId: $actorUserId
            );
        });
    }

    private function assertCanManageTeam(string $actorRole): void
    {
        if (! in_array($actorRole, ['owner', 'manager'], true)) {
            throw new RuntimeException('Acceso denegado: solo perfiles owner o manager pueden gestionar el equipo de la tienda.');
        }
    }
}
