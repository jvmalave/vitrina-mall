<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class ForceChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'new_password'              => ['required', 'string', 'min:6', 'max:10', 'confirmed'],
            'new_password_confirmation' => ['required', 'string', 'min:6', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return [
            'new_password.required'  => 'La nueva contraseña es obligatorio.',
            'new_password.min'       => 'La contraseña debe tener al menos 6 caracteres.',
            'new_password.max'       => 'La contraseña no puede superar los 10 caracteres.',
            'new_password.confirmed' => 'La confirmación de la nueva contraseña no coincide.',
        ];
    }
}
