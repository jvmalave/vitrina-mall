<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAttributeRequest;
use App\Models\Attribute;
use App\Services\AttributeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;


class AttributeController extends Controller
{
    public function __construct(
        protected AttributeService $attributeService
    ) {}

    /**
     * Lista todos los atributos con sus valores asociados del comercio (tenant_{uuid}).
     */
    public function index(): JsonResponse
    {
        $attributes = Attribute::with('values')->orderBy('name', 'asc')->get();

        return response()->json([
            'data' => $attributes
        ], 200);
    }

    /**
     * Registra un atributo junto a sus valores de forma atómica (Escenario B).
     */
    public function store(StoreAttributeRequest $request): JsonResponse
    {
        $attribute = $this->attributeService->createWithValues($request->validated());

        return response()->json([
            'message' => 'Atributo y valores creados exitosamente.',
            'data'    => $attribute
        ], 201);
    }

    public function update(\App\Http\Requests\UpdateAttributeRequest $request, int $id)
    {
        $attribute = $this->attributeService->updateAttribute($id, $request->validated());
        return response()->json(['data' => $attribute]);
    }

    /**
     * Elimina un atributo evaluando la salvaguarda de existencias activas (RN-E04-01.2).
     */
    public function destroy(int $id): Response
    {
        $this->attributeService->deleteAttribute($id);

        return response()->noContent(); // Retorna HTTP 204 No Content
    }
}