<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\StorePrivateMessageRequest;
use App\Http\Requests\Commerce\UpdatePrivateConversationStatusRequest;
use App\Services\Commerce\PrivateConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controlador delgado de Mensajes Privados para la Bandeja Unificada de tenant-admin.
 */
class PrivateConversationAdminController extends Controller
{
    public function __construct(
        private readonly PrivateConversationService $conversationService,
    ) {}

    /**
     * GET /api/v1/admin/conversations
     */
    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'all');
        $search = $request->query('search');
        $onlyUnread = filter_var($request->query('unread', false), FILTER_VALIDATE_BOOLEAN);
        $perPage = (int) $request->query('per_page', 20);

        $result = $this->conversationService->listForAdmin(
            status: $status,
            search: is_string($search) ? $search : null,
            onlyUnread: $onlyUnread,
            perPage: $perPage,
        );

        return response()->json(array_merge(['status' => 'success'], $result), Response::HTTP_OK);
    }

    /**
     * GET /api/v1/admin/conversations/unread-summary
     * Consolidado para el badge del App Shell (Q&A pendientes + conversaciones privadas sin leer).
     */
    public function unreadSummary(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => $this->conversationService->getAdminUnreadSummary(),
        ], Response::HTTP_OK);
    }

    /**
     * GET /api/v1/admin/conversations/{id}/messages?after_id={uuid}
     */
    public function messages(Request $request, string $id): JsonResponse
    {
        $afterId = $request->query('after_id');
        $limit = (int) $request->query('limit', 50);

        $payload = $this->conversationService->getAdminThreadMessages(
            conversationId: $id,
            afterId: is_string($afterId) ? $afterId : null,
            limit: $limit,
        );

        return response()->json([
            'status' => 'success',
            'data'   => $payload,
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/admin/conversations/{id}/messages
     * Permitido para owner, manager y staff.
     */
    public function storeMessage(StorePrivateMessageRequest $request, string $id): JsonResponse
    {
        $actor = [
            'id'   => (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? ''),
            'name' => (string) ($request->user()?->name ?? ''),
            'role' => strtolower((string) ($request->attributes->get('jwt_role') ?? $request->user()?->role ?? 'staff')),
        ];

        $payload = $this->conversationService->replyAsMerchant(
            conversationId: $id,
            actor: $actor,
            body: $request->validated('body'),
            attachment: $request->file('attachment'),
            isAiAssisted: (bool) $request->validated('is_ai_assisted', false),
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Respuesta enviada al cliente.',
            'data'    => $payload,
        ], Response::HTTP_CREATED);
    }

    /**
     * PATCH /api/v1/admin/conversations/{id}/status
     * Cambio de estado (resolver/archivar/reabrir) reservado para owner y manager.
     */
    public function updateStatus(UpdatePrivateConversationStatusRequest $request, string $id): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Solo el propietario o encargado de la tienda puede cerrar, archivar o reabrir conversaciones.',
            ], Response::HTTP_FORBIDDEN);
        }

        $actorId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');
        $updated = $this->conversationService->updateStatusAsMerchant(
            conversationId: $id,
            status: (string) $request->validated('status'),
            actorUserId: $actorId,
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Estado de la conversación actualizado.',
            'data'    => $updated,
        ], Response::HTTP_OK);
    }

    /**
     * GET /api/v1/admin/conversations/{id}/messages/{messageId}/attachment
     */
    public function attachment(string $id, string $messageId): StreamedResponse
    {
        return $this->conversationService->streamAttachmentForAdmin($id, $messageId);
    }

    private function isManagementRole(Request $request): bool
    {
        $role = strtolower((string) ($request->attributes->get('jwt_role') ?? $request->user()?->role ?? ''));
        return in_array($role, ['owner', 'manager'], true);
    }
}
