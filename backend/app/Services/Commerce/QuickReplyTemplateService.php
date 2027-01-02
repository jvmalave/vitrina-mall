<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\QuickReplyTemplate;
use App\Services\Tenant\TenantSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Administra el catálogo configurable de respuestas rápidas dentro de cada esquema tenant_{uuid}.
 * Alimenta tanto Preguntas Públicas (Etapa 1) como Mensajes Privados (Etapa 2) desde Plan Crecimiento.
 */
class QuickReplyTemplateService
{
    /**
     * Plantillas semilla editables cargadas una sola vez cuando el comercio abre el módulo por primera vez.
     *
     * @var array<int, array{title: string, body: string, channel_scope: string, sort_order: int}>
     */
    private const DEFAULT_STARTER_TEMPLATES = [
        [
            'title'         => 'Disponible hoy',
            'body'          => '¡Hola! Sí, tenemos disponibilidad inmediata en tienda. Puedes hacer tu pedido directamente por la vitrina.',
            'channel_scope' => QuickReplyTemplate::SCOPE_ALL,
            'sort_order'    => 1,
        ],
        [
            'title'         => 'Entrega comunitaria',
            'body'          => '¡Hola! Realizamos entregas hoy mismo dentro de la urbanización coordinando el horario al confirmar tu pedido.',
            'channel_scope' => QuickReplyTemplate::SCOPE_ALL,
            'sort_order'    => 2,
        ],
        [
            'title'         => 'Pago Móvil BCV',
            'body'          => '¡Hola! Aceptamos Pago Móvil a la tasa oficial del BCV del día y efectivo al momento de la entrega.',
            'channel_scope' => QuickReplyTemplate::SCOPE_ALL,
            'sort_order'    => 3,
        ],
        [
            'title'         => 'Retiro en tienda',
            'body'          => '¡Hola! Puedes retirar tu compra directamente en nuestra tienda hoy mismo una vez confirmado tu pedido.',
            'channel_scope' => QuickReplyTemplate::SCOPE_ALL,
            'sort_order'    => 4,
        ],
    ];

    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService,
    ) {}

    /**
     * Lista las plantillas del comercio filtrables por canal y estado.
     *
     * @return array<string, mixed>
     */
    public function listForAdmin(?string $channel = null, bool $includeInactive = false): array
    {
        $this->assertPlanSupportsQuickReplies();
        $this->seedStarterTemplatesIfNeverInitialized();

        $query = QuickReplyTemplate::query()->ordered();

        if (! $includeInactive) {
            $query->active();
        }

        if (is_string($channel) && in_array($channel, [
            QuickReplyTemplate::SCOPE_ALL,
            QuickReplyTemplate::SCOPE_PUBLIC_QA,
            QuickReplyTemplate::SCOPE_PRIVATE_CHAT,
        ], true)) {
            $query->forChannel($channel);
        }

        $items = $query->get()
            ->map(fn (QuickReplyTemplate $tpl) => $this->serialize($tpl))
            ->values()
            ->all();

        return [
            'data' => $items,
            'meta' => [
                'total'       => count($items),
                'max_allowed' => QuickReplyTemplate::MAX_TEMPLATES_PER_TENANT,
            ],
        ];
    }

    /**
     * Crea una nueva plantilla de respuesta rápida respetando el límite por tienda.
     *
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    public function create(array $validated, string $actorUserId): array
    {
        $this->assertPlanSupportsQuickReplies();
        $this->seedStarterTemplatesIfNeverInitialized();

        $activeTotal = QuickReplyTemplate::query()->count();
        if ($activeTotal >= QuickReplyTemplate::MAX_TEMPLATES_PER_TENANT) {
            throw ValidationException::withMessages([
                'title' => ['Alcanzaste el límite máximo de ' . QuickReplyTemplate::MAX_TEMPLATES_PER_TENANT . ' respuestas rápidas por tienda.'],
            ]);
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $nextOrder = ((int) QuickReplyTemplate::query()->max('sort_order')) + 1;
        $actorUuid = Str::isUuid($actorUserId) ? $actorUserId : null;

        $template = QuickReplyTemplate::create([
            'title'         => (string) $validated['title'],
            'body'          => (string) $validated['body'],
            'channel_scope' => (string) ($validated['channel_scope'] ?? QuickReplyTemplate::SCOPE_ALL),
            'sort_order'    => isset($validated['sort_order']) ? (int) $validated['sort_order'] : $nextOrder,
            'is_active'     => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            'created_by'    => $actorUuid,
            'updated_by'    => $actorUuid,
            'created_at'    => $nowUtc,
            'updated_at'    => $nowUtc,
        ]);

        return $this->serialize($template);
    }

    /**
     * Actualiza una plantilla existente en el esquema del inquilino.
     *
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    public function update(string $templateId, array $validated, string $actorUserId): array
    {
        $this->assertPlanSupportsQuickReplies();
        $template = $this->findOrFail($templateId);

        $template->fill([
            'title'         => array_key_exists('title', $validated) ? (string) $validated['title'] : $template->title,
            'body'          => array_key_exists('body', $validated) ? (string) $validated['body'] : $template->body,
            'channel_scope' => array_key_exists('channel_scope', $validated) ? (string) $validated['channel_scope'] : $template->channel_scope,
            'sort_order'    => array_key_exists('sort_order', $validated) ? (int) $validated['sort_order'] : $template->sort_order,
            'is_active'     => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $template->is_active,
            'updated_by'    => Str::isUuid($actorUserId) ? $actorUserId : $template->updated_by,
        ]);
        $template->updated_at = CarbonImmutable::now('UTC');
        $template->save();

        return $this->serialize($template);
    }

    /**
     * Elimina lógicamente una plantilla de respuesta rápida.
     */
    public function delete(string $templateId): void
    {
        $this->assertPlanSupportsQuickReplies();
        $template = $this->findOrFail($templateId);
        $template->delete();
    }

    /**
     * Inserta las 4 plantillas semilla solo si el comercio jamás ha inicializado ninguna
     * (incluye withTrashed para respetar si el comerciante eliminó deliberadamente todas).
     */
    private function seedStarterTemplatesIfNeverInitialized(): void
    {
        if (QuickReplyTemplate::withTrashed()->exists()) {
            return;
        }

        $nowUtc = CarbonImmutable::now('UTC');
        foreach (self::DEFAULT_STARTER_TEMPLATES as $starter) {
            QuickReplyTemplate::create([
                'title'         => $starter['title'],
                'body'          => $starter['body'],
                'channel_scope' => $starter['channel_scope'],
                'sort_order'    => $starter['sort_order'],
                'is_active'     => true,
                'created_at'    => $nowUtc,
                'updated_at'    => $nowUtc,
            ]);
        }
    }

    private function assertPlanSupportsQuickReplies(): void
    {
        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($tenantUuid === '') {
            throw new HttpException(403, 'Contexto de comercio no resuelto para respuestas rápidas.');
        }

        $settings = $this->tenantSettingsService->getPublicSettingsByUuid($tenantUuid);
        $planLevel = (int) ($settings['plan']['level'] ?? $settings['plan']['plan_level'] ?? 1);
        $planComm = is_array($settings['plan']['features']['communications'] ?? null)
            ? $settings['plan']['features']['communications']
            : [];
        $comm = is_array($settings['communications'] ?? null)
            ? $settings['communications']
            : [];

        $allowed = (bool) ($planComm['quick_replies'] ?? $comm['quick_replies'] ?? ($planLevel >= 2));

        if (! $allowed) {
            throw new HttpException(
                403,
                'Las Respuestas Rápidas configurables están disponibles a partir del Plan Crecimiento.'
            );
        }
    }

    private function findOrFail(string $templateId): QuickReplyTemplate
    {
        if (! Str::isUuid($templateId)) {
            throw (new ModelNotFoundException())->setModel(QuickReplyTemplate::class, [$templateId]);
        }

        $template = QuickReplyTemplate::query()->find($templateId);
        if (! $template) {
            throw (new ModelNotFoundException())->setModel(QuickReplyTemplate::class, [$templateId]);
        }

        return $template;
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
     * @return array<string, mixed>
     */
    private function serialize(QuickReplyTemplate $tpl): array
    {
        return [
            'id'            => (string) $tpl->id,
            'title'         => (string) $tpl->title,
            'body'          => (string) $tpl->body,
            'channel_scope' => (string) $tpl->channel_scope,
            'sort_order'    => (int) $tpl->sort_order,
            'is_active'     => (bool) $tpl->is_active,
            'created_at'    => $tpl->created_at?->setTimezone('UTC')->toIso8601String(),
            'updated_at'    => $tpl->updated_at?->setTimezone('UTC')->toIso8601String(),
        ];
    }
}
