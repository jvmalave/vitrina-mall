<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

class RestrictedAttributeDeletionException extends Exception
{
    /**
     * Renderiza la excepción como una respuesta HTTP JSON estructurada (Flujo Alternativo 1b).
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'error' => 'Atributo vinculado a inventario activo',
            'message' => 'No es posible eliminar el atributo porque existen variantes de producto con existencias en inventario asociadas a él.'
        ], 422);
    }
}