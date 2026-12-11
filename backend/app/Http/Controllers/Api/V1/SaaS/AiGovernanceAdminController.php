<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Services\AI\VitrinaAiStudioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiGovernanceAdminController extends Controller
{
    public function __construct(
        private readonly VitrinaAiStudioService $aiStudioService
    ) {}

    public function overview(): JsonResponse
    {
        $tenants = DB::table('tenancy.tenants')
            ->select('id', 'uuid', 'name', 'slug', 'status')
            ->orderBy('name')
            ->get();

        $items = $tenants->map(function ($t) {
            $status = $this->aiStudioService->getCreditsStatus((string) $t->uuid);
            return [
                'id' => $t->id,
                'uuid' => $t->uuid,
                'name' => $t->name,
                'slug' => $t->slug,
                'status' => $t->status,
                'monthly_quota' => $status['monthly_quota'],
                'used_credits' => $status['used_credits'],
                'remaining_credits' => $status['remaining_credits'],
                'provider' => $status['provider'],
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'active_driver' => config('services.gemini.api_key') ? 'google-gemini-api' : 'vitrina-local-engine',
                'active_model' => config('services.gemini.model', 'gemini-2.5-flash'),
                'tenants' => $items,
            ],
        ]);
    }

    public function updateTenantQuota(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'monthly_quota' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        $tenant = DB::table('tenancy.tenants')->where('id', $id)->first();
        if (!$tenant) {
            return response()->json([
                'status' => 'error',
                'message' => 'Comercio no encontrado.',
            ], 404);
        }

        $updated = $this->aiStudioService->setTenantMonthlyQuota(
            (string) $tenant->uuid,
            (int) $validated['monthly_quota']
        );

        return response()->json([
            'status' => 'success',
            'message' => "Cuota mensual de Créditos IA actualizada para {$tenant->name}.",
            'data' => $updated,
        ]);
    }
}
