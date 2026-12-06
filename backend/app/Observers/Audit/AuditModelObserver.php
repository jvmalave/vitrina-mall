<?php

declare(strict_types=1);

namespace App\Observers\Audit;

use App\Services\Audit\ForensicAuditService;
use Illuminate\Database\Eloquent\Model;

/**
 * Observador Eloquent que captura estados anteriores (before_state) y posteriores (after_state)
 * de entidades críticas y los persiste atómicamente en audit.trail_logs (CU-E03-01).
 */
final class AuditModelObserver
{
    public function __construct(
        private readonly ForensicAuditService $auditService,
    ) {}

    public function created(Model $model): void
    {
        $this->auditService->recordEvent(
            action: 'CREATE',
            entityType: $model::class,
            entityId: (string) $model->getKey(),
            beforeState: [],
            afterState: $this->sanitizeAttributes($model->getAttributes()),
        );
    }

    public function updated(Model $model): void
    {
        $dirty = $model->getChanges();
        unset($dirty['updated_at']);

        if ($dirty === []) {
            return;
        }

        $before = [];
        foreach (array_keys($dirty) as $key) {
            $before[$key] = $model->getRawOriginal($key);
        }

        $this->auditService->recordEvent(
            action: 'UPDATE',
            entityType: $model::class,
            entityId: (string) $model->getKey(),
            beforeState: $this->sanitizeAttributes($before),
            afterState: $this->sanitizeAttributes($dirty),
        );
    }

    public function deleted(Model $model): void
    {
        $this->auditService->recordEvent(
            action: 'DELETE',
            entityType: $model::class,
            entityId: (string) $model->getKey(),
            beforeState: $this->sanitizeAttributes($model->getOriginal()),
            afterState: [],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function sanitizeAttributes(array $attributes): array
    {
        unset($attributes['password'], $attributes['remember_token']);

        return $attributes;
    }
}
