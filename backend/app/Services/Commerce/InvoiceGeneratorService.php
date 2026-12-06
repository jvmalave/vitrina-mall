<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

/**
 * Servicio de compilación documental de facturas tributarias en PDF (US-E08-03).
 * Ejecutado exclusivamente por workers asíncronos en segundo plano (RN-E08-03.1).
 */
class InvoiceGeneratorService
{
    /**
     * Genera el buffer binario PDF de la factura asociada a una orden pagada.
     */
    public function compileInvoicePdf(Order $order, string $tenantUuid): string
    {
        $order->loadMissing('items');

        $tenant = DB::table('tenancy.tenants')
            ->where('uuid', $tenantUuid)
            ->first();

        $tenantName = $tenant->name ?? 'Comercio Vitrina Mall';

        $pdf = Pdf::loadView('pdf.invoice', [
            'order'      => $order,
            'tenantName' => $tenantName,
        ])->setPaper('letter', 'portrait');

        return $pdf->output();
    }
}