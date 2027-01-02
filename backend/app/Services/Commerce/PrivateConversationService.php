<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Events\Commerce\PrivateMessageSentEvent;
use App\Models\Order;
use App\Models\PrivateConversation;
use App\Models\PrivateMessage;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\Auth\CustomerSessionResolver;
use App\Services\Tenant\TenantSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Servicio de dominio para Mensajería Privada Contextual (Etapa 2).
 * Centraliza doble compuerta SaaS, antifragmentación de hilos, snapshots JSONB inmutables,
 * protección anti-IDOR, sondeo incremental por cursor (created_at, id) y adjuntos privados.
 */
class PrivateConversationService
{
    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService,
        private readonly CustomerSessionResolver $customerSessionResolver,
        private readonly PrivateAttachmentStorageService $attachmentStorageService,
        private readonly PrivateMessageNotificationService $notificationService,
    ) {}

    /**
     * Inicia una conversación contextual o reutiliza el hilo abierto existente (antifragmentación)
     * y persiste el mensaje inicial del comprador con imagen opcional.
     *
     * @param array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    public function startOrAppendForCustomer(
        array $customer,
        array $validated,
        ?UploadedFile $attachment = null
    ): array {
        $this->assertCustomerCanWritePrivateMessaging();

        $contextType = (string) ($validated['context_type'] ?? PrivateConversation::CONTEXT_GENERAL);
        $contextData = $this->resolveContextForCustomer($contextType, $validated, $customer);
        $cleanBody = isset($validated['body']) && is_string($validated['body']) && trim($validated['body']) !== ''
            ? trim($validated['body'])
            : null;

        $tenantUuid = $this->resolveCurrentTenantUuid();
        $displayName = $this->customerSessionResolver->abbreviateDisplayName($customer['name']);
        $storedAttachment = null;

        try {
            [$conversation, $message, $isNew] = DB::transaction(function () use (
                $customer,
                $displayName,
                $contextType,
                $contextData,
                $cleanBody,
                $attachment,
                $tenantUuid,
                &$storedAttachment
            ): array {
                [$conversation, $isNew] = $this->findOrCreateOpenConversation(
                    customer: $customer,
                    displayName: $displayName,
                    contextType: $contextType,
                    productId: $contextData['product_id'],
                    orderId: $contextData['order_id'],
                    snapshot: $contextData['snapshot'],
                );

                if ($attachment !== null) {
                    $storedAttachment = $this->attachmentStorageService->store(
                        $attachment,
                        $tenantUuid,
                        (string) $conversation->id
                    );
                }

                $nowUtc = CarbonImmutable::now('UTC');

                $message = PrivateMessage::create([
                    'conversation_id'       => (string) $conversation->id,
                    'sender_type'           => PrivateMessage::SENDER_CUSTOMER,
                    'sender_user_id'        => $customer['id'],
                    'sender_display_name'   => $displayName,
                    'body'                  => $cleanBody,
                    'attachment_path'       => $storedAttachment['path'] ?? null,
                    'attachment_mime'       => $storedAttachment['mime'] ?? null,
                    'attachment_size_bytes' => $storedAttachment['size_bytes'] ?? null,
                    'is_ai_assisted'        => false,
                    'created_at'            => $nowUtc,
                    'updated_at'            => $nowUtc,
                ]);

                $conversation->customer_display_name = $displayName;
                $conversation->customer_email = $customer['email'];
                $conversation->customer_phone = $customer['phone'];
                $conversation->unread_merchant_count = ((int) $conversation->unread_merchant_count) + 1;
                $conversation->last_message_at = $nowUtc;
                $conversation->last_message_preview = $this->buildPreview($cleanBody, $storedAttachment !== null);
                $conversation->last_sender_type = PrivateMessage::SENDER_CUSTOMER;
                $conversation->updated_at = $nowUtc;
                $conversation->save();

                return [$conversation, $message, $isNew];
            });
        } catch (Throwable $e) {
            if ($storedAttachment !== null) {
                $this->attachmentStorageService->deleteQuietly($storedAttachment['path']);
            }
            throw $e;
        }

        if ($tenantUuid !== '') {
            event(new PrivateMessageSentEvent(
                tenantUuid: $tenantUuid,
                conversationId: (string) $conversation->id,
                messageId: (string) $message->id,
                senderType: PrivateMessage::SENDER_CUSTOMER,
                isNewConversation: $isNew,
            ));
        }

        return [
            'is_new_conversation' => $isNew,
            'conversation'        => $this->serializeConversation($conversation, 'customer'),
            'message'             => $this->serializeMessage($message, 'customer'),
        ];
    }

    /**
     * Lista las conversaciones privadas pertenecientes estrictamente al comprador autenticado.
     *
     * @return array<string, mixed>
     */
    public function listForCustomer(string $customerUserId, int $perPage = 20): array
    {
        $gate = $this->resolveCommunicationGate();
        if (! $gate['plan_allows_private']) {
            throw new HttpException(
                403,
                'La mensajería privada contextual está disponible a partir del Plan Crecimiento.'
            );
        }

        $safePerPage = max(1, min(50, $perPage));
        $paginator = PrivateConversation::query()
            ->forCustomer($customerUserId)
            ->orderedForInbox()
            ->paginate($safePerPage);

        $unreadTotal = (int) PrivateConversation::query()
            ->forCustomer($customerUserId)
            ->sum('unread_customer_count');

        return [
            'data'         => collect($paginator->items())
                ->map(fn (PrivateConversation $c) => $this->serializeConversation($c, 'customer'))
                ->values()
                ->all(),
            'unread_total' => $unreadTotal,
            'capabilities' => [
                'private_messaging_enabled' => $gate['effective_private_enabled'],
                'max_attachment_mb'         => 3,
            ],
            'meta'         => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ];
    }

    /**
     * Retorna el contador total de mensajes no leídos del comprador en la tienda actual.
     */
    public function getCustomerUnreadCount(string $customerUserId): int
    {
        $gate = $this->resolveCommunicationGate();
        if (! $gate['plan_allows_private']) {
            return 0;
        }

        return (int) PrivateConversation::query()
            ->forCustomer($customerUserId)
            ->sum('unread_customer_count');
    }

    /**
     * Obtiene los mensajes de una conversación del comprador (con soporte incremental ?after_id)
     * y marca los mensajes del comercio como leídos.
     *
     * @return array<string, mixed>
     */
    public function getCustomerThreadMessages(
        string $conversationId,
        string $customerUserId,
        ?string $afterId = null,
        int $limit = 50
    ): array {
        $gate = $this->resolveCommunicationGate();
        if (! $gate['plan_allows_private']) {
            throw new HttpException(
                403,
                'La mensajería privada contextual está disponible a partir del Plan Crecimiento.'
            );
        }

        $conversation = $this->findCustomerConversationOrFail($conversationId, $customerUserId);
        $this->markIncomingMessagesRead($conversation, PrivateMessage::SENDER_MERCHANT);

        $messages = $this->fetchThreadMessages($conversation, $afterId, $limit);

        return [
            'conversation' => $this->serializeConversation($conversation->fresh(), 'customer'),
            'messages'     => collect($messages)
                ->map(fn (PrivateMessage $m) => $this->serializeMessage($m, 'customer'))
                ->values()
                ->all(),
            'capabilities' => [
                'can_reply'         => $gate['effective_private_enabled'] && $conversation->status === PrivateConversation::STATUS_OPEN,
                'max_attachment_mb' => 3,
            ],
        ];
    }

    /**
     * Permite al comprador responder dentro de uno de sus hilos abiertos (con imagen opcional).
     *
     * @param array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer
     * @return array<string, mixed>
     */
    public function replyAsCustomer(
        string $conversationId,
        array $customer,
        ?string $body,
        ?UploadedFile $attachment = null
    ): array {
        $this->assertCustomerCanWritePrivateMessaging();
        $conversation = $this->findCustomerConversationOrFail($conversationId, $customer['id']);

        if ($conversation->status !== PrivateConversation::STATUS_OPEN) {
            throw ValidationException::withMessages([
                'conversation' => ['Esta conversación fue cerrada por el comercio. Inicia una nueva consulta si necesitas más ayuda.'],
            ]);
        }

        $cleanBody = is_string($body) && trim($body) !== '' ? trim($body) : null;
        $tenantUuid = $this->resolveCurrentTenantUuid();
        $displayName = $this->customerSessionResolver->abbreviateDisplayName($customer['name']);
        $storedAttachment = null;

        try {
            $message = DB::transaction(function () use (
                $conversation,
                $customer,
                $displayName,
                $cleanBody,
                $attachment,
                $tenantUuid,
                &$storedAttachment
            ): PrivateMessage {
                if ($attachment !== null) {
                    $storedAttachment = $this->attachmentStorageService->store(
                        $attachment,
                        $tenantUuid,
                        (string) $conversation->id
                    );
                }

                $nowUtc = CarbonImmutable::now('UTC');

                $message = PrivateMessage::create([
                    'conversation_id'       => (string) $conversation->id,
                    'sender_type'           => PrivateMessage::SENDER_CUSTOMER,
                    'sender_user_id'        => $customer['id'],
                    'sender_display_name'   => $displayName,
                    'body'                  => $cleanBody,
                    'attachment_path'       => $storedAttachment['path'] ?? null,
                    'attachment_mime'       => $storedAttachment['mime'] ?? null,
                    'attachment_size_bytes' => $storedAttachment['size_bytes'] ?? null,
                    'is_ai_assisted'        => false,
                    'created_at'            => $nowUtc,
                    'updated_at'            => $nowUtc,
                ]);

                $conversation->unread_merchant_count = ((int) $conversation->unread_merchant_count) + 1;
                $conversation->last_message_at = $nowUtc;
                $conversation->last_message_preview = $this->buildPreview($cleanBody, $storedAttachment !== null);
                $conversation->last_sender_type = PrivateMessage::SENDER_CUSTOMER;
                $conversation->updated_at = $nowUtc;
                $conversation->save();

                return $message;
            });
        } catch (Throwable $e) {
            if ($storedAttachment !== null) {
                $this->attachmentStorageService->deleteQuietly($storedAttachment['path']);
            }
            throw $e;
        }

        if ($tenantUuid !== '') {
            event(new PrivateMessageSentEvent(
                tenantUuid: $tenantUuid,
                conversationId: (string) $conversation->id,
                messageId: (string) $message->id,
                senderType: PrivateMessage::SENDER_CUSTOMER,
                isNewConversation: false,
            ));
        }

        return [
            'conversation' => $this->serializeConversation($conversation->fresh(), 'customer'),
            'message'      => $this->serializeMessage($message, 'customer'),
        ];
    }

    /**
     * Marca explícitamente como leídos los mensajes del comercio para el comprador propietario.
     *
     * @return array<string, mixed>
     */
    public function markReadAsCustomer(string $conversationId, string $customerUserId): array
    {
        $this->assertPlanSupportsPrivateMessaging();
        $conversation = $this->findCustomerConversationOrFail($conversationId, $customerUserId);
        $this->markIncomingMessagesRead($conversation, PrivateMessage::SENDER_MERCHANT);

        return $this->serializeConversation($conversation->fresh(), 'customer');
    }

    /**
     * Entrega por streaming una imagen adjunta verificando propiedad anti-IDOR del comprador.
     */
    public function streamAttachmentForCustomer(
        string $conversationId,
        string $messageId,
        string $customerUserId
    ): StreamedResponse {
        $this->assertPlanSupportsPrivateMessaging();
        $conversation = $this->findCustomerConversationOrFail($conversationId, $customerUserId);
        $message = $this->findConversationMessageOrFail($conversation, $messageId);

        if (! $message->hasAttachment()) {
            throw new HttpException(404, 'Este mensaje no contiene una imagen adjunta.');
        }

        return $this->attachmentStorageService->stream(
            (string) $message->attachment_path,
            $this->resolveCurrentTenantUuid()
        );
    }

    /**
     * Lista conversaciones privadas para la Bandeja Unificada del comercio con filtros y KPIs.
     *
     * @return array<string, mixed>
     */
    public function listForAdmin(
        string $status = 'all',
        ?string $search = null,
        bool $onlyUnread = false,
        int $perPage = 20
    ): array {
        $gate = $this->resolveCommunicationGate();
        if (! $gate['plan_allows_private']) {
            throw new HttpException(
                403,
                'La mensajería privada contextual está disponible a partir del Plan Crecimiento.'
            );
        }

        $query = PrivateConversation::query()->orderedForInbox();

        if (in_array($status, [
            PrivateConversation::STATUS_OPEN,
            PrivateConversation::STATUS_RESOLVED,
            PrivateConversation::STATUS_ARCHIVED,
        ], true)) {
            $query->where('status', $status);
        }

        if ($onlyUnread) {
            $query->unreadForMerchant();
        }

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $cleanSearch) . '%';
            $query->where(function ($q) use ($like): void {
                $q->where('customer_display_name', 'ILIKE', $like)
                    ->orWhere('customer_email', 'ILIKE', $like)
                    ->orWhere('last_message_preview', 'ILIKE', $like)
                    ->orWhereRaw("COALESCE(context_snapshot->>'title', '') ILIKE ?", [$like])
                    ->orWhereRaw("COALESCE(context_snapshot->>'order_number', '') ILIKE ?", [$like]);
            });
        }

        $safePerPage = max(1, min(100, $perPage));
        $paginator = $query->paginate($safePerPage);

        return [
            'data'           => collect($paginator->items())
                ->map(fn (PrivateConversation $c) => $this->serializeConversation($c, 'admin'))
                ->values()
                ->all(),
            'counts'         => [
                'open'     => PrivateConversation::query()->where('status', PrivateConversation::STATUS_OPEN)->count(),
                'unread'   => PrivateConversation::query()->unreadForMerchant()->count(),
                'resolved' => PrivateConversation::query()->where('status', PrivateConversation::STATUS_RESOLVED)->count(),
                'archived' => PrivateConversation::query()->where('status', PrivateConversation::STATUS_ARCHIVED)->count(),
                'total'    => PrivateConversation::query()->count(),
            ],
            'communications' => $gate['raw_communications'],
            'meta'           => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ];
    }

    /**
     * Retorna el resumen consolidado de atención pendiente para el badge del menú lateral.
     * No arroja 403 en Plan Emprendedor para que el App Shell pueda consultar siempre el contador.
     *
     * @return array{pending_questions_count: int, unread_conversations_count: int, unread_messages_count: int, total_attention_count: int}
     */
    public function getAdminUnreadSummary(): array
    {
        $pendingQuestions = ProductQuestion::query()->pending()->count();
        $gate = $this->resolveCommunicationGate();

        if (! $gate['plan_allows_private']) {
            return [
                'pending_questions_count'    => $pendingQuestions,
                'unread_conversations_count' => 0,
                'unread_messages_count'      => 0,
                'total_attention_count'      => $pendingQuestions,
            ];
        }

        $unreadConversations = PrivateConversation::query()->unreadForMerchant()->count();
        $unreadMessages = (int) PrivateConversation::query()->sum('unread_merchant_count');

        return [
            'pending_questions_count'    => $pendingQuestions,
            'unread_conversations_count' => $unreadConversations,
            'unread_messages_count'      => $unreadMessages,
            'total_attention_count'      => $pendingQuestions + $unreadConversations,
        ];
    }

    /**
     * Obtiene los mensajes de un hilo para el backoffice (con cursor ?after_id) y marca lectura del comercio.
     *
     * @return array<string, mixed>
     */
    public function getAdminThreadMessages(
        string $conversationId,
        ?string $afterId = null,
        int $limit = 50
    ): array {
        $this->assertPlanSupportsPrivateMessaging();
        $conversation = $this->findAdminConversationOrFail($conversationId);
        $this->markIncomingMessagesRead($conversation, PrivateMessage::SENDER_CUSTOMER);

        $messages = $this->fetchThreadMessages($conversation, $afterId, $limit);

        return [
            'conversation' => $this->serializeConversation($conversation->fresh(), 'admin'),
            'messages'     => collect($messages)
                ->map(fn (PrivateMessage $m) => $this->serializeMessage($m, 'admin'))
                ->values()
                ->all(),
        ];
    }

    /**
     * Permite a owner, manager o staff responder a un cliente (con imagen opcional).
     *
     * @param array{id: string, name: string, role: string} $actor
     * @return array<string, mixed>
     */
    public function replyAsMerchant(
        string $conversationId,
        array $actor,
        ?string $body,
        ?UploadedFile $attachment = null,
        bool $isAiAssisted = false
    ): array {
        $this->assertPlanSupportsPrivateMessaging();
        $conversation = $this->findAdminConversationOrFail($conversationId);

        if ($conversation->status === PrivateConversation::STATUS_ARCHIVED) {
            throw ValidationException::withMessages([
                'conversation' => ['No se pueden enviar respuestas en una conversación archivada.'],
            ]);
        }

        $cleanBody = is_string($body) && trim($body) !== '' ? trim($body) : null;
        $tenantUuid = $this->resolveCurrentTenantUuid();
        $actorDisplayName = trim($actor['name']) !== '' ? trim($actor['name']) : $this->resolveStoreName();
        $storedAttachment = null;

        try {
            $message = DB::transaction(function () use (
                $conversation,
                $actor,
                $actorDisplayName,
                $cleanBody,
                $attachment,
                $isAiAssisted,
                $tenantUuid,
                &$storedAttachment
            ): PrivateMessage {
                if ($attachment !== null) {
                    $storedAttachment = $this->attachmentStorageService->store(
                        $attachment,
                        $tenantUuid,
                        (string) $conversation->id
                    );
                }

                $nowUtc = CarbonImmutable::now('UTC');

                // Marcar como leídos los mensajes pendientes del comprador al responder
                PrivateMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('sender_type', PrivateMessage::SENDER_CUSTOMER)
                    ->whereNull('read_at')
                    ->update(['read_at' => $nowUtc]);

                $message = PrivateMessage::create([
                    'conversation_id'       => (string) $conversation->id,
                    'sender_type'           => PrivateMessage::SENDER_MERCHANT,
                    'sender_user_id'        => Str::isUuid($actor['id']) ? $actor['id'] : null,
                    'sender_display_name'   => Str::limit($actorDisplayName, 80, ''),
                    'body'                  => $cleanBody,
                    'attachment_path'       => $storedAttachment['path'] ?? null,
                    'attachment_mime'       => $storedAttachment['mime'] ?? null,
                    'attachment_size_bytes' => $storedAttachment['size_bytes'] ?? null,
                    'is_ai_assisted'        => $isAiAssisted,
                    'created_at'            => $nowUtc,
                    'updated_at'            => $nowUtc,
                ]);

                $conversation->unread_merchant_count = 0;
                $conversation->unread_customer_count = ((int) $conversation->unread_customer_count) + 1;
                $conversation->last_message_at = $nowUtc;
                $conversation->last_message_preview = $this->buildPreview($cleanBody, $storedAttachment !== null);
                $conversation->last_sender_type = PrivateMessage::SENDER_MERCHANT;
                $conversation->updated_at = $nowUtc;
                $conversation->save();

                return $message;
            });
        } catch (Throwable $e) {
            if ($storedAttachment !== null) {
                $this->attachmentStorageService->deleteQuietly($storedAttachment['path']);
            }
            throw $e;
        }

        if ($tenantUuid !== '') {
            event(new PrivateMessageSentEvent(
                tenantUuid: $tenantUuid,
                conversationId: (string) $conversation->id,
                messageId: (string) $message->id,
                senderType: PrivateMessage::SENDER_MERCHANT,
                isNewConversation: false,
            ));
        }

        return [
            'conversation' => $this->serializeConversation($conversation->fresh(), 'admin'),
            'message'      => $this->serializeMessage($message, 'admin'),
        ];
    }

    /**
     * Cambia el estado de una conversación (open | resolved | archived). Reservado a owner y manager.
     *
     * @return array<string, mixed>
     */
    public function updateStatusAsMerchant(string $conversationId, string $status, string $actorUserId): array
    {
        $this->assertPlanSupportsPrivateMessaging();
        $conversation = $this->findAdminConversationOrFail($conversationId);
        $nowUtc = CarbonImmutable::now('UTC');

        if ($status === PrivateConversation::STATUS_OPEN && $conversation->status !== PrivateConversation::STATUS_OPEN) {
            // Validar que no exista otro hilo abierto con el mismo comprador y contexto antes de reabrir
            $conflictExists = $this->buildOpenContextQuery(
                customerUserId: (string) $conversation->customer_user_id,
                contextType: (string) $conversation->context_type,
                productId: $conversation->product_id ? (string) $conversation->product_id : null,
                orderId: $conversation->order_id ? (string) $conversation->order_id : null,
            )->where('id', '!=', $conversation->id)->exists();

            if ($conflictExists) {
                throw ValidationException::withMessages([
                    'status' => ['Ya existe otra conversación abierta con este cliente para el mismo contexto.'],
                ]);
            }

            $conversation->closed_by = null;
            $conversation->closed_at = null;
        } elseif ($status !== PrivateConversation::STATUS_OPEN) {
            $conversation->closed_by = Str::isUuid($actorUserId) ? $actorUserId : null;
            $conversation->closed_at = $nowUtc;
        }

        $conversation->status = $status;
        $conversation->updated_at = $nowUtc;
        $conversation->save();

        return $this->serializeConversation($conversation, 'admin');
    }

    /**
     * Entrega por streaming una imagen adjunta al equipo autorizado del comercio.
     */
    public function streamAttachmentForAdmin(string $conversationId, string $messageId): StreamedResponse
    {
        $this->assertPlanSupportsPrivateMessaging();
        $conversation = $this->findAdminConversationOrFail($conversationId);
        $message = $this->findConversationMessageOrFail($conversation, $messageId);

        if (! $message->hasAttachment()) {
            throw new HttpException(404, 'Este mensaje no contiene una imagen adjunta.');
        }

        return $this->attachmentStorageService->stream(
            (string) $message->attachment_path,
            $this->resolveCurrentTenantUuid()
        );
    }

    /**
     * Reutiliza un hilo abierto existente o crea uno nuevo protegiendo concurrencia por SQLSTATE 23505.
     *
     * @param array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer
     * @param array<string, mixed> $snapshot
     * @return array{0: PrivateConversation, 1: bool}
     */
    private function findOrCreateOpenConversation(
        array $customer,
        string $displayName,
        string $contextType,
        ?string $productId,
        ?string $orderId,
        array $snapshot
    ): array {
        $existing = $this->buildOpenContextQuery($customer['id'], $contextType, $productId, $orderId)->first();
        if ($existing !== null) {
            return [$existing, false];
        }

        $nowUtc = CarbonImmutable::now('UTC');

        try {
            $created = PrivateConversation::create([
                'customer_user_id'      => $customer['id'],
                'customer_display_name' => $displayName,
                'customer_email'        => $customer['email'],
                'customer_phone'        => $customer['phone'],
                'context_type'          => $contextType,
                'product_id'            => $productId,
                'order_id'              => $orderId,
                'context_snapshot'      => $snapshot,
                'status'                => PrivateConversation::STATUS_OPEN,
                'unread_merchant_count' => 0,
                'unread_customer_count' => 0,
                'last_message_at'       => $nowUtc,
                'created_at'            => $nowUtc,
                'updated_at'            => $nowUtc,
            ]);

            return [$created, true];
        } catch (QueryException $e) {
            // Manejo seguro ante doble clic concurrente que dispare el índice único parcial uq_pc_open_*
            if ((string) $e->getCode() === '23505') {
                $concurrent = $this->buildOpenContextQuery($customer['id'], $contextType, $productId, $orderId)->first();
                if ($concurrent !== null) {
                    return [$concurrent, false];
                }
            }

            throw $e;
        }
    }

    private function buildOpenContextQuery(
        string $customerUserId,
        string $contextType,
        ?string $productId,
        ?string $orderId
    ) {
        $query = PrivateConversation::query()
            ->where('customer_user_id', $customerUserId)
            ->where('context_type', $contextType)
            ->where('status', PrivateConversation::STATUS_OPEN);

        if ($contextType === PrivateConversation::CONTEXT_PRODUCT && $productId !== null) {
            $query->where('product_id', $productId);
        } elseif ($contextType === PrivateConversation::CONTEXT_ORDER && $orderId !== null) {
            $query->where('order_id', $orderId);
        }

        return $query;
    }

    /**
     * Resuelve el producto o pedido y congela el snapshot JSONB inmutable para el hilo.
     *
     * @param array<string, mixed> $validated
     * @param array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer
     * @return array{product_id: string|null, order_id: string|null, snapshot: array<string, mixed>}
     */
    private function resolveContextForCustomer(string $contextType, array $validated, array $customer): array
    {
        if ($contextType === PrivateConversation::CONTEXT_PRODUCT) {
            $ref = trim((string) ($validated['product_id'] ?? ''));
            $query = Product::query()->where('is_active', true)->with(['defaultImage', 'images']);
            if (Str::isUuid($ref)) {
                $query->where('id', $ref);
            } else {
                $query->where('slug', $ref);
            }

            $product = $query->first();
            if (! $product) {
                throw (new ModelNotFoundException())->setModel(Product::class, [$ref]);
            }

            return [
                'product_id' => (string) $product->id,
                'order_id'   => null,
                'snapshot'   => [
                    'type'          => PrivateConversation::CONTEXT_PRODUCT,
                    'title'         => (string) $product->name,
                    'product_id'    => (string) $product->id,
                    'slug'          => (string) $product->slug,
                    'base_price'    => (string) $product->base_price,
                    'thumbnail_url' => $this->extractProductThumbnail($product),
                ],
            ];
        }

        if ($contextType === PrivateConversation::CONTEXT_ORDER) {
            $ref = trim((string) ($validated['order_id'] ?? ''));
            $query = Order::query();
            if (Str::isUuid($ref)) {
                $query->where('id', $ref);
            } else {
                $query->where('order_number', $ref);
            }

            $order = $query->first();
            if (! $order) {
                throw (new ModelNotFoundException())->setModel(Order::class, [$ref]);
            }

            // Protección anti-IDOR: el comprador solo puede vincular pedidos propios
            $ownsById = $order->user_id !== null && (string) $order->user_id === $customer['id'];
            $ownsByEmail = is_string($customer['email']) && $customer['email'] !== ''
                && strtolower((string) $order->customer_email) === strtolower($customer['email']);

            if (! $ownsById && ! $ownsByEmail) {
                throw new HttpException(403, 'No tienes autorización para vincular este pedido a tu conversación.');
            }

            return [
                'product_id' => null,
                'order_id'   => (string) $order->id,
                'snapshot'   => [
                    'type'         => PrivateConversation::CONTEXT_ORDER,
                    'title'        => 'Pedido #' . (string) $order->order_number,
                    'order_id'     => (string) $order->id,
                    'order_number' => (string) $order->order_number,
                    'status'       => (string) $order->status,
                    'grand_total'  => (string) $order->grand_total,
                    'currency'     => (string) $order->currency,
                ],
            ];
        }

        return [
            'product_id' => null,
            'order_id'   => null,
            'snapshot'   => [
                'type'  => PrivateConversation::CONTEXT_GENERAL,
                'title' => 'Consulta directa a la tienda',
            ],
        ];
    }

    private function extractProductThumbnail(Product $product): ?string
    {
        $image = $product->defaultImage ?? $product->images->first();
        if ($image === null) {
            return null;
        }

        $candidate = $image->url
            ?? $image->image_url
            ?? $image->webp_url
            ?? $image->thumbnail_url
            ?? $image->path
            ?? $image->image_path
            ?? null;

        if (! is_string($candidate) || trim($candidate) === '') {
            return null;
        }

        $clean = trim($candidate);
        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://') || str_starts_with($clean, '/')) {
            return $clean;
        }

        return '/storage/' . ltrim($clean, '/');
    }

    /**
     * Consulta mensajes de un hilo aplicando cursor compuesto determinista (created_at, id).
     *
     * @return \Illuminate\Support\Collection<int, PrivateMessage>
     */
    private function fetchThreadMessages(PrivateConversation $conversation, ?string $afterId, int $limit)
    {
        $safeLimit = max(1, min(100, $limit));

        $query = PrivateMessage::query()
            ->where('conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->orderBy('id');

        if (is_string($afterId) && Str::isUuid($afterId)) {
            $anchor = PrivateMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('id', $afterId)
                ->first(['id', 'created_at']);

            if ($anchor !== null) {
                $query->where(function ($q) use ($anchor): void {
                    $q->where('created_at', '>', $anchor->created_at)
                        ->orWhere(function ($tie) use ($anchor): void {
                            $tie->where('created_at', '=', $anchor->created_at)
                                ->where('id', '>', $anchor->id);
                        });
                });
            }
        }

        return $query->limit($safeLimit)->get();
    }

    /**
     * Marca como leídos los mensajes emitidos por la contraparte y reinicia el contador correspondiente.
     */
    private function markIncomingMessagesRead(PrivateConversation $conversation, string $incomingSenderType): void
    {
        $nowUtc = CarbonImmutable::now('UTC');

        PrivateMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('sender_type', $incomingSenderType)
            ->whereNull('read_at')
            ->update(['read_at' => $nowUtc]);

        $tenantUuid = $this->resolveCurrentTenantUuid();

        if ($incomingSenderType === PrivateMessage::SENDER_CUSTOMER) {
            if ((int) $conversation->unread_merchant_count > 0) {
                $conversation->unread_merchant_count = 0;
                $conversation->save();
            }
            $this->notificationService->clearCooldown(
                $tenantUuid,
                (string) $conversation->id,
                PrivateMessageNotificationService::RECIPIENT_MERCHANT
            );
        } elseif ($incomingSenderType === PrivateMessage::SENDER_MERCHANT) {
            if ((int) $conversation->unread_customer_count > 0) {
                $conversation->unread_customer_count = 0;
                $conversation->save();
            }
            $this->notificationService->clearCooldown(
                $tenantUuid,
                (string) $conversation->id,
                PrivateMessageNotificationService::RECIPIENT_CUSTOMER
            );
        }
    }

    private function findCustomerConversationOrFail(string $conversationId, string $customerUserId): PrivateConversation
    {
        if (! Str::isUuid($conversationId)) {
            throw (new ModelNotFoundException())->setModel(PrivateConversation::class, [$conversationId]);
        }

        // Filtro combinado por ID + propietario: nunca filtra si el UUID pertenece a otro vecino
        $conversation = PrivateConversation::query()
            ->where('id', $conversationId)
            ->forCustomer($customerUserId)
            ->first();

        if (! $conversation) {
            throw (new ModelNotFoundException())->setModel(PrivateConversation::class, [$conversationId]);
        }

        return $conversation;
    }

    private function findAdminConversationOrFail(string $conversationId): PrivateConversation
    {
        if (! Str::isUuid($conversationId)) {
            throw (new ModelNotFoundException())->setModel(PrivateConversation::class, [$conversationId]);
        }

        $conversation = PrivateConversation::query()->find($conversationId);
        if (! $conversation) {
            throw (new ModelNotFoundException())->setModel(PrivateConversation::class, [$conversationId]);
        }

        return $conversation;
    }

    private function findConversationMessageOrFail(PrivateConversation $conversation, string $messageId): PrivateMessage
    {
        if (! Str::isUuid($messageId)) {
            throw (new ModelNotFoundException())->setModel(PrivateMessage::class, [$messageId]);
        }

        $message = PrivateMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', $messageId)
            ->first();

        if (! $message) {
            throw (new ModelNotFoundException())->setModel(PrivateMessage::class, [$messageId]);
        }

        return $message;
    }

    private function assertPlanSupportsPrivateMessaging(): void
    {
        $gate = $this->resolveCommunicationGate();
        if (! $gate['plan_allows_private']) {
            throw new HttpException(
                403,
                'La mensajería privada contextual está disponible a partir del Plan Crecimiento.'
            );
        }
    }

    private function assertCustomerCanWritePrivateMessaging(): void
    {
        $gate = $this->resolveCommunicationGate();
        if (! $gate['plan_allows_private']) {
            throw new HttpException(
                403,
                'La mensajería privada contextual no está incluida en el plan actual de esta tienda.'
            );
        }

        if (! $gate['effective_private_enabled']) {
            throw new HttpException(
                403,
                'Esta tienda ha pausado temporalmente la recepción de mensajes privados.'
            );
        }
    }

    /**
     * @return array{plan_allows_private: bool, effective_private_enabled: bool, raw_communications: array<string, mixed>, store_name: string}
     */
    private function resolveCommunicationGate(): array
    {
        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($tenantUuid === '') {
            return [
                'plan_allows_private'       => false,
                'effective_private_enabled' => false,
                'raw_communications'        => [
                    'public_qa'         => true,
                    'private_messaging' => false,
                    'quick_replies'     => false,
                    'ai_assistant'      => false,
                ],
                'store_name'                => 'Tienda',
            ];
        }

        $settings = $this->tenantSettingsService->getPublicSettingsByUuid($tenantUuid);
        $planLevel = (int) ($settings['plan']['level'] ?? $settings['plan']['plan_level'] ?? 1);
        $planComm = is_array($settings['plan']['features']['communications'] ?? null)
            ? $settings['plan']['features']['communications']
            : [];
        $comm = is_array($settings['communications'] ?? null)
            ? $settings['communications']
            : [];

        $planAllowsPrivate = (bool) ($planComm['private_messaging'] ?? ($planLevel >= 2));
        $effectivePrivate = $planAllowsPrivate && (bool) ($comm['private_messaging'] ?? false);

        return [
            'plan_allows_private'       => $planAllowsPrivate,
            'effective_private_enabled' => $effectivePrivate,
            'raw_communications'        => $comm,
            'store_name'                => (string) ($settings['name'] ?? 'Tienda'),
        ];
    }

    private function resolveStoreName(): string
    {
        return $this->resolveCommunicationGate()['store_name'];
    }

    private function resolveCurrentTenantUuid(): string
    {
        if (app()->bound('current_tenant')) {
            $tenant = app('current_tenant');
            if (is_object($tenant) && isset($tenant->uuid)) {
                return (string) $tenant->uuid;
            }
        }

        if (app()->bound('currentTenant')) {
            $tenant = app('currentTenant');
            if (is_object($tenant) && isset($tenant->uuid)) {
                return (string) $tenant->uuid;
            }
        }

        return '';
    }

    private function buildPreview(?string $body, bool $hasAttachment): string
    {
        if ($body !== null && $body !== '') {
            $flat = preg_replace('/\s+/u', ' ', $body) ?? $body;
            return Str::limit(trim($flat), 150, '…');
        }

        return $hasAttachment ? 'Imagen adjunta' : '';
    }

    /**
     * @param 'customer'|'admin' $audience
     * @return array<string, mixed>
     */
    private function serializeConversation(PrivateConversation $c, string $audience): array
    {
        $base = [
            'id'                    => (string) $c->id,
            'context_type'          => (string) $c->context_type,
            'product_id'            => $c->product_id ? (string) $c->product_id : null,
            'order_id'              => $c->order_id ? (string) $c->order_id : null,
            'context_snapshot'      => $c->context_snapshot ?? [],
            'status'                => (string) $c->status,
            'unread_merchant_count' => (int) $c->unread_merchant_count,
            'unread_customer_count' => (int) $c->unread_customer_count,
            'last_message_at'       => $c->last_message_at?->setTimezone('UTC')->toIso8601String(),
            'last_message_preview'  => $c->last_message_preview,
            'last_sender_type'      => $c->last_sender_type,
            'closed_at'             => $c->closed_at?->setTimezone('UTC')->toIso8601String(),
            'created_at'            => $c->created_at?->setTimezone('UTC')->toIso8601String(),
            'updated_at'            => $c->updated_at?->setTimezone('UTC')->toIso8601String(),
        ];

        if ($audience === 'admin') {
            $base['customer_display_name'] = (string) $c->customer_display_name;
            $base['customer_email'] = $c->customer_email;
            $base['customer_phone'] = $c->customer_phone;
            $base['unread_count'] = (int) $c->unread_merchant_count;
        } else {
            $base['unread_count'] = (int) $c->unread_customer_count;
        }

        return $base;
    }

    /**
     * @param 'customer'|'admin' $audience
     * @return array<string, mixed>
     */
    private function serializeMessage(PrivateMessage $m, string $audience): array
    {
        $attachmentUrl = null;
        if ($m->hasAttachment()) {
            $prefix = $audience === 'admin' ? '/api/v1/admin/conversations' : '/api/v1/conversations';
            $attachmentUrl = "{$prefix}/{$m->conversation_id}/messages/{$m->id}/attachment";
        }

        return [
            'id'                    => (string) $m->id,
            'conversation_id'       => (string) $m->conversation_id,
            'sender_type'           => (string) $m->sender_type,
            'sender_display_name'   => (string) $m->sender_display_name,
            'body'                  => $m->body,
            'has_attachment'        => $m->hasAttachment(),
            'attachment_url'        => $attachmentUrl,
            'attachment_mime'       => $m->attachment_mime,
            'attachment_size_bytes' => $m->attachment_size_bytes,
            'is_ai_assisted'        => (bool) $m->is_ai_assisted,
            'read_at'               => $m->read_at?->setTimezone('UTC')->toIso8601String(),
            'created_at'            => $m->created_at?->setTimezone('UTC')->toIso8601String(),
        ];
    }
}
