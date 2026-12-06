<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TenantCommerceSeeder extends Seeder
{
    public function run(): void
    {
        // UUID de tu tenant de desarrollo operativo
        $tenantUuid = '8ae1f717-04e0-4b36-9474-e8044f1fbbc1';
        $schema = "tenant_{$tenantUuid}";

        // Fijar el esquema transaccional de la tienda (Aislamiento de la conexión)
        DB::statement("SET search_path TO \"{$schema}\", public;");

        // Ejecutar las operaciones dentro de una transacción para garantizar integridad
        DB::transaction(function () use ($schema) {

            // 1. Sembrar usuario propietario (Owner)
            $ownerId = 'e8b8c1a2-3f4d-4e5a-9a1b-2c3d4e5f6a7b';
            DB::table('users')->updateOrInsert(
                ['email' => 'owner@calzados.mall.local'],
                [
                    'id' => $ownerId,
                    'name' => 'Comerciante Calzados',
                    'password' => Hash::make('secret123'),
                    'role' => 'owner',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            // 2. Sembrar Categoría de forma idempotente
            $existingCategory = DB::table('categories')->where('slug', 'calzado-deportivo')->first();
            if ($existingCategory) {
                $categoryId = $existingCategory->id;
            } else {
                $categoryId = DB::table('categories')->insertGetId([
                    'name' => 'Calzado Deportivo',
                    'slug' => 'calzado-deportivo',
                    'description' => 'Calzado especializado para alto rendimiento y uso diario',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // 3. Sembrar Atributos y Valores de forma idempotente
            $existingColorAttr = DB::table('attributes')->where('name', 'Color')->first();
            $colorAttrId = $existingColorAttr ? $existingColorAttr->id : DB::table('attributes')->insertGetId([
                'name' => 'Color',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $existingTallaAttr = DB::table('attributes')->where('name', 'Talla')->first();
            $tallaAttrId = $existingTallaAttr ? $existingTallaAttr->id : DB::table('attributes')->insertGetId([
                'name' => 'Talla',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $colors = ['Rojo', 'Azul', 'Negro'];
            $colorValIds = [];
            foreach ($colors as $color) {
                $existingVal = DB::table('attribute_values')
                    ->where('attribute_id', $colorAttrId)
                    ->where('value', $color)
                    ->first();

                $colorValIds[$color] = $existingVal ? $existingVal->id : DB::table('attribute_values')->insertGetId([
                    'attribute_id' => $colorAttrId,
                    'value' => $color,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $tallas = ['40', '41', '42', '43', '44'];
            $tallaValIds = [];
            foreach ($tallas as $talla) {
                $existingVal = DB::table('attribute_values')
                    ->where('attribute_id', $tallaAttrId)
                    ->where('value', $talla)
                    ->first();

                $tallaValIds[$talla] = $existingVal ? $existingVal->id : DB::table('attribute_values')->insertGetId([
                    'attribute_id' => $tallaAttrId,
                    'value' => $talla,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // 4. Producto Maestro: Calzado Runner Alpha
            $existingProdAlpha = DB::table('products')->where('slug', 'calzado-runner-alpha')->first();
            if ($existingProdAlpha) {
                $prodAlphaId = $existingProdAlpha->id;
            } else {
                $prodAlphaId = (string) Str::uuid();
                DB::table('products')->insert([
                    'id' => $prodAlphaId,
                    'category_id' => $categoryId,
                    'name' => 'Calzado Runner Alpha',
                    'slug' => 'calzado-runner-alpha',
                    'description' => 'Zapatilla ligera con amortiguación reactiva',
                    'base_price' => 150.00,
                    'base_cost_price' => 70.00,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Variante para Runner Alpha (Azul / 43)
            $skuAlpha = 'ALP-AZU-43'; // SKU directo para evitar dependencia
            $existingVarAlpha = DB::table('product_variants')->where('sku', $skuAlpha)->first();
            if (!$existingVarAlpha) {
                $varAlphaId = DB::table('product_variants')->insertGetId([
                    'product_id' => $prodAlphaId,
                    'sku' => $skuAlpha,
                    'price' => 150.00,
                    'cost_price' => 70.00,
                    'stock' => 6,
                    'low_stock_threshold' => 5,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('variant_attribute_values')->insert([
                    ['variant_id' => $varAlphaId, 'attribute_value_id' => $colorValIds['Azul']],
                    ['variant_id' => $varAlphaId, 'attribute_value_id' => $tallaValIds['43']],
                ]);
            }

            // 5. Producto Maestro: Zapato Deportivo Runner Pro
            $existingProdPro = DB::table('products')->where('slug', 'zapato-deportivo-runner-pro')->first();
            if ($existingProdPro) {
                $prodProId = $existingProdPro->id;
            } else {
                $prodProId = (string) Str::uuid();
                DB::table('products')->insert([
                    'id' => $prodProId,
                    'category_id' => $categoryId,
                    'name' => 'Zapato Deportivo Runner Pro',
                    'slug' => 'zapato-deportivo-runner-pro',
                    'description' => 'Calzado profesional para maratones y entrenamiento intensivo',
                    'base_price' => 145.00,
                    'base_cost_price' => 65.00,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Variante simple de Color Rojo (sin talla específica)
            $skuSimpleRojo = 'ZAPATO-D-ROJO';
            $existingVarRojo = DB::table('product_variants')->where('sku', $skuSimpleRojo)->first();
            if (!$existingVarRojo) {
                $varSimpleRojoId = DB::table('product_variants')->insertGetId([
                    'product_id' => $prodProId,
                    'sku' => $skuSimpleRojo,
                    'price' => 145.00,
                    'cost_price' => 65.00,
                    'stock' => 2,
                    'low_stock_threshold' => 5,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('variant_attribute_values')->insert([
                    ['variant_id' => $varSimpleRojoId, 'attribute_value_id' => $colorValIds['Rojo']],
                ]);
            }

            // Generar las 16 variantes combinadas restantes (Colores x Tallas)
            $seedMatrix = [
                ['color' => 'Rojo', 'talla' => '40', 'stock' => 4],
                ['color' => 'Rojo', 'talla' => '41', 'stock' => 5],
                ['color' => 'Rojo', 'talla' => '42', 'stock' => 3],
                ['color' => 'Rojo', 'talla' => '43', 'stock' => 2],
                ['color' => 'Rojo', 'talla' => '44', 'stock' => 1],
                ['color' => 'Azul', 'talla' => '40', 'stock' => 6],
                ['color' => 'Azul', 'talla' => '41', 'stock' => 4],
                ['color' => 'Azul', 'talla' => '42', 'stock' => 2],
                ['color' => 'Azul', 'talla' => '43', 'stock' => 3],
                ['color' => 'Azul', 'talla' => '44', 'stock' => 7],
                ['color' => 'Negro', 'talla' => '40', 'stock' => 8],
                ['color' => 'Negro', 'talla' => '41', 'stock' => 4],
                ['color' => 'Negro', 'talla' => '42', 'stock' => 2],
                ['color' => 'Negro', 'talla' => '43', 'stock' => 5],
                ['color' => 'Negro', 'talla' => '44', 'stock' => 9],
                ['color' => 'Negro', 'talla' => '42', 'stock' => 2, 'sku_custom' => 'ZAPATO-D-NEGRO-ESPECIAL'],
            ];

            foreach ($seedMatrix as $item) {
                $color = $item['color'];
                $talla = $item['talla'];
                
                // Formación manual del SKU para independizarnos del generador en el seed
                $sku = isset($item['sku_custom']) ? $item['sku_custom'] : "ZAP-PRO-" . strtoupper(substr($color, 0, 3)) . "-{$talla}";

                if (DB::table('product_variants')->where('sku', $sku)->exists()) {
                    continue;
                }

                $varId = DB::table('product_variants')->insertGetId([
                    'product_id' => $prodProId,
                    'sku' => $sku,
                    'price' => 145.00,
                    'cost_price' => 65.00,
                    'stock' => $item['stock'],
                    'low_stock_threshold' => 5,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('variant_attribute_values')->insert([
                    ['variant_id' => $varId, 'attribute_value_id' => $colorValIds[$color]],
                    ['variant_id' => $varId, 'attribute_value_id' => $tallaValIds[$talla]],
                ]);
            }
        });

        // 6. Restablecer el search_path de forma segura tras la transacción
        DB::statement('SET search_path TO public;');
    }
}