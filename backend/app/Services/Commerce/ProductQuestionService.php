<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Jobs\Commerce\SendProductQuestionAnsweredCustomerJob;
use App\Jobs\Commerce\SendProductQuestionCreatedMerchantJob;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\Auth\CustomerSessionResolver;
use App\Services\Tenant\TenantSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Servicio de dominio para Preguntas y Respuestas Públicas (Q&A) en tenant_{uuid}.
 * Centraliza la gobernanza de doble compuerta (Plan + Configuración), cálculo SLA,
 * protección de privacidad vecinal y moderación con borrado lógico.
 */
class ProductQuestionService
{
    private const DUPLICATE_WINDOW_MINUTES = 5;

    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService,
        private readonly CustomerSessionResolver $customerSessionResolver,
    ) {}

    /**
     * Lista las preguntas visibles para la ficha pública de un producto junto al SLA de la tienda.
     *
     * @return array<string, mixed>
     */
    public function listPublicForProduct(
        string $productIdOrSlug,
        ?string $viewerCustomerUserId = null,
        int $perPage = 15
    ): array {
        $product = $this->resolveActiveProductOrFail($productIdOrSlug);
        $commSettings = $this->getCommunicationSettings();
        $minAnswersForBadge = (int) ($commSettings['min_answers_for_sla_badge'] ?? 3);

        $safePerPage = max(1, min(50, $perPage));

        $paginator = ProductQuestion::query()
            ->where('product_id', $product->id)
            ->publicVisible($viewerCustomerUserId)
            ->orderedForStorefront()
            ->paginate($safePerPage);

        $items = collect($paginator->items())
            ->map(fn (ProductQuestion $q) => $this->serializePublicQuestion($q, $viewerCustomerUserId))
            ->values()
            ->all();

        return [
            'product' => [
                'id'   => (string) $product->id,
                'name' => (string) $product->name,
                'slug' => (string) $product->slug,
            ],
            'capabilities' => [
                'public_qa_enabled'         => (bool) ($commSettings['public_qa'] ?? true),
                'private_messaging_enabled' => (bool) ($commSettings['private_messaging'] ?? false),
            ],
            'sla'       => $this->calculateStoreResponseSla($minAnswersForBadge),
            'questions' => $items,
            'meta'      => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ];
    }

    /**
     * Registra una nueva pregunta de comprador aplicando doble compuerta y anti-duplicados.
     *
     * @param array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer
     * @return array<string, mixed>
     */
    public function createQuestion(
        string $productIdOrSlug,
        array $customer,
        string $questionText
    ): array {
        $commSettings = $this->getCommunicationSettings();

        // Doble compuerta: Plan SaaS + interruptor del comerciante
        if (! (bool) ($commSettings['public_qa'] ?? true)) {
            throw new HttpException(
                403,
                'Esta tienda ha pausado temporalmente la recepción de preguntas en sus productos.'
            );
        }

        $product = $this->resolveActiveProductOrFail($productIdOrSlug);

        // Prevención de duplicados consecutivos por el mismo comprador en una ventana corta
        $cutoffUtc = CarbonImmutable::now('UTC')->subMinutes(self::DUPLICATE_WINDOW_MINUTES);
        $duplicateExists = ProductQuestion::query()
            ->where('product_id', $product->id)
            ->where('customer_user_id', $customer['id'])
            ->where('created_at', '>=', $cutoffUtc)
            ->whereRaw('LOWER(TRIM(question_text)) = ?', [mb_strtolower(trim($questionText), 'UTF-8')])
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'question_text' => ['Ya enviaste esta misma pregunta recientemente. Espera unos minutos o formula una consulta diferente.'],
            ]);
        }

        $nowUtc = CarbonImmutable::now('UTC');

        $question = ProductQuestion::create([
            'product_id'            => (string) $product->id,
            'customer_user_id'      => $customer['id'],
            'customer_display_name' => $this->customerSessionResolver->abbreviateDisplayName($customer['name']),
            'customer_email'        => $customer['email'],
            'customer_phone'        => $customer['phone'],
            'question_text'         => $questionText,
            'status'                => ProductQuestion::STATUS_PENDING,
            'is_pinned'             => false,
            'created_at'            => $nowUtc,
            'updated_at'            => $nowUtc,
        ]);

        // Despacho asíncrono en Redis (cola notifications): Web Push PWA + WhatsApp al comerciante
        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($tenantUuid !== '') {
            SendProductQuestionCreatedMerchantJob::dispatch((string) $question->id, $tenantUuid);
        }

        return $this->serializePublicQuestion($question, $customer['id']);
    }

    /**
     * Lista preguntas para la bandeja administrativa con filtros, métricas SLA y contadores.
     *
     * @return array<string, mixed>
     */
    public function listForAdmin(
        string $status = 'all',
        ?string $search = null,
        int $perPage = 20
    ): array {
        $query = ProductQuestion::query()
            ->with(['product:id,name,slug'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 WHEN status = 'answered' THEN 1 ELSE 2 END ASC")
            ->orderByDesc('is_pinned')
            ->orderByDesc('created_at');

        if (in_array($status, [
            ProductQuestion::STATUS_PENDING,
            ProductQuestion::STATUS_ANSWERED,
            ProductQuestion::STATUS_HIDDEN,
        ], true)) {
            $query->where('status', $status);
        }

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $cleanSearch) . '%';
            $query->where(function ($q) use ($like): void {
                $q->where('question_text', 'ILIKE', $like)
                    ->orWhere('answer_text', 'ILIKE', $like)
                    ->orWhere('customer_display_name', 'ILIKE', $like)
                    ->orWhereHas('product', fn ($pq) => $pq->where('name', 'ILIKE', $like));
            });
        }

        $safePerPage = max(1, min(100, $perPage));
        $paginator = $query->paginate($safePerPage);

        $commSettings = $this->getCommunicationSettings();
        $minAnswersForBadge = (int) ($commSettings['min_answers_for_sla_badge'] ?? 3);

        return [
            'data' => collect($paginator->items())
                ->map(fn (ProductQuestion $q) => $this->serializeAdminQuestion($q))
                ->values()
                ->all(),
            'counts' => [
                'pending'  => ProductQuestion::query()->where('status', ProductQuestion::STATUS_PENDING)->count(),
                'answered' => ProductQuestion::query()->where('status', ProductQuestion::STATUS_ANSWERED)->count(),
                'hidden'   => ProductQuestion::query()->where('status', ProductQuestion::STATUS_HIDDEN)->count(),
                'total'    => ProductQuestion::query()->count(),
            ],
            'sla'            => $this->calculateStoreResponseSla($minAnswersForBadge),
            'communications' => $commSettings,
            'meta'           => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ];
    }

    /**
     * Retorna el número total de preguntas pendientes para el badge de navegación en tenant-admin.
     */
    public function getPendingCount(): int
    {
        return ProductQuestion::query()->pending()->count();
    }

    /**
     * Registra o actualiza la respuesta del comerciante y calcula el tiempo de primera respuesta (UTC).
     *
     * @return array<string, mixed>
     */
    public function answerQuestion(string $questionId, string $answerText, string $actorUserId): array
    {
        $question = $this->findOrFailQuestion($questionId);
        $nowUtc = CarbonImmutable::now('UTC');

        $isFirstAnswer = $question->answered_at === null;

        // Preservar métricas de primera respuesta si el comercio edita una respuesta existente
        $answeredAt = $question->answered_at
            ? CarbonImmutable::parse($question->answered_at, 'UTC')
            : $nowUtc;

        $responseTimeSeconds = $question->response_time_seconds;
        if ($responseTimeSeconds === null) {
            $createdAt = $question->created_at
                ? CarbonImmutable::parse($question->created_at, 'UTC')
                : $nowUtc;
            $responseTimeSeconds = max(0, (int) $createdAt->diffInSeconds($nowUtc, false));
        }

        $question->fill([
            'answer_text'           => $answerText,
            'answered_by'           => Str::isUuid($actorUserId) ? $actorUserId : null,
            'answered_at'           => $answeredAt,
            'response_time_seconds' => $responseTimeSeconds,
            'status'                => ProductQuestion::STATUS_ANSWERED,
        ]);
        $question->updated_at = $nowUtc;
        $question->save();

        $question->loadMissing('product:id,name,slug');

        // Despacho asíncrono en Redis (cola notifications) solo en la primera respuesta para evitar alertas duplicadas
        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($isFirstAnswer && $tenantUuid !== '') {
            SendProductQuestionAnsweredCustomerJob::dispatch((string) $question->id, $tenantUuid);
        }

        return $this->serializeAdminQuestion($question);
    }

    /**
     * Fija o desfija una pregunta respondida en la parte superior del producto.
     *
     * @return array<string, mixed>
     */
    public function togglePin(string $questionId): array
    {
        $question = $this->findOrFailQuestion($questionId);

        if (! $question->is_pinned && $question->status !== ProductQuestion::STATUS_ANSWERED) {
            throw ValidationException::withMessages([
                'is_pinned' => ['Solo se pueden fijar preguntas que ya hayan sido respondidas y estén visibles.'],
            ]);
        }

        $question->is_pinned = ! $question->is_pinned;
        $question->updated_at = CarbonImmutable::now('UTC');
        $question->save();

        $question->loadMissing('product:id,name,slug');

        return $this->serializeAdminQuestion($question);
    }

    /**
     * Oculta o restaura una pregunta en la vitrina pública (moderación sin pérdida de trazabilidad).
     *
     * @return array<string, mixed>
     */
    public function updateVisibility(string $questionId, bool $hidden): array
    {
        $question = $this->findOrFailQuestion($questionId);

        if ($hidden) {
            $question->status = ProductQuestion::STATUS_HIDDEN;
            $question->is_pinned = false;
        } else {
            $hasAnswer = is_string($question->answer_text) && trim($question->answer_text) !== '';
            $question->status = $hasAnswer
                ? ProductQuestion::STATUS_ANSWERED
                : ProductQuestion::STATUS_PENDING;
        }

        $question->updated_at = CarbonImmutable::now('UTC');
        $question->save();

        $question->loadMissing('product:id,name,slug');

        return $this->serializeAdminQuestion($question);
    }

    /**
     * Aplica borrado lógico (SoftDelete) a una pregunta inapropiada preservando auditoría.
     */
    public function deleteQuestion(string $questionId): void
    {
        $question = $this->findOrFailQuestion($questionId);
        $question->is_pinned = false;
        $question->save();
        $question->delete();
    }

    /**
     * Calcula el tiempo promedio de respuesta de la tienda respetando el umbral mínimo de respuestas.
     *
     * @return array{answered_count: int, min_answers_required: int, show_badge: bool, average_seconds: int|null, label: string|null}
     */
    public function calculateStoreResponseSla(int $minAnswersRequired = 3): array
    {
        $stats = ProductQuestion::query()
            ->where('status', ProductQuestion::STATUS_ANSWERED)
            ->whereNotNull('response_time_seconds')
            ->selectRaw('COUNT(*) AS answered_count, AVG(response_time_seconds) AS avg_seconds')
            ->first();

        $answeredCount = (int) ($stats->answered_count ?? 0);
        $avgSeconds = $answeredCount > 0 && $stats->avg_seconds !== null
            ? (int) round((float) $stats->avg_seconds)
            : null;

        $showBadge = $answeredCount >= $minAnswersRequired && $avgSeconds !== null;

        return [
            'answered_count'       => $answeredCount,
            'min_answers_required' => $minAnswersRequired,
            'show_badge'           => $showBadge,
            'average_seconds'      => $avgSeconds,
            'label'                => $showBadge ? $this->formatSlaLabel($avgSeconds) : null,
        ];
    }

    private function formatSlaLabel(int $avgSeconds): string
    {
        if ($avgSeconds < 3600) {
            $minutes = max(1, (int) round($avgSeconds / 60));
            return "Responde en ~{$minutes} min";
        }

        if ($avgSeconds < 86400) {
            $hours = max(1, (int) round($avgSeconds / 3600));
            return $hours === 1 ? 'Responde en ~1 hora' : "Responde en ~{$hours} horas";
        }

        $days = max(1, (int) round($avgSeconds / 86400));
        return $days === 1 ? 'Responde en ~1 día' : "Responde en ~{$days} días";
    }

    private function resolveActiveProductOrFail(string $idOrSlug): Product
    {
        $query = Product::query()->where('is_active', true);

        if (Str::isUuid($idOrSlug)) {
            $query->where('id', $idOrSlug);
        } else {
            $query->where('slug', $idOrSlug);
        }

        $product = $query->first(['id', 'name', 'slug']);
        if (! $product) {
            throw (new ModelNotFoundException())->setModel(Product::class, [$idOrSlug]);
        }

        return $product;
    }

    private function findOrFailQuestion(string $questionId): ProductQuestion
    {
        if (! Str::isUuid($questionId)) {
            throw (new ModelNotFoundException())->setModel(ProductQuestion::class, [$questionId]);
        }

        $question = ProductQuestion::query()->find($questionId);
        if (! $question) {
            throw (new ModelNotFoundException())->setModel(ProductQuestion::class, [$questionId]);
        }

        return $question;
    }

    /**
     * @return array<string, mixed>
     */
    private function getCommunicationSettings(): array
    {
        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($tenantUuid === '') {
            return [
                'public_qa'                 => true,
                'private_messaging'         => false,
                'quick_replies'             => false,
                'ai_assistant'              => false,
                'min_answers_for_sla_badge' => 3,
            ];
        }

        $settings = $this->tenantSettingsService->getPublicSettingsByUuid($tenantUuid);

        return is_array($settings['communications'] ?? null)
            ? $settings['communications']
            : [
                'public_qa'                 => true,
                'private_messaging'         => false,
                'quick_replies'             => false,
                'ai_assistant'              => false,
                'min_answers_for_sla_badge' => 3,
            ];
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

    /**
     * Serialización segura para el Storefront: nunca expone correo, teléfono ni UUID de usuario.
     *
     * @return array<string, mixed>
     */
    private function serializePublicQuestion(ProductQuestion $q, ?string $viewerCustomerUserId): array
    {
        return [
            'id'                    => (string) $q->id,
            'product_id'            => (string) $q->product_id,
            'customer_display_name' => (string) $q->customer_display_name,
            'question_text'         => (string) $q->question_text,
            'answer_text'           => $q->answer_text !== null ? (string) $q->answer_text : null,
            'status'                => (string) $q->status,
            'is_pinned'             => (bool) $q->is_pinned,
            'is_mine'               => $viewerCustomerUserId !== null && (string) $q->customer_user_id === $viewerCustomerUserId,
            'answered_at'           => $q->answered_at?->setTimezone('UTC')->toIso8601String(),
            'created_at'            => $q->created_at?->setTimezone('UTC')->toIso8601String(),
        ];
    }

    /**
     * Serialización completa para el backoffice del comerciante.
     *
     * @return array<string, mixed>
     */
    private function serializeAdminQuestion(ProductQuestion $q): array
    {
        return [
            'id'                    => (string) $q->id,
            'product_id'            => (string) $q->product_id,
            'product'               => $q->product ? [
                'id'   => (string) $q->product->id,
                'name' => (string) $q->product->name,
                'slug' => (string) $q->product->slug,
            ] : null,
            'customer_display_name' => (string) $q->customer_display_name,
            'customer_email'        => $q->customer_email,
            'customer_phone'        => $q->customer_phone,
            'question_text'         => (string) $q->question_text,
            'answer_text'           => $q->answer_text,
            'answered_by'           => $q->answered_by,
            'answered_at'           => $q->answered_at?->setTimezone('UTC')->toIso8601String(),
            'response_time_seconds' => $q->response_time_seconds,
            'status'                => (string) $q->status,
            'is_pinned'             => (bool) $q->is_pinned,
            'created_at'            => $q->created_at?->setTimezone('UTC')->toIso8601String(),
            'updated_at'            => $q->updated_at?->setTimezone('UTC')->toIso8601String(),
        ];
    }
}
