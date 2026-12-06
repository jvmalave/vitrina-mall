<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * Servicio de dominio encargado de validar las reglas estrictas de complejidad
 * y unicidad histórica de contraseñas (US-E01-05).
 */
final class PasswordPolicyService
{
    /**
     * Valida que la nueva contraseña cumpla:
     * - Longitud estricta entre 6 y 10 caracteres.
     * - Al menos 1 letra mayúscula [A-Z].
     * - Al menos 1 letra minúscula [a-z].
     * - Al menos 1 dígito [0-9].
     * - Al menos 1 carácter especial permitido (*, ., _ o -).
     * - Solo caracteres alfanuméricos o los especiales permitidos (*._-).
     * - Difiere criptográficamente de la contraseña anterior.
     */
    public function validateOrFail(string $newPassword, string $currentPasswordHash): void
    {
        $length = mb_strlen($newPassword, 'UTF-8');

        if ($length < 6 || $length > 10) {
            throw new InvalidArgumentException(
                'La contraseña debe tener entre 6 y 10 caracteres.'
            );
        }

        if (preg_match('/^[A-Za-z0-9*._-]+$/', $newPassword) !== 1) {
            throw new InvalidArgumentException(
                'La contraseña solo puede contener letras, números y los símbolos permitidos (*, ., _, -).'
            );
        }

        if (preg_match('/[A-Z]/', $newPassword) !== 1) {
            throw new InvalidArgumentException(
                'La contraseña debe incluir al menos una letra mayúscula (A-Z).'
            );
        }

        if (preg_match('/[a-z]/', $newPassword) !== 1) {
            throw new InvalidArgumentException(
                'La contraseña debe incluir al menos una letra minúscula (a-z).'
            );
        }

        if (preg_match('/[0-9]/', $newPassword) !== 1) {
            throw new InvalidArgumentException(
                'La contraseña debe incluir al menos un número (0-9).'
            );
        }

        if (preg_match('/[*._-]/', $newPassword) !== 1) {
            throw new InvalidArgumentException(
                'La contraseña debe incluir al menos un carácter especial permitido (*, ., _ o -).'
            );
        }

        if (Hash::check($newPassword, $currentPasswordHash)) {
            throw new InvalidArgumentException(
                'La nueva contraseña debe ser completamente diferente a la contraseña actual.'
            );
        }
    }
}
