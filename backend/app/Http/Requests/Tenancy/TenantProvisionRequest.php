<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenancy;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Validador de solicitud de alta de tienda adscrita a una comunidad (US-E02-01 / RN-E02-01.2).
 */
final class TenantProvisionRequest extends FormRequest
{
    /**
     * Subdominios reservados por la infraestructura central (RN-E02-01.2).
     *
     * @var array<int, string>
     */
    public const RESERVED_SUBDOMAINS = [
        'api',
        'www',
        'mall',
        'academy',
        'superadmin',
        'app',
        'mail',
        'admin',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('subdomain') && is_string($this->input('subdomain'))) {
            $this->merge([
                'subdomain' => strtolower(trim($this->input('subdomain'))),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'owner_password' => ['nullable', 'string', 'min:8'],
            'password' => ['nullable', 'string', 'min:8'],
            'owner_name' => ['nullable', 'string', 'max:150'],
            'owner_email' => ['nullable', 'email', 'max:150'],
            'community_id' => [
                'required',
                'integer',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $exists = DB::table('tenancy.communities')
                        ->where('id', (int) $value)
                        ->where('status', 'active')
                        ->exists();

                    if (! $exists) {
                        $fail('La comunidad seleccionada no existe o se encuentra inactiva.');
                    }
                },
            ],
            'name'      => ['required', 'string', 'min:3', 'max:150'],
            'tax_id'    => ['nullable', 'string', 'max:50'],
            'subdomain' => [
                'required',
                'string',
                'min:3',
                'max:63',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $subdomain = strtolower(trim((string) $value));

                    if ($this->isReserved($subdomain)) {
                        $fail("El subdominio '{$subdomain}' está reservado por la plataforma SaaS (RN-E02-01.2).");
                        return;
                    }

                    if (! $this->validateRfc($subdomain)) {
                        $fail("El subdominio '{$subdomain}' no cumple el formato RFC 1123 (solo letras minúsculas, números y guiones internos).");
                        return;
                    }

                    // Verificar unicidad tanto del subdominio directo como compuesto con la comunidad
                    $communityId = (int) $this->input('community_id');
                    $community = DB::table('tenancy.communities')->where('id', $communityId)->first();

                    $candidateDomains = [$subdomain, "{$subdomain}.mall.local"];
                    if ($community && ! empty($community->domain)) {
                        $candidateDomains[] = "{$subdomain}.{$community->domain}";
                    }
                    if ($community && ! empty($community->slug)) {
                        $candidateDomains[] = "{$subdomain}.{$community->slug}.mall.local";
                    }

                    $existsDomain = DB::table('tenancy.domains')
                        ->whereIn('domain', array_unique($candidateDomains))
                        ->exists();

                    $existsSlugInCommunity = DB::table('tenancy.tenants')
                        ->where('community_id', $communityId)
                        ->where('slug', $subdomain)
                        ->exists();

                    if ($existsDomain || $existsSlugInCommunity) {
                        $fail("El subdominio '{$subdomain}' ya se encuentra registrado en el ecosistema (RN-E02-01.2).");
                    }
                },
            ],
            'owner_name'     => ['nullable', 'string', 'max:150'],
            'email'          => ['required', 'email', 'max:150'],
            'password'       => ['nullable', 'string', 'min:8', 'max:100'],
            'plan_level'     => ['nullable', 'integer', 'in:0,1,2,3'],
            'whatsapp_phone'    => ['nullable', 'string', 'max:30'],
            'months'            => ['nullable', 'integer', 'min:1', 'max:24'],
            'payment_method'    => ['nullable', 'string', 'max:60'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'payment_notes'     => ['nullable', 'string', 'max:300'],
        ];
    }

    public function validateRfc(string $subdomain): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])?$/', $subdomain);
    }

    public function isReserved(string $subdomain): bool
    {
        $firstLabel = explode('.', strtolower(trim($subdomain)))[0];

        return in_array($firstLabel, self::RESERVED_SUBDOMAINS, true);
    }
}
