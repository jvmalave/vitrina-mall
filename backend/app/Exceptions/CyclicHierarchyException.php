<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

class CyclicHierarchyException extends Exception
{
    /**
     * Renderiza la excepción como una respuesta HTTP JSON estructurada (Flujo Alternativo 2a).
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'error' => 'Jerarquía circular no permitida',
            'message' => 'No es posible asignar como categoría padre a sí misma o a una de sus subcategorías descendientes.'
        ], 422);
    }
}