<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Orden de pago {{ $orden->folio }}</title>
    <style>
        @page { margin: 18mm 14mm; }
        body { font-family: DejaVu Sans, Arial, Helvetica, sans-serif; color: #1f2937; font-size: 10px; }
        h1 { font-size: 17px; margin: 0 0 4px; color: #2A4460; }
        .cab { width: 100%; border-bottom: 2px solid #2A4460; margin-bottom: 12px; }
        .cab td { vertical-align: top; padding: 0 0 8px; line-height: 1.5; }
        table.det { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.det th { background: #E4E9F0; text-align: left; padding: 5px 6px; font-size: 9px; text-transform: uppercase; }
        table.det td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        tr.folio td { background: #F1F5F9; font-weight: bold; border-top: 1px solid #94a3b8; }
        tr.linea td { color: #4b5563; }
        .der, table.det th.der { text-align: right; white-space: nowrap; }
        table.tot { width: 260px; margin-left: auto; border-collapse: collapse; }
        table.tot td { padding: 3px 6px; }
        table.tot tr.gran td { font-size: 13px; font-weight: bold; border-top: 2px solid #2A4460; }
        table.firmas { width: 100%; margin-top: 50px; }
        table.firmas td { text-align: center; padding: 0 16px; font-size: 9px; vertical-align: top; }
        .linea-firma { border-top: 1px solid #111; margin-bottom: 4px; }
        .estatus { display: inline-block; padding: 3px 10px; border-radius: 10px; font-weight: bold; font-size: 10px; letter-spacing: 1px; }
        .est-PAGADA { background: #DCFCE7; color: #166534; border: 1px solid #86EFAC; }
        .est-AUTORIZADA { background: #DBEAFE; color: #1E40AF; border: 1px solid #93C5FD; }
        .est-EN_APROBACION { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
        .est-RECHAZADA, .est-CANCELADA { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; }
        .sello-pagada { border: 2px solid #16A34A; background: #F0FDF4; color: #166534; padding: 8px 12px; margin-bottom: 12px; font-size: 11px; }
        .sello-pagada b.grande { font-size: 15px; letter-spacing: 2px; }
        .cliente { font-size: 12px; color: #2A4460; margin-top: 2px; }
    </style>
</head>
<body>
    <table class="cab">
        <tr>
            <td>
                <h1>Orden de pago {{ $orden->folio }}</h1>
                <div><b>Proveedor:</b> {{ $orden->proveedor }}</div>
                @if(!empty($cliente))
                    <div class="cliente"><b>Cliente:</b> {{ $cliente }}</div>
                @endif
                <div><b>Moneda:</b> {{ $orden->moneda }} &nbsp; <b>Folios:</b> {{ count($folios) }} &nbsp; <b>Operaciones:</b> {{ $operaciones }}</div>
            </td>
            <td style="text-align: right;">
                <div><span class="estatus est-{{ $orden->estatus }}">{{ str_replace('_', ' ', $orden->estatus) }}</span></div>
                <div><b>{{ $orden->estatus === 'PAGADA' ? 'Fecha de pago' : 'Fecha a pagarse' }}:</b>
                    {{ ($orden->estatus === 'PAGADA' ? $orden->fecha_pago : $orden->fecha_programada) ?: '--' }}</div>
                <div><b>Aprobaciones:</b> {{ count($aprobaciones) }}/{{ $orden->aprobaciones_requeridas }}</div>
                @if($orden->autorizada_at)
                    <div><b>Autorizada:</b> {{ $orden->autorizada_at->format('Y-m-d H:i') }}</div>
                @endif
                <div><b>Generado:</b> {{ $generado }}</div>
            </td>
        </tr>
    </table>

    @if($orden->estatus === 'PAGADA')
        <div class="sello-pagada">
            <b class="grande">PAGADA</b> &nbsp; el {{ $orden->fecha_pago ? \Carbon\Carbon::parse($orden->fecha_pago)->format('d/m/Y') : '--' }}
            @if($orden->comprobante_pago) &nbsp;·&nbsp; Comprobante de pago incluido en el paquete @endif
        </div>
    @endif

    <table class="det">
        <thead>
            <tr>
                <th>Folio / Fecha</th>
                <th>Cliente</th>
                <th>Pedimento</th>
                <th>Concepto</th>
                <th class="der">Monto</th>
            </tr>
        </thead>
        <tbody>
            @foreach($folios as $f)
                <tr class="folio">
                    <td>Folio {{ $f['folio'] }}</td>
                    <td colspan="3">{{ $f['operaciones'] }} operación(es) · {{ $f['clientes'] }}</td>
                    <td class="der">${{ number_format($f['total'], 2) }} {{ $f['moneda'] }}</td>
                </tr>
                @foreach($f['desglose'] as $d)
                    <tr class="linea">
                        <td style="padding-left: 18px;">{{ $d['fecha'] }}</td>
                        <td>{{ $d['cliente'] }}</td>
                        <td>{{ $d['pedimento'] }}</td>
                        <td>{{ $d['concepto'] }}</td>
                        <td class="der">${{ number_format($d['monto'], 2) }}</td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    <table class="tot">
        @if(!empty($cliente))
            {{-- PDF de un solo cliente: su total y, como referencia, el de toda la orden --}}
            <tr class="gran"><td>Total del cliente</td><td class="der">${{ number_format($total_cliente, 2) }} {{ $orden->moneda }}</td></tr>
            <tr><td style="color:#6b7280;">Total de la orden</td><td class="der" style="color:#6b7280;">${{ number_format($orden->total, 2) }} {{ $orden->moneda }}</td></tr>
        @else
            <tr><td>Subtotal</td><td class="der">${{ number_format($orden->subtotal, 2) }}</td></tr>
            <tr><td>IVA</td><td class="der">${{ number_format($orden->iva, 2) }}</td></tr>
            <tr><td>Retención</td><td class="der">-${{ number_format($orden->retencion, 2) }}</td></tr>
            <tr class="gran"><td>Total</td><td class="der">${{ number_format($orden->total, 2) }} {{ $orden->moneda }}</td></tr>
        @endif
    </table>
</body>
</html>
