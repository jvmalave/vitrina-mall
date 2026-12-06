<?php

declare(strict_types=1);

namespace App\DTOs\Tenancy;

/**
 * DTO inmutable con los indicadores financieros consolidados del negocio SaaS (CU-E02-03).
 */
final readonly class MetricsSummaryDTO
{
    /**
     * @param array<int, array{period: string, value: string}> $mrrEvolution
     * @param array<int, array<string, mixed>> $communityBreakdown
     */
    public function __construct(
        public string $mrr,
        public string $arr,
        public string $churnRate,
        public string $gmv,
        public int $activeTenantsCount,
        public int $suspendedTenantsCount,
        public int $totalCommunitiesCount,
        public array $mrrEvolution,
        public array $communityBreakdown,
        public string $generatedAtUtc,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'mrr'                     => $this->mrr,
            'arr'                     => $this->arr,
            'churn_rate'              => $this->churnRate,
            'gmv'                     => $this->gmv,
            'active_tenants_count'    => $this->activeTenantsCount,
            'suspended_tenants_count' => $this->suspendedTenantsCount,
            'total_communities_count' => $this->totalCommunitiesCount,
            'mrr_evolution'           => $this->mrrEvolution,
            'community_breakdown'     => $this->communityBreakdown,
            'generated_at'            => $this->generatedAtUtc,
        ];
    }
}
