<?php

declare(strict_types=1);

namespace App\Services\Commerce\Notifications;

use RuntimeException;

/**
 * Normaliza números telefónicos al estándar internacional E.164 (+[código][número])
 * evitando duplicación de reglas de saneamiento entre drivers de WhatsApp (DRY).
 */
trait NormalizesPhoneE164
{
    public function normalizeToE164(string $rawPhone): string
    {
        $cleaned = preg_replace('/[^\d+]/', '', trim($rawPhone)) ?? '';

        if ($cleaned === '') {
            throw new RuntimeException('El número telefónico del destinatario está vacío o no es válido.');
        }

        if (str_starts_with($cleaned, '+')) {
            return $cleaned;
        }

        if (str_starts_with($cleaned, '00')) {
            return '+' . substr($cleaned, 2);
        }

        // Formato local venezolano de 11 dígitos (ej. 04122722086 -> +584122722086)
        if (strlen($cleaned) === 11 && str_starts_with($cleaned, '0')) {
            return '+58' . substr($cleaned, 1);
        }

        // Formato internacional sin prefijo '+' (ej. 584122722086 -> +584122722086)
        if (strlen($cleaned) >= 10) {
            return '+' . $cleaned;
        }

        return '+58' . $cleaned;
    }
}
