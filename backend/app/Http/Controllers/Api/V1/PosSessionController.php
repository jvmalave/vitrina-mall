<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PosSessionController extends Controller
{
    public function current(Request $request, PlanFeatureGuardService $guard): JsonResponse
    {
        $user = $request->user();
        $userRole = (string) ($user?->role ?? 'staff');
        $canViewHistory = in_array($userRole, ['owner', 'manager'], true);
        $policy = $guard->getPosSessionPolicy();

        if (! Schema::hasTable('pos_sessions')) {
            return response()->json([
                'data' => [
                    'policy' => $policy,
                    'can_view_history' => $canViewHistory,
                'can_operate_pos' => $this->resolveCanOperatePos($request),
                    'my_session' => null,
                    'open_sessions' => [],
                    'recent_closed' => [],
                ],
            ]);
        }

        $openSessions = DB::table('pos_sessions')
            ->where('status', 'open')
            ->orderByDesc('opened_at')
            ->get()
            ->map(fn ($row) => $this->formatSession($row))
            ->values();

        $mySession = $openSessions->firstWhere('user_id', (string) ($user?->id ?? ''));

        $recentClosed = $canViewHistory
            ? DB::table('pos_sessions')
                ->where('status', 'closed')
                ->orderByDesc('closed_at')
                ->limit(10)
                ->get()
                ->map(fn ($row) => $this->formatSession($row))
                ->values()
            : collect();

        return response()->json([
            'data' => [
                'policy' => $policy,
                'can_view_history' => $canViewHistory,
                'can_operate_pos' => $this->resolveCanOperatePos($request),
                'my_session' => $mySession,
                'open_sessions' => $openSessions,
                'recent_closed' => $recentClosed,
            ],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $userRole = (string) ($request->user()?->role ?? 'staff');
        if (! in_array($userRole, ['owner', 'manager'], true)) {
            return response()->json([
                'message' => 'Solo el propietario (Owner) o un Gerente (Manager) puede consultar el historial de cierres de caja.',
            ], 403);
        }

        if (! Schema::hasTable('pos_sessions')) {
            return response()->json(['data' => []]);
        }

        $sessions = DB::table('pos_sessions')
            ->where('status', 'closed')
            ->orderByDesc('closed_at')
            ->limit(50)
            ->get()
            ->map(fn ($row) => $this->formatSession($row))
            ->values();

        return response()->json(['data' => $sessions]);
    }

    public function open(Request $request, PlanFeatureGuardService $guard): JsonResponse
    {
        $validated = $request->validate([
            'register_label' => ['nullable', 'string', 'max:100'],
            'opening_cash_usd' => ['nullable', 'numeric', 'min:0'],
            'opening_cash_ves' => ['nullable', 'numeric', 'min:0'],
            'force_takeover' => ['nullable', 'boolean'],
            'takeover_closing_cash_usd' => ['nullable', 'numeric', 'min:0'],
            'takeover_closing_cash_ves' => ['nullable', 'numeric', 'min:0'],
            'takeover_closing_notes' => ['nullable', 'string', 'max:500'],
            'operator_password' => ['required', 'string'],
        ]);

        $user = $request->user();
        $userId = (string) ($user?->id ?? '');
        $userName = (string) ($user?->name ?? 'Operador');
        $userRole = (string) ($user?->role ?? 'staff');
        $policy = $guard->getPosSessionPolicy();

        if (! $this->resolveCanOperatePos($request)) {
            return response()->json([
                'message' => 'No tienes permiso para abrir o cerrar caja POS. Solicita al propietario o gerente que active tu permiso de Caja POS en Equipo y Roles.',
            ], 403);
        }

        // Capa de seguridad: validar contraseña del operador autenticado
        $storedHash = (string) ($user?->password ?? '');
        if ($storedHash === '' && $userId !== '' && Schema::hasTable('users')) {
            $storedHash = (string) (DB::table('users')->where('id', $userId)->value('password') ?? '');
        }

        if ($storedHash === '' || ! Hash::check((string) $validated['operator_password'], $storedHash)) {
            return response()->json([
                'message' => 'Contraseña incorrecta. Verifica tu identidad para abrir la caja POS.',
                'errors' => [
                    'operator_password' => ['La contraseña ingresada no coincide con tu cuenta.'],
                ],
            ], 422);
        }

        // Si ya tiene una sesión abierta, retornarla directamente
        $existingMine = DB::table('pos_sessions')
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->first();

        if ($existingMine) {
            return response()->json([
                'message' => 'Ya tienes una caja POS abierta.',
                'data' => $this->formatSession($existingMine),
            ]);
        }

        // Relevo de caja en modo 1 Caja (solo owner o manager)
        $forceTakeover = (bool) ($validated['force_takeover'] ?? false);
        if ($policy['mode'] === 'single_register' && $forceTakeover) {
            if (! in_array($userRole, ['owner', 'manager'], true)) {
                return response()->json([
                    'message' => 'Solo el propietario (Owner) o un Gerente (Manager) puede relevar una caja abierta por otro usuario.',
                ], 403);
            }

            $takeoverNotes = trim((string) ($validated['takeover_closing_notes'] ?? ''));
            $baseNote = "Cerrada por relevo de caja (Modo 1 Caja) por {$userName}.";
            $finalNote = $takeoverNotes !== '' ? "{$baseNote} Obs: {$takeoverNotes}" : $baseNote;

            $updatePayload = [
                'status' => 'closed',
                'closed_at' => now('UTC'),
                'closing_notes' => $finalNote,
                'updated_at' => now('UTC'),
            ];

            if (array_key_exists('takeover_closing_cash_usd', $validated) && $validated['takeover_closing_cash_usd'] !== null) {
                $updatePayload['closing_cash_usd'] = round((float) $validated['takeover_closing_cash_usd'], 2);
            }
            if (array_key_exists('takeover_closing_cash_ves', $validated) && $validated['takeover_closing_cash_ves'] !== null) {
                $updatePayload['closing_cash_ves'] = round((float) $validated['takeover_closing_cash_ves'], 2);
            }

            DB::table('pos_sessions')
                ->where('status', 'open')
                ->update($updatePayload);
        } else {
            $guard->assertCanOpenPosSession($userId);
        }

        $id = (string) Str::uuid();
        $now = now('UTC');

        DB::table('pos_sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'user_name' => $userName,
            'register_label' => trim((string) ($validated['register_label'] ?? '')) ?: 'Caja Principal',
            'status' => 'open',
            'opening_cash_usd' => round((float) ($validated['opening_cash_usd'] ?? 0), 2),
            'opening_cash_ves' => round((float) ($validated['opening_cash_ves'] ?? 0), 2),
            'sales_count' => 0,
            'total_sales_usd' => 0,
            'payment_breakdown' => json_encode([], JSON_UNESCAPED_UNICODE),
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $created = DB::table('pos_sessions')->where('id', $id)->first();

        return response()->json([
            'message' => 'Caja POS abierta correctamente.',
            'data' => $this->formatSession($created),
        ], 201);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'closing_cash_usd' => ['nullable', 'numeric', 'min:0'],
            'closing_cash_ves' => ['nullable', 'numeric', 'min:0'],
            'closing_notes' => ['nullable', 'string', 'max:500'],
            'verified_methods' => ['nullable', 'array'],
            'verified_methods.*' => ['string', 'max:50'],
        ]);

        $session = DB::table('pos_sessions')->where('id', $id)->first();
        if (! $session || $session->status !== 'open') {
            return response()->json(['message' => 'La sesión de caja no existe o ya fue cerrada.'], 404);
        }

        $user = $request->user();
        $userId = (string) ($user?->id ?? '');
        $userRole = (string) ($user?->role ?? 'staff');

        if ((string) $session->user_id !== $userId && ! in_array($userRole, ['owner', 'manager'], true)) {
            return response()->json(['message' => 'No tienes permisos para cerrar la caja de otro colaborador.'], 403);
        }

        $breakdown = is_string($session->payment_breakdown)
            ? (json_decode($session->payment_breakdown, true) ?? [])
            : (is_array($session->payment_breakdown) ? $session->payment_breakdown : []);
        if (array_key_exists('verified_methods', $validated)) {
            $breakdown['_verified_methods'] = array_values(array_unique(array_map('strval', $validated['verified_methods'] ?? [])));
        }

        $now = now('UTC');
        DB::table('pos_sessions')->where('id', $id)->update([
            'payment_breakdown' => json_encode($breakdown, JSON_UNESCAPED_UNICODE),
            'status' => 'closed',
            'closing_cash_usd' => isset($validated['closing_cash_usd']) ? round((float) $validated['closing_cash_usd'], 2) : null,
            'closing_cash_ves' => isset($validated['closing_cash_ves']) ? round((float) $validated['closing_cash_ves'], 2) : null,
            'closing_notes' => $validated['closing_notes'] ?? null,
            'closed_at' => $now,
            'updated_at' => $now,
        ]);

        $closed = DB::table('pos_sessions')->where('id', $id)->first();

        return response()->json([
            'message' => 'Caja cerrada y arqueo registrado correctamente.',
            'data' => $this->formatSession($closed),
        ]);
    }

    private function resolveCanOperatePos(Request $request): bool
    {
        $user = $request->user();
        $role = (string) ($user?->role ?? 'staff');
        if (in_array($role, ['owner', 'manager'], true)) {
            return true;
        }

        $userId = (string) ($user?->id ?? '');
        if ($userId === '' || ! Schema::hasTable('users') || ! Schema::hasColumn('users', 'can_operate_pos')) {
            return false;
        }

        return (bool) DB::table('users')->where('id', $userId)->value('can_operate_pos');
    }

    private function formatSession(object $row): array
    {
        $breakdown = is_string($row->payment_breakdown)
            ? (json_decode($row->payment_breakdown, true) ?: [])
            : ((array) ($row->payment_breakdown ?? []));

        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'user_name' => $row->user_name,
            'register_label' => $row->register_label,
            'status' => $row->status,
            'opening_cash_usd' => (float) $row->opening_cash_usd,
            'opening_cash_ves' => (float) $row->opening_cash_ves,
            'closing_cash_usd' => $row->closing_cash_usd !== null ? (float) $row->closing_cash_usd : null,
            'closing_cash_ves' => $row->closing_cash_ves !== null ? (float) $row->closing_cash_ves : null,
            'sales_count' => (int) $row->sales_count,
            'total_sales_usd' => (float) $row->total_sales_usd,
            'payment_breakdown' => $breakdown,
            'closing_notes' => $row->closing_notes,
            'opened_at' => $row->opened_at,
            'closed_at' => $row->closed_at,
        ];
    }
}
