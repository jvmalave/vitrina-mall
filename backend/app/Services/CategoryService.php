<?php

namespace App\Services;

use App\Exceptions\CyclicHierarchyException;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CategoryService
{
    /**
     * Registra una nueva categoría validando jerarquías acíclicas y unicidad de slug (RN-E04-01.1).
     *
     * @param array $data
     * @return Category
     * @throws CyclicHierarchyException
     */
    public function createCategory(array $data): Category
    {
        // 1. Si se especificó parent_id, verificar que no genere ciclos en el grafo (DAG)
        if (!empty($data['parent_id'])) {
            $this->assertNoCyclicHierarchy(null, (int) $data['parent_id']);
        }

        // 2. Generación determinista y validación de unicidad de slug intra-tenant
        $baseSlug = Str::slug($data['name']);
        $slug = $baseSlug;
        $counter = 1;

        while (Category::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $data['slug'] = $slug;

        // 3. Persistencia en la tabla categories del esquema activo
        return Category::create($data);
    }

    /**
     * Valida que targetParentId no sea la categoría actual ni uno de sus descendientes usando WITH RECURSIVE.
     *
     * @param int|null $categoryId ID de la categoría que se está creando o actualizando.
     * @param int $targetParentId ID de la categoría padre deseada.
     * @throws CyclicHierarchyException
     */
    public function assertNoCyclicHierarchy(?int $categoryId, int $targetParentId): void
    {
        if ($categoryId === null) {
            // Al ser un registro nuevo, la categoría padre solo debe existir (validado en el Request)
            return;
        }

        if ($categoryId === $targetParentId) {
            throw new CyclicHierarchyException();
        }

        // Consulta de grafo acíclico recursivo para detectar descendencia en PostgreSQL
        $descendants = DB::select("
            WITH RECURSIVE category_tree AS (
                SELECT id, parent_id
                FROM categories
                WHERE id = :categoryId
                UNION ALL
                SELECT c.id, c.parent_id
                FROM categories c
                INNER JOIN category_tree ct ON c.parent_id = ct.id
            )
            SELECT id FROM category_tree WHERE id = :targetParentId
        ", [
            'categoryId' => $categoryId,
            'targetParentId' => $targetParentId,
        ]);

        if (!empty($descendants)) {
            throw new CyclicHierarchyException();
        }
    }

    /**
     * Actualiza una categoría existente generando nuevo slug si cambia el nombre
     */
    public function updateCategory(int $id, array $data): array
    {
        $category = DB::table('categories')->where('id', $id)->first();
        if (!$category) {
            abort(404, 'Categoría no encontrada.');
        }

        $slug = $category->slug;
        if (isset($data['name']) && $data['name'] !== $category->name) {
            $baseSlug = Str::slug($data['name']);
            $slug = $baseSlug;
            $count = 1;
            while (DB::table('categories')->where('slug', $slug)->where('id', '!=', $id)->exists()) {
                $slug = "{$baseSlug}-{$count}";
                $count++;
            }
        }

        DB::table('categories')->where('id', $id)->update([
            'name' => $data['name'] ?? $category->name,
            'slug' => $slug,
            'parent_id' => array_key_exists('parent_id', $data) ? $data['parent_id'] : $category->parent_id,
            'description' => array_key_exists('description', $data) ? $data['description'] : $category->description,
            'tax_rate' => array_key_exists('tax_rate', $data) ? $data['tax_rate'] : ($category->tax_rate ?? null),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $category->is_active,
            'updated_at' => now(),
        ]);

        return (array) DB::table('categories')->where('id', $id)->first();
    }

    /**
     * Eliminación controlada de categoría (valida que no tenga hijos ni productos asociados)
     */
    public function deleteCategory(int $id): void
    {
        $hasChildren = DB::table('categories')->where('parent_id', $id)->exists();
        if ($hasChildren) {
            abort(422, 'No se puede eliminar la categoría porque contiene subcategorías asociadas.');
        }

        // Si la tabla products existe en el esquema, validar productos vinculados
        if (\Illuminate\Support\Facades\Schema::hasTable('products')) {
            $hasProducts = DB::table('products')->where('category_id', $id)->exists();
            if ($hasProducts) {
                abort(422, 'No se puede eliminar la categoría porque tiene productos asignados.');
            }
        }

        DB::table('categories')->where('id', $id)->delete();
    }
}