<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCategoryRequest;
use App\Models\Category;
use App\Services\CategoryService;
use Illuminate\Http\JsonResponse;

class CategoryController extends Controller
{
    public function __construct(
        protected CategoryService $categoryService
    ) {}

    /**
     * Lista todas las categorías activas del comercio con sus subcategorías (tenant_{uuid}).
     */
    public function index(): JsonResponse
    {
        $categories = Category::whereNull('parent_id')
            ->with('children')
            ->orderBy('name', 'asc')
            ->get();

        return response()->json([
            'data' => $categories
        ], 200);
    }

    /**
     * Registra una categoría jerárquica con validación acíclica (Escenario A).
     */
    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $category = $this->categoryService->createCategory($request->validated());

        return response()->json([
            'message' => 'Categoría creada exitosamente.',
            'data'    => $category
        ], 201);
    }

    public function update(\App\Http\Requests\UpdateCategoryRequest $request, int $id)
    {
        $category = $this->categoryService->updateCategory($id, $request->validated());
        return response()->json(['data' => $category]);
    }

    public function destroy(int $id)
    {
        $this->categoryService->deleteCategory($id);
        return response()->json(['message' => 'Categoría eliminada exitosamente.'], 200);
    }
}