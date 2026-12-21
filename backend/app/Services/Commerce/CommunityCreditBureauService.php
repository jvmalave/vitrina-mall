<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Buró de Confianza Comunitario (esquema mall).
 * Consolida métricas objetivas y anónimas de comportamiento de pago por comunidad y cédula,
 * sin exponer nombres de comercios ni montos de deudas entre inquilinos.
 */
class CommunityCreditBureauService
{
    public function normalizeIdNumber(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($raw)) ?? '');

        return strlen($clean) >= 5 ? $clean : null;
    }

    /**
     * Consulta el semáforo comunitario para una cédula dentro de una comunidad.
     *
     * @return array<string, mixed>
     */
    public function getRiskSnapshot(string $communitySlug, ?string $rawIdNumber): array
    {
        $idNumber = $this->normalizeIdNumber($rawIdNumber);
        if ($idNumber === null) {
            return $this->formatSnapshot(null);
        }

        $row = DB::table('mall.community_credit_profiles')
            ->where('community_slug', $communitySlug ?: 'general')
            ->where('id_number_normalized', $idNumber)
            ->first();

        return $this->formatSnapshot($row);
    }

    /**
     * Consulta en lote el semáforo comunitario para múltiples cédulas (optimizado para listados).
     *
     * @param array<int, string|null> $rawIdNumbers
     * @return array<string, array<string, mixed>>
     */
    public function getRiskSnapshotsBatch(string $communitySlug, array $rawIdNumbers): array
    {
        $normalized = [];
        foreach ($rawIdNumbers as $raw) {
            $n = $this->normalizeIdNumber($raw);
            if ($n !== null) {
                $normalized[$n] = $n;
            }
        }

        if (empty($normalized)) {
            return [];
        }

        $rows = DB::table('mall.community_credit_profiles')
            ->where('community_slug', $communitySlug ?: 'general')
            ->whereIn('id_number_normalized', array_values($normalized))
            ->get()
            ->keyBy('id_number_normalized');

        $result = [];
        foreach ($normalized as $idNum) {
            $result[$idNum] = $this->formatSnapshot($rows->get($idNum));
        }

        return $result;
    }

    /**
     * Registra un evento de pago/abono y recalcula el nivel de riesgo comunitario.
     */
    public function recordPaymentBehavior(
        string $communitySlug,
        ?string $rawIdNumber,
        bool $wasOnTime,
        int $daysLate = 0,
        bool $creditCompleted = false,
        ?int $remainingOverdueCount = null
    ): void {
        $idNumber = $this->normalizeIdNumber($rawIdNumber);
        if ($idNumber === null) {
            return;
        }

        $slug = $communitySlug ?: 'general';
        $now = Carbon::now('America/Caracas');

        $existing = DB::table('mall.community_credit_profiles')
            ->where('community_slug', $slug)
            ->where('id_number_normalized', $idNumber)
            ->first();

        $completed = (int) ($existing->completed_credits_count ?? 0) + ($creditCompleted ? 1 : 0);
        $onTime = (int) ($existing->on_time_payments_count ?? 0) + ($wasOnTime ? 1 : 0);
        $late = (int) ($existing->late_payments_count ?? 0) + ($wasOnTime ? 0 : 1);
        $activeOverdue = $remainingOverdueCount !== null
            ? max(0, $remainingOverdueCount)
            : (int) ($existing->active_overdue_count ?? 0);
        $maxDays = max((int) ($existing->max_days_overdue ?? 0), max(0, $daysLate));

        $riskLevel = $this->computeRiskLevel($completed, $onTime, $late, $activeOverdue, $maxDays);

        DB::table('mall.community_credit_profiles')->updateOrInsert(
            [
                'community_slug'       => $slug,
                'id_number_normalized' => $idNumber,
            ],
            [
                'completed_credits_count' => $completed,
                'on_time_payments_count'  => $onTime,
                'late_payments_count'     => $late,
                'active_overdue_count'    => $activeOverdue,
                'max_days_overdue'        => $maxDays,
                'risk_level'              => $riskLevel,
                'last_event_at'           => $now,
                'updated_at'              => $now,
                'created_at'              => $existing->created_at ?? $now,
            ]
        );
    }

    /**
     * Sincroniza la existencia de cuotas vencidas activas detectadas en el ledger.
     */
    public function syncOverdueStatus(
        string $communitySlug,
        ?string $rawIdNumber,
        int $activeOverdueCount,
        int $maxDaysOverdue = 0
    ): void {
        $idNumber = $this->normalizeIdNumber($rawIdNumber);
        if ($idNumber === null) {
            return;
        }

        $slug = $communitySlug ?: 'general';
        $now = Carbon::now('America/Caracas');

        $existing = DB::table('mall.community_credit_profiles')
            ->where('community_slug', $slug)
            ->where('id_number_normalized', $idNumber)
            ->first();

        if (! $existing && $activeOverdueCount <= 0) {
            return;
        }

        $completed = (int) ($existing->completed_credits_count ?? 0);
        $onTime = (int) ($existing->on_time_payments_count ?? 0);
        $late = (int) ($existing->late_payments_count ?? 0);
        $overdue = max(0, $activeOverdueCount);
        $maxDays = max((int) ($existing->max_days_overdue ?? 0), max(0, $maxDaysOverdue));

        $riskLevel = $this->computeRiskLevel($completed, $onTime, $late, $overdue, $maxDays);

        DB::table('mall.community_credit_profiles')->updateOrInsert(
            [
                'community_slug'       => $slug,
                'id_number_normalized' => $idNumber,
            ],
            [
                'completed_credits_count' => $completed,
                'on_time_payments_count'  => $onTime,
                'late_payments_count'     => $late,
                'active_overdue_count'    => $overdue,
                'max_days_overdue'        => $maxDays,
                'risk_level'              => $riskLevel,
                'last_event_at'           => $now,
                'updated_at'              => $now,
                'created_at'              => $existing->created_at ?? $now,
            ]
        );
    }

    private function computeRiskLevel(
        int $completed,
        int $onTime,
        int $late,
        int $activeOverdue,
        int $maxDaysOverdue
    ): string {
        if ($activeOverdue > 0) {
            return 'high_risk';
        }

        if ($late >= 2 || $maxDaysOverdue >= 5) {
            return 'caution';
        }

        if ($onTime >= 2 || $completed >= 1) {
            return 'trusted';
        }

        return 'neutral';
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSnapshot(?object $row): array
    {
        if (! $row) {
            return [
                'risk_level' => 'neutral',
                'label'      => 'Sin Historial',
                'color'      => 'secondary',
                'summary'    => 'Sin historial crediticio previo en la comunidad.',
                'metrics'    => [
                    'completed_credits' => 0,
                    'on_time_payments'  => 0,
                    'late_payments'     => 0,
                    'active_overdue'    => 0,
                    'max_days_overdue'  => 0,
                ],
            ];
        }

        $level = (string) ($row->risk_level ?? 'neutral');
        $completed = (int) ($row->completed_credits_count ?? 0);
        $onTime = (int) ($row->on_time_payments_count ?? 0);
        $late = (int) ($row->late_payments_count ?? 0);
        $overdue = (int) ($row->active_overdue_count ?? 0);
        $maxDays = (int) ($row->max_days_overdue ?? 0);

        $meta = match ($level) {
            'trusted' => [
                'label'   => 'Confiable',
                'color'   => 'success',
                'summary' => "Buen historial comunitario ({$onTime} pagos a tiempo).",
            ],
            'caution' => [
                'label'   => 'Precaución',
                'color'   => 'warning',
                'summary' => "Registra pagos con retraso reciente ({$late} atrasos).",
            ],
            'high_risk' => [
                'label'   => 'Mora Activa',
                'color'   => 'danger',
                'summary' => "Alerta: mantiene {$overdue} cuota(s) vencida(s) en la comunidad.",
            ],
            default => [
                'label'   => 'Sin Historial',
                'color'   => 'secondary',
                'summary' => 'Sin historial crediticio suficiente en la comunidad.',
            ],
        };

        return [
            'risk_level' => $level,
            'label'      => $meta['label'],
            'color'      => $meta['color'],
            'summary'    => $meta['summary'],
            'metrics'    => [
                'completed_credits' => $completed,
                'on_time_payments'  => $onTime,
                'late_payments'     => $late,
                'active_overdue'    => $overdue,
                'max_days_overdue'  => $maxDays,
            ],
        ];
    }
}
