<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\SaaS\TaxGovernanceService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Valida que el porcentaje de IVA enviado corresponda a una alícuota
 * vigente y activa configurada por el SuperAdmin en tenancy.tax_rates.
 */
class ValidActiveTaxRate implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_numeric($value)) {
            $fail('La alícuota de IVA debe ser un valor numérico válido.');
            return;
        }

        /** @var TaxGovernanceService $governance */
        $governance = app(TaxGovernanceService::class);

        if (! $governance->isValidActiveRate((string) $value)) {
            $activeList = collect($governance->getActiveRates())
                ->map(fn (array $r) => "{$r['rate']}% ({$r['name']})")
                ->implode(', ');

            $fail("La alícuota {$value}% no está vigente o autorizada por la administración tributaria. Alícuotas activas: {$activeList}.");
        }
    }
}
