<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class ChangePasswordWithPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pin'                       => ['required', 'string', 'size:6', 'regex:/^[0-9]{6}$/'],
            'new_password'              => ['required', 'string', 'min:6', 'max:10', 'confirmed'],
            'new_password_confirmation' => ['required', 'string', 'min:6', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return [
            'pin.required'           => 'El PIN de verificación de 6 dígitos es obligatorio.',
            'pin.size'               => 'El PIN de verificación debe tener exactamente 6 dígitos.',
            'pin.regex'              => 'El PIN de verificación debe contener únicamente 6 dígitos numéricos.',
            'new_password.required'  => 'La nueva contraseña es obligatoria.',
            'new_password.min'       => 'La contraseña debe tener al menos 6 caracteres.',
            'new_password.max'       => 'La contraseña no puede superar los 10 caracteres.',
            'new_password.confirmed' => 'La confirmación de la nueva contraseña no coincide.',
        ];
    }
}
