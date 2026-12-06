<?php

declare(strict_types=1);

use App\Services\Audit\CanonicalJsonSerializer;
use App\Services\Audit\ForensicAuditService;
use App\Services\Audit\ForensicHashChainService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::statement("SET SESSION audit.worm_bypass_for_forensic_test = 'on';");
    DB::table('audit.trail_logs')->delete();
    DB::statement("SET SESSION audit.worm_bypass_for_forensic_test = 'off';");
});

it('serializa objetos JSONB de forma determinista ordenando recursivamente las claves alfabéticamente (RN-E03-02.1)', function (): void {
    $serializer = new CanonicalJsonSerializer();

    $payloadA = ['z_key' => 10, 'a_key' => ['d' => 4, 'b' => 2], 'm_key' => 'valor'];
    $payloadB = ['a_key' => ['b' => 2, 'd' => 4], 'm_key' => 'valor', 'z_key' => 10];

    expect($serializer->serialize($payloadA))
        ->toBe($serializer->serialize($payloadB))
        ->and($serializer->serialize($payloadA))
        ->toBe('{"a_key":{"b":2,"d":4},"m_key":"valor","z_key":10}');
});

it('encadena múltiples registros partiendo de la semilla génesis de 64 ceros y verifica integridad al 100% con audit:verify-chain (US-E03-02)', function (): void {
    $auditService = app(ForensicAuditService::class);

    $first = $auditService->recordEvent('CREATE', 'Product', '1', [], ['price' => '50.0000']);
    $second = $auditService->recordEvent('UPDATE', 'Product', '1', ['price' => '50.0000'], ['price' => '45.0000']);
    $third = $auditService->recordEvent('UPDATE', 'Product', '1', ['price' => '45.0000'], ['price' => '40.0000']);

    $row1 = DB::table('audit.trail_logs')->where('id', $first->id)->first();
    $row2 = DB::table('audit.trail_logs')->where('id', $second->id)->first();
    $row3 = DB::table('audit.trail_logs')->where('id', $third->id)->first();

    expect($row1->previous_hash)->toBe(ForensicHashChainService::GENESIS_SEED)
        ->and($row2->previous_hash)->toBe($row1->entry_hash)
        ->and($row3->previous_hash)->toBe($row2->entry_hash);

    $exitCode = Artisan::call('audit:verify-chain');
    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('INTEGRITY_CONFIRMED');
});

it('detecta adulteración directa en un registro histórico y reporta el ID exacto comprometido con código de salida 1 (RN-E03-02.2)', function (): void {
    $auditService = app(ForensicAuditService::class);

    $first = $auditService->recordEvent('CREATE', 'Order', '101', [], ['total' => '100.0000']);
    $second = $auditService->recordEvent('UPDATE', 'Order', '101', ['total' => '100.0000'], ['total' => '150.0000']);
    $auditService->recordEvent('UPDATE', 'Order', '101', ['total' => '150.0000'], ['total' => '200.0000']);

    // Simular que un atacante con acceso de superusuario elude temporalmente el trigger y altera el monto en el 2do registro
    DB::transaction(function () use ($second): void {
        DB::statement("SET SESSION audit.worm_bypass_for_forensic_test = 'on';");
        DB::table('audit.trail_logs')
            ->where('id', $second->id)
            ->update(['after_state' => json_encode(['total' => '9999.0000'])]);
    });

    $exitCode = Artisan::call('audit:verify-chain');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('INTEGRITY_COMPROMISED')
        ->and($output)->toContain($second->id);
});
