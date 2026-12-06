<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class TenantSettingsRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado a realizar esta solicitud.
     * Al ser un endpoint público de catálogo y branding, se autoriza a cualquier cliente.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la consulta de configuración pública del tenant.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // No requiere parámetros obligatorios por query string; el tenant es resuelto por el middleware perimetral
        ];
    }
}