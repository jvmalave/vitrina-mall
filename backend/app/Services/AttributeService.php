<?php

namespace App\Services;

use App\Exceptions\RestrictedAttributeDeletionException;
use App\Models\Attribute;
use App\Models\AttributeValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AttributeService
{
    /**
     * Registra un atributo junto a sus valores iniciales de forma atómica (Escenario B).
     *
     * @param array $data
     * @return Attribute
     */
    public function createWithValues(array $data): Attribute
    {
        return DB::transaction(function () use ($data) {
            $attribute = Attribute::create([
                'name' => $data['name'],
            ]);

            $valueColors = is_array($data['value_colors'] ?? null) ? $data['value_colors'] : [];

            if (!empty($data['values']) && is_array($data['values'])) {
                foreach ($data['values'] as $val) {
                    $trimmed = trim($val);
                    $hex = isset($valueColors[$trimmed]) && is_string($valueColors[$trimmed]) && trim($valueColors[$trimmed]) !== ''
                        ? strtoupper(trim($valueColors[$trimmed]))
                        : null;
                    AttributeValue::create([
                        'attribute_id' => $attribute->id,
                        'value'        => $trimmed,
                        'hex_color'    => $hex,
                    ]);
                }
            }

            return $attribute->load('values');
        });
    }

    /**
     * Actualiza el nombre del atributo e inserta nuevos valores sin eliminar los existentes
     */
    public function updateAttribute(int $id, array $data): array
    {
        $attribute = DB::table('attributes')->where('id', $id)->first();
        if (!$attribute) {
            abort(404, 'Atributo no encontrado.');
        }

        DB::beginTransaction();
        try {
            if (isset($data['name'])) {
                DB::table('attributes')->where('id', $id)->update([
                    'name' => $data['name'],
                    'updated_at' => now(),
                ]);
            }

            $valueColors = is_array($data['value_colors'] ?? null) ? $data['value_colors'] : [];

            if (!empty($data['values']) && is_array($data['values'])) {
                $existingValues = DB::table('attribute_values')
                    ->where('attribute_id', $id)
                    ->pluck('value')
                    ->toArray();

                foreach ($data['values'] as $val) {
                    $valTrim = trim($val);
                    if ($valTrim !== '' && !in_array($valTrim, $existingValues)) {
                        $hex = isset($valueColors[$valTrim]) && is_string($valueColors[$valTrim]) && trim($valueColors[$valTrim]) !== ''
                            ? strtoupper(trim($valueColors[$valTrim]))
                            : null;
                        DB::table('attribute_values')->insert([
                            'attribute_id' => $id,
                            'value' => $valTrim,
                            'hex_color' => $hex,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            if (!empty($valueColors)) {
                foreach ($valueColors as $valKey => $hexVal) {
                    $valTrim = trim((string) $valKey);
                    if ($valTrim === '') continue;
                    $hex = is_string($hexVal) && trim($hexVal) !== '' ? strtoupper(trim($hexVal)) : null;
                    DB::table('attribute_values')
                        ->where('attribute_id', $id)
                        ->where('value', $valTrim)
                        ->update([
                            'hex_color' => $hex,
                            'updated_at' => now(),
                        ]);
                }
            }

            DB::commit();

            $values = DB::table('attribute_values')->where('attribute_id', $id)->get();
            return [
                'id' => $attribute->id,
                'name' => $data['name'] ?? $attribute->name,
                'values' => $values,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Elimina un atributo verificando la regla de salvaguarda de inventario (RN-E04-01.2).
     *
     * @param int $attributeId
     * @return void
     * @throws RestrictedAttributeDeletionException
     */
    public function deleteAttribute(int $attributeId): void
    {
        $attribute = Attribute::findOrFail($attributeId);

        // Salvaguarda: comprobar si existen variantes con stock activo asociadas al atributo
        if (Schema::hasTable('product_variants') && Schema::hasTable('variant_attribute_values')) {
            $activeStock = DB::table('product_variants as pv')
                ->join('variant_attribute_values as vav', 'pv.id', '=', 'vav.variant_id')
                ->join('attribute_values as av', 'av.id', '=', 'vav.attribute_value_id')
                ->where('av.attribute_id', $attributeId)
                ->where('pv.stock', '>', 0)
                ->sum('pv.stock');

            if ($activeStock > 0) {
                throw new RestrictedAttributeDeletionException();
            }
        }

        // Si el stock es cero o no tiene variantes vinculadas, se procede con el borrado suave
        $attribute->delete();
    }

}