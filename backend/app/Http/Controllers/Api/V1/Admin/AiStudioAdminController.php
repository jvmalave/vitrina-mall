<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AI\VitrinaAiStudioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiStudioAdminController extends Controller
{
    public function __construct(
        private readonly VitrinaAiStudioService $aiStudioService
    ) {}

    public function creditsStatus(Request $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->aiStudioService->getCreditsStatus($tenantUuid),
        ]);
    }

    public function generateProductCopy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:180'],
            'category_name' => ['nullable', 'string', 'max:120'],
            'attributes_summary' => ['nullable', 'string', 'max:255'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'store_url' => ['nullable', 'string', 'max:255'],
            'product_url' => ['nullable', 'string', 'max:255'],
            'action_type' => ['nullable', 'string', 'max:60'],
            'discount_pct' => ['nullable', 'numeric', 'min:0', 'max:95'],
            'store_name' => ['nullable', 'string', 'max:120'],
            'flash_duration' => ['nullable', 'string', 'max:80'],
            'image_base64' => ['nullable', 'string'],
            'image_mime' => ['nullable', 'string', 'max:50'],
        ]);

        try {
            $tenantUuid = $this->resolveTenantUuid($request);
            $data = $this->aiStudioService->generateProductCreativeCopy($tenantUuid, $validated);

            return response()->json([
                'status' => 'success',
                'message' => 'Textos comerciales generados con Vitrina AI Studio.',
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function analyzeBusiness(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:4', 'max:500'],
        ]);

        try {
            $tenantUuid = $this->resolveTenantUuid($request);
            $data = $this->aiStudioService->analyzeBusinessQuestion($tenantUuid, $validated['question']);

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function resolveTenantUuid(Request $request): string
    {
        $tenant = $request->attributes->get('tenant') ?? app('currentTenant');
        if (is_object($tenant) && isset($tenant->uuid)) {
            return (string) $tenant->uuid;
        }
        return 'default-tenant';
    }
}
