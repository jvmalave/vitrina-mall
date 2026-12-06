<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>Comprobante de Compra #{{ $order->order_number ?? $order->id }}</title>
    <style>
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #111827;
            font-size: 12px;
            line-height: 1.5;
            margin: 0;
            padding: 20px;
        }

        .header {
            border-bottom: 2px solid #0F172A;
            padding-bottom: 15px;
            margin-bottom: 20px;
            display: table;
            width: 100%;
        }

        .header-left {
            display: table-cell;
            vertical-align: middle;
        }

        .header-right {
            display: table-cell;
            text-align: right;
            vertical-align: middle;
        }

        .brand-title {
            font-size: 20px;
            font-weight: bold;
            color: #0F172A;
            margin: 0;
        }

        .brand-subtitle {
            font-size: 10px;
            color: #4B5563;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .doc-title {
            font-size: 16px;
            font-weight: bold;
            color: #111827;
            margin: 0;
        }

        .meta-box {
            background-color: #FAFAFA;
            border: 1px solid #E5E7EB;
            border-radius: 6px;
            padding: 12px;
            margin-bottom: 20px;
            width: 100%;
            display: table;
        }

        .meta-col {
            display: table-cell;
            width: 50%;
            vertical-align: top;
        }

        .section-label {
            font-size: 10px;
            font-weight: bold;
            color: #4B5563;
            text-transform: uppercase;
            margin-bottom: 4px;
        }

        table.items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }

        table.items-table th {
            background-color: #0F172A;
            color: #FFFFFF;
            font-size: 10px;
            text-transform: uppercase;
            padding: 8px;
            text-align: left;
        }

        table.items-table td {
            border-bottom: 1px solid #E5E7EB;
            padding: 8px;
            font-size: 11px;
        }

        .text-right {
            text-align: right !important;
        }

        .text-center {
            text-align: center !important;
        }

        .totals-wrapper {
            width: 45%;
            margin-left: 55%;
        }

        table.totals-table {
            width: 100%;
            border-collapse: collapse;
        }

        table.totals-table td {
            padding: 5px 8px;
            font-size: 11px;
        }

        .total-row {
            border-top: 2px solid #0F172A;
            font-weight: bold;
            font-size: 13px !important;
            color: #0F172A;
        }

        .footer {
            margin-top: 40px;
            border-top: 1px solid #E5E7EB;
            padding-top: 10px;
            text-align: center;
            font-size: 10px;
            color: #6B7280;
        }

        .badge-paid {
            display: inline-block;
            background-color: #10B981;
            color: #FFFFFF;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: bold;
        }
    </style>
</head>

<body>
    <div class="header">
        <div class="header-left">
            <p class="brand-title">{{ $tenantName }}</p>
            <span class="brand-subtitle">Vitrina Mall · Ecosistema Comunitario</span>
        </div>
        <div class="header-right">
            <p class="doc-title">COMPROBANTE DE COMPRA</p>
            <div><strong>Orden:</strong> #{{ $order->order_number ?? $order->id }}</div>
            <div><strong>Fecha (UTC):</strong>
                {{ $order->paid_at ? $order->paid_at->format('d/m/Y H:i') : now('UTC')->format('d/m/Y H:i') }}</div>
            <div style="margin-top: 4px;"><span class="badge-paid">PAGADO</span></div>
        </div>
    </div>

    <div class="meta-box">
        <div class="meta-col">
            <div class="section-label">Datos del Comprador</div>
            <div><strong>Nombre:</strong> {{ $order->customer_name }}</div>
            <div><strong>Correo:</strong> {{ $order->customer_email }}</div>
            @if ($order->customer_phone)
                <div><strong>Teléfono:</strong> {{ $order->customer_phone }}</div>
            @endif
        </div>
        <div class="meta-col">
            <div class="section-label">Detalles de Liquidación</div>
            <div><strong>Método de Pago:</strong>
                {{ $order->payment_method === 'pago_movil' ? 'Pago Móvil' : strtoupper((string) $order->payment_method) }}
            </div>
            @if ($order->payment_intent_id)
                <div><strong>Referencia / Transacción:</strong> {{ $order->payment_intent_id }}</div>
            @endif
            <div><strong>Moneda:</strong> {{ $order->currency ?? 'USD' }}</div>
        </div>
    </div>

    <table class="items-table">
        <thead>
            <tr>
                <th>Producto / SKU</th>
                <th class="text-center">Cant.</th>
                <th class="text-right">Precio Unit.</th>
                <th class="text-right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $item)
                <tr>
                    <td>
                        <strong>{{ $item->product_name }}</strong><br>
                        <span style="color: #6B7280; font-size: 10px;">SKU: {{ $item->sku }}</span>
                    </td>
                    <td class="text-center">{{ $item->quantity }}</td>
                    <td class="text-right">${{ number_format((float) $item->unit_price, 2, '.', ',') }}</td>
                    <td class="text-right">
                        ${{ number_format((float) ($item->line_subtotal ?? bcmul((string) $item->unit_price, (string) $item->quantity, 4)), 2, '.', ',') }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals-wrapper">
        <table class="totals-table">
            <tr>
                <td>Subtotal:</td>
                <td class="text-right">${{ number_format((float) $order->subtotal, 2, '.', ',') }}</td>
            </tr>
            @php
                $discount = (float) ($order->discount_amount ?? 0);
            @endphp
            @if ($discount > 0)
                <tr style="color: #10B981;">
                    <td>Descuento {{ $order->coupon_code ? "({$order->coupon_code})" : '' }}:</td>
                    <td class="text-right">-${{ number_format($discount, 2, '.', ',') }}</td>
                </tr>
            @endif
            <tr>
                <td>Impuestos (IVA):</td>
                <td class="text-right">${{ number_format((float) ($order->tax_amount ?? 0), 2, '.', ',') }}</td>
            </tr>
            <tr>
                <td class="total-row">TOTAL PAGADO:</td>
                <td class="text-right total-row">${{ number_format((float) $order->grand_total, 2, '.', ',') }}</td>
            </tr>
        </table>
    </div>

    <div class="footer">
        Documento electrónico generado automáticamente por el motor transaccional de Vitrina Mall.<br>
        Conserve este comprobante como respaldo de su operación comercial.
    </div>
</body>

</html>
