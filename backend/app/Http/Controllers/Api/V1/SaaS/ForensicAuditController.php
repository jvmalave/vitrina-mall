<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Services\Audit\ForensicHashChainService;
use App\Services\Audit\SecurityAlertNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Controlador para inspección de la bitácora forense WORM (audit.trail_logs)
 * y verificación criptográfica HMAC-SHA256 desde superadmin-portal (US-E03-01 & US-E03-02).
 */
final class ForensicAuditController extends Controller
{
    public function __construct(
        private readonly ForensicHashChainService $hashChainService,
        private readonly SecurityAlertNotifier $alertNotifier,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $limit = min(100, max(1, (int) $request->query('limit', 50)));
        $action = $request->query('action');
        $tenantId = $request->query('tenant_id');

        $query = DB::table('audit.trail_logs')->orderByDesc('id');

        if (is_string($action) && $action !== '') {
            $query->where('action', $action);
        }

        if (is_string($tenantId) && $tenantId !== '') {
            $query->where('tenant_id', $tenantId);
        }

        $logs = $query->limit($limit)->get()->map(static function ($row): array {
            return [
                'id'            => (string) $row->id,
                'timestamp'     => (string) $row->timestamp,
                'tenant_id'     => $row->tenant_id ? (string) $row->tenant_id : null,
                'user_id'       => $row->user_id ? (string) $row->user_id : null,
                'action'        => (string) $row->action,
                'entity_type'   => (string) $row->entity_type,
                'entity_id'     => (string) $row->entity_id,
                'before_state'  => json_decode((string) $row->before_state, true) ?? [],
                'after_state'   => json_decode((string) $row->after_state, true) ?? [],
                'ip_address'    => (string) $row->ip_address,
                'user_agent'    => (string) $row->user_agent,
                'previous_hash' => trim((string) $row->previous_hash),
                'entry_hash'    => trim((string) $row->entry_hash),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => $logs,
        ]);
    }

    public function verifyChain(): JsonResponse
    {
        $result = $this->hashChainService->verifyChainIntegrity();

        if (! $result->isIntact) {
            $this->alertNotifier->dispatchSecurityBreachAlert(
                compromisedRecordId: (string) $result->compromisedId,
                timestamp: (string) $result->compromisedTimestamp,
                reason: (string) $result->errorMessage,
            );

            return response()->json([
                'status'                => 'compromised',
                'is_intact'             => false,
                'total_verified'        => $result->totalVerified,
                'compromised_id'        => $result->compromisedId,
                'compromised_timestamp' => $result->compromisedTimestamp,
                'error_message'         => $result->errorMessage,
            ], 409);
        }

        return response()->json([
            'status'         => 'intact',
            'is_intact'      => true,
            'total_verified' => $result->totalVerified,
            'message'        => 'INTEGRITY_CONFIRMED: 100% Intacta',
        ]);
    }
}
