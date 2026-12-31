<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Normaliza los nombres, slugs, tarifas, límites y capacidades de comunicación
     * de los 4 planes oficiales de Vitrina Mall (Demo, Emprendedor, Crecimiento, Consolidado).
     */
    public function up(): void
    {
        $canonicalPlans = [
            0 => [
                'name'               => 'Plan Demo',
                'slug'               => 'demo',
                'monthly_price'      => '0.0000',
                'max_products'       => 15,
                'commission_rate'    => '0.00',
                'has_academy_access' => true,
                'communications'     => [
                    'public_qa'         => true,
                    'private_messaging' => false,
                    'quick_replies'     => false,
                    'ai_assistant'      => false,
                ],
            ],
            1 => [
                'name'               => 'Plan Emprendedor',
                'slug'               => 'emprendedor',
                'monthly_price'      => '6.0000',
                'max_products'       => 40,
                'commission_rate'    => '0.00',
                'has_academy_access' => true,
                'communications'     => [
                    'public_qa'         => true,
                    'private_messaging' => false,
                    'quick_replies'     => false,
                    'ai_assistant'      => false,
                ],
            ],
            2 => [
                'name'               => 'Plan Crecimiento',
                'slug'               => 'crecimiento',
                'monthly_price'      => '12.0000',
                'max_products'       => 200,
                'commission_rate'    => '0.00',
                'has_academy_access' => true,
                'communications'     => [
                    'public_qa'         => true,
                    'private_messaging' => true,
                    'quick_replies'     => true,
                    'ai_assistant'      => false,
                ],
            ],
            3 => [
                'name'               => 'Plan Consolidado',
                'slug'               => 'consolidado',
                'monthly_price'      => '20.0000',
                'max_products'       => 800,
                'commission_rate'    => '0.00',
                'has_academy_access' => true,
                'communications'     => [
                    'public_qa'         => true,
                    'private_messaging' => true,
                    'quick_replies'     => true,
                    'ai_assistant'      => true,
                ],
            ],
        ];

        $now = now('UTC');

        foreach ($canonicalPlans as $level => $plan) {
            $existing = DB::table('tenancy.plans')->where('level', $level)->first();
            $existingFeatures = [];

            if ($existing && isset($existing->features)) {
                $decoded = is_string($existing->features)
                    ? json_decode($existing->features, true)
                    : (is_array($existing->features) ? $existing->features : []);
                if (is_array($decoded)) {
                    $existingFeatures = $decoded;
                }
            }

            $existingFeatures['communications'] = $plan['communications'];

            $payload = [
                'name'               => $plan['name'],
                'slug'               => $plan['slug'],
                'monthly_price'      => $plan['monthly_price'],
                'max_products'       => $plan['max_products'],
                'commission_rate'    => $plan['commission_rate'],
                'has_academy_access' => $plan['has_academy_access'],
                'features'           => json_encode($existingFeatures, JSON_UNESCAPED_UNICODE),
                'is_active'          => true,
                'updated_at'         => $now,
            ];

            if ($existing) {
                DB::table('tenancy.plans')->where('level', $level)->update($payload);
            } else {
                DB::table('tenancy.plans')->insert(array_merge($payload, [
                    'level'      => $level,
                    'created_at' => $now,
                ]));
            }
        }
    }

    /**
     * Reversión segura: elimina únicamente el bloque communications sin restaurar nombres legados.
     */
    public function down(): void
    {
        $rows = DB::table('tenancy.plans')->get(['id', 'features']);

        foreach ($rows as $row) {
            $decoded = is_string($row->features)
                ? json_decode($row->features, true)
                : (is_array($row->features) ? $row->features : []);

            if (is_array($decoded) && array_key_exists('communications', $decoded)) {
                unset($decoded['communications']);
                DB::table('tenancy.plans')
                    ->where('id', $row->id)
                    ->update([
                        'features'   => json_encode($decoded, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now('UTC'),
                    ]);
            }
        }
    }
};
