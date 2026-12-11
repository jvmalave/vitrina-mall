<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Services\AI\VitrinaAiStudioService;
use App\Services\Audit\ForensicAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiGovernanceAdminController extends Controller
{
    public function __construct(
        private readonly VitrinaAiStudioService $aiStudioService,
        private readonly ForensicAuditService $auditService,
    ) {}

    public function overview(): JsonResponse
    {
        $plans = DB::table('tenancy.plans')
            ->orderBy('level')
            ->get(['id', 'name', 'slug', 'level', 'monthly_price', 'max_products', 'ai_monthly_credits', 'is_active']);

        $tenants = DB::table('tenancy.tenants as t')
            ->leftJoin('tenancy.communities as c', 'c.id', '=', 't.community_id')
            ->select('t.id', 't.uuid', 't.name', 't.slug', 't.status', 'c.name as community_name')
            ->orderBy('t.name')
            ->get();

        $items = $tenants->map(function ($t) {
            $status = $this->aiStudioService->getCreditsStatus((string) $t->uuid);
            return [
                'id' => (int) $t->id,
                'uuid' => (string) $t->uuid,
                'name' => (string) $t->name,
                'slug' => (string) $t->slug,
                'status' => (string) $t->status,
                'community_name' => (string) ($t->community_name ?? 'Sin Comunidad'),
                'plan_name' => $status['plan_name'],
                'plan_level' => $status['plan_level'],
                'plan_quota' => $status['plan_quota'],
                'quota_source' => $status['quota_source'],
                'monthly_quota' => $status['monthly_quota'],
                'used_credits' => $status['used_credits'],
                'remaining_credits' => $status['remaining_credits'],
                'provider' => $status['provider'],
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => now('UTC')->format('Y-m'),
                'active_driver' => config('services.gemini.api_key') ? 'google-gemini-api' : 'vitrina-local-engine',
                'active_model' => config('services.gemini.model', 'gemini-flash-lite-latest'),
                'plans' => $plans,
                'tenants' => $items,
            ],
        ]);
    }

    public function updatePlanQuota(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'ai_monthly_credits' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        $plan = DB::table('tenancy.plans')->where('id', $id)->first();
        if (!$plan) {
            return response()->json([
                'status' => 'error',
                'message' => 'Plan de suscripción no encontrado.',
            ], 404);
        }

        $newCredits = (int) $validated['ai_monthly_credits'];

        DB::table('tenancy.plans')
            ->where('id', $id)
            ->update([
                'ai_monthly_credits' => $newCredits,
                'updated_at' => now('UTC'),
            ]);

        $this->auditService->recordEvent(
            action: 'SAAS_PLAN_AI_CREDITS_UPDATED',
            entityType: 'Tenancy\\Plan',
            entityId: (string) $plan->slug,
            beforeState: ['ai_monthly_credits' => (int) $plan->ai_monthly_credits],
            afterState: ['ai_monthly_credits' => $newCredits],
        );

        return response()->json([
            'status' => 'success',
            'message' => "Cuota mensual de Créditos IA actualizada a {$newCredits} para {$plan->name}.",
            'data' => DB::table('tenancy.plans')->where('id', $id)->first(),
        ]);
    }

    public function updateTenantQuota(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'monthly_quota' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'reset_to_plan' => ['nullable', 'boolean'],
        ]);

        $tenant = DB::table('tenancy.tenants')->where('id', $id)->first();
        if (!$tenant) {
            return response()->json([
                'status' => 'error',
                'message' => 'Comercio no encontrado.',
            ], 404);
        }

        $before = $this->aiStudioService->getCreditsStatus((string) $tenant->uuid);
        $resetToPlan = (bool) ($validated['reset_to_plan'] ?? false);

        if ($resetToPlan) {
            $updated = $this->aiStudioService->resetTenantQuotaToPlan((string) $tenant->uuid);
            $msg = "Cuota de {$tenant->name} restablecida a su plan contratado ({$updated['monthly_quota']} créditos/mes).";
        } else {
            $quota = (int) ($validated['monthly_quota'] ?? $before['monthly_quota']);
            $updated = $this->aiStudioService->setTenantMonthlyQuota((string) $tenant->uuid, $quota);
            $msg = "Cuota mensual personalizada actualizada a {$quota} Créditos IA para {$tenant->name}.";
        }

        $this->auditService->recordEvent(
            action: 'TENANT_AI_CREDITS_UPDATED',
            entityType: 'Tenancy\\Tenant',
            entityId: (string) $tenant->uuid,
            beforeState: [
                'monthly_quota' => $before['monthly_quota'],
                'quota_source' => $before['quota_source'],
            ],
            afterState: [
                'monthly_quota' => $updated['monthly_quota'],
                'quota_source' => $updated['quota_source'],
            ],
            tenantId: (string) $tenant->uuid,
        );

        return response()->json([
            'status' => 'success',
            'message' => $msg,
            'data' => $updated,
        ]);
    }
}
