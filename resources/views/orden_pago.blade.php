{{-- Correo de la orden de pago. Tablas y estilos en línea para que se vea bien en Outlook, Gmail y celular. --}}
@php
    $azul = '#005177';
    $azulClaro = '#009ED9';
    $verde = '#00C09F';
    $gris = '#6B7280';
    $fmt = fn($v) => '$' . number_format((float) $v, 2);
    $estatusColor = [
        'PAGADA'        => ['#DCFCE7', '#166534', 'Pagada'],
        'AUTORIZADA'    => ['#DBEAFE', '#1E40AF', 'Autorizada'],
        'EN_APROBACION' => ['#FEF3C7', '#92400E', 'En aprobación'],
    ][$orden->estatus] ?? ['#F3F4F6', '#374151', $orden->estatus];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orden de pago {{ $orden->folio }}</title>
</head>
<body style="margin:0; padding:0; background-color:#EEF2F6; font-family:Arial, Helvetica, sans-serif; color:#1F2937;">
    {{-- Texto de vista previa en la bandeja de entrada --}}
    <div style="display:none; max-height:0; overflow:hidden; opacity:0;">
        {{ $orden->proveedor }} · {{ $fmt($orden->total) }} {{ $orden->moneda }} · {{ count($folios) }} folio(s) con sus facturas adjuntas
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#EEF2F6;">
        <tr>
            <td align="center" style="padding:28px 12px;">
                <table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:100%; max-width:640px; background-color:#FFFFFF; border-radius:12px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,0.06);">

                    {{-- Encabezado --}}
                    <tr>
                        <td style="background-color:{{ $azul }}; padding:26px 32px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="color:#BFE7F7; font-size:12px; letter-spacing:2px; text-transform:uppercase; font-weight:bold;">
                                        Orden de pago a proveedor
                                    </td>
                                    <td align="right">
                                        <span style="display:inline-block; background-color:{{ $estatusColor[0] }}; color:{{ $estatusColor[1] }}; font-size:12px; font-weight:bold; padding:5px 12px; border-radius:20px;">
                                            {{ $estatusColor[2] }}
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="2" style="color:#FFFFFF; font-size:28px; font-weight:bold; padding-top:8px;">
                                        {{ $orden->folio }}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Mensaje de quien envía --}}
                    @if (!empty($mensajeUsuario))
                        <tr>
                            <td style="padding:24px 32px 0 32px;">
                                <div style="border-left:4px solid {{ $azulClaro }}; background-color:#F0F9FF; padding:14px 18px; border-radius:6px; font-size:15px; line-height:1.55; color:#1F2937;">
                                    {!! nl2br(e($mensajeUsuario)) !!}
                                </div>
                            </td>
                        </tr>
                    @endif

                    {{-- Resumen --}}
                    <tr>
                        <td style="padding:24px 32px 8px 32px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E5E7EB; border-radius:10px;">
                                <tr>
                                    <td style="padding:18px 20px; border-bottom:1px solid #E5E7EB;" colspan="2">
                                        <div style="font-size:12px; color:{{ $gris }}; text-transform:uppercase; letter-spacing:1px;">Proveedor</div>
                                        <div style="font-size:18px; font-weight:bold; color:#111827; padding-top:4px;">{{ $orden->proveedor }}</div>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:18px 20px; vertical-align:top;" width="50%">
                                        <div style="font-size:12px; color:{{ $gris }}; text-transform:uppercase; letter-spacing:1px;">{{ $orden->estatus === 'PAGADA' ? 'Total pagado' : 'Total a pagar' }}</div>
                                        <div style="font-size:26px; font-weight:bold; color:{{ $azul }}; padding-top:4px;">
                                            {{ $fmt($orden->total) }} <span style="font-size:14px; color:{{ $gris }};">{{ $orden->moneda }}</span>
                                        </div>
                                    </td>
                                    <td style="padding:18px 20px; vertical-align:top; font-size:14px; line-height:1.8; color:#374151;" width="50%">
                                        <b>Folios:</b> {{ count($folios) }} &nbsp;·&nbsp; <b>Operaciones:</b> {{ $operaciones }}<br>
                                        @if ($orden->sucursal)<b>Sucursal:</b> {{ $orden->sucursal }}<br>@endif
                                        @if ($orden->fecha_pago)
                                            <b>Pagada el:</b> {{ \Carbon\Carbon::parse($orden->fecha_pago)->format('d/m/Y') }}
                                        @elseif ($orden->fecha_programada)
                                            <b>Pago programado:</b> {{ \Carbon\Carbon::parse($orden->fecha_programada)->format('d/m/Y') }}
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Folios de factura del proveedor --}}
                    <tr>
                        <td style="padding:16px 32px 0 32px;">
                            <div style="font-size:13px; font-weight:bold; color:{{ $azul }}; text-transform:uppercase; letter-spacing:1px; padding-bottom:8px;">Facturas incluidas</div>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px; border-collapse:collapse;">
                                <tr style="background-color:#F3F4F6;">
                                    <th align="left" style="padding:10px 12px; color:{{ $gris }}; font-size:12px; text-transform:uppercase;">Folio</th>
                                    <th align="left" style="padding:10px 12px; color:{{ $gris }}; font-size:12px; text-transform:uppercase;">Cliente</th>
                                    <th align="left" style="padding:10px 12px; color:{{ $gris }}; font-size:12px; text-transform:uppercase;">Pedimentos</th>
                                    <th align="center" style="padding:10px 12px; color:{{ $gris }}; font-size:12px; text-transform:uppercase;">Ops.</th>
                                    <th align="right" style="padding:10px 12px; color:{{ $gris }}; font-size:12px; text-transform:uppercase;">Importe</th>
                                </tr>
                                @foreach ($folios as $i => $f)
                                    <tr style="background-color:{{ $i % 2 ? '#FAFAFA' : '#FFFFFF' }};">
                                        <td style="padding:10px 12px; border-bottom:1px solid #EEF0F3; font-weight:bold; color:#111827; white-space:nowrap;">{{ $f['folio'] }}</td>
                                        <td style="padding:10px 12px; border-bottom:1px solid #EEF0F3; color:#374151; font-size:13px;">{{ $f['clientes'] }}</td>
                                        <td style="padding:10px 12px; border-bottom:1px solid #EEF0F3; color:#4B5563; font-size:13px;">{{ $f['pedimentos'] ?: '—' }}</td>
                                        <td align="center" style="padding:10px 12px; border-bottom:1px solid #EEF0F3; color:#4B5563;">{{ $f['operaciones'] }}</td>
                                        <td align="right" style="padding:10px 12px; border-bottom:1px solid #EEF0F3; white-space:nowrap;">{{ $fmt($f['importe']) }}</td>
                                    </tr>
                                @endforeach
                                @if ((float) $orden->iva > 0 || (float) $orden->retencion > 0)
                                    <tr>
                                        <td colspan="4" align="right" style="padding:8px 12px 2px; color:{{ $gris }};">Subtotal</td>
                                        <td align="right" style="padding:8px 12px 2px; white-space:nowrap;">{{ $fmt($orden->subtotal) }}</td>
                                    </tr>
                                    @if ((float) $orden->iva > 0)
                                        <tr>
                                            <td colspan="4" align="right" style="padding:2px 12px; color:{{ $gris }};">IVA</td>
                                            <td align="right" style="padding:2px 12px; white-space:nowrap;">{{ $fmt($orden->iva) }}</td>
                                        </tr>
                                    @endif
                                    @if ((float) $orden->retencion > 0)
                                        <tr>
                                            <td colspan="4" align="right" style="padding:2px 12px; color:{{ $gris }};">Retención</td>
                                            <td align="right" style="padding:2px 12px; white-space:nowrap;">-{{ $fmt($orden->retencion) }}</td>
                                        </tr>
                                    @endif
                                @endif
                                <tr>
                                    <td colspan="4" align="right" style="padding:12px; font-weight:bold; color:{{ $azul }}; border-top:2px solid {{ $azul }};">Total</td>
                                    <td align="right" style="padding:12px; font-weight:bold; color:{{ $azul }}; border-top:2px solid {{ $azul }}; white-space:nowrap;">{{ $fmt($orden->total) }} {{ $orden->moneda }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Aprobaciones --}}
                    @if (count($aprobaciones))
                        <tr>
                            <td style="padding:20px 32px 0 32px;">
                                <div style="font-size:13px; font-weight:bold; color:{{ $azul }}; text-transform:uppercase; letter-spacing:1px; padding-bottom:8px;">Autorizada por</div>
                                @foreach ($aprobaciones as $a)
                                    <div style="font-size:14px; color:#374151; padding:4px 0;">
                                        <span style="color:{{ $verde }}; font-weight:bold;">&#10003;</span>
                                        <b>{{ $a['nombre'] }}</b>
                                        <span style="color:{{ $gris }};">· {{ $a['fecha'] }}</span>
                                    </div>
                                @endforeach
                            </td>
                        </tr>
                    @endif

                    {{-- Adjunto --}}
                    <tr>
                        <td style="padding:22px 32px 26px 32px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F8FAFC; border:1px dashed #CBD5E1; border-radius:10px;">
                                <tr>
                                    <td width="56" align="center" style="padding:16px 0 16px 16px; vertical-align:middle;">
                                        <div style="width:40px; height:40px; line-height:40px; border-radius:8px; background-color:{{ $azulClaro }}; color:#FFFFFF; font-size:12px; font-weight:bold; text-align:center;">ZIP</div>
                                    </td>
                                    <td style="padding:16px; font-size:14px; color:#374151; line-height:1.5;">
                                        <b style="color:#111827;">{{ $adjunto['nombre'] }}</b>
                                        <span style="color:{{ $gris }};">· {{ $adjunto['tamano'] }}</span><br>
                                        Orden de pago en PDF, {{ $adjunto['facturas'] }} archivo(s) de factura separados por cliente{{ $orden->comprobante_pago ? ' y el comprobante de pago' : '' }}.
                                        @if (!empty($adjuntosExtra))
                                            <br><span style="color:{{ $gris }};">También se adjunta:</span> {{ implode(', ', $adjuntosExtra) }}
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Pie --}}
                    <tr>
                        <td style="background-color:#F9FAFB; border-top:1px solid #E5E7EB; padding:18px 32px; font-size:12px; color:{{ $gris }}; line-height:1.6;">
                            @if ($enviadoPor)Enviado por <b>{{ $enviadoPor }}</b> · @endif{{ $fechaEnvio }}<br>
                            Correo generado por Control de Proveedores. Si tienes dudas sobre esta orden, responde a este correo.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
