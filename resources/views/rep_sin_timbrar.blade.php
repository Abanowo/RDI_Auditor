<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Complementos de pago sin timbrar</title>
</head>
<body style="margin:0; padding:24px; background-color:#F4F6F9; font-family:Arial, Helvetica, sans-serif; color:#1f2937;">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width:900px; margin:0 auto; background-color:#ffffff; border-radius:8px; overflow:hidden; border:1px solid #e5e7eb;">
        <tr>
            <td style="background-color:#2A3A4D; padding:18px 24px; color:#ffffff;">
                <div style="font-size:18px; font-weight:bold;">Complementos de pago sin timbrar</div>
                <div style="font-size:13px; color:#d1d5db; margin-top:4px;">
                    Se generó su TXT, pero todavía no se guardan su XML y/o PDF timbrados.
                </div>
            </td>
        </tr>
        <tr>
            <td style="padding:20px 24px;">
                <p style="margin:0 0 12px; font-size:14px;">
                    Revisa en CONTPAQi que se hayan timbrado los siguientes complementos ({{ count($renglones) }}).
                </p>

                <table width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px; background-color:#fffbeb; border:1px solid #fcd34d; border-radius:6px;">
                    <tr>
                        <td style="padding:12px 16px; font-size:13px; color:#92400e;">
                            <div style="font-weight:bold; margin-bottom:6px;">Antes de volver a generarlo o timbrarlo, verifica:</div>
                            <div style="margin-bottom:4px;">&#10003; Que el <b>monto</b> del complemento sea el correcto (depósito del ingreso).</div>
                            <div>&#10003; Que <b>no se haya generado ya un complemento con el mismo folio</b>, para no duplicar el pago de la factura.</div>
                        </td>
                    </tr>
                </table>

                <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; font-size:13px;">
                    <thead>
                        <tr style="background-color:#f3f4f6; text-align:left;">
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">Sucursal</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">Cliente</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">Referencias</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">Folio(s)</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db; text-align:right;">Depósito</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">TXT</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">TXT generado</th>
                            <th style="padding:8px; border-bottom:2px solid #d1d5db;">Falta</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($renglones as $r)
                            <tr>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top;">{{ $r['sucursal'] }}</td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top; font-weight:bold;">{{ $r['cliente'] }}</td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top;">
                                    @forelse ($r['referencias'] as $referencia)
                                        <div>{{ $referencia }}</div>
                                    @empty
                                        <span style="color:#9ca3af;">Sin referencia</span>
                                    @endforelse
                                </td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top;">{{ $r['folios'] ?: '—' }}</td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top; text-align:right; white-space:nowrap;">${{ number_format($r['deposito'], 2) }}</td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top; font-size:12px;">{{ $r['txt'] }}</td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top; white-space:nowrap;">{{ $r['generado'] }}</td>
                                <td style="padding:8px; border-bottom:1px solid #e5e7eb; vertical-align:top;">
                                    <span style="background-color:#fee2e2; color:#b91c1c; padding:2px 8px; border-radius:10px; font-weight:bold; white-space:nowrap;">{{ $r['falta'] }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <p style="margin:18px 0 0; font-size:12px; color:#6b7280;">
                    Cuando rep:buscar-xml guarde su XML y su PDF timbrados, dejarán de aparecer en este aviso.
                </p>
            </td>
        </tr>
    </table>
</body>
</html>