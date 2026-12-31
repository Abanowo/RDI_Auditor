<?php

namespace App\Services\OrdenPago;

use App\Models\CuentaPorPagar;
use App\Models\FacturaProveedor;
use App\Models\OrdenPago;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Paquete descargable de una orden de pago (ZIP):
 *
 *   OP_<folio>/
 *     Orden_de_pago_<folio>.pdf          ← orden completa agrupada por folio, con aprobaciones
 *     Comprobante_de_pago.<ext>          ← si la orden ya se pagó y se subió
 *     LEEME.txt                          ← resumen, aprobaciones y bitácora de auditoría de cada archivo
 *     Facturas/
 *       <CLIENTE>/                       ← una carpeta por cliente con las facturas (PDF y XML subidos) de sus folios
 *                                          (un folio con operaciones de dos clientes va en las dos carpetas)
 *
 * Solo se genera cuando todos los folios de la orden tienen su factura cargada.
 * Se guarda una copia en storage/app/ordenes_pago/paquetes y se reutiliza mientras la orden no cambie
 * (subir o eliminar una factura actualiza la orden).
 */
class PaqueteOrdenPagoService
{
    public function __construct(private AuditoriaFacturasService $auditoria)
    {
    }

    /**
     * @return array{ruta:string, nombre:string, folios:int, faltantes:array}
     */
    public function generar(OrdenPago $orden, bool $regenerar = false): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('La extensión zip de PHP no está habilitada (ZipArchive). Actívala en php.ini.');
        }

        $folios = $this->auditoria->foliosDeOrden($orden);
        if (!AuditoriaFacturasService::resumen($folios)['lista']) {
            throw new \DomainException(AuditoriaFacturasService::motivoNoLista($folios));
        }

        $carpeta = storage_path('app/ordenes_pago/paquetes');
        if (!is_dir($carpeta)) {
            mkdir($carpeta, 0775, true);
        }

        $nombre = 'OP_' . $orden->folio . '.zip';
        $ruta = $carpeta . DIRECTORY_SEPARATOR . $nombre;
        $meta = $ruta . '.json';

        // Reutiliza la copia guardada si la orden no ha cambiado desde que se generó
        if (!$regenerar && is_file($ruta) && is_file($meta)) {
            $info = json_decode((string) file_get_contents($meta), true) ?: [];
            if (($info['orden_actualizada'] ?? null) === $this->huellaOrden($orden)) {
                return ['ruta' => $ruta, 'nombre' => $nombre, 'folios' => (int) ($info['folios'] ?? 0), 'faltantes' => $info['faltantes'] ?? []];
            }
        }

        $datos = $this->datosOrden($orden);
        $raiz = 'OP_' . $this->limpiarNombre($orden->folio) . '/';

        $temporal = $ruta . '.tmp';
        @unlink($temporal);
        $zip = new \ZipArchive();
        if ($zip->open($temporal, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('No se pudo crear el archivo ZIP.');
        }

        // 1. Orden de pago en PDF (o HTML si no hay librería de PDF instalada)
        // Plantilla resources/views/pdf_orden_pago.blade.php si existe; si no, la misma orden armada aquí
        $html = view()->exists('pdf_orden_pago')
            ? view('pdf_orden_pago', $datos)->render()
            : $this->htmlOrden($datos);
        $pdf = $this->htmlAPdf($html);
        if ($pdf !== null) {
            $zip->addFromString($raiz . 'Orden_de_pago_' . $this->limpiarNombre($orden->folio) . '.pdf', $pdf);
        } else {
            $zip->addFromString($raiz . 'Orden_de_pago_' . $this->limpiarNombre($orden->folio) . '.html', $html);
        }

        // 2. Facturas/<CLIENTE>/: las facturas de los folios de cada cliente (la orden de pago va solo en la raíz)
        $faltantes = [];
        $foliosRevisados = [];
        foreach ($this->datosPorCliente($datos) as $cliente => $datosCliente) {
            $carpeta = $raiz . 'Facturas/' . $this->limpiarNombre($cliente) . '/';

            $nombresUsados = [];
            foreach ($datosCliente['folios'] as $folio) {
                $archivos = $this->archivosDelFolio($folio, $orden->proveedor);
                $primeraVez = !isset($foliosRevisados[$folio['folio']]);
                $foliosRevisados[$folio['folio']] = true;

                if (empty($archivos['encontrados'])) {
                    if ($primeraVez) {
                        $faltantes[] = [
                            'folio'      => $folio['folio'],
                            'pedimentos' => implode(', ', array_unique(array_column($folio['desglose'], 'pedimento'))),
                            'motivo'     => $archivos['motivo'],
                        ];
                    }
                    continue;
                }

                foreach ($archivos['encontrados'] as $archivo) {
                    $contenido = $this->leerSubido($archivo['ruta']);
                    if ($contenido === null) {
                        if ($primeraVez) {
                            $faltantes[] = ['folio' => $folio['folio'], 'pedimentos' => '', 'motivo' => 'No se encontró en el almacenamiento ' . $archivo['name']];
                        }
                        continue;
                    }
                    $nombreArchivo = $carpeta . $this->limpiarNombre($archivo['name']);
                    $huella = md5($contenido);
                    if (isset($nombresUsados[$nombreArchivo])) {
                        if ($nombresUsados[$nombreArchivo] === $huella) {
                            continue; // el mismo archivo ya va en esta carpeta
                        }
                        // Otro folio trae un archivo con el mismo nombre: se antepone su folio para no encimarlo
                        $nombreArchivo = $carpeta . $this->limpiarNombre($folio['folio'] . '_' . $archivo['name']);
                        if (isset($nombresUsados[$nombreArchivo])) {
                            continue;
                        }
                    }
                    $nombresUsados[$nombreArchivo] = $huella;
                    $zip->addFromString($nombreArchivo, $contenido);
                }
            }
        }

        // 3. Comprobante de pago
        if ($orden->comprobante_pago) {
            try {
                $disco = Storage::disk(config('pagos_proveedores.disco_comprobantes', 'storageOldProyect'));
                if ($disco->exists($orden->comprobante_pago)) {
                    $ext = pathinfo($orden->comprobante_pago, PATHINFO_EXTENSION) ?: 'pdf';
                    $zip->addFromString($raiz . 'Comprobante_de_pago.' . $ext, $disco->get($orden->comprobante_pago));
                }
            } catch (\Throwable $e) {
                Log::warning('[PAQUETE OP] No se pudo agregar el comprobante', ['orden' => $orden->folio, 'error' => $e->getMessage()]);
            }
        }

        // 4. Resumen
        $zip->addFromString($raiz . 'LEEME.txt', $this->resumen($datos, $faltantes, $pdf !== null, $folios));
        $zip->close();

        @unlink($ruta);
        rename($temporal, $ruta);
        file_put_contents($meta, json_encode([
            'orden_actualizada' => $this->huellaOrden($orden),
            'generado'          => now()->toDateTimeString(),
            'folios'            => count($datos['folios']),
            'faltantes'         => $faltantes,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        Log::info('[PAQUETE OP] Generado', ['orden' => $orden->folio, 'folios' => count($datos['folios']), 'faltantes' => count($faltantes)]);

        return ['ruta' => $ruta, 'nombre' => $nombre, 'folios' => count($datos['folios']), 'faltantes' => $faltantes];
    }

    /**
     * Datos de la orden agrupados por folio (mismo criterio que el detalle de la pantalla).
     */
    public function datosOrden(OrdenPago $orden): array
    {
        $orden->loadMissing('aprobaciones');

        $cuentas = CuentaPorPagar::query()
            ->join('ingresos_conciliados as i', 'i.id', '=', 'cuentas_por_pagar_proveedores.ingreso_id')
            ->leftJoin('empresas as e', 'e.id', '=', 'i.cliente_id')
            ->where('cuentas_por_pagar_proveedores.orden_pago_id', $orden->id)
            ->select('cuentas_por_pagar_proveedores.*', DB::raw('COALESCE(e.nombre, i.cliente) as cliente_nombre'), 'i.fecha as fecha_ingreso')
            ->orderBy('cuentas_por_pagar_proveedores.factura_proveedor')
            ->orderBy('i.fecha')
            ->get();

        $folios = $cuentas
            ->groupBy(fn($c) => OrdenesPagoService::normalizarFolio($c->factura_proveedor) ?: 'SIN FOLIO')
            ->map(fn($grupo) => [
                'folio'       => $grupo->first()->factura_proveedor ?: 'SIN FOLIO',
                'operaciones' => $grupo->count(),
                'clientes'    => $grupo->pluck('cliente_nombre')->filter()->unique()->implode(', '),
                'total'       => round((float) $grupo->sum('monto'), 2),
                'moneda'      => $grupo->first()->moneda,
                'desglose'    => $grupo->map(fn($c) => [
                    'fecha'          => $c->fecha_ingreso,
                    'cliente'        => $c->cliente_nombre ?: 'Sin Cliente',
                    'pedimento'      => $c->pedimento ?: '--',
                    'referencia'     => $c->referencia,
                    'concepto'       => $c->subconcepto ?: $c->concepto,
                    'concepto_base'  => $c->concepto,
                    'monto'          => (float) $c->monto,
                    'operacion_id'   => $c->operacion_id,
                    'operacion_type' => $c->operacion_type,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        $aprobaciones = $orden->aprobaciones
            ->where('decision', 'APROBADA')
            ->sortBy('created_at')
            ->map(fn($a) => ['usuario' => $a->nombre_usuario, 'fecha' => optional($a->created_at)->format('Y-m-d H:i')])
            ->values()
            ->all();

        return [
            'orden'        => $orden,
            'folios'       => $folios,
            'operaciones'  => $cuentas->count(),
            'aprobaciones' => $aprobaciones,
            'generado'     => now()->format('Y-m-d H:i'),
        ];
    }

    /**
     * Archivos subidos a mano para un folio.
     */
    private function archivosDelFolio(array $folio, string $proveedor): array
    {
        $clave = AuditoriaFacturasService::claveFolio($folio['folio']);
        $subidas = FacturaProveedor::delFolio($proveedor, $clave)->orderBy('created_at')->get();

        return [
            'encontrados' => $subidas->map(fn($f) => ['name' => $f->nombre_archivo, 'ruta' => $f->ruta])->all(),
            'motivo'      => $subidas->isEmpty() ? 'Sin factura cargada' : '',
        ];
    }

    /**
     * Lo que cambia el contenido del paquete. Incluye el estatus y los datos del pago,
     * así al marcar la orden como pagada el PDF se vuelve a generar aunque la hora de actualización coincida.
     */
    private function huellaOrden(OrdenPago $orden): string
    {
        return implode('|', [
            'v6', // v6: Facturas/<CLIENTE>/ con todos los archivos subidos (sin auditoría)
            $orden->estatus,
            (string) $orden->updated_at,
            (string) $orden->fecha_pago,
            (string) $orden->comprobante_pago,
            $orden->aprobaciones()->count(),
        ]);
    }

    private function leerSubido(string $ruta): ?string
    {
        try {
            $disco = Storage::disk(FacturaProveedor::disco());
            return $disco->exists($ruta) ? $disco->get($ruta) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Los folios de la orden separados por cliente (para las carpetas del ZIP):
     * cada cliente con sus folios, solo las líneas que le corresponden y su total.
     * @return array [cliente => datos para la plantilla del PDF]
     */
    public function datosPorCliente(array $datos): array
    {
        $porCliente = [];
        foreach ($datos['folios'] as $folio) {
            foreach (collect($folio['desglose'])->groupBy('cliente') as $cliente => $lineas) {
                $porCliente[$cliente][] = array_merge($folio, [
                    'operaciones' => $lineas->count(),
                    'clientes'    => $cliente,
                    'total'       => round((float) $lineas->sum('monto'), 2),
                    'desglose'    => $lineas->values()->all(),
                ]);
            }
        }
        ksort($porCliente);

        $resultado = [];
        foreach ($porCliente as $cliente => $folios) {
            $resultado[$cliente] = array_merge($datos, [
                'folios'        => $folios,
                'operaciones'   => array_sum(array_column($folios, 'operaciones')),
                'cliente'       => $cliente,
                'total_cliente' => round(array_sum(array_column($folios, 'total')), 2),
            ]);
        }
        return $resultado;
    }

    /**
     * HTML de la orden (mismo diseño que resources/views/pdf_orden_pago.blade.php),
     * para que el paquete se genere aunque la plantilla no esté en el proyecto.
     */
    private function htmlOrden(array $datos): string
    {
        $o = $datos['orden'];
        $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $m = fn($v) => number_format((float) $v, 2);

        $filas = '';
        foreach ($datos['folios'] as $f) {
            $filas .= '<tr class="folio"><td>Folio ' . $e($f['folio']) . '</td><td colspan="3">' . (int) $f['operaciones']
                . ' operación(es) · ' . $e($f['clientes']) . '</td><td class="der">$' . $m($f['total']) . ' ' . $e($f['moneda']) . '</td></tr>';
            foreach ($f['desglose'] as $d) {
                $filas .= '<tr class="linea"><td style="padding-left:18px">' . $e($d['fecha']) . '</td><td>' . $e($d['cliente']) . '</td><td>'
                    . $e($d['pedimento']) . '</td><td>' . $e($d['concepto']) . '</td><td class="der">$' . $m($d['monto']) . '</td></tr>';
            }
        }

        $fechaEtiqueta = $o->estatus === 'PAGADA' ? 'Fecha de pago' : 'Fecha a pagarse';
        $fecha = ($o->estatus === 'PAGADA' ? $o->fecha_pago : $o->fecha_programada) ?: '--';
        $sello = $o->estatus === 'PAGADA'
            ? '<div class="sello-pagada"><b class="grande">PAGADA</b> &nbsp; el '
                . $e($o->fecha_pago ? \Carbon\Carbon::parse($o->fecha_pago)->format('d/m/Y') : '--')
                . ($o->comprobante_pago ? ' &nbsp;·&nbsp; Comprobante de pago incluido en el paquete' : '') . '</div>'
            : '';
        $autorizada = $o->autorizada_at ? '<div><b>Autorizada:</b> ' . $e($o->autorizada_at->format('Y-m-d H:i')) . '</div>' : '';

        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Orden de pago ' . $e($o->folio) . '</title><style>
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
            .estatus { display: inline-block; padding: 3px 10px; border-radius: 10px; font-weight: bold; font-size: 10px; letter-spacing: 1px; }
            .est-PAGADA { background: #DCFCE7; color: #166534; border: 1px solid #86EFAC; }
            .est-AUTORIZADA { background: #DBEAFE; color: #1E40AF; border: 1px solid #93C5FD; }
            .est-EN_APROBACION { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
            .est-RECHAZADA, .est-CANCELADA { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; }
            .sello-pagada { border: 2px solid #16A34A; background: #F0FDF4; color: #166534; padding: 8px 12px; margin-bottom: 12px; font-size: 11px; }
            .sello-pagada b.grande { font-size: 15px; letter-spacing: 2px; }
        </style></head><body>
        <table class="cab"><tr><td>
            <h1>Orden de pago ' . $e($o->folio) . '</h1>
            <div><b>Proveedor:</b> ' . $e($o->proveedor) . '</div>
            <div><b>Moneda:</b> ' . $e($o->moneda) . ' &nbsp; <b>Folios:</b> ' . count($datos['folios']) . ' &nbsp; <b>Operaciones:</b> ' . (int) $datos['operaciones'] . '</div>
        </td><td style="text-align:right">
            <div><span class="estatus est-' . $e($o->estatus) . '">' . $e(str_replace('_', ' ', $o->estatus)) . '</span></div>
            <div><b>' . $fechaEtiqueta . ':</b> ' . $e($fecha) . '</div>
            <div><b>Aprobaciones:</b> ' . count($datos['aprobaciones']) . '/' . (int) $o->aprobaciones_requeridas . '</div>
            ' . $autorizada . '
            <div><b>Generado:</b> ' . $e($datos['generado']) . '</div>
        </td></tr></table>
        ' . $sello . '
        <table class="det"><thead><tr><th>Folio / Fecha</th><th>Cliente</th><th>Pedimento</th><th>Concepto</th><th class="der">Monto</th></tr></thead>
        <tbody>' . $filas . '</tbody></table>
        <table class="tot">
            <tr><td>Subtotal</td><td class="der">$' . $m($o->subtotal) . '</td></tr>
            <tr><td>IVA</td><td class="der">$' . $m($o->iva) . '</td></tr>
            <tr><td>Retención</td><td class="der">-$' . $m($o->retencion) . '</td></tr>
            <tr class="gran"><td>Total</td><td class="der">$' . $m($o->total) . ' ' . $e($o->moneda) . '</td></tr>
        </table>
        </body></html>';
    }

    /** PDF con dompdf si está instalado (barryvdh/laravel-dompdf o dompdf/dompdf) */
    private function htmlAPdf(string $html): ?string
    {
        try {
            if (app()->bound('dompdf.wrapper')) {
                return app('dompdf.wrapper')->loadHTML($html)->setPaper('letter')->output();
            }
            if (class_exists(\Dompdf\Dompdf::class)) {
                $dompdf = new \Dompdf\Dompdf(['isRemoteEnabled' => false]);
                $dompdf->loadHtml($html, 'UTF-8');
                $dompdf->setPaper('letter');
                $dompdf->render();
                return $dompdf->output();
            }
        } catch (\Throwable $e) {
            Log::warning('[PAQUETE OP] No se pudo generar el PDF, se incluye en HTML', ['error' => $e->getMessage()]);
        }
        return null;
    }

    private function resumen(array $datos, array $faltantes, bool $esPdf, $foliosAuditoria = null): string
    {
        $o = $datos['orden'];
        $lineas = [
            'ORDEN DE PAGO ' . $o->folio,
            'Proveedor: ' . $o->proveedor,
            'Moneda: ' . $o->moneda . '   Total: $' . number_format($o->total, 2),
            'Folios: ' . count($datos['folios']) . '   Operaciones: ' . $datos['operaciones'],
            'Estatus: ' . $o->estatus,
            'Generado: ' . $datos['generado'],
            '',
            'APROBACIONES',
        ];
        foreach ($datos['aprobaciones'] as $a) {
            $lineas[] = '  - ' . $a['usuario'] . ' · ' . $a['fecha'];
        }
        if (empty($datos['aprobaciones'])) {
            $lineas[] = '  (sin aprobaciones)';
        }
        $lineas[] = '';
        $lineas[] = 'FOLIOS';
        foreach ($datos['folios'] as $f) {
            $lineas[] = '  - ' . $f['folio'] . ': $' . number_format($f['total'], 2) . ' ' . $f['moneda'] . ' (' . $f['operaciones'] . ' operación(es))';
        }
        if ($foliosAuditoria) {
            $lineas[] = '';
            $lineas[] = 'FACTURAS INCLUIDAS';
            foreach ($foliosAuditoria as $f) {
                $lineas[] = '  Folio ' . $f['folio'];
                foreach ($f['archivos'] as $a) {
                    $lineas[] = '    - ' . $a->nombre_archivo
                        . ' · subió ' . ($a->nombre_usuario ?: 's/d') . ' ' . optional($a->created_at)->format('Y-m-d H:i');
                }
            }
        }
        if (!empty($faltantes)) {
            $lineas[] = '';
            $lineas[] = 'ARCHIVOS QUE NO SE PUDIERON INCLUIR';
            foreach ($faltantes as $f) {
                $lineas[] = '  - ' . $f['folio'] . ($f['pedimentos'] ? ' [' . $f['pedimentos'] . ']' : '') . ': ' . $f['motivo'];
            }
        }
        if (!$esPdf) {
            $lineas[] = '';
            $lineas[] = 'Nota: la orden va en HTML porque no hay librería de PDF instalada (composer require barryvdh/laravel-dompdf).';
        }
        return implode("\r\n", $lineas) . "\r\n";
    }

    private function limpiarNombre(string $nombre): string
    {
        $limpio = preg_replace('/[^A-Za-z0-9._ -]/', '_', $nombre);
        return trim(preg_replace('/_+/', '_', $limpio), ' ._') ?: 'archivo';
    }
}
