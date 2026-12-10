<?php

namespace App\Http\Requests;

use App\Rules\ValidActiveTaxRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $categoryId = (int) $this->route('id');

        return [
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'parent_id' => [
                'nullable',
                'integer',
                Rule::notIn([$categoryId]), // No puede ser padre de sí misma
                Rule::exists('categories', 'id'),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'tax_rate'    => ['nullable', 'numeric', 'min:0', 'max:100', new ValidActiveTaxRate()],
            'is_active' => ['boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($v) {
            $categoryId = (int) $this->route('id');
            $parentId = $this->input('parent_id');

            if ($parentId && $this->detectCycle($categoryId, (int) $parentId)) {
                $v->errors()->add('parent_id', 'Jerarquía circular no permitida: una categoría no puede ser subcategoría de sus propios descendientes.');
            }
        });
    }

    /**
     * Prevención de ciclos en grafos jerárquicos usando CTE recursivo (Escenario 2a)
     */
    private function detectCycle(int $categoryId, int $targetParentId): bool
    {
        $sql = "
            WITH RECURSIVE category_descendants AS (
                SELECT id, parent_id
                FROM categories
                WHERE parent_id = :category_id
                UNION ALL
                SELECT c.id, c.parent_id
                FROM categories c
                INNER JOIN category_descendants cd ON cd.id = c.parent_id
            )
            SELECT COUNT(*) AS total
            FROM category_descendants
            WHERE id = :target_parent_id
        ";

        $result = DB::selectOne($sql, [
            'category_id' => $categoryId,
            'target_parent_id' => $targetParentId,
        ]);

        return ($result->total ?? 0) > 0;
    }
}