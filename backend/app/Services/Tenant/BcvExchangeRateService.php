<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use App\Jobs\SaaS\SendBcvSyncFailureWhatsAppJob;
use App\Services\Audit\ForensicAuditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/**
 * Fuente Única de Verdad (SSOT) para la Tasa de Cambio Oficial del BCV (USD -> VES / Bs.).
 */
class BcvExchangeRateService
{
    public const CURRENCY_PAIR = 'USD_VES';
    public const CARACAS_TZ = 'America/Caracas';
    private const CACHE_KEY_PREFIX = 'saas:exchange_rate:usd_ves:';
    private const CACHE_TTL_SECONDS = 3600;
    private const DEFAULT_FALLBACK_RATE = '914.0218';
    private const BCV_PORTAL_URL = 'https://www.bcv.org.ve';

    public function __construct(
        private readonly ForensicAuditService $auditService
    ) {}

    /**
     * Obtiene la Tasa Oficial BCV vigente para la fecha actual en Caracas (o una fecha de referencia dada).
     */
    public function getCurrentRate(?string $referenceDateCaracas = null): array
    {
        $targetDate = $referenceDateCaracas
            ? Carbon::parse($referenceDateCaracas, self::CARACAS_TZ)->toDateString()
            : Carbon::now(self::CARACAS_TZ)->toDateString();

        $cacheKey = self::CACHE_KEY_PREFIX . $targetDate;

        try {
            $cached = Redis::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                $decoded = json_decode($cached, true);
                if (is_array($decoded) && isset($decoded['rate_ves'], $decoded['value_date'])) {
                    return $decoded;
                }
            }
        } catch (\Throwable) {
            // Resiliencia si Redis no está disponible
        }

        $row = null;
        try {
            $row = DB::table('tenancy.exchange_rates')
                ->where('currency_pair', self::CURRENCY_PAIR)
                ->where('is_active', true)
                ->where('value_date', '<=', $targetDate)
                ->orderByDesc('value_date')
                ->orderByDesc('id')
                ->first();

            if (! $row) {
                $row = DB::table('tenancy.exchange_rates')
                    ->where('currency_pair', self::CURRENCY_PAIR)
                    ->where('is_active', true)
                    ->orderByDesc('value_date')
                    ->orderByDesc('id')
                    ->first();
            }
        } catch (\Throwable) {
            $row = null;
        }

        $rateVes = $row ? $this->normalizeDecimalString((string) $row->rate_ves, 4) : self::DEFAULT_FALLBACK_RATE;
        $operationDate = $row ? (string) $row->operation_date : $targetDate;
        $valueDate = $row ? (string) $row->value_date : $targetDate;
        $source = $row ? (string) $row->source : 'BCV_FALLBACK';
        $updatedAt = $row && isset($row->updated_at)
            ? Carbon::parse((string) $row->updated_at)->toIso8601String()
            : Carbon::now('UTC')->toIso8601String();

        $payload = [
            'currency_pair'      => self::CURRENCY_PAIR,
            'rate_ves'           => $rateVes,
            'rate_ves_formatted' => bcadd($rateVes, '0', 2),
            'operation_date'     => $operationDate,
            'value_date'         => $valueDate,
            'source'             => $source,
            'updated_at'         => $updatedAt,
        ];

        try {
            Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable) {
            // Ignorar desconexión de Redis
        }

        return $payload;
    }

    /**
     * Convierte un monto en USD a Bolívares (VES) utilizando aritmética de precisión arbitraria BCMath.
     */
    public function convertUsdToVes(string $usdAmount, ?string $explicitRateVes = null, int $scale = 2): string
    {
        $cleanUsd = $this->normalizeDecimalString($usdAmount, 4);
        $rate = $explicitRateVes !== null
            ? $this->normalizeDecimalString($explicitRateVes, 4)
            : $this->getCurrentRate()['rate_ves'];

        $rawProduct = bcmul($cleanUsd, $rate, 8);

        return $this->roundBcMath($rawProduct, $scale);
    }

    /**
     * Registra o actualiza de forma atómica una tasa oficial BCV, resuelve alertas pendientes,
     * invalida caché en Redis y deja rastro forense WORM en audit.trail_logs.
     */
    public function upsertRate(
        string $rateVes,
        string $operationDate,
        string $valueDate,
        string $source = 'BCV_OFFICIAL',
        ?string $userId = null
    ): array {
        $normalizedRate = $this->normalizeDecimalString($rateVes, 4);
        if (bccomp($normalizedRate, '0.0000', 4) <= 0) {
            throw new \InvalidArgumentException('La tasa oficial del BCV debe ser estrictamente mayor a cero.');
        }

        $opDate = Carbon::parse($operationDate, self::CARACAS_TZ)->toDateString();
        $valDate = Carbon::parse($valueDate, self::CARACAS_TZ)->toDateString();

        DB::transaction(function () use ($normalizedRate, $opDate, $valDate, $source, $userId): void {
            $existing = DB::table('tenancy.exchange_rates')
                ->where('currency_pair', self::CURRENCY_PAIR)
                ->where('value_date', $valDate)
                ->first();

            $beforeState = $existing ? [
                'rate_ves'       => (string) $existing->rate_ves,
                'operation_date' => (string) $existing->operation_date,
                'value_date'     => (string) $existing->value_date,
                'source'         => (string) $existing->source,
            ] : [];

            DB::table('tenancy.exchange_rates')->updateOrInsert(
                [
                    'currency_pair' => self::CURRENCY_PAIR,
                    'value_date'    => $valDate,
                ],
                [
                    'rate_ves'       => $normalizedRate,
                    'operation_date' => $opDate,
                    'source'         => $source,
                    'is_active'      => true,
                    'published_at'   => now('UTC'),
                    'created_by'     => $userId,
                    'updated_at'     => now('UTC'),
                ]
            );

            // Resolver automáticamente cualquier alerta de sincronización pendiente
            $this->resolvePendingAlerts($userId);

            $this->auditService->recordEvent(
                action: 'BCV_EXCHANGE_RATE_SYNCED',
                entityType: 'Tenancy\ExchangeRate',
                entityId: self::CURRENCY_PAIR . ':' . $valDate,
                beforeState: $beforeState,
                afterState: [
                    'currency_pair'  => self::CURRENCY_PAIR,
                    'rate_ves'       => $normalizedRate,
                    'operation_date' => $opDate,
                    'value_date'     => $valDate,
                    'source'         => $source,
                ],
                tenantId: null,
                userId: $userId
            );
        });

        $this->invalidateExchangeRateCache($valDate);

        return $this->getCurrentRate($valDate);
    }

    /**
     * Sincroniza la tasa oficial directamente desde el portal del BCV.
     * Ante cualquier fallo, registra una alerta crítica y despacha notificación por WhatsApp al SuperAdmin.
     */
    public function syncFromOfficialBcv(?string $userId = null): array
    {
        try {
            $response = Http::withoutVerifying()
                ->timeout(15)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) VitrinaMallSaaS/1.0',
                    'Accept'     => 'text/html,application/xhtml+xml',
                ])
                ->get(self::BCV_PORTAL_URL);

            if (! $response->successful()) {
                throw new \RuntimeException('No fue posible conectar con el portal del BCV (HTTP ' . $response->status() . ').');
            }

            $parsed = $this->parseBcvHtml((string) $response->body());
            if (! $parsed) {
                throw new \RuntimeException('No se pudo extraer la tasa USD o la Fecha Valor del DOM del BCV.');
            }

            $operationDate = Carbon::now(self::CARACAS_TZ)->toDateString();

            return $this->upsertRate(
                rateVes: $parsed['rate_ves'],
                operationDate: $operationDate,
                valueDate: $parsed['value_date'],
                source: 'BCV_WEB_SCRAPER',
                userId: $userId
            );
        } catch (\Throwable $e) {
            $this->recordSyncFailureAndNotify($e->getMessage());
            throw $e;
        }
    }

    /**
     * Registra la falla en tenancy.exchange_rate_sync_alerts y encola notificación WhatsApp al SuperAdmin.
     */
    public function recordSyncFailureAndNotify(string $errorMessage): int
    {
        $nowCaracas = Carbon::now(self::CARACAS_TZ)->format('Y-m-d H:i:s');

        $alertId = (int) DB::table('tenancy.exchange_rate_sync_alerts')->insertGetId([
            'currency_pair'     => self::CURRENCY_PAIR,
            'status'            => 'unresolved',
            'error_message'     => $errorMessage,
            'whatsapp_notified' => false,
            'created_at'        => now('UTC'),
            'updated_at'        => now('UTC'),
        ]);

        // Evitar spam de WhatsApp si ya se notificó una alerta no resuelta en los últimos 45 minutos
        $recentNotified = DB::table('tenancy.exchange_rate_sync_alerts')
            ->where('status', 'unresolved')
            ->where('whatsapp_notified', true)
            ->where('id', '<', $alertId)
            ->where('created_at', '>=', now('UTC')->subMinutes(45))
            ->exists();

        if (! $recentNotified) {
            SendBcvSyncFailureWhatsAppJob::dispatch($alertId, $errorMessage, $nowCaracas);
        }

        return $alertId;
    }

    /**
     * Marca como resueltas todas las alertas activas de sincronización BCV.
     */
    public function resolvePendingAlerts(?string $userId = null): void
    {
        try {
            DB::table('tenancy.exchange_rate_sync_alerts')
                ->where('status', 'unresolved')
                ->update([
                    'status'      => 'resolved',
                    'resolved_by' => $userId,
                    'resolved_at' => now('UTC'),
                    'updated_at'  => now('UTC'),
                ]);
        } catch (\Throwable) {
            // Resiliencia si la tabla aún no existe en entornos aislados
        }
    }

    /**
     * Retorna la alerta activa más reciente (si existe) para el panel del SuperAdmin.
     */
    public function getActiveSyncAlert(): ?object
    {
        try {
            return DB::table('tenancy.exchange_rate_sync_alerts')
                ->where('status', 'unresolved')
                ->orderByDesc('id')
                ->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Retorna el historial reciente de tasas registradas en tenancy.exchange_rates.
     */
    public function getRecentRates(int $limit = 7): array
    {
        try {
            return DB::table('tenancy.exchange_rates')
                ->where('currency_pair', self::CURRENCY_PAIR)
                ->orderByDesc('value_date')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Analiza el HTML del portal del BCV para extraer el valor del bloque #dolar y la Fecha Valor.
     */
    public function parseBcvHtml(string $html): ?array
    {
        $rateMatch = [];
        $hasRate = preg_match(
            '/id=["\']dolar["\'][\s\S]*?<strong>\s*([0-9]+(?:[.,][0-9]+)?)\s*<\/strong>/i',
            $html,
            $rateMatch
        );

        if (! $hasRate || empty($rateMatch[1])) {
            return null;
        }

        $rawRateString = str_replace(',', '.', trim($rateMatch[1]));
        $rateVes = $this->normalizeDecimalString($rawRateString, 4);

        $valueDate = null;
        $isoMatch = [];
        if (preg_match('/Fecha\s+Valor[\s\S]*?content=["\'](\d{4}-\d{2}-\d{2})/i', $html, $isoMatch)) {
            $valueDate = $isoMatch[1];
        }

        if (! $valueDate) {
            $textMatch = [];
            if (preg_match('/Fecha\s+Valor:\s*<\/span>\s*<span[^>]*>\s*[^0-9]*(\d{1,2})\s+([A-Za-záéíóúÁÉÍÓÚ]+)\s+(\d{4})/iu', $html, $textMatch)) {
                $day = str_pad($textMatch[1], 2, '0', STR_PAD_LEFT);
                $monthName = mb_strtolower(trim($textMatch[2]), 'UTF-8');
                $year = $textMatch[3];
                $months = [
                    'enero' => '01', 'febrero' => '02', 'marzo' => '03', 'abril' => '04',
                    'mayo' => '05', 'junio' => '06', 'julio' => '07', 'agosto' => '08',
                    'septiembre' => '09', 'setiembre' => '09', 'octubre' => '10',
                    'noviembre' => '11', 'diciembre' => '12',
                ];
                if (isset($months[$monthName])) {
                    $valueDate = "{$year}-{$months[$monthName]}-{$day}";
                }
            }
        }

        if (! $valueDate) {
            $valueDate = Carbon::now(self::CARACAS_TZ)->toDateString();
        }

        return [
            'rate_ves'   => $rateVes,
            'value_date' => $valueDate,
        ];
    }

    public function invalidateExchangeRateCache(?string $specificDate = null): void
    {
        try {
            $todayCaracas = Carbon::now(self::CARACAS_TZ)->toDateString();
            Redis::del(self::CACHE_KEY_PREFIX . $todayCaracas);
            if ($specificDate !== null) {
                Redis::del(self::CACHE_KEY_PREFIX . $specificDate);
            }
        } catch (\Throwable) {
            // Ignorar
        }
    }

    private function normalizeDecimalString(string $value, int $scale = 4): string
    {
        $clean = str_replace(',', '.', trim($value));
        if (! preg_match('/^-?\d+(\.\d+)?$/', $clean)) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($clean, '0', $scale);
    }

    private function roundBcMath(string $number, int $scale): string
    {
        $offset = '0.' . str_repeat('0', $scale) . '5';
        if (str_starts_with($number, '-')) {
            return bcsub($number, $offset, $scale);
        }

        return bcadd($number, $offset, $scale);
    }
}
