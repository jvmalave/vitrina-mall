<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\StartPrivateConversationRequest;
use App\Http\Requests\Commerce\StorePrivateMessageRequest;
use App\Services\Commerce\PrivateConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controlador delgado para la Mensajería Privada del comprador en el Storefront PWA.
 */
class PrivateConversationPublicController extends Controller
{
    public function __construct(
        private readonly PrivateConversationService $conversationService,
    ) {}

    /**
     * GET /api/v1/conversations
     */
    public function index(Request $request): JsonResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);
        $perPage = (int) $request->query('per_page', 20);

        $result = $this->conversationService->listForCustomer($customer['id'], $perPage);

        return response()->json(array_merge(['status' => 'success'], $result), Response::HTTP_OK);
    }

    /**
     * GET /api/v1/conversations/unread-count
     */
    public function unreadCount(Request $request): JsonResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);

        return response()->json([
            'status' => 'success',
            'data'   => [
                'unread_count' => $this->conversationService->getCustomerUnreadCount($customer['id']),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/conversations/start
     */
    public function start(StartPrivateConversationRequest $request): JsonResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);

        $result = $this->conversationService->startOrAppendForCustomer(
            customer: $customer,
            validated: $request->validated(),
            attachment: $request->file('attachment'),
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Tu mensaje privado fue enviado al comercio.',
            'data'    => $result,
        ], Response::HTTP_CREATED);
    }

    /**
     * GET /api/v1/conversations/{id}/messages?after_id={uuid}
     */
    public function messages(Request $request, string $id): JsonResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);
        $afterId = $request->query('after_id');
        $limit = (int) $request->query('limit', 50);

        $payload = $this->conversationService->getCustomerThreadMessages(
            conversationId: $id,
            customerUserId: $customer['id'],
            afterId: is_string($afterId) ? $afterId : null,
            limit: $limit,
        );

        return response()->json([
            'status' => 'success',
            'data'   => $payload,
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/conversations/{id}/messages
     */
    public function storeMessage(StorePrivateMessageRequest $request, string $id): JsonResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);

        $payload = $this->conversationService->replyAsCustomer(
            conversationId: $id,
            customer: $customer,
            body: $request->validated('body'),
            attachment: $request->file('attachment'),
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Mensaje enviado correctamente.',
            'data'    => $payload,
        ], Response::HTTP_CREATED);
    }

    /**
     * PATCH /api/v1/conversations/{id}/read
     */
    public function markRead(Request $request, string $id): JsonResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);

        $conversation = $this->conversationService->markReadAsCustomer($id, $customer['id']);

        return response()->json([
            'status' => 'success',
            'data'   => $conversation,
        ], Response::HTTP_OK);
    }

    /**
     * GET /api/v1/conversations/{id}/messages/{messageId}/attachment
     */
    public function attachment(Request $request, string $id, string $messageId): StreamedResponse
    {
        $customer = $this->resolveAuthenticatedCustomer($request);

        return $this->conversationService->streamAttachmentForCustomer($id, $messageId, $customer['id']);
    }

    /**
     * @return array{id: string, name: string, email: string|null, phone: string|null, role: string}
     */
    private function resolveAuthenticatedCustomer(Request $request): array
    {
        /** @var array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer */
        $customer = $request->attributes->get('authenticated_customer');

        return $customer;
    }
}
