<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\IngresoConciliado;
use App\Models\Empresas;
use App\Models\Sucursales;
use App\Models\SaldoFavor;
use App\Models\ComplementoPago;
use App\Models\User;
use App\Jobs\VerificarTimbradoRep;
use App\Mail\NotificacionSaldoFavorMail;
use App\Mail\NotificacionSaldoContraMail;
use App\Mail\ComplementoPagoMail;
use App\Services\GeneradorTxtRep;
use App\Services\OrdenPago\CuentasPorPagarService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Exports\IngresosMensualesExport;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;

class IngresoConciliadoController extends Controller
{
    // =====================================================================
    // MÉTODOS PARA: INGRESOS CONCILIADOS
    // =====================================================================
    // 1. Enviar los catálogos al frontend (Modal y Filtros)
    public function opciones()
    {
        $clientes = Empresas::select('id', 'nombre')->orderBy('nombre', 'asc')->get();

        // Sucursales marítimas: solo importación (se listan sin IMPO / EXPO, igual que Manzanillo)
        $maritimas = ['MANZANILLO', 'ALTAMIRA', 'VERACRUZ', 'ENSENADA'];

        $sucursalesDb = Sucursales::whereIn('id', [1, 2, 3, 4, 5, 11, 12])
            ->orWhere(function ($q) {
                $q->where('nombre', 'like', '%ALTAMIRA%')
                  ->orWhere('nombre', 'like', '%VERACRUZ%')
                  ->orWhere('nombre', 'like', '%ENSENADA%');
            })
            ->orderBy('id', 'asc')
            ->get();

        $sucursales = [];
        $sucursalesBase = [];

        foreach ($sucursalesDb as $sucursal) {
            $nombreRaw = trim((string) $sucursal->nombre);
            $nombreBase = strtoupper($nombreRaw);

            $maritima = collect($maritimas)->first(function ($m) use ($nombreBase) {
                return str_contains($nombreBase, $m);
            });

            if ($maritima) {
                $sucursales[] = $maritima;
                $sucursalesBase[] = mb_convert_case(strtolower($maritima), MB_CASE_TITLE, 'UTF-8');
                continue;
            }

            $sucursalesBase[] = mb_convert_case(strtolower($nombreRaw), MB_CASE_TITLE, 'UTF-8');
            $sucursales[] = $nombreBase . ' IMPO';
            $sucursales[] = $nombreBase . ' EXPO';
        }

        // Si alguna marítima no está en la tabla de sucursales, se agrega igual
        foreach ($maritimas as $maritima) {
            if (!in_array($maritima, $sucursales, true)) {
                $sucursales[] = $maritima;
                $sucursalesBase[] = mb_convert_case(strtolower($maritima), MB_CASE_TITLE, 'UTF-8');
            }
        }

        $sucursales = array_values(array_unique($sucursales));
        $sucursalesBase = array_values(array_unique($sucursalesBase));

        $bancos = [
            'BBVA REC NOG 2749',
            'BBVA REC LRD 1199',
            'BBVA REC TIJ 1465',
            'BBVA REC MXL 2461',
            'BBVA REC ZLO 9378',
            'BBVA REC VER 6464',
            'BBVA REC REY 3802',
            'Santander Rec Nog 1306',
            'Santander Rec Zlo ',
            'Santander Rec Ver',
            'Santander DLLS Nog 2628',
            'Santander Dlls ZLO 6205',
            'BBVA Rec Transpo 1903',
            'BBVA Rec Intshipperts 1586',
            'Santander Rec Transpo 1347',
            'Santander DLLS Transpo 5154'
        ];

        $foliosFactura = IngresoConciliado::whereNotNull('folio_sc')
            ->pluck('folio_sc')
            ->unique()
            ->values()
            ->toArray();

        $foliosComplemento = ComplementoPago::whereNotNull('folio')
            ->pluck('folio')
            ->unique()
            ->values()
            ->toArray();

        return response()->json([
            'clientes'          => $clientes,
            'sucursales'        => $sucursales,
            'sucursalesBase'    => $sucursalesBase,
            'bancos'            => $bancos,
            'foliosFactura'     => $foliosFactura,
            'foliosComplemento' => $foliosComplemento
        ]);
    }

    // 2. Traer los datos para mostrarlos en la tabla principal de Vue
    public function index(Request $request)
    {
        $query = IngresoConciliado::with(['operaciones'])
            ->select(
                'ingresos_conciliados.*',
                // Toma empresas.nombre, si es nulo, toma ingresos_conciliados.cliente
                DB::raw('COALESCE(empresas.nombre, ingresos_conciliados.cliente) as cliente')
            )
            ->leftJoin('empresas', 'ingresos_conciliados.cliente_id', '=', 'empresas.id')
            ->addSelect([
                'folio_complemento' => ComplementoPago::selectRaw("COALESCE(CONCAT(IFNULL(serie, ''), folio), REPLACE(ruta_xml, '.xml', ''))")
                    ->whereColumn('ingreso_conciliado_id', 'ingresos_conciliados.id')
                    ->where(function ($q) {
                        $q->whereNotNull('folio')->orWhere(function ($q2) {
                            $q2->whereNotNull('ruta_xml')->where('ruta_xml', '!=', '');
                        });
                    })
                    ->orderBy('id', 'desc')
                    ->limit(1),
            ]);

        // ==========================================
        // 2. APLICAR FILTROS (Enviados desde Vue)
        // ==========================================

        if ($request->filled('sucursal') && $request->sucursal !== 'Todas') {
            $query->where('ingresos_conciliados.sucursal_origen', 'LIKE', '%' . $request->sucursal . '%');
        }

        if ($request->filled('cliente') && $request->cliente !== 'Todos') {
            $query->where('empresas.nombre', $request->cliente);
        }

        if ($request->filled('tipo_operacion') && $request->tipo_operacion !== 'Ambos') {
            $query->where('ingresos_conciliados.sucursal_origen', 'LIKE', '%' . $request->tipo_operacion . '%');
        }

        if ($request->filled('tipo_comprobante') && $request->tipo_comprobante !== 'Todos') {
            $query->where('ingresos_conciliados.tipo_comprobante', $request->tipo_comprobante);
        }

        if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
            $query->whereBetween('ingresos_conciliados.fecha', [$request->fecha_inicio, $request->fecha_fin]);
        }

        // Filtro por Folio SC / Factura
        if ($request->filled('folio_factura') && $request->folio_factura !== 'Todos') {
            $query->where('ingresos_conciliados.folio_sc', 'LIKE', '%' . $request->folio_factura . '%');
        }

        // Filtro por Folio Complemento
        if ($request->filled('folio_complemento') && $request->folio_complemento !== 'Todos') {
            $query->whereIn('ingresos_conciliados.id', function ($subquery) use ($request) {
                $subquery->select('ingreso_conciliado_id')
                    ->from('complemento_pago')
                    ->where('folio', 'LIKE', '%' . $request->folio_complemento . '%');
            });
        }

        if ($request->filled('estado_envio')) {
            $estadoEnvio = strtoupper($request->estado_envio);

            if ($estadoEnvio === 'ENVIADO') {
                $query->where('ingresos_conciliados.estado_envio', 'ENVIADO');
            } elseif ($estadoEnvio === 'PENDIENTE') {
                $query->where(function ($q) {
                    $q->where('ingresos_conciliados.estado_envio', 'PENDIENTE')
                        ->orWhereNull('ingresos_conciliados.estado_envio')
                        ->orWhere('ingresos_conciliados.estado_envio', '');
                });
            }
        }

        if ($request->filled('tipo_servicio') && $request->tipo_servicio !== 'Todos') {
            $servicio = $request->tipo_servicio;

            if ($servicio === 'INTSHIPPERTS') {
                $query->where(function ($q) {
                    $q->where('empresas.nombre', 'LIKE', '%INTSHIPPERTS%')
                      ->orWhere('ingresos_conciliados.cliente', 'LIKE', '%INTSHIPPERTS%')
                      ->orWhere('ingresos_conciliados.sucursal_origen', 'LIKE', '%INTSHIPPERT%');
                });
            } elseif ($servicio === 'Transportactics') {
                $query->where(function ($q) {
                    $q->where('empresas.nombre', 'LIKE', '%TRANSPORTACTICS%')
                      ->orWhere('ingresos_conciliados.cliente', 'LIKE', '%TRANSPORTACTICS%')
                      ->orWhere('ingresos_conciliados.sucursal_origen', 'LIKE', '%TRANSPORTACTIC%');
                });
            } elseif ($servicio === 'InTactics') {
                $query->where(function ($q) {
                    // Excluimos Intshipperts de ambas columnas
                    $q->where(function ($sub) {
                        $sub->whereNull('empresas.nombre')->orWhere('empresas.nombre', 'NOT LIKE', '%INTSHIPPERTS%');
                    })
                    ->where(function ($sub) {
                        $sub->whereNull('ingresos_conciliados.cliente')->orWhere('ingresos_conciliados.cliente', 'NOT LIKE', '%INTSHIPPERTS%');
                    })
                    ->where('ingresos_conciliados.sucursal_origen', 'NOT LIKE', '%INTSHIPPERT%')
                    
                    // Excluimos Transportactics de ambas columnas
                    ->where(function ($sub) {
                        $sub->whereNull('empresas.nombre')->orWhere('empresas.nombre', 'NOT LIKE', '%TRANSPORTACTICS%');
                    })
                    ->where(function ($sub) {
                        $sub->whereNull('ingresos_conciliados.cliente')->orWhere('ingresos_conciliados.cliente', 'NOT LIKE', '%TRANSPORTACTICS%');
                    })
                    ->where('ingresos_conciliados.sucursal_origen', 'NOT LIKE', '%TRANSPORTACTIC%');
                });
            }
        }
        
        if ($request->filled('banco') && $request->banco !== 'Todos') {
            $query->whereRaw('TRIM(UPPER(ingresos_conciliados.banco_receptor)) = ?', [
                strtoupper(trim($request->banco))
            ]);
        }

        // ==========================================
        // 3. CÁLCULO DE KPIs (Ingresos Totales, etc.)
        // ==========================================

        $kpis = [
            'depositos'  => (clone $query)->sum('ingresos_conciliados.monto_deposito'),
            'honorarios' => (clone $query)->sum('ingresos_conciliados.honorarios'),
            'honorariosPendientes' => round((float) $this->calcularFacturasHonorarios($request->input('sucursal'))->sum('saldo_pendiente'), 2),
            'gpcPendientes' => round((float) $this->calcularFacturasHonorarios($request->input('sucursal'))->sum('gpc_pendiente'), 2),

            'notaCargo'  => (clone $query)->sum(DB::raw("
                CASE 
                    WHEN ingresos_conciliados.sucursal_origen LIKE '%MANZANILLO%' OR ingresos_conciliados.sucursal_origen LIKE '%INTSHIPPERT%' 
                    THEN (COALESCE(ingresos_conciliados.impuestos, 0) + COALESCE(ingresos_conciliados.flete, 0) + COALESCE(ingresos_conciliados.anticipo, 0) + COALESCE(ingresos_conciliados.garantias, 0) + COALESCE(ingresos_conciliados.desglose_naviera, 0))
                    
                    ELSE (COALESCE(ingresos_conciliados.impuestos, 0) + COALESCE(ingresos_conciliados.eci, 0) + COALESCE(ingresos_conciliados.maniobras, 0) + COALESCE(ingresos_conciliados.flete, 0) + COALESCE(ingresos_conciliados.muestras, 0) + COALESCE(ingresos_conciliados.llc, 0))
                END
            "))
        ];

        // ==========================================
        // 4. PAGINACIÓN Y RETORNO
        // ==========================================
        $perPage = $request->input('per_page', 10);
        $resultados = $query->orderBy('ingresos_conciliados.created_at', 'desc')->paginate($perPage);

        // Estado de las facturas de honorarios que abonó cada ingreso de la página
        $items = collect($resultados->items());
        $ids = $items->pluck('id')->all();

        $foliosPorIngreso = empty($ids) ? collect() : DB::table('ingreso_operacion')
            ->whereIn('ingreso_id', $ids)
            ->whereNotNull('folio_factura')
            ->where('folio_factura', '!=', '')
            ->get(['ingreso_id', 'folio_factura', 'monto_cfdi', 'monto_gpc'])
            ->groupBy('ingreso_id');

        $foliosUnicos = $foliosPorIngreso->flatten(1)->pluck('folio_factura')->unique()->values()->all();
        $estadosFacturas = $this->calcularFacturasHonorarios(null, $foliosUnicos)->keyBy('llave');

        $items->each(function ($ingreso) use ($foliosPorIngreso, $estadosFacturas) {
            $base = $this->sucursalBaseFactura($ingreso->sucursal_origen);

            $lista = collect($foliosPorIngreso->get($ingreso->id, []))
                ->groupBy('folio_factura')
                ->map(function ($filas, $folio) use ($estadosFacturas, $base, $ingreso) {
                    $estado = $estadosFacturas->get($base . '|' . $folio);
                    $pago = collect($estado['pagos'] ?? [])->firstWhere('ingreso_id', $ingreso->id);

                return [
                    'folio'              => (string) $folio,
                    'total_facturado'    => $estado['total_facturado'] ?? 0,
                    'saldo_pendiente'    => $estado['saldo_pendiente'] ?? 0,
                    'estatus_honorarios' => $estado['estatus_honorarios'] ?? null,
                    'gpc_facturado'      => $estado['gpc_facturado'] ?? 0,
                    'gpc_pendiente'      => $estado['gpc_pendiente'] ?? 0,
                    'estatus_gpc'        => $estado['estatus_gpc'] ?? null,
                    'estatus'            => $estado['estatus'] ?? 'PENDIENTE',
                    'monto'              => round((float) $filas->sum('monto_cfdi'), 2),
                    'monto_gpc'          => round((float) $filas->sum('monto_gpc'), 2),
                    'parcialidad'        => $pago['parcialidad'] ?? null,
                    'parcialidad_gpc'    => $pago['parcialidad_gpc'] ?? null,
                ];
                })
                ->values();

            $ingreso->setAttribute('facturas_honorarios', $lista);
        });

        return response()->json([
            'data'  => $items->values(),
            'total' => $resultados->total(),
            'kpis'  => $kpis
        ]);
    }

    public function listarPedimentosSheet(Request $request)
    {
        $sucursalRaw = strtoupper(trim($request->input('sucursal', '')));
        $esTransportactics = filter_var($request->input('es_transportactics', false), FILTER_VALIDATE_BOOLEAN);
        $esIntshipperts = filter_var($request->input('es_intshipperts', false), FILTER_VALIDATE_BOOLEAN);

        if (empty($sucursalRaw)) {
            return response()->json([]);
        }

        $sucursalLimpia = trim(str_replace(['TRANSPORTACTICS', 'INTSHIPPERTS', 'IMPO/EXPO'], '', $sucursalRaw));
        $ciudadBase = trim(explode(' ', $sucursalLimpia)[0]); 
        $esManzanillo = str_contains($sucursalRaw, 'MANZANILLO') || str_contains($sucursalRaw, 'INTSHIPPERT');

        if ($esManzanillo) {
            $sheetId = app()->environment('production') ? '18-5okzV-vw35V0Ugjn5KjNcWgHyZ9Qfc6pf5w4VU-2I' : '1zHUYpViLZyu_KPkNCUEx37WjoK0lVt7F0bC1B9Jo8s0';
            $pestanasAProbar = ['ZLO'];
        } else {
            $sheetId = app()->environment('production') ? '1f_I9miUfQb5Xl379DNP1fciHUEYAU6MrM832Z6QqSi0' : '17hBoRx5u5jxi2hqHiC98zX-3lqF0w5tTkHBzElCHwDM';
            $pestanasAProbar = array_unique(array_filter([
                $sucursalRaw,
                $sucursalLimpia,
                $ciudadBase,
                $ciudadBase . ' IMPO',
                $ciudadBase . ' EXPO'
            ]));
        }

        $responseBody = null;

        foreach ($pestanasAProbar as $pestana) {
            $csvUrl = "https://docs.google.com/spreadsheets/d/{$sheetId}/gviz/tq?tqx=out:csv&sheet=" . rawurlencode($pestana);
            $res = Http::withoutVerifying()->timeout(15)->get($csvUrl);

            if ($res->successful()) {
                $body = $res->body();
                $esErrorGoogle = str_contains($body, 'google.visualization.Query')
                              || str_contains($body, 'invalid_query')
                              || str_contains($body, 'Invalid sheet name')
                              || str_contains($body, '<html');

                if (!$esErrorGoogle && !empty(trim($body))) {
                    $responseBody = $body;
                    break;
                }
            }
        }

        if (!$responseBody) {
            return response()->json(['error' => "No se encontró una pestaña válida para '{$sucursalRaw}'."], 404);
        }

        // Importación y exportación juntas: se leen las pestañas IMPO y EXPO
        if (!$esManzanillo && $this->esSucursalImpoExpo($sucursalRaw)) {
            $responseBody = $this->unirPestanasImpoExpo($sheetId, $ciudadBase, $responseBody);
        }

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $responseBody);
        rewind($stream);

        $rows = [];
        while (($cols = fgetcsv($stream)) !== false) {
            if (empty(trim(implode('', $cols)))) {
                continue;
            }
            $rows[] = $cols;
        }
        fclose($stream);

        if (empty($rows)) {
            return response()->json([]);
        }

        $idxSucursal  = null;
        $idxCliente   = 1;
        $idxPedimento = 2;
        $idxConcepto  = 3;
        $idxProveedor = 4;
        $idxFacturaP  = 5;
        $idxMonto     = 6;
        $idxFacturaSC = 8;

        $encontroEncabezados = false;
        foreach (array_slice($rows, 0, 5) as $filaHeader) {
            foreach ($filaHeader as $i => $col) {
                $txt = strtolower(trim($col));
                if (str_contains($txt, 'sucursal') || str_contains($txt, 'aduana') || str_contains($txt, 'origen')) {
                    $idxSucursal = $i;
                }
                if (str_contains($txt, 'cliente')) {
                    $idxCliente = $i;
                    $encontroEncabezados = true;
                }
                if (str_contains($txt, 'pedimento') && !str_contains($txt, 'folio')) {
                    $idxPedimento = $i;
                    $encontroEncabezados = true;
                }
                if (str_contains($txt, 'pxcc') || str_contains($txt, 'concepto') || str_contains($txt, 'descripcion')) {
                    $idxConcepto = $i;
                }
                if (str_contains($txt, 'factura sc') || str_contains($txt, 'folio sc')) {
                    $idxFacturaSC = $i;
                }
                if (str_contains($txt, 'proveedor')) {
                    $idxProveedor = $i;
                }
                if (str_contains($txt, 'factura p') || str_contains($txt, 'factura prov')) {
                    $idxFacturaP = $i;
                }
                if (str_contains($txt, 'monto') && !str_contains($txt, 'llc')) {
                    $idxMonto = $i;
                }
            }
            if ($encontroEncabezados) {
                break;
            }
        }

        // AGRUPAMIENTO POR BLOQUES OPERATIVOS
        $bloques = [];
        $bloqueActual = [];

        foreach ($rows as $index => $cols) {
            if ($index === 0 && $encontroEncabezados) {
                continue;
            }

            if ($idxSucursal !== null) {
                $sucursalFila = strtoupper(trim($cols[$idxSucursal] ?? ''));
                if (!empty($sucursalFila) && !str_contains($sucursalFila, $ciudadBase) && !str_contains($ciudadBase, $sucursalFila)) {
                    continue;
                }
            }

            $clienteCol   = trim($cols[$idxCliente] ?? '');
            $pedimentoCol = trim($cols[$idxPedimento] ?? '');

            if (!empty($bloqueActual)) {
                $tieneClienteOPedimento = false;
                $pedimentoAnterior = '';

                foreach ($bloqueActual as $r) {
                    if (!empty(trim($r[$idxCliente] ?? ''))) {
                        $tieneClienteOPedimento = true;
                    }
                    if (!empty(trim($r[$idxPedimento] ?? ''))) {
                        $tieneClienteOPedimento = true;
                        if (empty($pedimentoAnterior)) {
                            $pedimentoAnterior = trim($r[$idxPedimento]);
                        }
                    }
                }

                // Un bloque solo se corta cuando entra un CLIENTE NUEVO o un PEDIMENTO DIFERENTE
                $esNuevoRegistro = false;
                if ($tieneClienteOPedimento) {
                    if (!empty($clienteCol)) {
                        $esNuevoRegistro = true;
                    } elseif (!empty($pedimentoCol) && !empty($pedimentoAnterior) && $pedimentoCol !== $pedimentoAnterior) {
                        $esNuevoRegistro = true;
                    }
                }

                if ($esNuevoRegistro) {
                    $bloques[] = $bloqueActual;
                    $bloqueActual = [];
                }
            }

            $bloqueActual[] = $cols;
        }

        if (!empty($bloqueActual)) {
            $bloques[] = $bloqueActual;
        }

        $pedimentos = [];

        foreach ($bloques as $bloque) {
            $clienteBlock   = '';
            $pedimentoBlock = '';
            $facturaSCBlock = '';
            $folioTRBlock   = '';
            $proveedorBlock = '';
            $montoBlock     = 0;

            foreach ($bloque as $cols) {
                $c    = trim(preg_replace('/\s+/', ' ', $cols[$idxCliente] ?? ''));
                $p    = trim(preg_replace('/\s+/', ' ', $cols[$idxPedimento] ?? ''));
                $sc   = trim(preg_replace('/\s+/', ' ', $cols[$idxFacturaSC] ?? ''));
                $tr   = trim(preg_replace('/\s+/', ' ', $cols[$idxFacturaP] ?? ''));
                $prov = strtoupper(trim($cols[$idxProveedor] ?? ''));
                $monto = (float) filter_var(trim($cols[$idxMonto] ?? '0'), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);

                if (!empty($c) && $clienteBlock === '') {
                    $clienteBlock = $c;
                }
                if (!empty($p) && $pedimentoBlock === '') {
                    $pedimentoBlock = $p;
                }
                if (!empty($sc) && $facturaSCBlock === '' && !str_contains($sc, '$')) {
                    $facturaSCBlock = $sc;
                }

                if (str_contains($prov, 'TRANSPORTACTIC')) {
                    $proveedorBlock = $prov;
                    if (!empty($tr)) {
                        $folioTRBlock = $tr;
                    }
                } elseif (empty($folioTRBlock) && !empty($tr)) {
                    $folioTRBlock = $tr;
                }

                if ($monto > 0) {
                    $montoBlock += $monto;
                }
            }

            if (empty($pedimentoBlock) && !empty($folioTRBlock) && is_numeric($folioTRBlock) && strlen($folioTRBlock) >= 6) {
                $pedimentoBlock = $folioTRBlock;
            }

            if (empty($pedimentoBlock) && !empty($facturaSCBlock)) {
                $pedimentoBlock = $facturaSCBlock;
            }

            if (empty($clienteBlock) && empty($pedimentoBlock) && empty($folioTRBlock) && empty($facturaSCBlock)) {
                continue;
            }

            if (strtoupper($clienteBlock) === 'CLIENTE' || strtoupper($pedimentoBlock) === 'PEDIMENTO') {
                continue;
            }

            if ($esTransportactics) {
                if (empty($proveedorBlock) || $montoBlock <= 0) {
                    continue;
                }
            }

            // EXTRACCIÓN DE FOLIOS EN CELDAS (ZLOI, ZLO NORMAL)
            $folioIntshipperts = '';
            if (preg_match('/(ZLOI\s*[0-9]+)/i', $facturaSCBlock, $matches)) {
                $folioIntshipperts = strtoupper(str_replace(' ', '', $matches[1]));
            } elseif (preg_match('/(ZLOI\s*[0-9]+)/i', $pedimentoBlock, $matches)) {
                $folioIntshipperts = strtoupper(str_replace(' ', '', $matches[1]));
            }

            $folioZloNormal = '';
            if (preg_match('/(ZLO(?!I)\s*[0-9]+)/i', $facturaSCBlock, $matches)) {
                $folioZloNormal = strtoupper(str_replace(' ', '', $matches[1]));
            } elseif (preg_match('/(ZLO(?!I)\s*[0-9]+)/i', $pedimentoBlock, $matches)) {
                $folioZloNormal = strtoupper(str_replace(' ', '', $matches[1]));
            }

            $folioSecundario = '';
            if ($facturaSCBlock !== '' && $facturaSCBlock !== $pedimentoBlock) {
                $folioSecundario = $facturaSCBlock;
            }

            // LIMPIEZA DEL PEDIMENTO (Remueve etiquetas ZLO/ZLOI del texto numérico)
            $pedimentoLimpioBase = trim(preg_replace('/ZLO[A-Z]*\s*[0-9]*/i', '', $pedimentoBlock));
            $pedimentoLimpioBase = trim($pedimentoLimpioBase, ' -/');

            $patentePrefijo = '';
            if (preg_match('/^(\d{4})\s*[-_\/\s]/', $pedimentoLimpioBase, $mPatente)) {
                $patentePrefijo = $mPatente[1];
            }

            preg_match_all('/\b\d{4,8}\b/', $pedimentoLimpioBase, $mNums);
            $numerosEncontrados = array_unique($mNums[0] ?? []);

            $pedimentosDesglosados = [];

            if (empty($numerosEncontrados)) {
                $valDisplay = !empty($pedimentoBlock) ? $pedimentoBlock : (!empty($facturaSCBlock) ? $facturaSCBlock : 'S/F');
                $pedimentosDesglosados[] = ['clean' => $valDisplay, 'display' => $valDisplay];
            } else {
                foreach ($numerosEncontrados as $num) {
                    if ($num === $patentePrefijo && count($numerosEncontrados) > 1) {
                        continue;
                    }

                    if (!empty($patentePrefijo) && $num !== $patentePrefijo && !str_contains($num, $patentePrefijo)) {
                        $pedDisplay = $patentePrefijo . ' - ' . $num;
                        $pedClean = $num;
                    } else {
                        $pedDisplay = $num;
                        $pedClean = $num;
                    }

                    $pedimentosDesglosados[] = ['clean' => $pedClean, 'display' => $pedDisplay];
                }
            }

            // GENERACIÓN DE OPCIONES ESTRUCTURADAS
            foreach ($pedimentosDesglosados as $itemPed) {
                $pedClean = $itemPed['clean'];
                $pedDisplay = $itemPed['display'];

                // Determina el Folio SC Principal (Prioridades: ZLO Normal / ZLOI / TR / Folio SC)
                $folioSCPrincipal = '';
                if (!empty($folioZloNormal)) {
                    $folioSCPrincipal = $folioZloNormal;
                } elseif (!empty($folioIntshipperts)) {
                    $folioSCPrincipal = $folioIntshipperts;
                } elseif ($esTransportactics && !empty($folioTRBlock)) {
                    $folioSCPrincipal = $folioTRBlock;
                } elseif (!empty($folioSecundario) && $folioSecundario !== $patentePrefijo && $folioSecundario !== $pedClean) {
                    $folioSCPrincipal = $folioSecundario;
                }

                $partesEtiqueta = [];

                // 1. Folio SC / TR / INT (Si existe, va PRIMERO)
                if ($esTransportactics) {
                    $partesEtiqueta[] = 'TR: ' . ($folioTRBlock !== '' ? $folioTRBlock : 'S/F');
                } elseif ($esIntshipperts) {
                    $partesEtiqueta[] = 'INT: ' . ($folioIntshipperts !== '' ? $folioIntshipperts : 'S/F');
                } else {
                    $partesEtiqueta[] = !empty($folioSCPrincipal) ? $folioSCPrincipal : 'S/F';
                }

                // 2. Pedimento (Se incluye si existe y no es idéntico al Folio SC)
                if (!empty($pedDisplay) && $pedDisplay !== $folioSCPrincipal && $pedDisplay !== 'S/F') {
                    $partesEtiqueta[] = $pedDisplay;
                }

                // 3. Cliente
                if (!empty($clienteBlock) && $clienteBlock !== 'CLIENTE') {
                    $partesEtiqueta[] = $clienteBlock;
                }

                $etiqueta = implode(' - ', array_filter($partesEtiqueta, function($p) {
                    return trim($p) !== '';
                }));

                if (!empty($etiqueta)) {
                    $pedimentos[] = [
                        'label'     => $etiqueta,
                        'folio'     => $etiqueta,
                        'cliente'   => strtoupper($clienteBlock),
                        'pedimento' => $pedClean,
                        'folio_sc'  => !empty($folioSCPrincipal) ? $folioSCPrincipal : $pedClean,
                        'folio_tr'  => $folioTRBlock
                    ];
                }
            }
        }

        $pedimentos = collect($pedimentos)->unique('label')->values()->all();

        return response()->json($pedimentos);
    }

    /** "NOGALES IMPO/EXPO" → true */
    private function esSucursalImpoExpo(string $sucursal): bool
    {
        $s = strtoupper($sucursal);
        return str_contains($s, 'IMPO') && str_contains($s, 'EXPO');
    }

    /**
     * Junta las pestañas "CIUDAD IMPO" y "CIUDAD EXPO" del Sheet en un solo CSV.
     * Si la sucursal no tiene las dos pestañas (p. ej. una sola pestaña por ciudad), regresa el CSV que ya se leyó.
     * Del CSV de exportación se quitan sus encabezados (hasta la fila que dice PEDIMENTO).
     */
    private function unirPestanasImpoExpo(string $sheetId, string $ciudadBase, string $csvActual): string
    {
        $leer = function (string $pestana) use ($sheetId) {
            try {
                $url = "https://docs.google.com/spreadsheets/d/{$sheetId}/gviz/tq?tqx=out:csv&sheet=" . rawurlencode($pestana);
                $res = Http::withoutVerifying()->timeout(15)->get($url);
                if (!$res->successful()) {
                    return null;
                }
                $body = $res->body();
                $error = str_contains($body, 'google.visualization.Query')
                    || str_contains($body, 'invalid_query')
                    || str_contains($body, 'Invalid sheet name')
                    || str_contains($body, '<html');
                return (!$error && trim($body) !== '') ? $body : null;
            } catch (\Throwable $e) {
                Log::warning("[SHEET] No se pudo leer la pestaña {$pestana}: " . $e->getMessage());
                return null;
            }
        };

        $ciudad = strtoupper(trim($ciudadBase));
        $impo = $leer("{$ciudad} IMPO");
        $expo = $leer("{$ciudad} EXPO");

        // gviz regresa la primera pestaña cuando el nombre no existe: si las dos son iguales, no hay pestañas separadas
        if (!$impo || !$expo || md5($impo) === md5($expo)) {
            return $csvActual;
        }

        $lineasExpo = preg_split("/\r\n|\n|\r/", rtrim($expo));
        $inicio = 0;
        foreach (array_slice($lineasExpo, 0, 6, true) as $i => $linea) {
            if (stripos($linea, 'PEDIMENTO') !== false) {
                $inicio = $i + 1;
                break;
            }
        }

        return rtrim($impo) . "\n" . implode("\n", array_slice($lineasExpo, $inicio));
    }
    
    public function resolverPerfil(array $json, string $sucursalIngreso)
    {
        $sucursalUpper = $this->normalizar($sucursalIngreso);
        // "NOGALES IMPO/EXPO": se usa la configuración de importación (si no existe, la de exportación)
        $tipo = (str_contains($sucursalUpper, 'EXPO') && !str_contains($sucursalUpper, 'IMPO')) ? 'exportacion' : 'importacion';

        $datosTipo = $json['tipos_operacion'][$tipo] ?? null;
        if (!is_array($datosTipo)) {
            // Si no existe el tipo, se intenta con el otro
            $otroTipo = $tipo === 'importacion' ? 'exportacion' : 'importacion';
            $datosTipo = $json['tipos_operacion'][$otroTipo] ?? [];
            if (!empty($datosTipo)) {
                $this->advertencias['tipo_operacion'] = "El cliente no tiene configuración de {$tipo}; se usó la de {$otroTipo}.";
                $tipo = $otroTipo;
            }
        }

        $campos = (array) ($json['campos'] ?? []);
        $sucursales = (array) ($datosTipo['sucursales'] ?? []);
        $razonSocialAlterna = null;

        // Facturación a otra razón social
        if (!empty($datosTipo['factura_a_otra_razon_social'])) {
            foreach ((array) ($json['otras_razones_sociales'] ?? []) as $otra) {
                $camposOtra = (array) ($otra['campos'] ?? []);
                if (trim((string) ($camposOtra['cteRFC'] ?? '')) !== '') {
                    $razonSocialAlterna = $otra['id'] ?? null;
                    $campos = $camposOtra;
                    if (!empty($otra['sucursales'])) {
                        $sucursales = (array) $otra['sucursales'];
                    }
                    break;
                }
            }
            if ($razonSocialAlterna === null) {
                $this->advertencias['razon_social'] = 'El cliente está marcado para facturar a otra razón social, pero ninguna tiene RFC; se usó la principal.';
            }
        }

        // Sucursal del endpoint que corresponde al ingreso ("Laredo y Reynosa", "Manzanillo y Veracruz", ...)
        // Se busca primero en las sucursales elegidas (tipo u otra razón social), luego en las de la
        // razón social principal y al final en las del otro tipo de operación.
        $otroTipo = $tipo === 'importacion' ? 'exportacion' : 'importacion';
        $listasSucursales = [
            'elegida'           => $sucursales,
            'principal'         => (array) ($datosTipo['sucursales'] ?? []),
            'otro_tipo'         => (array) ($json['tipos_operacion'][$otroTipo]['sucursales'] ?? []),
        ];

        $sucursalJson = null;
        $origenSucursal = null;
        foreach ($listasSucursales as $origen => $lista) {
            $sucursalJson = $this->buscarSucursalEndpoint($lista, $sucursalUpper);
            if ($sucursalJson !== null) {
                $origenSucursal = $origen;
                break;
            }
        }

        if ($origenSucursal === 'principal') {
            $this->advertencias['sucursal'] = 'La otra razón social no tiene la sucursal; se usó el código de la razón social principal.';
        } elseif ($origenSucursal === 'otro_tipo') {
            $this->advertencias['sucursal'] = "La sucursal no está en {$tipo}; se usó la configurada en {$otroTipo}.";
        }

        if ($sucursalJson === null) {
            $disponibles = [];
            foreach ($listasSucursales as $origen => $lista) {
                foreach ($lista as $c) {
                    $disponibles[] = trim((string) ($c['sucursal'] ?? '')) . " ({$origen})";
                }
            }
            $disponibles = array_values(array_unique(array_filter($disponibles)));

            $this->errores['cteCODIGO'] = "El endpoint del cliente no tiene configurada la sucursal '{$sucursalIngreso}' para {$tipo}."
                . (empty($disponibles) ? ' El endpoint no trae sucursales.' : ' Sucursales en el endpoint: ' . implode(', ', $disponibles) . '.');

            Log::warning('[REP] Sucursal no encontrada en el endpoint', [
                'empresa_id'  => $json['empresa_id'] ?? null,
                'sucursal'    => $sucursalIngreso,
                'tipo'        => $tipo,
                'otra_razon'  => $razonSocialAlterna,
                'disponibles' => $disponibles,
            ]);
            return null;
        }

        // Cuenta bancaria del cliente: la del tipo de operación o, si no es válida, la del otro tipo
        $banco = $this->bancoOrdenante((array) ($datosTipo['bancos'] ?? []));
        if ($banco === null) {
            $otroTipo = $tipo === 'importacion' ? 'exportacion' : 'importacion';
            $banco = $this->bancoOrdenante((array) ($json['tipos_operacion'][$otroTipo]['bancos'] ?? []));
            if ($banco !== null) {
                $this->advertencias['bancos'] = "La cuenta bancaria de {$tipo} no está identificada; se usó la de {$otroTipo} ({$banco['banco']} {$banco['cuenta']}).";
            } else {
                $this->advertencias['bancos'] = 'El cliente no tiene una cuenta bancaria identificada en el endpoint; se omiten las líneas de banco.';
            }
        }

        $perfil = [
            'empresa_id'          => $json['empresa_id'] ?? null,
            'tipo'                => $tipo,
            'campos'              => $campos,
            'datos_tipo'          => $datosTipo,
            'sucursal'            => $sucursalJson,
            'sucursales'          => $sucursales,
            'banco_ordenante'     => $banco,
            'razon_social_alterna' => $razonSocialAlterna,
        ];

        $this->resumen['perfil'] = [
            'empresa_id'    => $perfil['empresa_id'],
            'razon_social'  => $campos['cteRAZONSOCIAL'] ?? '',
            'rfc'           => $campos['cteRFC'] ?? '',
            'tipo'          => $tipo,
            'sucursal'      => $sucursalJson['sucursal'] ?? '',
            'cte_codigo'    => $sucursalJson['cteCodigo'] ?? '',
            'otra_razon'    => $razonSocialAlterna,
        ];

        return $perfil;
    }

    public function buscarEnSheet(Request $request)
    {
        $terminosCrudos = (array) $request->input('pedimentos', []);
        $sucursalBuscada = strtoupper(trim($request->input('sucursal', '')));

        // [FIX 1] Normalizamos el tipo de comprobante (mayúsculas, sin espacios/guiones)
        // para que "Nota Cargo", "NOTA CARGO", "Nota de Cargo", "nota_cargo" o "GPC" funcionen igual.
        $tiposComprobante = (array) $request->input('tipo_comprobante', []);
        $tiposNorm = array_map(function ($t) {
            return strtoupper(str_replace([' ', '_', '-'], '', trim((string) $t)));
        }, $tiposComprobante);

        $sucursalLimpia = trim(str_replace(['TRANSPORTACTICS', 'INTSHIPPERTS', 'IMPO', 'EXPO', '/'], '', $sucursalBuscada));
        $ciudadBase = trim(explode(' ', $sucursalLimpia)[0]);

        $terminosBuscados = [];
        foreach ($terminosCrudos as $term) {
            $termLimpio = str_replace('TR: ', '', (string) $term);

            if (str_contains($termLimpio, ' - ')) {
                $partes = array_values(array_map('trim', explode(' - ', $termLimpio)));
                $totalPartes = count($partes);

                for ($i = 0; $i < $totalPartes; $i++) {
                    $parteLimpia = $partes[$i];

                    if (!preg_match('/[0-9]/', $parteLimpia)) {
                        continue;
                    }

                    // [FIX 5] Si la parte es una patente (4 dígitos) seguida del número de pedimento
                    // (6 a 8 dígitos), la descartamos para no generar coincidencias falsas.
                    $siguiente = $partes[$i + 1] ?? '';
                    if (preg_match('/^\d{4}$/', $parteLimpia) && preg_match('/^\d{6,8}$/', $siguiente)) {
                        continue;
                    }

                    $terminosBuscados[] = $parteLimpia;
                }
            } else {
                // Si lo escribieron a mano sin guiones
                $terminosBuscados[] = trim($termLimpio);
            }
        }

        // Limpiamos vacíos y duplicados
        $terminosBuscados = array_values(array_unique(array_filter($terminosBuscados)));

        if (empty($terminosBuscados) || empty($sucursalBuscada)) {
            return response()->json(['error' => 'Faltan datos para buscar.'], 400);
        }

        // Si detecta Transportactics, redirige a la API usando la sucursal limpia
        if (str_contains($sucursalBuscada, 'TRANSPORTACTICS')) {
            return $this->procesarIngresoTransportactics($terminosBuscados, $ciudadBase);
        }

        // Si detecta Intshipperts, redirige usando la sucursal limpia
        if (str_contains($sucursalBuscada, 'INTSHIPPERTS')) {
            return $this->procesarIngresoIntshipperts($terminosBuscados, $ciudadBase);
        }

        // [FIX 1] Comparación contra los valores normalizados
        $quiereCFDI      = in_array('CFDI', $tiposNorm);
        $quiereNotaCargo = in_array('NOTACARGO', $tiposNorm)
                        || in_array('NOTADECARGO', $tiposNorm)
                        || in_array('GPC', $tiposNorm);

        $esManzanillo = str_contains($sucursalBuscada, 'MANZANILLO');
        $isTransportacticsGlobal = str_contains($sucursalBuscada, 'TRANSPORTACTICS');
        // "NOGALES IMPO/EXPO" (importación y exportación juntas): se busca primero importación y si no, exportación
        $esExpoSucursal = str_contains($sucursalBuscada, 'EXPO') && !str_contains($sucursalBuscada, 'IMPO');

        if ($esManzanillo) {
            $spreadsheetId = app()->environment('production') ? '18-5okzV-vw35V0Ugjn5KjNcWgHyZ9Qfc6pf5w4VU-2I' : '1zHUYpViLZyu_KPkNCUEx37WjoK0lVt7F0bC1B9Jo8s0';
            $pestanasAProbar = ['ZLO'];
        } else {
            $spreadsheetId = app()->environment('production') ? '1f_I9miUfQb5Xl379DNP1fciHUEYAU6MrM832Z6QqSi0' : '17hBoRx5u5jxi2hqHiC98zX-3lqF0w5tTkHBzElCHwDM';
            $pestanasAProbar = array_unique(array_filter([
                $sucursalBuscada,
                $sucursalLimpia,
                $ciudadBase,
                $ciudadBase . ' IMPO',
                $ciudadBase . ' EXPO'
            ]));
        }

        // 1. OBTENCIÓN ROBUSTA DEL CSV DE GOOGLE SHEETS
        $responseBody = null;
        foreach ($pestanasAProbar as $pestana) {
            $csvUrl = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/gviz/tq?tqx=out:csv&sheet=" . rawurlencode($pestana);
            $res = Http::withoutVerifying()->timeout(15)->get($csvUrl);

            if ($res->successful()) {
                $body = $res->body();
                $esErrorGoogle = str_contains($body, 'google.visualization.Query')
                              || str_contains($body, 'invalid_query')
                              || str_contains($body, 'Invalid sheet name')
                              || str_contains($body, '<html');

                if (!$esErrorGoogle && !empty(trim($body))) {
                    $responseBody = $body;
                    break;
                }
            }
        }

        if (!$responseBody) {
            return response()->json(['error' => "No se encontró una pestaña válida para '{$sucursalBuscada}' en Google Sheets."], 404);
        }

        // Importación y exportación juntas: se leen las pestañas IMPO y EXPO
        if (!$esManzanillo && $this->esSucursalImpoExpo($sucursalBuscada)) {
            $responseBody = $this->unirPestanasImpoExpo($spreadsheetId, $ciudadBase, $responseBody);
        }

        try {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $responseBody);
            rewind($stream);

            if ($esManzanillo) {
                $resultados = [
                    'honorarios' => 0,
                    'impuestos' => 0,
                    'eci' => 0,
                    'maniobras' => 0,
                    'flete' => 0,
                    'muestras' => 0,
                    'llc' => 0,
                    'anticipo' => 0,
                    'garantias' => 0,
                    'desglose_naviera' => 0,
                    'proveedor_maniobras' => null,
                    'factura_maniobras' => null,
                    'detalle_maniobras' => [],
                    'proveedor_flete' => null,
                    'factura_flete' => null,
                    'proveedor_muestras' => null,
                    'factura_muestras' => null,
                    'proveedor_llc' => null,
                    'factura_llc' => null,
                    'folio_sc' => [],
                    'operacion_id' => null,
                    'operation_type' => null,
                    'pedimento_detectado' => [],
                    'cliente_detectado' => null,
                    'operaciones' => [],
                    'metodo_pago' => null
                ];

                $ultimoCliente = '';
                $ultimoPedimento = '';
                $pedimentosDetectados = [];
                $encontroAlgo = false;

                $excelHonorarios = 0;
                $excelImpuestos = 0;
                $excelAnticipo = 0;

                while (($fila = fgetcsv($stream)) !== false) {
                    if (count($fila) < 6) {
                        continue;
                    }

                    $clienteFila = trim($fila[1] ?? '');
                    $pedimentoFila = trim($fila[2] ?? '');

                    if (strtoupper($clienteFila) === 'CLIENTE' || strtoupper($pedimentoFila) === 'PEDIMENTO') {
                        continue;
                    }

                    if (!empty($clienteFila)) {
                        $ultimoCliente = $clienteFila;
                    }
                    if (!empty($pedimentoFila)) {
                        $ultimoPedimento = preg_replace('/\s+/', ' ', $pedimentoFila);
                    }

                    if (empty($ultimoPedimento)) {
                        continue;
                    }

                    $coincide = false;
                    foreach ($terminosBuscados as $termino) {
                        $termino = strtoupper(trim($termino));
                        if ($termino !== '' && (str_contains(strtoupper($ultimoPedimento), $termino) || str_contains($termino, strtoupper($ultimoPedimento)))) {
                            $coincide = true;
                            break;
                        }
                    }

                    if ($coincide) {
                        $encontroAlgo = true;
                        $resultados['cliente_detectado'] = $ultimoCliente;

                        if (!in_array($ultimoPedimento, $pedimentosDetectados)) {
                            $pedimentosDetectados[] = $ultimoPedimento;
                        }

                        $concepto = strtoupper(trim($fila[7] ?? ''));
                        $montoStr = trim($fila[5] ?? '0');
                        $monto = (float) filter_var(str_replace(['$', ','], '', $montoStr), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);

                        $clienteUpper = strtoupper($ultimoCliente);
                        $esAlmacenadoras = str_contains($clienteUpper, 'ALMACENADORA');

                        if ($quiereNotaCargo) {
                            if (str_contains($concepto, 'IMPUEST')) {
                                $excelImpuestos += $monto;
                            } elseif (str_contains($concepto, 'ANTICIPO') && !$esAlmacenadoras) {
                                // Solo acumula anticipo si NO es Almacenadoras
                                $excelAnticipo += $monto;
                            }
                        }

                        if ($quiereCFDI || $quiereNotaCargo) {
                            if (str_contains($concepto, 'HONORARIO') || str_contains($concepto, 'COMISION') || str_contains($concepto, 'COMISIÓN')) {
                                $excelHonorarios += $monto;
                            }
                        }
                    }
                }
                fclose($stream);

                // [FIX 6] Primero los pedimentos detectados en el Sheet (traen el folio ZLO en la 2da parte)
                // y después los términos escritos, para que el folio de factura esté disponible desde la primera pasada.
                $pedimentosParaBuscar = array_values(array_unique(array_merge($pedimentosDetectados, $terminosBuscados)));
                $terminosParaTransito = $terminosBuscados;

                // [FIX 2] Alias con los que puede venir registrada la sucursal de Manzanillo en BD
                $aliasZlo = ['MANZANILLO', 'ZLO', 'MANZ'];
                $coincideZlo = function ($candidato) use ($aliasZlo) {
                    $texto = strtoupper(($candidato->sucursal ?? '') . ' ' . ($candidato->aduana ?? ''));
                    foreach ($aliasZlo as $alias) {
                        if (strpos($texto, $alias) !== false) {
                            return true;
                        }
                    }
                    return false;
                };

                // [FIX 6] Control de operaciones ya procesadas para no sumar dos veces la misma prefactura
                $operacionesProcesadas = [];

                $apiImpuestos = 0;
                $apiAnticipo = 0;
                $apiGarantias = 0;
                $apiNaviera = 0;

                // [LOG TEMPORAL] Quitar cuando se confirme que todo funciona
                Log::info('[ZLO] Entrada', [
                    'tipos_recibidos'   => $tiposComprobante,
                    'tipos_normalizados'=> $tiposNorm,
                    'quiereCFDI'        => $quiereCFDI,
                    'quiereNotaCargo'   => $quiereNotaCargo,
                    'terminosBuscados'  => $terminosBuscados,
                    'pedimentosBuscar'  => $pedimentosParaBuscar,
                ]);

                foreach ($pedimentosParaBuscar as $pedimentoReal) {

                    // [FIX 4] Reiniciamos el folio de la prefactura en cada operación
                    $folioPref = '';

                    $partes = explode(' ', $pedimentoReal);
                    $pedimentoCompleto = trim($partes[0] ?? $pedimentoReal);
                    $pedimentoBusqueda = str_contains($pedimentoCompleto, '-') ? explode('-', $pedimentoCompleto)[1] : $pedimentoCompleto;
                    $pedimentoBusqueda = trim($pedimentoBusqueda);

                    if ($pedimentoBusqueda === '') {
                        continue;
                    }

                    $terminosParaTransito[] = $pedimentoBusqueda;
                    $terminosParaTransito[] = $pedimentoCompleto;

                    // Folio de la factura que viene en la referencia (ej. "3711-6031615 ZLO6748 / ZLOI591" → 6748)
                    $folioFacturaZlo = '';
                    if (count($partes) > 1) {
                        $folioFacturaZlo = ltrim(preg_replace('/[^0-9]/', '', $partes[1]), '0');
                    }

                    // [FIX 2] Traemos todas las candidatas y elegimos en PHP la de Manzanillo;
                    // si ninguna coincide con los alias, tomamos la más reciente como respaldo.
                    $imposCandidatas = DB::table('operaciones_importacion')
                        ->join('pedimiento', 'operaciones_importacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
                        ->where('pedimiento.num_pedimiento', 'LIKE', "%{$pedimentoBusqueda}%")
                        ->select('operaciones_importacion.*')
                        ->orderBy('operaciones_importacion.id_importacion', 'desc')
                        ->get();

                    $impo = $imposCandidatas->first($coincideZlo);
                    if (!$impo) {
                        $impo = $imposCandidatas->first();
                    }

                    $expo = null;
                    if (!$impo) {
                        $exposCandidatas = DB::table('operaciones_exportacion')
                            ->join('pedimiento', 'operaciones_exportacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
                            ->where('pedimiento.num_pedimiento', 'LIKE', "%{$pedimentoBusqueda}%")
                            ->select('operaciones_exportacion.*')
                            ->orderBy('operaciones_exportacion.id_exportacion', 'desc')
                            ->get();

                        $expo = $exposCandidatas->first($coincideZlo);
                        if (!$expo) {
                            $expo = $exposCandidatas->first();
                        }
                    }

                    // [LOG TEMPORAL]
                    Log::info('[ZLO] Búsqueda de operación', [
                        'pedimentoReal'     => $pedimentoReal,
                        'pedimentoBusqueda' => $pedimentoBusqueda,
                        'impo_id'           => $impo ? $impo->id_importacion : null,
                        'impo_sucursal'     => $impo ? ($impo->sucursal ?? null) : null,
                        'expo_id'           => $expo ? $expo->id_exportacion : null,
                        'expo_sucursal'     => $expo ? ($expo->sucursal ?? null) : null,
                    ]);

                    if ($impo || $expo) {
                        $encontroAlgo = true;

                        if (!in_array($pedimentoReal, $resultados['pedimento_detectado'])) {
                            $resultados['pedimento_detectado'][] = $pedimentoReal;
                        }

                        $idOp = $impo ? $impo->id_importacion : $expo->id_exportacion;
                        $tipoApi = $impo ? 'importaciones' : 'exportaciones';
                        $idPadre = $impo ? ($impo->parent ?? null) : ($expo->parent ?? null);
                        $opType = $impo ? 'App\Models\OperacionImportacion' : 'App\Models\OperacionExportacion';

                        // [FIX 6] Si esta operación ya se procesó (mismo pedimento con otro texto), la saltamos
                        $llaveOperacion = $tipoApi . '-' . $idOp;
                        if (isset($operacionesProcesadas[$llaveOperacion])) {
                            continue;
                        }
                        $operacionesProcesadas[$llaveOperacion] = true;

                        $op_cfdi = 0;
                        $op_gpc = 0;
                        $op_honorariosXML = 0;
                        $folioXmlOperacion = null;
                        $resXml = null;

                        $impuestosPref = 0;
                        $garantiasPref = 0;
                        $navieraPref = 0;
                        $anticipoPref = 0;

                        if ($quiereNotaCargo) {
                            $urlPrefactura = "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idOp}/prefacturas-momentaneo";
                            $respPrefactura = Http::withoutVerifying()->timeout(10)->get($urlPrefactura);

                            // [LOG TEMPORAL]
                            Log::info('[ZLO] Prefactura', [
                                'url'    => $urlPrefactura,
                                'status' => $respPrefactura->status(),
                                'body'   => substr($respPrefactura->body(), 0, 3000),
                            ]);

                            // [FIX 3] Normalizamos la estructura de la respuesta
                            $jsonPref = $respPrefactura->successful() ? $respPrefactura->json() : null;

                            if (is_array($jsonPref) && isset($jsonPref['data']) && is_array($jsonPref['data'])) {
                                $jsonPref = $jsonPref['data'];
                            }
                            if (is_array($jsonPref) && isset($jsonPref['encabezado'])) {
                                // Vino una sola prefactura en lugar de una lista
                                $jsonPref = [$jsonPref];
                            }

                            if (is_array($jsonPref)) {
                                $totalPrefactura = 0;
                                $clientePrefactura = '';
                                $todasLasDescripciones = '';

                                foreach ($jsonPref as $prefactura) {
                                    if (!is_array($prefactura)) {
                                        continue;
                                    }

                                    $folioPrefActual = $prefactura['encabezado']['folio'] ?? $prefactura['encabezado']['factura'] ?? $prefactura['encabezado']['serie_folio'] ?? '';
                                    if (!empty($folioPrefActual)) {
                                        $folioPref = $folioPrefActual;
                                    }

                                    $clientePrefactura = strtoupper($prefactura['encabezado']['cliente'] ?? $clientePrefactura);
                                    $totalPrefactura += (float) ($prefactura['totales']['total'] ?? 0);

                                    $resumenSecciones = [];

                                    foreach ($prefactura['secciones'] ?? [] as $seccion) {
                                        if (!is_array($seccion)) {
                                            continue;
                                        }

                                        $key = strtolower(trim((string) ($seccion['key'] ?? '')));
                                        $titulo = strtoupper(trim((string) ($seccion['titulo'] ?? '')));
                                        $totalSeccion = $this->aNumero($seccion['total'] ?? null);
                                        $garantiasEnEstaSeccion = 0;
                                        $sumaItems = 0;

                                        if (isset($seccion['items']) && is_array($seccion['items'])) {
                                            foreach ($seccion['items'] as $item) {
                                                $desc = strtoupper($item['descripcion'] ?? '');
                                                $pesos = $this->aNumero($item['pesos'] ?? $item['importe'] ?? $item['total'] ?? 0);
                                                $sumaItems += $pesos;
                                                $todasLasDescripciones .= $desc . ' ';

                                                if ((str_contains($desc, 'GARANTIA') || str_contains($desc, 'GARANTÍA')) && !str_contains($desc, 'RECUPERACION')) {
                                                    $garantiasEnEstaSeccion += $pesos;
                                                }
                                            }
                                        }

                                        // Si la sección no trae total, lo reconstruimos con la suma de sus items
                                        if ($totalSeccion <= 0 && $sumaItems > 0) {
                                            $totalSeccion = $sumaItems;
                                        }

                                        $garantiasPref += $garantiasEnEstaSeccion;
                                        $totalEfectivo = max(0, $totalSeccion - $garantiasEnEstaSeccion);
                                        $clienteEvaluar = strtoupper(!empty($clientePrefactura) ? $clientePrefactura : ($resultados['cliente_detectado'] ?? ''));
                                        $esAlmacenadoras = str_contains($clienteEvaluar, 'ALMACENADORA');

                                        $esHonorarios = $key === 'honorarios' || str_contains($titulo, 'HONORARIO');
                                        $esNaviera = $key === 'muestra' || str_contains($titulo, 'MUESTRA')
                                                  || $key === 'naviera' || str_contains($titulo, 'NAVIERA')
                                                  || $key === 'desglose_naviera';

                                        $clasificacion = 'ignorado';

                                        if ($esHonorarios) {
                                            $clasificacion = 'honorarios';
                                        } elseif ($this->esSeccionImpuestos($key, $titulo)) {
                                            $impuestosPref += $totalEfectivo;
                                            $clasificacion = 'impuestos';
                                        } elseif ($esNaviera) {
                                            $navieraPref += $totalEfectivo;
                                            $clasificacion = 'naviera';
                                        } elseif (!$esAlmacenadoras) {
                                            $anticipoPref += $totalEfectivo;
                                            $clasificacion = 'anticipo';
                                        }

                                        $resumenSecciones[] = [
                                            'key'           => $key,
                                            'titulo'        => $titulo,
                                            'total_raw'     => $seccion['total'] ?? null,
                                            'total_usado'   => $totalEfectivo,
                                            'clasificacion' => $clasificacion,
                                        ];
                                    }

                                    // [LOG TEMPORAL] Muestra cómo se clasificó cada sección
                                    Log::info('[ZLO] Secciones prefactura', [
                                        'idOp'      => $idOp,
                                        'secciones' => $resumenSecciones,
                                    ]);
                                }

                                $clienteEvaluar = strtoupper(!empty($clientePrefactura) ? $clientePrefactura : ($resultados['cliente_detectado'] ?? ''));

                                // [FIX 4] El ajuste de redondeo de G Y S se SUMA al anticipo en lugar de reemplazarlo
                                if (str_contains($clienteEvaluar, 'G Y S') || str_contains($clienteEvaluar, 'GYS')) {
                                    $mod = fmod($totalPrefactura, 100);
                                    $ajusteRedondeo = ($mod < 10) ? -$mod : (100 - $mod);
                                    $totalPrefactura += $ajusteRedondeo;
                                    $anticipoPref += $ajusteRedondeo;
                                }

                                if (str_contains($clienteEvaluar, 'COPSAYS') || str_contains($clienteEvaluar, 'ACUMEN') || str_contains($clienteEvaluar, 'MAYOUT')) {
                                    if ($this->existeEnTransito($terminosParaTransito)) {
                                        // 1. Corregir el error de la API (Mueve el dinero de Impuestos al Anticipo)
                                        if ($impuestosPref > 0) {
                                            $anticipoPref += $impuestosPref;
                                            $impuestosPref = 0;
                                        }

                                        // 2. Garantía Fija basada en Naviera
                                        $textoNaviera = ($impo && !empty($impo->viaje) ? strtoupper($impo->viaje) : '') . ' ' . $todasLasDescripciones;
                                        $tc = 18.50;
                                        $nuevaGarantia = null;

                                        if (str_contains($textoNaviera, 'CMA')) {
                                            $nuevaGarantia = 66000;
                                        } elseif (str_contains($textoNaviera, 'COSCO')) {
                                            $nuevaGarantia = 25000;
                                        } elseif (str_contains($textoNaviera, 'EVERGREEN')) {
                                            $nuevaGarantia = 21000;
                                        } elseif (str_contains($textoNaviera, 'HAPAG')) {
                                            $nuevaGarantia = 25000;
                                        } elseif (str_contains($textoNaviera, 'MAERSK')) {
                                            $nuevaGarantia = 1000 * $tc;
                                        } elseif (str_contains($textoNaviera, 'MSC')) {
                                            $nuevaGarantia = 2000 * $tc;
                                        } elseif (str_contains($textoNaviera, 'NORTON')) {
                                            $nuevaGarantia = 1000 * $tc;
                                        } elseif (str_contains($textoNaviera, 'ONE')) {
                                            $nuevaGarantia = 1000 * $tc;
                                        } elseif (str_contains($textoNaviera, 'PIL')) {
                                            $nuevaGarantia = 1000 * $tc;
                                        } elseif (str_contains($textoNaviera, 'WAN')) {
                                            $nuevaGarantia = 30000;
                                        } elseif (str_contains($textoNaviera, 'ALTAMARITIMA')) {
                                            $nuevaGarantia = 50000;
                                        }

                                        // Sobrescribimos el valor de la Garantía
                                        if ($nuevaGarantia !== null) {
                                            $garantiasPref = $nuevaGarantia;
                                        }
                                    }
                                }

                                // Sumatoria final para enviar al frontend
                                $apiImpuestos += $impuestosPref;
                                $apiGarantias += $garantiasPref;
                                $apiNaviera += $navieraPref;
                                $apiAnticipo += $anticipoPref;
                            }
                        }

                        if ($quiereCFDI) {
                            $archivos = [];
                            $urlApi = "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idOp}/get-files-momentaneo";
                            $respOp = Http::withoutVerifying()->timeout(10)->get($urlApi);
                            if ($respOp->successful() && is_array($respOp->json())) {
                                $archivos = array_merge($archivos, $respOp->json());
                            }

                            if (!empty($idPadre)) {
                                $urlApiPadre = "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idPadre}/get-files-momentaneo";
                                $respPadre = Http::withoutVerifying()->timeout(10)->get($urlApiPadre);
                                if ($respPadre->successful() && is_array($respPadre->json())) {
                                    $archivos = array_merge($archivos, $respPadre->json());
                                }
                            }

                            if (!empty($archivos)) {
                                $candidatosAlta = [];
                                $candidatosBaja = [];

                                foreach ($archivos as $archivo) {
                                    $ext = strtolower(pathinfo($archivo['name'] ?? '', PATHINFO_EXTENSION));
                                    if ($ext === 'xml') {
                                        $nombreMayus = strtoupper($archivo['name'] ?? '');
                                        $tipoPivot = strtolower($archivo['pivot']['type'] ?? '');

                                        $esTipoSC = in_array($tipoPivot, ['sc', 'honorarios-sc', 'exportacion-sc', 'sc-expo', 'fac-expo', 'factura-sc']);
                                        $esNombreSC = (!empty($folioFacturaZlo) && str_contains($nombreMayus, $folioFacturaZlo)) || (!empty($pedimentoBusqueda) && str_contains($nombreMayus, $pedimentoBusqueda));

                                        if ($esNombreSC) {
                                            $candidatosAlta[] = $archivo;
                                        } elseif ($esTipoSC) {
                                            $candidatosBaja[] = $archivo;
                                        }
                                    }
                                }

                                $candidatos = array_merge($candidatosAlta, $candidatosBaja);
                                if (empty($candidatos)) {
                                    $candidatos = array_filter($archivos, function ($a) {
                                        return strtolower(pathinfo($a['name'] ?? '', PATHINFO_EXTENSION)) === 'xml';
                                    });
                                }

                                $honorariosXmlBlock = 0;
                                $folioXmlBlock = null;
                                $metodoXmlBlock = null;

                                // Solo se acepta el XML de la factura de la agencia:
                                // 1) si la referencia trae folio (ZLO6748), el Folio del XML debe ser ese;
                                // 2) si no trae folio, la Serie del XML debe ser de Manzanillo (ZLO...).
                                // Así se descartan XML de proveedores (naviera, flete, etc.) que traen el pedimento en el nombre.
                                $respaldoXml = null;
                                // XML de honorarios de la agencia con otro folio (p. ej. el Sheet dice ZLO8057 y la factura es ZLO8027)
                                $xmlAgenciaOtroFolio = null;
                                $archivoAgenciaOtroFolio = '';

                                foreach ($candidatos as $archivo) {
                                    $urlCandidate = $archivo['url']['normal'] ?? null;
                                    if (!$urlCandidate) {
                                        continue;
                                    }

                                    $resXml = $this->extraerHonorariosAgenciaXML($urlCandidate, $folioFacturaZlo, $sucursalBuscada);
                                    if (($resXml['honorarios'] ?? 0) <= 0) {
                                        continue;
                                    }

                                    $folioDelXml = ltrim(preg_replace('/[^0-9]/', '', (string) ($resXml['folio'] ?? '')), '0');
                                    $serieDelXml = strtoupper((string) ($resXml['serie'] ?? ''));
                                    $esSerieZlo = $serieDelXml !== '' && (str_starts_with($serieDelXml, 'ZLO') || str_starts_with($serieDelXml, 'MANZ'));

                                    // Factura de la agencia: archivo de honorarios (SC), serie ZLO o nombre ZLO####.xml.
                                    // Los XML de proveedores (tipo PROVEEDORES: SSA, navieras, fletes) nunca cuentan.
                                    $tipoPivotXml = strtolower($archivo['pivot']['type'] ?? '');
                                    $nombreXml = strtoupper($archivo['name'] ?? '');
                                    $esXmlAgencia = in_array($tipoPivotXml, ['sc', 'honorarios-sc', 'factura-sc', 'exportacion-sc', 'sc-expo', 'fac-expo'], true)
                                        || $esSerieZlo
                                        || preg_match('/^ZLO\d+/', $nombreXml) === 1;

                                    if ($folioFacturaZlo !== '') {
                                        if ($folioDelXml === $folioFacturaZlo) {
                                            $respaldoXml = $resXml;
                                            break;
                                        }

                                        // Folio distinto al del Sheet: se guarda por si no aparece el exacto
                                        if ($esXmlAgencia && $xmlAgenciaOtroFolio === null) {
                                            $xmlAgenciaOtroFolio = $resXml;
                                            $archivoAgenciaOtroFolio = $archivo['name'] ?? '';
                                            continue;
                                        }

                                        Log::info('[ZLO CFDI] XML descartado: el folio no coincide con la referencia', [
                                            'archivo'     => $archivo['name'] ?? '',
                                            'folio_xml'   => $resXml['folio'] ?? null,
                                            'serie_xml'   => $serieDelXml,
                                            'folio_ref'   => $folioFacturaZlo,
                                        ]);
                                        continue;
                                    }

                                    if ($esSerieZlo || $esXmlAgencia) {
                                        $respaldoXml = $resXml;
                                        break;
                                    }

                                    Log::info('[ZLO CFDI] XML descartado: no es la factura de la agencia', [
                                        'archivo'   => $archivo['name'] ?? '',
                                        'folio_xml' => $resXml['folio'] ?? null,
                                        'serie_xml' => $serieDelXml,
                                    ]);
                                }

                                // No hubo XML con el folio del Sheet: se usa la factura de la agencia que sí está en la operación
                                if (!$respaldoXml && $xmlAgenciaOtroFolio) {
                                    Log::warning('[ZLO CFDI] El folio del Sheet no coincide con la factura de la operación; se usa la del XML', [
                                        'idOp'        => $idOp,
                                        'archivo'     => $archivoAgenciaOtroFolio,
                                        'folio_sheet' => $folioFacturaZlo,
                                        'folio_xml'   => $xmlAgenciaOtroFolio['folio'] ?? null,
                                    ]);
                                    $respaldoXml = $xmlAgenciaOtroFolio;
                                }

                                if ($respaldoXml) {
                                    $resXml = $respaldoXml;
                                    $honorariosXmlBlock = (float) $resXml['honorarios'];
                                    $folioXmlBlock = $resXml['folio'];
                                    $metodoXmlBlock = strtoupper((string) ($resXml['metodo_pago'] ?? ''));
                                }

                                if ($honorariosXmlBlock > 0) {
                                    $resultados['honorarios'] += $honorariosXmlBlock;
                                    $op_honorariosXML += $honorariosXmlBlock;
                                }
                                if ($folioXmlBlock) {
                                    $folioXmlOperacion = $folioXmlBlock;
                                }

                                // El método de pago sale del XML; si alguna factura es PPD, el ingreso es PPD
                                if (in_array($metodoXmlBlock, ['PPD', 'PUE'], true) && $resultados['metodo_pago'] !== 'PPD') {
                                    $resultados['metodo_pago'] = $metodoXmlBlock;
                                }

                                // [LOG] Por qué no se tomó el XML (honorarios en 0 → queda PUE)
                                if ($honorariosXmlBlock <= 0) {
                                    Log::info('[ZLO CFDI] No se obtuvieron honorarios del XML', [
                                        'idOp'        => $idOp,
                                        'idPadre'     => $idPadre,
                                        'folio_sheet' => $folioFacturaZlo,
                                        'pedimento'   => $pedimentoBusqueda,
                                        'candidatos'  => array_values(array_map(function ($a) {
                                            return ($a['name'] ?? '') . ' [' . ($a['pivot']['type'] ?? '') . ']';
                                        }, $candidatos)),
                                        'ultimo_xml'  => $resXml['debug'] ?? null,
                                    ]);
                                }
                            } else {
                                Log::info('[ZLO CFDI] La operación no tiene archivos', ['idOp' => $idOp, 'idPadre' => $idPadre]);
                            }
                        
                        }

                        $op_gpc = $anticipoPref + $garantiasPref + $navieraPref + $impuestosPref;
                        $op_cfdi = $op_honorariosXML;

                        $folioLimpio = '';
                        if (!empty($folioXmlOperacion)) {
                            $folioLimpio = preg_replace('/[^0-9]/', '', $folioXmlOperacion);
                        }
                        if ($folioLimpio === '' && !empty($folioFacturaZlo)) {
                            $folioLimpio = $folioFacturaZlo;
                        }
                        if ($folioLimpio === '' && !empty($folioPref)) {
                            $folioLimpio = preg_replace('/[^0-9]/', '', $folioPref);
                            Log::info('[ZLO] Se usó el folio de la prefactura como folio de la factura', [
                                'idOp'  => $idOp,
                                'folio' => $folioLimpio,
                            ]);
                        }

                        // Un solo folio por operación en folio_sc
                        if ($folioLimpio !== '') {
                            $resultados['folio_sc'][] = $folioLimpio;
                        }

                        Log::info('[ZLO] Folio elegido', [
                            'pedimentoReal' => $pedimentoReal,
                            'idOp'          => $idOp,
                            'xml'           => $folioXmlOperacion,
                            'referencia'    => $folioFacturaZlo,
                            'prefactura'    => $folioPref,
                            'final'         => $folioLimpio,
                            'metodo_pago'   => $resultados['metodo_pago'],
                        ]);

                        $resultados['operaciones'][] = [
                            'id'               => $idOp,
                            'type'             => $opType,
                            'folio'            => $folioLimpio,
                            'folio_factura'    => $this->normalizarFolioFactura($folioLimpio) ?: null,
                            'pedimento'        => $pedimentoBusqueda,
                            'monto_cfdi'       => round($op_cfdi, 2),
                            'monto_gpc'        => round($op_gpc, 2),
                            'anticipo'         => round($anticipoPref, 2),
                            'impuestos'        => round($impuestosPref, 2),
                            'garantias'        => round($garantiasPref, 2),
                            'desglose_naviera' => round($navieraPref, 2),
                        ];
                    }
                }

                if (!$encontroAlgo) {
                    return response()->json(['error' => 'No se encontró información en el Google Sheet ni en el Sistema Intactics.'], 404);
                }

                $resultados['impuestos'] = $apiImpuestos > 0 ? $apiImpuestos : $excelImpuestos;
                $resultados['anticipo']  = $apiAnticipo > 0 ? $apiAnticipo : $excelAnticipo;

                // [FIX 4] Se conservan los honorarios extraídos del XML; el Excel solo es respaldo
                $resultados['honorarios'] = $resultados['honorarios'] > 0 ? $resultados['honorarios'] : $excelHonorarios;

                $resultados['garantias'] = $apiGarantias;
                $resultados['desglose_naviera'] = $apiNaviera;

                $nombreClienteFinal = strtoupper($resultados['cliente_detectado'] ?? '');

                if (str_contains($nombreClienteFinal, 'ALMACENADORA')) {
                    $resultados['anticipo'] = 0;
                }

                $esClienteTransito = str_contains($nombreClienteFinal, 'COPSAYS')
                                  || str_contains($nombreClienteFinal, 'ACUMEN')
                                  || str_contains($nombreClienteFinal, 'MAYOUT');

                if ($esClienteTransito && $apiImpuestos == 0 && $resultados['impuestos'] > 0) {
                    if ($this->existeEnTransito($terminosParaTransito)) {
                        $resultados['anticipo'] += $resultados['impuestos'];
                        $resultados['impuestos'] = 0;
                    }
                }

                if ($quiereNotaCargo) {
                    $fleteAlman = $this->extraerFleteAlman($terminosParaTransito);
                    if ($fleteAlman > 0) {
                        $resultados['flete'] += $fleteAlman;
                    }
                }

                $montoGarantias = floatval($resultados['garantias'] ?? 0);
                $montoNaviera = floatval($resultados['desglose_naviera'] ?? 0);
                $montoImpuestos = floatval($resultados['impuestos'] ?? 0);

                if ($montoGarantias > 0 || $montoNaviera > 0 || $montoImpuestos > 0) {
                    $resultados['flete'] = 0;
                }

                // [FIX 4] Deduplicamos por tipo + id de operación (antes era por folio y se perdían operaciones con folio vacío)
                $resultados['operaciones'] = collect($resultados['operaciones'])->unique(function ($op) {
                    return $op['type'] . '-' . $op['id'];
                })->values()->all();

                $resultados['folio_sc'] = implode(', ', array_unique(array_filter((array) $resultados['folio_sc'])));
                $resultados['pedimento_detectado'] = implode(', ', array_unique((array) $resultados['pedimento_detectado']));

                $llavesNumericas = ['honorarios', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc', 'anticipo', 'garantias', 'desglose_naviera'];
                foreach ($llavesNumericas as $key) {
                    if (isset($resultados[$key])) {
                        if ($key === 'flete' && $resultados[$key] == 0) {
                            $resultados[$key] = 0.00;
                        } else {
                            $resultados[$key] = round($resultados[$key], 2);
                        }
                    }
                }

                // Facturas de honorarios y notas de cargo: lo facturado, lo pagado antes y lo pendiente
                $this->adjuntarFacturasHonorarios($resultados, $sucursalBuscada, $request->input('ingreso_id'));

                // [LOG TEMPORAL]
                Log::info('[ZLO] Resultado final', [
                    'impuestos'        => $resultados['impuestos'],
                    'anticipo'         => $resultados['anticipo'],
                    'garantias'        => $resultados['garantias'],
                    'desglose_naviera' => $resultados['desglose_naviera'],
                    'honorarios'       => $resultados['honorarios'],
                    'operaciones'      => count($resultados['operaciones']),
                ]);

                return response()->json($resultados);
            }

            // ==============================================================
            // LÓGICA PARA SUCURSALES DISTINTAS A MANZANILLO
            // ==============================================================
            $bloques = [];
            $bloqueActual = [];

            while (($fila = fgetcsv($stream)) !== false) {
                if (count($fila) < 4) {
                    continue;
                }
                $concepto = strtoupper(trim($fila[3] ?? ''));
                if (str_contains($concepto, 'IMPUEST') && !empty($bloqueActual)) {
                    $bloques[] = $bloqueActual;
                    $bloqueActual = [];
                }
                $bloqueActual[] = $fila;
            }
            if (!empty($bloqueActual)) {
                $bloques[] = $bloqueActual;
            }
            fclose($stream);

            // Solo se busca en las columnas que identifican la operación:
            // C = Pedimento, I = Factura SC. Las facturas de proveedores (columna F)
            // y demás columnas se ignoran para no mezclar bloques de otros clientes.
            $colPedimentoSheet = 2; // Columna C
            $colFacturaSC      = 8; // Columna I

            $bloquesEncontrados = [];
            $pedimentoRespaldo = []; // pedimento con que se encontró cada bloque por el respaldo

            foreach ($bloques as $bloque) {
                foreach ($bloque as $fila) {
                    $celdaPedimento = $fila[$colPedimentoSheet] ?? '';
                    $celdaFacturaSC = $fila[$colFacturaSC] ?? '';

                    foreach ($terminosBuscados as $termino) {
                        if ($this->celdaCoincide($celdaFacturaSC, $termino) || $this->celdaCoincide($celdaPedimento, $termino)) {
                            $bloquesEncontrados[] = $bloque;
                            continue 3; // siguiente bloque
                        }
                    }
                }
            }

            // Respaldo: pedimentos de 7 dígitos que en el Sheet están en otra columna.
            // Los folios cortos NO entran aquí, para no confundirlos con facturas de proveedores.
            if (empty($bloquesEncontrados)) {
                $pedimentosBuscados = array_values(array_filter($terminosBuscados, function ($t) {
                    return preg_match('/^\d{7}$/', trim((string) $t)) === 1;
                }));

                if (!empty($pedimentosBuscados)) {
                    foreach ($bloques as $bloque) {
                        foreach ($bloque as $fila) {
                            foreach ($fila as $celda) {
                                foreach ($pedimentosBuscados as $ped) {
                                    if ($this->celdaCoincide($celda, $ped)) {
                                        $bloquesEncontrados[] = $bloque;
                                        $pedimentoRespaldo[count($bloquesEncontrados) - 1] = $ped;
                                        continue 4; // siguiente bloque
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Pedimentos que no están en el Sheet pero sí en el sistema: se agregan como bloque vacío
            // para buscar la operación en la base de datos y los honorarios en el XML (endpoint de archivos).
            // Los conceptos de la nota de cargo (impuestos, maniobras…) solo existen en el Sheet y quedan en 0.
            $pedimentosSinSheet = [];
            foreach ($terminosBuscados as $termino) {
                $pedimentoTermino = $this->pedimentoDeTermino($termino);
                if ($pedimentoTermino === '') {
                    continue;
                }
                $yaEncontrado = false;
                foreach ($bloquesEncontrados as $bloqueRevisado) {
                    foreach ($bloqueRevisado as $filaRevisada) {
                        foreach ($filaRevisada as $celdaRevisada) {
                            if ($this->celdaCoincide($celdaRevisada, $pedimentoTermino)) {
                                $yaEncontrado = true;
                                break 3;
                            }
                        }
                    }
                }
                if ($yaEncontrado || in_array($pedimentoTermino, $pedimentosSinSheet, true)) {
                    continue;
                }
                $existeEnSistema = DB::table('pedimiento')->where('num_pedimiento', 'LIKE', "%{$pedimentoTermino}%")->exists();
                if (!$existeEnSistema) {
                    continue;
                }
                // Columnas: A, B cliente, C pedimento, D concepto, E proveedor, F factura, G monto, H, I factura SC
                $bloquesEncontrados[] = [['', '', $pedimentoTermino, 'SIN SHEET', '', '', '0', '', '']];
                $pedimentoRespaldo[count($bloquesEncontrados) - 1] = $pedimentoTermino;
                $pedimentosSinSheet[] = $pedimentoTermino;
            }
            if (!empty($pedimentosSinSheet)) {
                Log::info('[buscarEnSheet] Pedimentos que no están en el Sheet; se buscan en el sistema', [
                    'sucursal'   => $sucursalBuscada,
                    'pedimentos' => $pedimentosSinSheet,
                ]);
            }

            if (empty($bloquesEncontrados)) {
                $apariciones = [];
                foreach ($bloques as $bloque) {
                    foreach ($bloque as $fila) {
                        foreach ($fila as $idxCol => $celda) {
                            foreach ($terminosBuscados as $termino) {
                                if ($termino !== '' && str_contains(strtoupper((string) $celda), strtoupper($termino))) {
                                    $apariciones[] = ['columna' => $idxCol, 'celda' => $celda, 'cliente' => $fila[1] ?? ''];
                                }
                            }
                        }
                    }
                }
                Log::info('[buscarEnSheet] Sin bloques', [
                    'sucursal'    => $sucursalBuscada,
                    'terminos'    => $terminosBuscados,
                    'apariciones' => array_slice($apariciones, 0, 20),
                ]);

                return response()->json(['error' => 'No se encontró información para los folios ingresados.'], 404);
            }

            $clienteMaestro = '';
            foreach ($bloquesEncontrados as $idx => $bloqueFinal) {
                $clienteActual = strtoupper(trim($bloqueFinal[0][1] ?? ''));
                if ($idx === 0) {
                    $clienteMaestro = $clienteActual;
                } else {
                    if ($clienteMaestro !== $clienteActual && !empty($clienteActual)) {
                        return response()->json([
                            'error' => "Los folios pertenecen a clientes diferentes ({$clienteMaestro} vs {$clienteActual})."
                        ], 400);
                    }
                }
            }

            $resultados = [
                'honorarios' => 0,
                'impuestos' => 0,
                'eci' => 0,
                'maniobras' => 0,
                'flete' => 0,
                'muestras' => 0,
                'llc' => 0,
                'llc_usd' => 0,
                'anticipo' => 0,
                'garantias' => 0,
                'desglose_naviera' => 0,
                'proveedor_maniobras' => null,
                'factura_maniobras' => null,
                'detalle_maniobras' => [],
                'proveedor_flete' => null,
                'factura_flete' => null,
                'proveedor_muestras' => null,
                'factura_muestras' => null,
                'proveedor_llc' => null,
                'factura_llc' => null,
                'folio_sc' => [],
                'operacion_id' => null,
                'operation_type' => null,
                'pedimento_detectado' => [],
                'operaciones' => [],
                'metodo_pago' => null,
                // Conceptos con estatus PAGO DIRECTO / HONORARIOS en el Sheet: no suman, solo van a Pagos a proveedores
                'pagos_directos' => [],
                // Pedimentos que no están en el Sheet (solo se obtuvieron los honorarios del XML)
                'sin_sheet' => $pedimentosSinSheet
            ];

            foreach ($bloquesEncontrados as $idxBloque => $bloqueFinal) {

                // Folio de la columna I: el primero no vacío del bloque (puede no estar en el primer renglón)
                $folioFacturaEnSheet = '';
                foreach ($bloqueFinal as $filaFolio) {
                    $valorFolio = trim($filaFolio[$colFacturaSC] ?? '');
                    if ($valorFolio !== '' && !str_contains($valorFolio, '$')) {
                        $folioFacturaEnSheet = $valorFolio;
                        break;
                    }
                }

                $pedimentoReal = '';
                foreach ($bloqueFinal as $fila) {
                    $colPedimento = strtoupper(trim($fila[2] ?? ''));
                    $colRefProv = strtoupper(trim($fila[5] ?? ''));

                    $candidato = !empty($colPedimento) ? $colPedimento : (is_numeric($colRefProv) ? $colRefProv : '');

                    if (!empty($candidato)) {
                        // Cortamos todo lo que esté después de la primera diagonal
                        if (str_contains($candidato, '/')) {
                            $candidato = trim(explode('/', $candidato)[0]);
                        }
                        $pedimentoReal = $candidato; // ¡Pedimento puro rescatado!
                        break;
                    }
                }

                // Si el bloque se encontró por el respaldo y la columna C está vacía, se usa el pedimento buscado
                if (empty($pedimentoReal) && !empty($pedimentoRespaldo[$idxBloque])) {
                    $pedimentoReal = $pedimentoRespaldo[$idxBloque];
                }

                if (!empty($pedimentoReal)) {
                    $resultados['pedimento_detectado'][] = $pedimentoReal;
                }

                if (!empty($folioFacturaEnSheet)) {
                    $resultados['folio_sc'][] = $folioFacturaEnSheet;
                }

                $impo = null;
                $expo = null;

                if (!empty($pedimentoReal)) {
                    $terminosSucursal = [];
                    if (str_contains($ciudadBase, 'LAREDO')) {
                        $terminosSucursal = ['LAREDO', 'NL', 'NUEVO LAREDO', 'NLD', 'LRD'];
                    } elseif (str_contains($ciudadBase, 'NOGALES')) {
                        $terminosSucursal = ['NOGALES', 'NOG'];
                    } elseif (str_contains($ciudadBase, 'TIJUANA')) {
                        $terminosSucursal = ['TIJUANA', 'TIJ'];
                    } elseif (str_contains($ciudadBase, 'MEXICALI')) {
                        $terminosSucursal = ['MEXICALI', 'MXL'];
                    } else {
                        $terminosSucursal = [$ciudadBase];
                    }

                    // Descargamos TODAS las importaciones y exportaciones relacionadas al pedimento
                    $imposCandidatas = DB::table('operaciones_importacion')
                        ->join('pedimiento', 'operaciones_importacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
                        ->where('pedimiento.num_pedimiento', 'LIKE', "%{$pedimentoReal}%")
                        ->select('operaciones_importacion.*')
                        ->orderBy('operaciones_importacion.id_importacion', 'desc')
                        ->get();

                    $exposCandidatas = DB::table('operaciones_exportacion')
                        ->join('pedimiento', 'operaciones_exportacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
                        ->where('pedimiento.num_pedimiento', 'LIKE', "%{$pedimentoReal}%")
                        ->select('operaciones_exportacion.*')
                        ->orderBy('operaciones_exportacion.id_exportacion', 'desc')
                        ->get();

                    // Solo se toma una operación de la sucursal buscada (por id de sucursal o por texto)
                    if ($esExpoSucursal) {
                        // Sucursales EXPO: primero exportación, si no hay, importación
                        $expo = $this->elegirOperacionDeSucursal($exposCandidatas, $ciudadBase, $terminosSucursal);
                        if (!$expo) {
                            $impo = $this->elegirOperacionDeSucursal($imposCandidatas, $ciudadBase, $terminosSucursal);
                        }
                    } else {
                        // Sucursales IMPO: primero importación, si no hay, exportación
                        $impo = $this->elegirOperacionDeSucursal($imposCandidatas, $ciudadBase, $terminosSucursal);
                        if (!$impo) {
                            $expo = $this->elegirOperacionDeSucursal($exposCandidatas, $ciudadBase, $terminosSucursal);
                        }
                    }
                }

                $idOp = null;
                $tipoApi = null;
                $idPadre = null;
                $opType = null;

                if ($impo) {
                    $idOp = $impo->id_importacion;
                    $tipoApi = 'importaciones';
                    $idPadre = $impo->parent ?? null;
                    $opType = 'App\Models\OperacionImportacion';
                } elseif ($expo) {
                    $idOp = $expo->id_exportacion;
                    $tipoApi = 'exportaciones';
                    $idPadre = $expo->parent ?? null;
                    $opType = 'App\Models\OperacionExportacion';
                }

                $op_honorarios = 0;
                $op_impuestos = 0;
                $op_eci = 0;
                $op_maniobras = 0;
                $op_flete = 0;
                $op_muestras = 0;
                $op_llc = 0;
                $op_llc_usd = 0;

                $op_prov_maniobras = null;
                $op_fac_maniobras = null;
                $op_detalle_maniobras = [];
                $op_prov_flete = null;
                $op_fac_flete = null;
                $op_prov_muestras = null;
                $op_fac_muestras = null;
                $op_prov_llc = null;
                $op_fac_llc = null;
                $resXml = null;
                $folioXmlOperacion = null;
                $op_pagos_directos = [];
                $op_pd_por_clave = [];   // monto de pago directo / honorarios por concepto (no suma al GPC)
                $op_pd_estatus = [];     // estatus de pago directo por concepto

                // Honorarios según el Sheet: respaldo si no se encuentra el XML de la factura
                $op_honorariosSheet = 0;
                foreach ($bloqueFinal as $filaHon) {
                    $conceptoHon = strtoupper(trim($filaHon[3] ?? ''));
                    if (str_contains($conceptoHon, 'HONORARIO')) {
                        $op_honorariosSheet += (float) filter_var($filaHon[6] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                    }
                }

                if ($quiereNotaCargo) {
                    $clientesDesgloseNL = ['CENTRO ABARROTERO DEL BAJIO', 'ALMACENADORA Y MAQUILAS', 'ALMACENADORAS Y MAQUILA', 'ALMACENADORAS Y MAQUILAS', 'SURTIDORA DEL BAJIO'];

                    $esLaredo = str_contains($sucursalBuscada, 'LAREDO');
                    $aplicaDesgloseManiobras = $esLaredo && in_array($clienteMaestro, $clientesDesgloseNL);

                    foreach ($bloqueFinal as $fila) {
                        $concepto = strtoupper(trim($fila[3] ?? ''));
                        $proveedor = trim($fila[4] ?? '');
                        $factura   = trim($fila[5] ?? '');
                        $montoLimpio = (float) filter_var($fila[6] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);

                        // Columna J (ESTATUS): PAGO DIRECTO / HONORARIOS se queda en su renglón (concepto, proveedor,
                        // factura, monto y estatus) pero NO suma al GPC ni a los totales del ingreso.
                        $estatusSheet = $this->estatusPagoDirecto($fila[9] ?? '');
                        $esPagoDirecto = $estatusSheet !== null && $concepto !== '' && !str_contains($concepto, 'HONORARIO') && $montoLimpio != 0;
                        $claveConcepto = null;

                        $esManiobra = false;
                        if ($aplicaDesgloseManiobras) {
                            if (str_contains($concepto, 'MANIOBRAS') || str_contains($concepto, 'FERROVIARIA') || str_contains($concepto, 'FUMIGACI')) {
                                $esManiobra = true;
                            }
                        } else {
                            if (str_contains($concepto, 'MANIOBRAS')) {
                                $esManiobra = true;
                            }
                        }

                        if (str_contains($concepto, 'HONORARIO')) {
                            // Los honorarios se calculan aparte: XML primero y, si no hay, el Sheet
                        } elseif (str_contains($concepto, 'IMPUEST')) {
                            $resultados['impuestos'] += $montoLimpio;
                            $op_impuestos += $montoLimpio;
                            $claveConcepto = 'impuestos';
                        } elseif (str_contains($concepto, 'ECI')) {
                            $resultados['eci'] += $montoLimpio;
                            $op_eci += $montoLimpio;
                            $claveConcepto = 'eci';
                        } elseif ($esManiobra) {
                            $resultados['maniobras'] += $montoLimpio;
                            $op_maniobras += $montoLimpio;
                            if (!empty($proveedor)) {
                                $resultados['proveedor_maniobras'] = $proveedor;
                                $op_prov_maniobras = $proveedor;
                            }
                            if (!empty($factura)) {
                                $resultados['factura_maniobras'] = $factura;
                                $op_fac_maniobras = $factura;
                            }
                            $claveConcepto = 'maniobras';
                            $lineaManiobra = [
                                'concepto'  => $concepto,          // FERROVIARIAS, FERROVIARIAS 2, FUMIGACION, MANIOBRAS...
                                'proveedor' => $proveedor ?: null,
                                'factura'   => $factura ?: null,
                                'monto'     => round($montoLimpio, 2),
                                'estatus'   => $esPagoDirecto ? $estatusSheet : null,
                            ];
                            $op_detalle_maniobras[] = $lineaManiobra;
                            $resultados['detalle_maniobras'][] = $lineaManiobra;
                        } elseif (str_contains($concepto, 'FLETE')) {
                            $resultados['flete'] += $montoLimpio;
                            $op_flete += $montoLimpio;
                            $claveConcepto = 'flete';
                            if (!empty($proveedor)) {
                                $resultados['proveedor_flete'] = $proveedor;
                                $op_prov_flete = $proveedor;
                            }
                            if (!empty($factura)) {
                                $resultados['factura_flete'] = $factura;
                                $op_fac_flete = $factura;
                            }
                        } elseif (str_contains($concepto, 'MUESTRA')) {
                            $resultados['muestras'] += $montoLimpio;
                            $op_muestras += $montoLimpio;
                            $claveConcepto = 'muestras';
                            if (!empty($proveedor)) {
                                $resultados['proveedor_muestras'] = $proveedor;
                                $op_prov_muestras = $proveedor;
                            }
                            if (!empty($factura)) {
                                $resultados['factura_muestras'] = $factura;
                                $op_fac_muestras = $factura;
                            }
                        } elseif (str_contains($concepto, 'LLC')) {
                            $resultados['llc'] += $montoLimpio;
                            $op_llc += $montoLimpio;
                            $claveConcepto = 'llc';

                            $montoLlcUsd = (float) filter_var(str_replace(['$', ','], '', trim($fila[10] ?? '0')), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                            $resultados['llc_usd'] += $montoLlcUsd;
                            $op_llc_usd += $montoLlcUsd;

                            if (!empty($proveedor)) {
                                $resultados['proveedor_llc'] = $proveedor;
                                $op_prov_llc = $proveedor;
                            }
                            if (!empty($factura)) {
                                $resultados['factura_llc'] = $factura;
                                $op_fac_llc = $factura;
                            }
                        }

                        // Pago directo / honorarios: se registra para descontarlo del GPC
                        if ($esPagoDirecto && $claveConcepto !== null) {
                            $pagoDirecto = [
                                'clave'     => $claveConcepto,
                                'concepto'  => $concepto,
                                'proveedor' => $proveedor ?: null,
                                'factura'   => $factura ?: null,
                                'monto'     => round($montoLimpio, 2),
                                'estatus'   => $estatusSheet,
                            ];
                            $op_pagos_directos[] = $pagoDirecto;
                            $resultados['pagos_directos'][] = $pagoDirecto;
                            $op_pd_por_clave[$claveConcepto] = ($op_pd_por_clave[$claveConcepto] ?? 0) + $montoLimpio;
                            $op_pd_estatus[$claveConcepto] = $estatusSheet;
                        }
                    }
                }

                if ($quiereCFDI) {
                    if (!empty($folioFacturaEnSheet) || !empty($pedimentoReal)) {
                        $folioLimpio = preg_replace('/[^0-9]/', '', $folioFacturaEnSheet);

                        if ($idOp) {
                            $archivos = [];

                            $urlApi = "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idOp}/get-files-momentaneo";
                            $respOp = Http::withoutVerifying()->timeout(10)->get($urlApi);
                            if ($respOp->successful() && is_array($respOp->json())) {
                                $archivos = array_merge($archivos, $respOp->json());
                            }

                            if (!empty($idPadre)) {
                                $urlApiPadre = "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idPadre}/get-files-momentaneo";
                                $respPadre = Http::withoutVerifying()->timeout(10)->get($urlApiPadre);
                                if ($respPadre->successful() && is_array($respPadre->json())) {
                                    $archivos = array_merge($archivos, $respPadre->json());
                                }
                            }

                            if (!empty($archivos)) {
                                $candidatosAlta = [];
                                $candidatosBaja = [];

                                foreach ($archivos as $archivo) {
                                    $ext = strtolower(pathinfo($archivo['name'] ?? '', PATHINFO_EXTENSION));
                                    if ($ext === 'xml') {
                                        $nombreMayus = strtoupper($archivo['name'] ?? '');
                                        $tipoPivot = strtolower($archivo['pivot']['type'] ?? '');

                                        $esTipoSC = in_array($tipoPivot, ['sc', 'honorarios-sc', 'exportacion-sc', 'sc-expo', 'fac-expo', 'factura-sc']);
                                        $esNombreSC = (!empty($folioLimpio) && str_contains($nombreMayus, $folioLimpio)) || (!empty($pedimentoReal) && str_contains($nombreMayus, $pedimentoReal));

                                        if ($esNombreSC) {
                                            $candidatosAlta[] = $archivo;
                                        } elseif ($esTipoSC) {
                                            $candidatosBaja[] = $archivo;
                                        }
                                    }
                                }

                                $candidatos = array_merge($candidatosAlta, $candidatosBaja);
                                if (empty($candidatos)) {
                                    $candidatos = array_filter($archivos, function ($a) {
                                        return strtolower(pathinfo($a['name'] ?? '', PATHINFO_EXTENSION)) === 'xml';
                                    });
                                }

                                $honorariosXmlBlock = 0;
                                $folioXmlBlock = null;

                                foreach ($candidatos as $archivo) {
                                    $urlCandidate = $archivo['url']['normal'] ?? null;
                                    if ($urlCandidate) {
                                        $resXml = $this->extraerHonorariosAgenciaXML($urlCandidate, $folioLimpio, $sucursalBuscada);
                                        if ($resXml['honorarios'] > 0) {
                                            $honorariosXmlBlock = $resXml['honorarios'];
                                            $folioXmlBlock = $resXml['folio'];

                                            // El método de pago sale del XML; si alguna factura es PPD, el ingreso es PPD
                                            $metodoXmlBlock = strtoupper((string) ($resXml['metodo_pago'] ?? ''));
                                            if (in_array($metodoXmlBlock, ['PPD', 'PUE'], true) && $resultados['metodo_pago'] !== 'PPD') {
                                                $resultados['metodo_pago'] = $metodoXmlBlock;
                                            }
                                            break;
                                        }
                                    }
                                }

                                if ($honorariosXmlBlock > 0) {
                                    $resultados['honorarios'] += $honorariosXmlBlock;
                                    $op_honorarios += $honorariosXmlBlock;
                                }
                                if ($folioXmlBlock) {
                                    $resultados['folio_sc'][] = $folioXmlBlock;
                                    $folioXmlOperacion = $folioXmlBlock;
                                }

                                // [LOG] Por qué no se tomaron honorarios del XML
                                if ($honorariosXmlBlock <= 0) {
                                    Log::info('[CFDI] No se obtuvieron honorarios del XML', [
                                        'idOp'        => $idOp,
                                        'idPadre'     => $idPadre,
                                        'folio'       => $folioLimpio,
                                        'pedimento'   => $pedimentoReal,
                                        'xml_totales' => count(array_filter($archivos, fn($a) => strtolower(pathinfo($a['name'] ?? '', PATHINFO_EXTENSION)) === 'xml')),
                                        'candidatos'  => array_values(array_map(fn($a) => ($a['name'] ?? '') . ' [' . ($a['pivot']['type'] ?? '') . ']', $candidatos)),
                                        'ultimo_xml'  => $resXml['debug'] ?? null,
                                    ]);
                                }
                            } else {
                                Log::info('[CFDI] La operación no tiene archivos', ['idOp' => $idOp, 'idPadre' => $idPadre]);
                            }
                        }
                    }
                }

                // Honorarios de la operación: el XML tiene prioridad; si no se encontró, se usa el Sheet
                if ($op_honorarios <= 0 && $op_honorariosSheet > 0 && ($quiereCFDI || $quiereNotaCargo)) {
                    $op_honorarios = round($op_honorariosSheet, 2);
                    $resultados['honorarios'] += $op_honorarios;
                }

                // Folio para el control de pagos parciales: columna I → folio del XML → pedimento
                $folioControl = $this->normalizarFolioFactura($folioFacturaEnSheet);
                if ($folioControl === '' && !empty($folioXmlOperacion)) {
                    $folioControl = $this->normalizarFolioFactura($folioXmlOperacion);
                }
                if ($folioControl === '' && !empty($pedimentoReal)) {
                    // Últimos 7 dígitos (quita la patente si viene pegada: "3711-6000769" → "6000769")
                    $digitosPedimento = preg_replace('/\D/', '', $pedimentoReal);
                    if (strlen($digitosPedimento) >= 7) {
                        $folioControl = substr($digitosPedimento, -7);
                    }
                }

                // Se agrega aunque la operación no exista en el sistema, para conservar el folio
                if ($idOp || $folioControl !== '') {
                    $opType = $opType ?: 'GENERICO';

                    if ($isTransportacticsGlobal) {
                        $op_cfdi = $op_flete;
                        $op_gpc = 0;
                    } else {
                        $op_cfdi = $op_honorarios;
                        $op_gpc = $op_impuestos + $op_eci + $op_maniobras + $op_flete + $op_muestras + $op_llc;
                        // Pago directo / honorarios: aparece en su concepto pero no se cobra en la nota de cargo
                        $op_gpc -= array_sum($op_pd_por_clave);
                    }

                    // Estatus del concepto cuando todo su monto es pago directo / honorarios
                    $montosOp = [
                        'impuestos' => $op_impuestos, 'eci' => $op_eci, 'maniobras' => $op_maniobras,
                        'flete' => $op_flete, 'muestras' => $op_muestras, 'llc' => $op_llc,
                    ];
                    $op_estatus = [];
                    foreach ($op_pd_por_clave as $clavePd => $montoPd) {
                        if (abs(($montosOp[$clavePd] ?? 0) - $montoPd) < 0.01) {
                            $op_estatus['estatus_pago_' . $clavePd] = $op_pd_estatus[$clavePd];
                        }
                    }

                    // INYECTAR EL DESGLOSE DIRECTAMENTE EN LA OPERACIÓN PARA VUE
                    $resultados['operaciones'][] = [
                        'id'                  => $idOp,
                        'type'                => $opType,
                        'folio'               => $folioFacturaEnSheet !== '' ? $folioFacturaEnSheet : $folioControl,
                        'folio_factura'       => $folioControl !== '' ? $folioControl : null,
                        'pedimento'           => $pedimentoReal,
                        'monto_cfdi'          => round($op_cfdi, 2),
                        'monto_gpc'           => round($op_gpc, 2),

                        // Conceptos
                        'honorarios'          => round($op_honorarios, 2),
                        'impuestos'           => round($op_impuestos, 2),
                        'eci'                 => round($op_eci, 2),
                        'maniobras'           => round($op_maniobras, 2),
                        'flete'               => round($op_flete, 2),
                        'muestras'            => round($op_muestras, 2),
                        'llc'                 => round($op_llc, 2),
                        'llc_usd'             => round($op_llc_usd, 2),

                        // Proveedores y facturas
                        'proveedor_maniobras' => $op_prov_maniobras,
                        'factura_maniobras'   => $op_fac_maniobras,
                        'proveedor_flete'     => $op_prov_flete,
                        'factura_flete'       => $op_fac_flete,
                        'proveedor_muestras'  => $op_prov_muestras,
                        'factura_muestras'    => $op_fac_muestras,
                        'proveedor_llc'       => $op_prov_llc,
                        'factura_llc'         => $op_fac_llc,
                        'detalle_maniobras'   => $op_detalle_maniobras,
                        'pagos_directos'      => $op_pagos_directos,
                        'estatus_pago_impuestos' => $op_estatus['estatus_pago_impuestos'] ?? null,
                        'estatus_pago_eci'       => $op_estatus['estatus_pago_eci'] ?? null,
                        'estatus_pago_maniobras' => $op_estatus['estatus_pago_maniobras'] ?? null,
                        'estatus_pago_flete'     => $op_estatus['estatus_pago_flete'] ?? null,
                        'estatus_pago_muestras'  => $op_estatus['estatus_pago_muestras'] ?? null,
                        'estatus_pago_llc'       => $op_estatus['estatus_pago_llc'] ?? null,
                        // true = no está en el Sheet: solo honorarios del XML, sin conceptos de la nota de cargo
                        'sin_sheet'           => !empty($pedimentoReal) && in_array($pedimentoReal, $pedimentosSinSheet, true),
                    ];
                }
            }

            // Con una sola operación, el estatus de pago directo también va en los totales
            if (count($resultados['operaciones']) === 1) {
                foreach (['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc'] as $claveEst) {
                    if (!empty($resultados['operaciones'][0]['estatus_pago_' . $claveEst])) {
                        $resultados['estatus_pago_' . $claveEst] = $resultados['operaciones'][0]['estatus_pago_' . $claveEst];
                    }
                }
            }

            $resultados['pedimento_detectado'] = implode(', ', array_unique((array) $resultados['pedimento_detectado']));
            $resultados['folio_sc'] = implode(', ', array_unique(array_filter((array) $resultados['folio_sc'])));

            // Deduplicar por operación y folio (antes era solo por folio y se juntaban operaciones sin folio)
            $resultados['operaciones'] = collect($resultados['operaciones'])->unique(function ($op) {
                return ($op['type'] ?? '') . '-' . ($op['id'] ?? '') . '-' . ($op['folio_factura'] ?? $op['folio'] ?? '');
            })->values()->all();

            $montoGarantias = floatval($resultados['garantias'] ?? 0);
            $montoNaviera = floatval($resultados['desglose_naviera'] ?? 0);

            if ($montoGarantias > 0 || $montoNaviera > 0) {
                $resultados['flete'] = 0;
            }

            // Redondeo final de llaves numéricas
            $llavesNumericas = ['honorarios', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc', 'llc_usd', 'anticipo', 'garantias', 'desglose_naviera'];
            foreach ($llavesNumericas as $key) {
                if (isset($resultados[$key])) {
                    if ($key === 'flete' && $resultados[$key] == 0) {
                        $resultados[$key] = 0.00;
                    } else {
                        $resultados[$key] = round($resultados[$key], 2);
                    }
                }
            }

            // Facturas de honorarios y notas de cargo: lo facturado, lo pagado antes y lo pendiente
            $this->adjuntarFacturasHonorarios($resultados, $sucursalBuscada, $request->input('ingreso_id'));

            return response()->json($resultados);
        } catch (\Exception $e) {
            Log::error('[buscarEnSheet] ' . $e->getMessage(), [
                'archivo' => $e->getFile(),
                'linea'   => $e->getLine(),
            ]);
            return response()->json(['error' => 'Error interno: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Pedimento (7 dígitos) de lo que escribió el usuario: "6000769", "3711-6000769", "3711 6000769".
     * Folios cortos (71542) o texto libre regresan ''.
     */
    private function pedimentoDeTermino($termino): string
    {
        $texto = strtoupper(trim((string) $termino));
        if ($texto === '') {
            return '';
        }
        if (preg_match('/^\d{7}$/', $texto)) {
            return $texto;
        }
        if (preg_match('/^\d{2,4}\s*[-_\/\s]\s*(\d{7})$/', $texto, $m)) {
            return $m[1];
        }
        return '';
    }

    /**
     * Estatus de la columna J del Sheet que NO suma al ingreso.
     * "PAGO DIRECTO" → 'PAGO DIRECTO', "HONORARIOS" → 'HONORARIOS'; cualquier otro → null.
     */
    private function estatusPagoDirecto($valor): ?string
    {
        $texto = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $valor)));
        if ($texto === '') {
            return null;
        }
        if (str_contains($texto, 'PAGO DIRECTO')) {
            return 'PAGO DIRECTO';
        }
        if (str_starts_with($texto, 'HONORARIO')) {
            return 'HONORARIOS';
        }
        return null;
    }

    /**
     * Conceptos con PAGO DIRECTO / HONORARIOS de una operación (columna ingreso_operacion.pagos_directos).
     * Acepta arreglo o JSON; regresa [['clave','concepto','proveedor','factura','monto','estatus'], ...].
     * El monto sigue en su concepto (impuestos, maniobras…); esta lista solo dice cuánto NO suma al GPC.
     */
    private function normalizarPagosDirectos($valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        if (!is_array($valor)) {
            return [];
        }

        $lineas = [];
        foreach ($valor as $linea) {
            if (!is_array($linea)) {
                continue;
            }
            $monto = round((float) str_replace(['$', ','], '', (string) ($linea['monto'] ?? 0)), 2);
            $concepto = strtoupper(trim((string) ($linea['concepto'] ?? '')));
            if ($concepto === '' && $monto == 0) {
                continue;
            }
            $estatus = $this->estatusPagoDirecto($linea['estatus'] ?? '') ?? 'PAGO DIRECTO';
            $nueva = [
                'clave'     => null,
                'concepto'  => $concepto !== '' ? $concepto : 'SIN CONCEPTO',
                'proveedor' => trim((string) ($linea['proveedor'] ?? '')) ?: null,
                'factura'   => trim((string) ($linea['factura'] ?? '')) ?: null,
                'monto'     => $monto,
                'estatus'   => $estatus,
            ];
            $nueva['clave'] = $this->clavePagoDirecto(array_merge($nueva, ['clave' => $linea['clave'] ?? null]));
            $lineas[] = $nueva;
        }
        return $lineas;
    }

    /**
     * Columna de ingreso_operacion a la que pertenece un pago directo (impuestos, eci, maniobras, flete, muestras, llc).
     */
    private function clavePagoDirecto(array $pd): ?string
    {
        $validas = ['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc'];
        $clave = strtolower(trim((string) ($pd['clave'] ?? '')));
        if (in_array($clave, $validas, true)) {
            return $clave;
        }
        $concepto = strtoupper((string) ($pd['concepto'] ?? ''));
        if (str_contains($concepto, 'IMPUEST')) {
            return 'impuestos';
        }
        if (str_contains($concepto, 'ECI')) {
            return 'eci';
        }
        if (str_contains($concepto, 'MANIOBRA') || str_contains($concepto, 'FERROVIARIA') || str_contains($concepto, 'FUMIGACI')) {
            return 'maniobras';
        }
        if (str_contains($concepto, 'FLETE')) {
            return 'flete';
        }
        if (str_contains($concepto, 'MUESTRA')) {
            return 'muestras';
        }
        if (str_contains($concepto, 'LLC')) {
            return 'llc';
        }
        return null;
    }

    /**
     * Folio de la factura de honorarios de una operación. La referencia puede ser el folio o el pedimento:
     * 1. El folio que mandó el modal (viene de la columna I del Sheet).
     * 2. El folio con que ya se registró antes esa misma operación (mismo pedimento).
     * 3. Un segmento de la referencia que no sea pedimento (7 dígitos) ni patente (4 dígitos antes del pedimento).
     */
    private function folioFacturaDeOperacion($op): ?string
    {
        if (!is_array($op)) {
            return null;
        }

        // 1. Lo que mandó el modal
        $folio = $this->normalizarFolioFactura($op['folio_factura'] ?? '');
        if ($folio !== '') {
            return $folio;
        }

        // Sin factura de honorarios ni nota de cargo no hay nada que controlar
        $tieneFactura = $this->aNumero($op['honorarios_facturado'] ?? 0) > 0;
        $tieneNota    = $this->aNumero($op['gpc_facturado'] ?? 0) > 0;
        if (!$tieneFactura && !$tieneNota) {
            return null;
        }

        // 2. La misma operación (mismo pedimento) ya se registró antes con su folio
        $opId = $op['id'] ?? $op['operacion_id'] ?? null;
        $opType = $op['type'] ?? $op['operacion_type'] ?? null;

        if (is_numeric($opId) && !empty($opType)) {
            $folioPrevio = DB::table('ingreso_operacion')
                ->where('operacion_id', (int) $opId)
                ->where('operacion_type', $opType)
                ->whereNotNull('folio_factura')
                ->where('folio_factura', '!=', '')
                ->orderBy('id', 'desc')
                ->value('folio_factura');

            if (!empty($folioPrevio)) {
                return (string) $folioPrevio;
            }
        }

        // 3. De la referencia, descartando pedimentos, patentes y nombres
        $texto = (string) ($op['referencia'] ?? $op['folio'] ?? '');
        $partes = array_values(array_filter(array_map('trim', preg_split('/\s+-\s+|,/', $texto))));

        foreach ($partes as $i => $parte) {
            // Solo segmentos tipo "71081", "F-71081" o "ZLO1234" (descarta nombres, "S/F", "3739-6005233", etc.)
            if (!preg_match('/^(?:[A-Z]{1,5}[\s\-:]*)?\d{1,8}$/i', $parte)) {
                continue;
            }

            $digitos = preg_replace('/\D/', '', $parte);
            $siguiente = preg_replace('/\D/', '', $partes[$i + 1] ?? '');

            if (strlen($digitos) === 7) {
                continue; // Es un pedimento
            }
            if (strlen($digitos) === 4 && strlen($siguiente) === 7) {
                continue; // Es la patente que va antes del pedimento
            }

            $candidato = $this->normalizarFolioFactura($digitos);
            if ($candidato !== '') {
                return $candidato;
            }
        }

        return null;
    }

    /**
     * Suma lo abonado a un folio en otros ingresos (excluye el que se está editando).
     * $columna: monto_cfdi (honorarios) o monto_gpc (nota de cargo).
     */
    private function sumaAbonosFolio(string $folio, string $sucursalBase, string $columna, $excluirIngresoId = null): float
    {
        if (!in_array($columna, ['monto_cfdi', 'monto_gpc'], true)) {
            return 0.0;
        }

        $consulta = DB::table('ingreso_operacion as o')
            ->join('ingresos_conciliados as i', 'i.id', '=', 'o.ingreso_id')
            ->where('o.folio_factura', $folio)
            ->where('i.sucursal_origen', 'LIKE', $sucursalBase . '%');

        if (!empty($excluirIngresoId)) {
            $consulta->where('o.ingreso_id', '!=', (int) $excluirIngresoId);
        }

        return round((float) $consulta->sum('o.' . $columna), 2);
    }

    /**
     * Verifica si el término aparece en la celda como valor completo
     * (no como parte de otro número): "70787" coincide con "70787", "NL 70787" o "F-70787",
     * pero no con "170787" ni "707871".
     */
    private function celdaCoincide($celda, string $termino): bool
    {
        $celda = strtoupper(trim((string) $celda));
        $termino = strtoupper(trim($termino));

        if ($celda === '' || $termino === '') {
            return false;
        }

        $patron = '/(?<![0-9A-Z])' . preg_quote($termino, '/') . '(?![0-9A-Z])/';
        return preg_match($patron, $celda) === 1;
    }
    /**
     * Folio normalizado: solo dígitos y sin ceros a la izquierda ("F-070787" → "70787").
     */
    private function normalizarFolioFactura($folio): string
    {
        return ltrim(preg_replace('/[^0-9]/', '', (string) $folio), '0');
    }

    /**
     * Ciudad de la sucursal sin IMPO/EXPO ("LAREDO EXPO" → "LAREDO").
     */
    private function sucursalBaseFactura($sucursal): string
    {
        $s = strtoupper(trim((string) $sucursal));
        $s = str_replace(['TRANSPORTACTICS', 'INTSHIPPERTS', ' IMPO', ' EXPO'], '', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /**
     * Lo abonado a una factura en otros ingresos (excluye el que se está editando).
     */
    private function pagadoFacturaHonorarios(string $folio, string $sucursalBase, $excluirIngresoId = null): float
    {
        return $this->sumaAbonosFolio($folio, $sucursalBase, 'monto_cfdi', $excluirIngresoId);
    }

    private function pagadoNotaCargo(string $folio, string $sucursalBase, $excluirIngresoId = null): float
    {
        return $this->sumaAbonosFolio($folio, $sucursalBase, 'monto_gpc', $excluirIngresoId);
    }

    /**
     * Facturas de honorarios a partir de las operaciones que encontró buscarEnSheet.
     * Si una factura cubre varias operaciones, se toma una sola vez.
     */
    private function armarFacturasHonorarios(array $operaciones, string $sucursal, $excluirIngresoId = null): array
    {
        $base = $this->sucursalBaseFactura($sucursal);
        $porFolio = [];

        foreach ($operaciones as $op) {
            $total = round((float) ($op['monto_cfdi'] ?? 0), 2);
            $folio = $this->normalizarFolioFactura($op['folio_factura'] ?? $op['folio'] ?? '');
            if ($total <= 0 || $folio === '') {
                continue;
            }
            $porFolio[$folio] = max($porFolio[$folio] ?? 0, $total);
        }

        $lista = [];
        foreach ($porFolio as $folio => $total) {
            $pagado = $this->pagadoFacturaHonorarios((string) $folio, $base, $excluirIngresoId);
            $pendiente = max(0, round($total - $pagado, 2));

            $lista[] = [
                'folio'           => (string) $folio,
                'total_facturado' => $total,
                'pagado_previo'   => $pagado,
                'pendiente'       => $pendiente,
                'abono'           => $pendiente, // por defecto se propone liquidar
            ];
        }

        return $lista;
    }

    /**
     * Notas de cargo (GPC) a partir de las operaciones que encontró buscarEnSheet.
     * Si un folio cubre varias operaciones, se suman sus GPC (cada operación tiene sus propios gastos).
     */
    private function armarNotasCargo(array $operaciones, string $sucursal, $excluirIngresoId = null): array
    {
        $base = $this->sucursalBaseFactura($sucursal);
        $porFolio = [];

        foreach ($operaciones as $op) {
            $total = round((float) ($op['monto_gpc'] ?? 0), 2);
            $folio = $this->normalizarFolioFactura($op['folio_factura'] ?? $op['folio'] ?? '');
            if ($total <= 0 || $folio === '') {
                continue;
            }
            $porFolio[$folio] = round(($porFolio[$folio] ?? 0) + $total, 2);
        }

        $lista = [];
        foreach ($porFolio as $folio => $total) {
            $pagado = $this->pagadoNotaCargo((string) $folio, $base, $excluirIngresoId);
            $pendiente = max(0, round($total - $pagado, 2));

            $lista[] = [
                'folio'           => (string) $folio,
                'total_facturado' => $total,
                'pagado_previo'   => $pagado,
                'pendiente'       => $pendiente,
                'abono'           => $pendiente, // por defecto se propone liquidar
            ];
        }

        return $lista;
    }

    /**
     * Agrega las facturas a la respuesta de buscarEnSheet y descuenta de los honorarios
     * lo que ya se abonó en ingresos anteriores.
     */
    private function adjuntarFacturasHonorarios(array &$resultados, string $sucursal, $excluirIngresoId = null): void
    {
        $operaciones = $resultados['operaciones'] ?? [];

        $facturas = $this->armarFacturasHonorarios($operaciones, $sucursal, $excluirIngresoId);
        $resultados['facturas_honorarios'] = $facturas;

        if (!empty($facturas)) {
            $pagadoPrevio = array_sum(array_column($facturas, 'pagado_previo'));
            $resultados['honorarios'] = max(0, round((float) $resultados['honorarios'] - $pagadoPrevio, 2));
        }

        $resultados['notas_cargo'] = $this->armarNotasCargo($operaciones, $sucursal, $excluirIngresoId);
    }

    /**
     * Valida que ningún abono exceda lo pendiente de su factura.
     */
    private function validarAbonosFacturas($operaciones, string $sucursal, $excluirIngresoId = null): void
    {
        if (!is_array($operaciones)) {
            return;
        }

        $base = $this->sucursalBaseFactura($sucursal);
        $abonosFactura = [];
        $totalesFactura = [];
        $abonosNota = [];
        $totalesNota = [];

        foreach ($operaciones as $op) {
            if (!is_array($op)) {
                continue;
            }
            $folio = (string) $this->folioFacturaDeOperacion($op);
            if ($folio === '') {
                continue;
            }

            $abonosFactura[$folio]  = ($abonosFactura[$folio] ?? 0) + $this->aNumero($op['monto_cfdi'] ?? 0);
            $totalesFactura[$folio] = max($totalesFactura[$folio] ?? 0, $this->aNumero($op['honorarios_facturado'] ?? 0));

            $abonosNota[$folio]  = ($abonosNota[$folio] ?? 0) + $this->aNumero($op['monto_gpc'] ?? 0);
            $totalesNota[$folio] = max($totalesNota[$folio] ?? 0, $this->aNumero($op['gpc_facturado'] ?? 0));
        }

        foreach ($abonosFactura as $folio => $abono) {
            $total = $totalesFactura[$folio] ?? 0;
            if ($total <= 0) {
                continue;
            }
            $pendiente = round($total - $this->pagadoFacturaHonorarios((string) $folio, $base, $excluirIngresoId), 2);

            if (round($abono, 2) - $pendiente > 0.05) {
                throw new \DomainException(sprintf(
                    'El abono de $%s a la factura de honorarios %s excede su saldo pendiente de $%s.',
                    number_format($abono, 2),
                    $folio,
                    number_format(max(0, $pendiente), 2)
                ));
            }
        }

        foreach ($abonosNota as $folio => $abono) {
            $total = $totalesNota[$folio] ?? 0;
            if ($total <= 0) {
                continue;
            }
            $pendiente = round($total - $this->pagadoNotaCargo((string) $folio, $base, $excluirIngresoId), 2);

            // Tolerancia un poco mayor por el redondeo del prorrateo de conceptos
            if (round($abono, 2) - $pendiente > 0.10) {
                throw new \DomainException(sprintf(
                    'El abono de $%s a la nota de cargo %s excede su saldo pendiente de $%s.',
                    number_format($abono, 2),
                    $folio,
                    number_format(max(0, $pendiente), 2)
                ));
            }
        }
    }

    /**
     * Estado de las facturas de honorarios (facturado, pagado, pendiente, parcialidades),
     * calculado directamente desde ingreso_operacion.
     */
    private function calcularFacturasHonorarios($sucursal = null, ?array $folios = null)
    {
        if (is_array($folios) && empty($folios)) {
            return collect();
        }

        $consulta = DB::table('ingreso_operacion as o')
            ->join('ingresos_conciliados as i', 'i.id', '=', 'o.ingreso_id')
            ->leftJoin('empresas as e', 'e.id', '=', 'i.cliente_id')
            ->whereNotNull('o.folio_factura')
            ->where('o.folio_factura', '!=', '')
            ->select(
                'o.id',
                'o.ingreso_id',
                'o.folio_factura',
                'o.honorarios_facturado',
                'o.monto_cfdi',
                'o.gpc_facturado',
                'o.monto_gpc',
                'i.fecha',
                'i.sucursal_origen',
                'i.banco_receptor',
                DB::raw('COALESCE(e.nombre, i.cliente) as cliente_nombre')
            )
            ->orderBy('i.fecha', 'asc')
            ->orderBy('o.id', 'asc');

        if (!empty($sucursal) && $sucursal !== 'Todas') {
            $consulta->where('i.sucursal_origen', 'LIKE', '%' . strtoupper($sucursal) . '%');
        }
        if (is_array($folios)) {
            $consulta->whereIn('o.folio_factura', $folios);
        }

        $grupos = [];
        foreach ($consulta->get() as $fila) {
            $base = $this->sucursalBaseFactura($fila->sucursal_origen);
            $llave = $base . '|' . $fila->folio_factura;

            if (!isset($grupos[$llave])) {
                $grupos[$llave] = [
                    'llave'           => $llave,
                    'folio'           => $fila->folio_factura,
                    'sucursal_base'   => $base,
                    'cliente_nombre'  => $fila->cliente_nombre,
                    'total_facturado' => 0.0,
                    'gpc_facturado'   => 0.0,
                    'pagos'           => [],
                ];
            }

            $grupos[$llave]['total_facturado'] = max($grupos[$llave]['total_facturado'], (float) $fila->honorarios_facturado);
            $grupos[$llave]['gpc_facturado']   = max($grupos[$llave]['gpc_facturado'], (float) $fila->gpc_facturado);

            $montoCfdi = round((float) $fila->monto_cfdi, 2);
            $montoGpc  = round((float) $fila->monto_gpc, 2);

            if ($montoCfdi <= 0 && $montoGpc <= 0) {
                continue;
            }

            // Un ingreso puede tener varias filas con el mismo folio: se agrupan en un solo abono
            $idIngreso = $fila->ingreso_id;
            if (!isset($grupos[$llave]['pagos'][$idIngreso])) {
                $grupos[$llave]['pagos'][$idIngreso] = [
                    'ingreso_id'     => $idIngreso,
                    'fecha'          => $fila->fecha,
                    'banco_receptor' => $fila->banco_receptor,
                    'monto'          => 0.0,
                    'monto_gpc'      => 0.0,
                ];
            }
            $grupos[$llave]['pagos'][$idIngreso]['monto']     = round($grupos[$llave]['pagos'][$idIngreso]['monto'] + $montoCfdi, 2);
            $grupos[$llave]['pagos'][$idIngreso]['monto_gpc'] = round($grupos[$llave]['pagos'][$idIngreso]['monto_gpc'] + $montoGpc, 2);
        }

        return collect($grupos)
            ->filter(function ($g) {
                return $g['total_facturado'] > 0 || $g['gpc_facturado'] > 0;
            })
            ->map(function ($g) {
                $pagos = array_values($g['pagos']);

                $saldoHonorarios = round($g['total_facturado'], 2);
                $saldoGpc = round($g['gpc_facturado'], 2);
                $parcialidadHonorarios = 0;
                $parcialidadGpc = 0;

                foreach ($pagos as &$pago) {
                    // Honorarios
                    $pago['parcialidad'] = null;
                    $pago['saldo_anterior'] = $saldoHonorarios;
                    if ($pago['monto'] > 0) {
                        $parcialidadHonorarios++;
                        $pago['parcialidad'] = $parcialidadHonorarios;
                        $saldoHonorarios = round($saldoHonorarios - $pago['monto'], 2);
                    }
                    $pago['saldo_insoluto'] = max(0, $saldoHonorarios);

                    // Nota de cargo
                    $pago['parcialidad_gpc'] = null;
                    $pago['saldo_anterior_gpc'] = $saldoGpc;
                    if ($pago['monto_gpc'] > 0) {
                        $parcialidadGpc++;
                        $pago['parcialidad_gpc'] = $parcialidadGpc;
                        $saldoGpc = round($saldoGpc - $pago['monto_gpc'], 2);
                    }
                    $pago['saldo_insoluto_gpc'] = max(0, $saldoGpc);
                }
                unset($pago);

                $g['pagos'] = $pagos;

                // Honorarios
                $g['total_pagado']    = round(array_sum(array_column($pagos, 'monto')), 2);
                $g['saldo_pendiente'] = max(0, round($g['total_facturado'] - $g['total_pagado'], 2));
                $g['estatus_honorarios'] = $g['total_facturado'] > 0
                    ? ($g['saldo_pendiente'] <= 0.05 ? 'LIQUIDADA' : 'PENDIENTE')
                    : null;

                // Nota de cargo
                $g['gpc_pagado']    = round(array_sum(array_column($pagos, 'monto_gpc')), 2);
                $g['gpc_pendiente'] = max(0, round($g['gpc_facturado'] - $g['gpc_pagado'], 2));
                $g['estatus_gpc'] = $g['gpc_facturado'] > 0
                    ? ($g['gpc_pendiente'] <= 0.10 ? 'LIQUIDADA' : 'PENDIENTE')
                    : null;

                // Estatus general del folio: pendiente si falta algo de cualquiera de los dos
                $g['estatus'] = ($g['estatus_honorarios'] === 'PENDIENTE' || $g['estatus_gpc'] === 'PENDIENTE')
                    ? 'PENDIENTE'
                    : 'LIQUIDADA';

                return $g;
            })
            ->values();
    }

    /**
     * Facturas y abonos de un ingreso (para abrir el modal de edición).
     */
    public function facturasHonorariosIngreso($id)
    {
        $ingreso = IngresoConciliado::findOrFail($id);
        $base = $this->sucursalBaseFactura($ingreso->sucursal_origen);

        $filas = DB::table('ingreso_operacion')
            ->where('ingreso_id', $id)
            ->whereNotNull('folio_factura')
            ->where('folio_factura', '!=', '')
            ->get(['folio_factura', 'honorarios_facturado', 'monto_cfdi', 'gpc_facturado', 'monto_gpc']);

        $facturas = [];
        $notas = [];

        foreach ($filas->groupBy('folio_factura') as $folio => $grupo) {
            $totalHonorarios = round((float) $grupo->max('honorarios_facturado'), 2);
            if ($totalHonorarios > 0) {
                $pagadoOtros = $this->pagadoFacturaHonorarios((string) $folio, $base, $id);
                $facturas[] = [
                    'folio'           => (string) $folio,
                    'total_facturado' => $totalHonorarios,
                    'pagado_previo'   => $pagadoOtros,
                    'pendiente'       => max(0, round($totalHonorarios - $pagadoOtros, 2)),
                    'abono'           => round((float) $grupo->sum('monto_cfdi'), 2),
                ];
            }

            $totalGpc = round((float) $grupo->max('gpc_facturado'), 2);
            if ($totalGpc > 0) {
                $pagadoOtrosGpc = $this->pagadoNotaCargo((string) $folio, $base, $id);
                $notas[] = [
                    'folio'           => (string) $folio,
                    'total_facturado' => $totalGpc,
                    'pagado_previo'   => $pagadoOtrosGpc,
                    'pendiente'       => max(0, round($totalGpc - $pagadoOtrosGpc, 2)),
                    'abono'           => round((float) $grupo->sum('monto_gpc'), 2),
                ];
            }
        }

        return response()->json([
            'facturas' => $facturas,
            'notas'    => $notas,
        ]);
    }

    /**
     * Listado de folios con facturas de honorarios y notas de cargo, con su historial de abonos.
     */
    public function indexFacturasHonorarios(Request $request)
    {
        $facturas = $this->calcularFacturasHonorarios($request->input('sucursal'));

        $estatus = strtoupper((string) $request->input('estatus', 'PENDIENTE'));
        if ($estatus !== 'TODAS') {
            $facturas = $facturas->where('estatus', $estatus)->values();
        }

        return response()->json([
            'data'                => $facturas,
            'total_pendiente'     => round((float) $facturas->sum('saldo_pendiente'), 2),
            'total_pendiente_gpc' => round((float) $facturas->sum('gpc_pendiente'), 2),
        ]);
    }
    /**
     * Convierte a número valores que pueden venir como "12,345.67", "$ 1,200" o null.
     */
    private function aNumero($valor): float
    {
        if ($valor === null || $valor === '') {
            return 0.0;
        }
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $limpio = str_replace(['$', ',', ' ', 'MXN', 'USD'], '', strtoupper((string) $valor));
        return is_numeric($limpio) ? (float) $limpio : 0.0;
    }
    private function normalizarDetalleManiobras($detalle): array
    {
        if (is_string($detalle)) {
            $detalle = json_decode($detalle, true);
        }
        if (!is_array($detalle)) {
            return [];
        }

        $permitidos = ['PAGADO', 'PAGADO POR ANT'];
        $limpio = [];

        foreach ($detalle as $linea) {
            if (!is_array($linea)) {
                continue;
            }
            $monto = round((float) str_replace(['$', ',', ' '], '', (string) ($linea['monto'] ?? 0)), 2);
            $proveedor = trim((string) ($linea['proveedor'] ?? ''));
            $factura = trim((string) ($linea['factura'] ?? ''));

            if ($monto == 0 && $proveedor === '' && $factura === '') {
                continue;
            }

            $estatus = strtoupper(trim((string) ($linea['estatus'] ?? '')));

            $limpio[] = [
                'concepto'  => strtoupper(trim((string) ($linea['concepto'] ?? ''))) ?: 'MANIOBRAS',
                'proveedor' => $proveedor !== '' ? $proveedor : null,
                'factura'   => $factura !== '' ? $factura : null,
                'monto'     => $monto,
                'estatus'   => in_array($estatus, $permitidos, true) ? $estatus : null,
            ];
        }

        return $limpio;
    }

    private function obtenerDetalleManiobras($op, Request $request, int $totalElementos): ?string
    {
        $detalle = is_array($op) ? ($op['detalle_maniobras'] ?? null) : null;
        if (empty($detalle) && $totalElementos === 1) {
            $detalle = $request->input('detalle_maniobras');
        }
        $limpio = $this->normalizarDetalleManiobras($detalle);
        return empty($limpio) ? null : json_encode($limpio, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Determina si una sección de la prefactura corresponde a impuestos / contribuciones.
     */
    private function esSeccionImpuestos(string $key, string $titulo): bool
    {
        $texto = strtoupper($key . ' ' . $titulo);
        $texto = str_replace(['_', '-'], ' ', $texto);

        $palabrasClave = [
            'IMPUEST',
            'CONTRIBUCI',
            'PAGO DE PEDIMENTO',
            'PAGO PEDIMENTO',
            'PEDIMENTO',
            'IGI',
            'DTA',
        ];

        foreach ($palabrasClave as $palabra) {
            if (strpos($texto, $palabra) !== false) {
                return true;
            }
        }
        return false;
    }
    /**
     * Verifica de forma ultrarrápida si el pedimento existe en el reporte de TRANSITO.
     */
    private function existeEnTransito(array $terminos): bool
    {
        $sheetId = app()->environment('production') ? '1MS1A1bDIY2H2HHZvNbZwOHLs_NIT0jIoZECLF0mk3KE' : '1CW-0O4efVXOIBA1Rm3jJ96nlgfNtmw2HXxzBiFWcDUo';
        $csvUrl = "https://docs.google.com/spreadsheets/d/{$sheetId}/gviz/tq?tqx=out:csv&sheet=TRANSITO";

        try {
            $response = Http::withoutVerifying()->timeout(10)->get($csvUrl);

            if ($response->successful()) {
                // Pasamos todo el CSV a mayúsculas para que la búsqueda sea insensible a minúsculas
                $body = strtoupper($response->body());

                foreach ($terminos as $termino) {
                    $termino = strtoupper(trim($termino));
                    if (!empty($termino) && str_contains($body, $termino)) {
                        return true;
                    }
                }
            }
        } catch (\Exception $e) {
            // Silencioso
        }

        return false;
    }

    /**
     * Ids de la tabla sucursales que corresponden a una ciudad ("NOGALES" → [1]).
     */
    private function idsSucursal(string $ciudadBase): array
    {
        static $cache = [];
        $ciudadBase = strtoupper(trim($ciudadBase));

        if (!isset($cache[$ciudadBase])) {
            $cache[$ciudadBase] = $ciudadBase === ''
                ? []
                : Sucursales::where('nombre', 'LIKE', '%' . $ciudadBase . '%')
                    ->pluck('id')
                    ->map(fn($id) => (int) $id)
                    ->all();
        }

        return $cache[$ciudadBase];
    }

    /**
     * Elige, de las operaciones con el mismo pedimento, la que pertenece a la sucursal buscada:
     * 1. Por id de sucursal (operaciones_importacion.sucursal / operaciones_exportacion.sucursal).
     * 2. Por texto en sucursal o aduana (registros con nombre en lugar de id).
     * 3. Una operación sin sucursal registrada.
     * Nunca toma una operación de otra sucursal.
     */
    private function elegirOperacionDeSucursal($candidatas, string $ciudadBase, array $terminosSucursal)
    {
        if (!$candidatas || $candidatas->isEmpty()) {
            return null;
        }

        // 1. Por id de sucursal
        $ids = $this->idsSucursal($ciudadBase);
        if (!empty($ids)) {
            $operacion = $candidatas->first(function ($c) use ($ids) {
                return is_numeric($c->sucursal ?? null) && in_array((int) $c->sucursal, $ids, true);
            });
            if ($operacion) {
                return $operacion;
            }
        }

        // 2. Por texto
        $operacion = $candidatas->first(function ($c) use ($terminosSucursal) {
            $texto = strtoupper(($c->sucursal ?? '') . ' ' . ($c->aduana ?? ''));
            foreach ($terminosSucursal as $termino) {
                if ($termino !== '' && !is_numeric($termino) && str_contains($texto, $termino)) {
                    return true;
                }
            }
            return false;
        });
        if ($operacion) {
            return $operacion;
        }

        // 3. Sin sucursal registrada
        return $candidatas->first(function ($c) {
            return empty($c->sucursal) && empty($c->aduana);
        });
    }

    /**
     * Se conecta a la hoja de ALMAN para extraer el total de ALMAN/Flete asociado a los pedimentos o contenedores.
     */
    private function extraerFleteAlman(array $terminos): float
    {
        if (empty($terminos)) {
            return 0.0;
        }

        $montoFlete = 0.0;

        $sheetId = app()->environment('production') ? '1FvhWp2AeOyoiv1KIrmQNOKf9ZoDRy5L7HVd5FcRQBio' : '1yOcPGlvycRBCg5KpWs5-b8EmLQrUNPgh4aqurXQT1Uo';
        $csvUrl = "https://docs.google.com/spreadsheets/d/{$sheetId}/gviz/tq?tqx=out:csv&sheet=ALMAN";

        try {
            $response = Http::withoutVerifying()->timeout(15)->get($csvUrl);

            if ($response->successful()) {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, $response->body());
                rewind($stream);

                $rows = [];
                while (($cols = fgetcsv($stream)) !== false) {
                    if (empty(trim(implode('', $cols)))) {
                        continue;
                    }
                    $rows[] = $cols;

                    // 🔥 TRAMPA DEFINITIVA: Rayos X al archivo crudo de Google
                    // Convertimos toda la fila en un solo texto separado por " | "
                    $filaCruda = implode(' | ', $cols);

                    // Si la fila menciona a Surtidora, 3739 o el pedimento 464, lo capturamos
                    if (str_contains($filaCruda, '3739') || str_contains(strtoupper($filaCruda), 'SURTIDORA') || str_contains($filaCruda, '464/')) {
                        Log::info('--- RAYOS X CSV ---', ['datos_crudos' => $filaCruda]);
                    }
                }
                fclose($stream);

                $idxTotal = -1;
                $idxPedimento = -1;
                $idxContenedor = -1;

                foreach ($rows as $cols) {
                    if ($idxTotal === -1) {
                        foreach ($cols as $i => $col) {
                            $txt = strtolower(trim($col));
                            if (strpos($txt, 'total') !== false && $idxTotal === -1) {
                                $idxTotal = $i;
                            }
                            if (strpos($txt, 'pedimento') !== false && $idxPedimento === -1) {
                                $idxPedimento = $i;
                            }
                            if (strpos($txt, 'contenedor') !== false && $idxContenedor === -1) {
                                $idxContenedor = $i;
                            }
                        }
                    }
                    if ($idxTotal !== -1) {
                        break;
                    }
                }

                $tCol = $idxTotal !== -1 ? $idxTotal : 9;
                $pCol = $idxPedimento !== -1 ? $idxPedimento : 4;
                $cCol = $idxContenedor !== -1 ? $idxContenedor : 3;

                $ultimoPedimento = '';
                $ultimoContenedor = '';

                foreach ($rows as $cols) {
                    $pedimentoCelda = trim($cols[$pCol] ?? '');
                    $contenedorCelda = trim($cols[$cCol] ?? '');
                    $totalCelda = trim($cols[$tCol] ?? '0');

                    if (preg_match('/[4-7]\d{6}/', $pedimentoCelda, $mPed)) {
                        $ultimoPedimento = $mPed[0];
                    }

                    if ($contenedorCelda !== '') {
                        $ultimoContenedor = $contenedorCelda;
                    }

                    $coincide = false;
                    foreach ($terminos as $termino) {
                        $term = strtoupper(trim($termino));
                        if ($term === '') {
                            continue;
                        }

                        // Buscamos coincidencia exacta o parcial en las celdas y en la memoria heredada
                        if (
                            str_contains(strtoupper($ultimoPedimento), $term) ||
                            str_contains(strtoupper($ultimoContenedor), $term) ||
                            str_contains(strtoupper($pedimentoCelda), $term) ||
                            str_contains(strtoupper($contenedorCelda), $term)
                        ) {
                            $coincide = true;
                            break;
                        }
                    }

                    if ($coincide) {
                        $montoLimpio = (float) filter_var(str_replace(',', '', $totalCelda), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);

                        // Si tiene dinero y no es la fila de encabezado
                        if ($montoLimpio > 0 && stripos($totalCelda, 'total') === false && stripos($cols[0] ?? '', 'total') === false) {
                            $montoFlete += $montoLimpio;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // Falla silenciosa para no interrumpir el flujo principal si el excel no responde
        }

        return $montoFlete;
    }

    public function extraerHonorariosAgenciaXML(string $urlCompleta, ?string $folioEsperado = null, ?string $sucursalBuscada = null): array
    {
        $debug = [
            'intento_1' => $urlCompleta,
            'status_1' => 0,
            'xml_encontrado' => false,
            'honorarios_extraidos' => 0,
            'folio_extraido' => null,
            'serie_extraida' => null,
            'metodo_pago_extraido' => null
        ];

        try {
            $headers = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'];

            $response = Http::withoutVerifying()->withHeaders($headers)->timeout(15)->get($urlCompleta);
            $debug['status_1'] = $response->status();
            $xmlString = $response->successful() ? $response->body() : null;

            if (!$xmlString) {
                $nombreArchivo = basename($urlCompleta);
                $rutaAlternativa = "https://intactics.nyc3.cdn.digitaloceanspaces.com/production/uploads/{$nombreArchivo}";
                $debug['intento_2'] = $rutaAlternativa;

                $responseAlt = Http::withoutVerifying()->withHeaders($headers)->timeout(15)->get($rutaAlternativa);
                $debug['status_2'] = $responseAlt->status();
                $xmlString = $responseAlt->successful() ? $responseAlt->body() : null;
            }

            if (!$xmlString) {
                return ['honorarios' => 0.0, 'folio' => null, 'metodo_pago' => 'PUE', 'debug' => $debug];
            }

            $debug['xml_encontrado'] = true;
            $honorarios = 0.0;
            $folio = null;
            $serie = null;
            $metodoPago = null;

            try {
                $xmlObj = @simplexml_load_string($xmlString);
                if ($xmlObj !== false) {
                    $atributos = $xmlObj->attributes();

                    foreach ($atributos as $key => $val) {
                        $keyLower = strtolower($key);
                        if ($keyLower === 'total') {
                            $honorarios = (float) $val;
                        } elseif ($keyLower === 'folio') {
                            $folio = (string) $val;
                        } elseif ($keyLower === 'serie') {
                            $serie = strtoupper((string) $val);
                        } elseif ($keyLower === 'metodopago') {
                            $metodoPago = strtoupper((string) $val);
                        }
                    }
                }
            } catch (\Throwable $th) {
            }

            if ($honorarios === 0.0 && preg_match('/\bTotal=["\']([0-9\,\.]+)["\']/i', $xmlString, $matches)) {
                $honorarios = (float) str_replace(',', '', $matches[1]);
            }
            if (empty($folio) && preg_match('/\bFolio=["\']([^"\']+)["\']/i', $xmlString, $matches)) {
                $folio = trim($matches[1]);
            }
            if (empty($serie) && preg_match('/\bSerie=["\']([^"\']+)["\']/i', $xmlString, $matches)) {
                $serie = strtoupper(trim($matches[1]));
            }
            if (empty($metodoPago)) {
                if (preg_match('/\bMetodoPago=["\'](PUE|PPD)["\']/i', $xmlString, $matches)) {
                    $metodoPago = strtoupper(trim($matches[1]));
                } else {
                    $metodoPago = 'PUE';
                }
            }

            // Evalúa si el nombre del archivo o el folio interno coinciden
            $nombreArchivo = strtoupper(basename($urlCompleta));
            $folioLimpioBusqueda = !empty($folioEsperado) ? ltrim(preg_replace('/[^0-9]/', '', $folioEsperado), '0') : '';
            $folioLimpioXml = !empty($folio) ? ltrim(preg_replace('/[^0-9]/', '', $folio), '0') : '';

            $esFolioExacto = false;
            if (!empty($folioLimpioBusqueda)) {
                if ($folioLimpioXml === $folioLimpioBusqueda || str_contains($nombreArchivo, $folioLimpioBusqueda)) {
                    $esFolioExacto = true;
                }
            } else {
                $esFolioExacto = true;
            }

            // Validación estricta de Serie SOLO si el archivo no demostró ser nuestro archivo esperado
            if (!$esFolioExacto && !empty($sucursalBuscada)) {
                $prefijosSucursal = [
                    'LAREDO'   => ['NL', 'LAR', 'NLE', 'LARE', 'LDE', 'NLDEX'],
                    'NOGALES'  => ['NOG', 'NGE', 'NOGE', 'NEX'],
                    'TIJUANA'  => ['TIJ', 'TJ', 'TIJE', 'TJX'],
                    'MEXICALI' => ['MXL', 'MXLE', 'MXE'],
                    'MANZANILLO' => ['ZLO', 'MANZ', 'ZLOE']
                ];

                $ciudad = strtoupper(trim(explode(' ', $sucursalBuscada)[0]));
                $prefijosEsperados = $prefijosSucursal[$ciudad] ?? [];

                if (!empty($serie) && !empty($prefijosEsperados)) {
                    $serieValida = false;
                    foreach ($prefijosEsperados as $pref) {
                        if (str_contains($serie, $pref)) {
                            $serieValida = true;
                            break;
                        }
                    }

                    if (!$serieValida) {
                        $debug['error_sucursal'] = "XML descartado: Serie '{$serie}' no pertenece a {$ciudad}";
                        return ['honorarios' => 0.0, 'folio' => null, 'metodo_pago' => 'PUE', 'debug' => $debug];
                    }
                }
            }

            return [
                'honorarios'  => $honorarios,
                'folio'       => $folio,
                'metodo_pago' => $metodoPago,
                'debug'       => $debug
            ];
        } catch (\Throwable $e) {
            $debug['error'] = $e->getMessage();
            return ['honorarios' => 0.0, 'folio' => null, 'metodo_pago' => 'PUE', 'debug' => $debug];
        }
    }

    private function procesarIngresoTransportactics(array $terminosBuscados, $sucursalLimpia = null)
    {
        $resultados = [
            'honorarios' => 0,
            'impuestos' => 0,
            'eci' => 0,
            'maniobras' => 0,
            'flete' => 0,
            'pago_proveedor' => 0,
            'muestras' => 0,
            'llc' => 0,
            'anticipo' => 0,
            'garantias' => 0,
            'desglose_naviera' => 0,
            'folio_sc' => [],
            'pedimento_detectado' => [],
            'operaciones' => [],
            'metodo_pago' => null,
        ];

        $totalFleteCfdi = 0;
        $totalGpc = 0;
        $totalPagoProveedor = 0;
        $urlsProcesadas = [];

        // Términos de los que no se encontró la operación (para el mensaje de error)
        $sinPedimento = [];

        $tiposComprobante = (array) (request()->input('TIPO_COMPROBANTE') ?? request()->input('tipo_comprobante') ?? []);
        $tiposUpper = array_map('strtoupper', $tiposComprobante);

        $permiteCfdi = empty($tiposUpper) || in_array('CFDI', $tiposUpper);
        $permiteGpc = empty($tiposUpper) || in_array('NOTA CARGO', $tiposUpper) || in_array('NOTACARGO', $tiposUpper) || in_array('GPC', $tiposUpper);

        // Archivos de una operación en la API (con reintento; un timeout no tumba la búsqueda)
        $obtenerArchivos = function (string $url, $idOp, string $etiqueta) {
            try {
                $respuesta = Http::withoutVerifying()
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->retry(2, 500, null, false)
                    ->get($url);

                if ($respuesta->successful() && is_array($respuesta->json())) {
                    return $respuesta->json();
                }

                Log::warning("[TRANSPORTACTICS] {$etiqueta} sin respuesta válida", [
                    'idOp'   => $idOp,
                    'status' => $respuesta->status(),
                ]);
            } catch (\Throwable $e) {
                Log::warning("[TRANSPORTACTICS] {$etiqueta} falló", [
                    'idOp'  => $idOp,
                    'error' => $e->getMessage(),
                ]);
            }
            return null;
        };

        foreach ($terminosBuscados as $termino) {
            $termLimpio = strtoupper(trim($termino));
            if (empty($termLimpio)) {
                continue;
            }

            if (preg_match('/\b\d{6,7}\b/', $termLimpio, $matches)) {
                $pedimentoBusqueda = $matches[0];
            } else {
                $pedimentoExtraido = explode(' ', $termLimpio)[0];
                $pedimentoBusqueda = str_contains($pedimentoExtraido, '-') ? explode('-', $pedimentoExtraido)[1] : $pedimentoExtraido;
            }

            $pedimentoBusqueda = trim($pedimentoBusqueda);

            Log::info('[TRANSPORTACTICS] Término', [
                'termino'           => $termino,
                'pedimentoBusqueda' => $pedimentoBusqueda,
            ]);

            $pedimentosDB = DB::table('pedimiento')
                ->where('num_pedimiento', 'LIKE', "%{$pedimentoBusqueda}%")
                ->orderBy('id_pedimiento', 'desc')
                ->get();

            // El término no es un pedimento (p. ej. la Factura SC 71477): se busca su pedimento en el Sheet
            if ($pedimentosDB->isEmpty() || strlen(preg_replace('/[^0-9]/', '', $pedimentoBusqueda)) < 7) {
                $pedimentoSheet = $this->pedimentoDesdeSheetPorFolio($pedimentoBusqueda, $sucursalLimpia);

                Log::info('[TRANSPORTACTICS] Pedimento desde el Sheet', [
                    'folio'     => $pedimentoBusqueda,
                    'pedimento' => $pedimentoSheet,
                ]);

                if ($pedimentoSheet) {
                    $pedimentoBusqueda = $pedimentoSheet;
                    $pedimentosDB = DB::table('pedimiento')
                        ->where('num_pedimiento', 'LIKE', "%{$pedimentoBusqueda}%")
                        ->orderBy('id_pedimiento', 'desc')
                        ->get();
                }
            }

            if ($pedimentosDB->isEmpty()) {
                Log::info('[TRANSPORTACTICS] No hay pedimento en la tabla pedimiento', [
                    'pedimentoBusqueda' => $pedimentoBusqueda,
                ]);
                $sinPedimento[] = $termino;
                continue;
            }

            $operacionesAExaminar = [];

            foreach ($pedimentosDB as $pedDB) {
                $resultados['pedimento_detectado'][] = $pedDB->num_pedimiento;

                // Importaciones
                $impos = DB::table('operaciones_importacion')->where('id_pedimiento', $pedDB->id_pedimiento)->get();
                foreach ($impos as $imp) {
                    $operacionesAExaminar[] = [
                        'id'             => $imp->id_importacion,
                        'tipo'           => 'importaciones',
                        'clase'          => 'App\Models\OperacionImportacion',
                        'pedimento_real' => $pedDB->num_pedimiento,
                    ];
                    if (!empty($imp->parent)) {
                        $operacionesAExaminar[] = [
                            'id'             => $imp->parent,
                            'tipo'           => 'importaciones',
                            'clase'          => 'App\Models\OperacionImportacion',
                            'pedimento_real' => $pedDB->num_pedimiento,
                        ];
                    }
                }

                // Exportaciones
                $expos = DB::table('operaciones_exportacion')->where('id_pedimiento', $pedDB->id_pedimiento)->get();
                foreach ($expos as $exp) {
                    $operacionesAExaminar[] = [
                        'id'             => $exp->id_exportacion,
                        'tipo'           => 'exportaciones',
                        'clase'          => 'App\Models\OperacionExportacion',
                        'pedimento_real' => $pedDB->num_pedimiento,
                    ];
                    if (!empty($exp->parent)) {
                        $operacionesAExaminar[] = [
                            'id'             => $exp->parent,
                            'tipo'           => 'exportaciones',
                            'clase'          => 'App\Models\OperacionExportacion',
                            'pedimento_real' => $pedDB->num_pedimiento,
                        ];
                    }
                }
            }

            $operacionesAExaminar = collect($operacionesAExaminar)->unique(function ($o) {
                return $o['tipo'] . '-' . $o['id'];
            })->values()->all();

            Log::info('[TRANSPORTACTICS] Operaciones a revisar', [
                'pedimentoBusqueda' => $pedimentoBusqueda,
                'pedimentos'        => $pedimentosDB->pluck('num_pedimiento')->all(),
                'operaciones'       => array_map(function ($o) {
                    return $o['tipo'] . '#' . $o['id'];
                }, $operacionesAExaminar),
            ]);

            foreach ($operacionesAExaminar as $op) {
                $idOp = $op['id'];
                $tipoApi = $op['tipo'];
                $opType = $op['clase'];
                $pedimentoOpStr = $op['pedimento_real'];

                $montoCfdiOp = 0;
                $montoGpcOp = 0;
                $montoPagoProveedorOp = 0;
                
                $facturaFleteOp = null;

                $bloquesArchivos = [];

                // 1. Archivos UI normal (Ingresos)
                $archivosNormales = $obtenerArchivos(
                    "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idOp}/get-files-momentaneo",
                    $idOp,
                    'get-files-momentaneo'
                );
                if (is_array($archivosNormales)) {
                    $bloquesArchivos[] = $archivosNormales;
                }

                // 2. Archivos extras (TXT y Cuentas por Pagar)
                $archivosTxt = $obtenerArchivos(
                    "https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$idOp}/get-files-txt-momentaneo",
                    $idOp,
                    'get-files-txt-momentaneo'
                );
                if (is_array($archivosTxt)) {
                    $bloquesArchivos[] = $archivosTxt;
                }

                $archivosPlanos = [];

                foreach ($bloquesArchivos as $bloque) {
                    foreach ($bloque as $keySeccion => $contenido) {
                        if (!is_array($contenido)) {
                            continue;
                        }

                        if (isset($contenido['name']) || isset($contenido['filename']) || isset($contenido['url'])) {
                            if (!isset($contenido['pivot']['type'])) {
                                $contenido['pivot'] = ['type' => $keySeccion];
                            }
                            $archivosPlanos[] = $contenido;
                        } else {
                            foreach ($contenido as $subItem) {
                                if (is_array($subItem)) {
                                    if (!isset($subItem['pivot']['type'])) {
                                        $subItem['pivot'] = ['type' => is_string($keySeccion) ? $keySeccion : 'DESCONOCIDO'];
                                    }
                                    $archivosPlanos[] = $subItem;
                                }
                            }
                        }
                    }
                }

                Log::info('[TRANSPORTACTICS] Archivos de la operación', [
                    'idOp'     => $idOp,
                    'tipo'     => $tipoApi,
                    'archivos' => array_map(function ($a) {
                        $nombre = $a['name'] ?? $a['filename'] ?? $a['file_name'] ?? $a['original_name'] ?? '';
                        return $nombre . ' [' . ($a['pivot']['type'] ?? '') . ']';
                    }, $archivosPlanos),
                ]);

                foreach ($archivosPlanos as $archivo) {
                    $nombreReal = $archivo['name'] ?? $archivo['filename'] ?? $archivo['file_name'] ?? $archivo['original_name'] ?? '';
                    if (empty($nombreReal)) {
                        continue;
                    }

                    $ext = strtolower(pathinfo($nombreReal, PATHINFO_EXTENSION));
                    $nombreArchivo = strtoupper($nombreReal);
                    $pivotType = strtoupper($archivo['pivot']['type'] ?? '');

                    $urlNormal = null;
                    $rawUrl = $archivo['url'] ?? $archivo['newUrl'] ?? $archivo['path'] ?? null;
                    if (is_array($rawUrl)) {
                        $urlNormal = $rawUrl['normal'] ?? $rawUrl['medium'] ?? reset($rawUrl);
                    } elseif (is_string($rawUrl) && str_starts_with($rawUrl, 'http')) {
                        $urlNormal = $rawUrl;
                    }

                    if (!$urlNormal) {
                        $urlNormal = "https://sistema.intactics.com/v2/uploads/{$nombreReal}";
                    }

                    if (in_array($urlNormal, $urlsProcesadas)) {
                        continue;
                    }

                    $pivotNormalizado = str_replace([' ', '-', '_'], '', $pivotType);

                    $esCarpetaCuentasPagar = str_contains($pivotNormalizado, 'CUENTASPORPAGAR')
                                          || str_contains($pivotNormalizado, 'CUENTASPAGAR')
                                          || str_starts_with($nombreArchivo, 'FN');

                    $esCarpetaTransportactics = str_contains($pivotNormalizado, 'TRANSPORTACTICS') && !$esCarpetaCuentasPagar;

                    if ($ext !== 'xml' || (!$esCarpetaTransportactics && !$esCarpetaCuentasPagar)) {
                        continue;
                    }

                    $datosFactura = $this->extraerDatosXML($urlNormal);
                    $montoXML = (float) ($datosFactura['total'] ?? 0);

                    Log::info('[TRANSPORTACTICS] XML leído', [
                        'idOp'          => $idOp,
                        'archivo'       => $nombreReal,
                        'carpeta'       => $pivotType,
                        'cuentas_pagar' => $esCarpetaCuentasPagar,
                        'total'         => $montoXML,
                        'folio'         => $datosFactura['folio'] ?? null,
                        'es_gpc'        => $datosFactura['es_gpc'] ?? null,
                        'metodo_pago'   => $datosFactura['metodo_pago'] ?? null,
                    ]);

                    if ($montoXML <= 0) {
                        continue;
                    }

                    $esGpcODocumento = !empty($datosFactura['es_gpc'])
                                    || str_contains($nombreArchivo, 'NOTACARGO')
                                    || str_contains($nombreArchivo, 'NOTA_CARGO')
                                    || str_contains($nombreArchivo, 'GPC')
                                    || str_contains($pivotNormalizado, 'NOTACARGO')
                                    || str_contains($pivotNormalizado, 'GPC');

                    if ($esCarpetaTransportactics) {
                        if ($esGpcODocumento) {
                            if (!$permiteGpc) {
                                continue;
                            }
                            $urlsProcesadas[] = $urlNormal;
                            $totalGpc += $montoXML;
                            $montoGpcOp += $montoXML;
                        } else {
                            if (!$permiteCfdi) {
                                continue;
                            }
                            $urlsProcesadas[] = $urlNormal;
                            $totalFleteCfdi += $montoXML;
                            $montoCfdiOp += $montoXML;

                            // El método de pago sale del XML; si alguna factura es PPD, el ingreso es PPD
                            $metodoXml = $datosFactura['metodo_pago'] ?? null;
                            if ($metodoXml && $resultados['metodo_pago'] !== 'PPD') {
                                $resultados['metodo_pago'] = $metodoXml;
                            }

                            if (empty($facturaFleteOp) && !empty($datosFactura['folio'])) {
                                $facturaFleteOp = $datosFactura['folio'];
                            }
                        }

                        if (!empty($datosFactura['folio']) && !in_array($datosFactura['folio'], $resultados['folio_sc'])) {
                            $resultados['folio_sc'][] = $datosFactura['folio'];
                        }
                    }

                    if ($esCarpetaCuentasPagar) {
                        $urlsProcesadas[] = $urlNormal;
                        $totalPagoProveedor += $montoXML;
                        $montoPagoProveedorOp += $montoXML;

                        if (!empty($datosFactura['folio']) && !in_array($datosFactura['folio'], $resultados['folio_sc'])) {
                            $resultados['folio_sc'][] = $datosFactura['folio'];
                        }
                    }
                }

                $montoFleteOp = $montoCfdiOp > 0 ? $montoCfdiOp : $montoGpcOp;

                $resultados['operaciones'][] = [
                    'id'              => $idOp,
                    'type'            => $opType,
                    'folio'           => $pedimentoOpStr,
                    'referencia'      => $pedimentoOpStr,
                    'pedimento'       => $pedimentoOpStr,
                    'folio_factura'   => $facturaFleteOp ? ($this->normalizarFolioFactura($facturaFleteOp) ?: null) : null,
                    'monto_cfdi'      => round($montoFleteOp, 2),
                    'monto_gpc'       => 0, // Transportactics usa flete y pago proveedor
                    'flete'           => round($montoFleteOp, 2),
                    'pago_proveedor'  => round($montoPagoProveedorOp, 2),
                    'ganancia'        => round($montoFleteOp - $montoPagoProveedorOp, 2),
                    'factura_flete'   => $facturaFleteOp,
                    'proveedor_flete' => 'TRANSPORTACTICS',
                ];
            }
        }

        $montoFleteFinal = $totalFleteCfdi > 0 ? $totalFleteCfdi : $totalGpc;

        $resultados['flete']          = round($montoFleteFinal, 2);
        $resultados['honorarios']     = 0;
        $resultados['pago_proveedor'] = round($totalPagoProveedor, 2);

        Log::info('[TRANSPORTACTICS] Resultado', [
            'terminos'       => $terminosBuscados,
            'flete_cfdi'     => $totalFleteCfdi,
            'gpc'            => $totalGpc,
            'pago_proveedor' => $totalPagoProveedor,
            'tipos'          => $tiposUpper,
            'sin_pedimento'  => $sinPedimento,
        ]);

        if ($montoFleteFinal == 0 && $totalPagoProveedor == 0) {
            if (!empty($sinPedimento) && empty($resultados['operaciones'])) {
                return response()->json([
                    'error' => 'No se encontró la operación de: ' . implode(', ', $sinPedimento)
                        . '. En el Sheet ese renglón no tiene pedimento; captúralo y vuelve a buscar.',
                ], 404);
            }

            return response()->json(['error' => 'No se logró extraer ningún XML admisible con los filtros seleccionados.'], 404);
        }

        $resultados['pedimento_detectado'] = implode(', ', array_unique($resultados['pedimento_detectado']));
        $resultados['folio_sc'] = implode(', ', array_unique($resultados['folio_sc']));
        $resultados['operaciones'] = collect($resultados['operaciones'])->unique('id')->values()->all();

        return response()->json($resultados);
    }

    /**
     * Busca en el Google Sheet el pedimento (7 dígitos) del renglón cuya Factura SC o folio TR es $folio.
     * Se usa cuando la referencia de Transportactics trae la Factura SC en lugar del pedimento
     * (p. ej. "TR: NOG6929 - 71477 - ALIMENTOS SOLES").
     * Revisa el renglón del folio y los renglones vecinos del mismo bloque (mismo cliente).
     */
    private function pedimentoDesdeSheetPorFolio(string $folio, ?string $ciudadBase): ?string
    {
        $folioNumero = ltrim(preg_replace('/[^0-9]/', '', $folio), '0');
        if ($folioNumero === '' || empty($ciudadBase)) {
            return null;
        }

        $spreadsheetId = app()->environment('production')
            ? '1f_I9miUfQb5Xl379DNP1fciHUEYAU6MrM832Z6QqSi0'
            : '17hBoRx5u5jxi2hqHiC98zX-3lqF0w5tTkHBzElCHwDM';
        $ciudad = strtoupper(trim($ciudadBase));
        $pestanas = array_unique([$ciudad, $ciudad . ' IMPO', $ciudad . ' EXPO']);

        foreach ($pestanas as $pestana) {
            try {
                $csvUrl = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/gviz/tq?tqx=out:csv&sheet=" . rawurlencode($pestana);
                $res = Http::withoutVerifying()->timeout(15)->get($csvUrl);
            } catch (\Throwable $e) {
                Log::warning('[TRANSPORTACTICS] No se pudo leer el Sheet', ['pestana' => $pestana, 'error' => $e->getMessage()]);
                continue;
            }

            $body = $res->successful() ? $res->body() : '';
            if ($body === '' || str_contains($body, 'google.visualization.Query') || str_contains($body, '<html')) {
                continue;
            }

            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $body);
            rewind($stream);
            $filas = [];
            while (($cols = fgetcsv($stream)) !== false) {
                $filas[] = $cols;
            }
            fclose($stream);

            $pedimentoDeFila = function ($cols) use ($folioNumero) {
                foreach ($cols as $celda) {
                    // Pedimento: 7 dígitos (puede venir como "3711-6002000" o "3711 6002000")
                    if (preg_match('/(?:\b\d{4}\s*[-\/ ]\s*)?\b(\d{7})\b/', (string) $celda, $m) && $m[1] !== $folioNumero) {
                        return $m[1];
                    }
                }
                return null;
            };

            foreach ($filas as $i => $cols) {
                // ¿Este renglón trae el folio (Factura SC "71477" / "F-71477" o folio TR "NOG6929")?
                $tieneFolio = false;
                foreach ($cols as $celda) {
                    $numeroCelda = ltrim(preg_replace('/[^0-9]/', '', (string) $celda), '0');
                    if ($numeroCelda === $folioNumero && strlen(trim((string) $celda)) <= 15) {
                        $tieneFolio = true;
                        break;
                    }
                }
                if (!$tieneFolio) {
                    continue;
                }

                // 1) El mismo renglón
                $pedimento = $pedimentoDeFila($cols);
                if ($pedimento) {
                    return $pedimento;
                }

                // 2) Renglones del mismo bloque: hacia arriba hasta el renglón con cliente, y hacia abajo hasta el siguiente cliente
                for ($j = $i - 1; $j >= max(0, $i - 15); $j--) {
                    $pedimento = $pedimentoDeFila($filas[$j]);
                    if ($pedimento) {
                        return $pedimento;
                    }
                    if (trim((string) ($filas[$j][1] ?? '')) !== '') {
                        break; // inicio del bloque (columna B = cliente)
                    }
                }
                for ($j = $i + 1; $j <= min(count($filas) - 1, $i + 15); $j++) {
                    if (trim((string) ($filas[$j][1] ?? '')) !== '') {
                        break; // empieza otro bloque
                    }
                    $pedimento = $pedimentoDeFila($filas[$j]);
                    if ($pedimento) {
                        return $pedimento;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Lista de archivos de una operación desde la API de sistema.intactics.com.
     * Reintenta una vez y, si no responde, regresa null sin cortar la búsqueda.
     */
    private function archivosApiOperacion(string $url, $idOperacion, string $etiqueta): ?array
    {
        try {
            $respuesta = Http::withoutVerifying()
                ->connectTimeout(5)
                ->timeout(20)
                ->retry(2, 500, null, false) // 2 intentos, medio segundo entre ellos, sin lanzar excepción por HTTP 4xx/5xx
                ->get($url);

            if ($respuesta->successful() && is_array($respuesta->json())) {
                return $respuesta->json();
            }

            Log::warning('[TRANSPORTACTICS] La API de archivos no respondió bien', [
                'operacion' => $idOperacion,
                'lista'     => $etiqueta,
                'status'    => $respuesta->status(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[TRANSPORTACTICS] La API de archivos no respondió a tiempo', [
                'operacion' => $idOperacion,
                'lista'     => $etiqueta,
                'error'     => $e->getMessage(),
            ]);
        }

        return null;
    }

    private function procesarIngresoIntshipperts(array $terminosBuscados)
    {
        $resultados = [
            'honorarios'          => 0,
            'impuestos'           => 0,
            'eci'                 => 0,
            'maniobras'           => 0,
            'flete'               => 0,
            'muestras'            => 0,
            'llc'                 => 0,
            'anticipo'            => 0,
            'garantias'           => 0,
            'desglose_naviera'    => 0,
            'folio_sc'            => [],
            'pedimento_detectado' => [],
            'operaciones'         => [],
            'metodo_pago'         => null,
        ];

        $totalFacturasXML = 0;
        $pedimentosLimpios = [];
        $operacionesProcesadas = [];
        $xmlProcesados = [];

        foreach ($terminosBuscados as $termino) {
            $termLimpio = strtoupper(trim($termino));
            if (empty($termLimpio)) {
                continue;
            }

            if (preg_match('/\b\d{6,7}\b/', $termLimpio, $matches)) {
                $pedimentoBusqueda = $matches[0];
            } else {
                $pedimentoExtraido = explode(' ', $termLimpio)[0];
                $pedimentoBusqueda = str_contains($pedimentoExtraido, '-') ? explode('-', $pedimentoExtraido)[1] : $pedimentoExtraido;
            }

            $pedimentoBusqueda = trim($pedimentoBusqueda);
            if ($pedimentoBusqueda === '') {
                continue;
            }
            $pedimentosLimpios[] = $pedimentoBusqueda;

            // Todas las operaciones con ese pedimento (puede haber varios pedimentos con los mismos dígitos)
            $candidatas = collect();

            $impos = DB::table('operaciones_importacion')
                ->join('pedimiento', 'operaciones_importacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
                ->where('pedimiento.num_pedimiento', 'LIKE', "%{$pedimentoBusqueda}%")
                ->orderBy('operaciones_importacion.id_importacion', 'desc')
                ->select('operaciones_importacion.id_importacion as id_op', 'operaciones_importacion.parent', 'pedimiento.num_pedimiento')
                ->get();
            foreach ($impos as $o) {
                $candidatas->push((object) [
                    'id'        => $o->id_op,
                    'parent'    => $o->parent ?? null,
                    'pedimento' => $o->num_pedimiento,
                    'tipoApi'   => 'importaciones',
                    'opType'    => 'App\Models\OperacionImportacion',
                ]);
            }

            $expos = DB::table('operaciones_exportacion')
                ->join('pedimiento', 'operaciones_exportacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
                ->where('pedimiento.num_pedimiento', 'LIKE', "%{$pedimentoBusqueda}%")
                ->orderBy('operaciones_exportacion.id_exportacion', 'desc')
                ->select('operaciones_exportacion.id_exportacion as id_op', 'operaciones_exportacion.parent', 'pedimiento.num_pedimiento')
                ->get();
            foreach ($expos as $o) {
                $candidatas->push((object) [
                    'id'        => $o->id_op,
                    'parent'    => $o->parent ?? null,
                    'pedimento' => $o->num_pedimiento,
                    'tipoApi'   => 'exportaciones',
                    'opType'    => 'App\Models\OperacionExportacion',
                ]);
            }

            if ($candidatas->isEmpty()) {
                Log::info('[INTSHIPPERTS] Sin operaciones para el pedimento', ['pedimento' => $pedimentoBusqueda]);
                continue;
            }

            // Se revisan las candidatas hasta encontrar la que tenga facturas de Intshipperts
            $operacionElegida = null;
            $montoCfdiOp = 0;
            $facturaOpStr = null;
            $revisados = [];

            foreach ($candidatas->take(5) as $cand) {
                $llave = $cand->tipoApi . '-' . $cand->id;
                if (isset($operacionesProcesadas[$llave])) {
                    $operacionElegida = false; // ya se sumó con otro término
                    break;
                }

                $archivos = $this->archivosOperacionIntshipperts($cand->tipoApi, $cand->id, $cand->parent);
                $montoCand = 0;
                $folioCand = null;

                foreach ($archivos as $archivo) {
                    $nombre = (string) ($archivo['name'] ?? '');
                    if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'xml') {
                        continue;
                    }
                    $urlXml = $archivo['url']['normal'] ?? null;
                    if (!$urlXml || isset($xmlProcesados[$urlXml])) {
                        continue;
                    }

                    $datosFactura = $this->extraerDatosXML($urlXml);
                    $carpeta = strtoupper(str_replace([' ', '-', '_'], '', (string) ($archivo['pivot']['type'] ?? '')));
                    $esIntshipperts = $this->esEmisorIntshipperts($datosFactura['emisor'] ?? '', $datosFactura['rfc_emisor'] ?? '')
                        || str_contains($carpeta, 'INTSHIPP');

                    $revisados[] = [
                        'op'      => $llave,
                        'archivo' => $nombre,
                        'carpeta' => $archivo['pivot']['type'] ?? '',
                        'emisor'  => $datosFactura['emisor'] ?? '',
                        'total'   => $datosFactura['total'] ?? 0,
                        'tomado'  => $esIntshipperts && ($datosFactura['total'] ?? 0) > 0 && empty($datosFactura['es_gpc']),
                    ];

                    if (!$esIntshipperts || ($datosFactura['total'] ?? 0) <= 0 || !empty($datosFactura['es_gpc'])) {
                        continue;
                    }

                    $xmlProcesados[$urlXml] = true;
                    $montoCand += (float) $datosFactura['total'];

                    if (!empty($datosFactura['folio'])) {
                        $resultados['folio_sc'][] = $datosFactura['folio'];
                        $folioCand = $folioCand ?: $datosFactura['folio'];
                    }

                    // El método de pago sale de la factura; si alguna es PPD, el ingreso es PPD
                    $metodoXml = $datosFactura['metodo_pago'] ?? null;
                    if ($metodoXml && $resultados['metodo_pago'] !== 'PPD') {
                        $resultados['metodo_pago'] = $metodoXml;
                    }
                }

                if ($montoCand > 0) {
                    $operacionElegida = $cand;
                    $montoCfdiOp = $montoCand;
                    $facturaOpStr = $folioCand;
                    break;
                }
            }

            Log::info('[INTSHIPPERTS] XML revisados', [
                'pedimento'  => $pedimentoBusqueda,
                'candidatas' => $candidatas->take(5)->map(function ($c) {
                    return $c->tipoApi . '-' . $c->id . ' (' . $c->pedimento . ')';
                })->all(),
                'xml'        => $revisados,
            ]);

            if ($operacionElegida === false) {
                continue;
            }

            // Sin factura: se registra la operación más reciente para que el ALMAN se pueda asignar
            if ($operacionElegida === null) {
                $operacionElegida = $candidatas->first();
            }

            $operacionesProcesadas[$operacionElegida->tipoApi . '-' . $operacionElegida->id] = true;
            $totalFacturasXML += $montoCfdiOp;
            $resultados['pedimento_detectado'][] = $operacionElegida->pedimento;

            $resultados['operaciones'][] = [
                'id'              => $operacionElegida->id,
                'type'            => $operacionElegida->opType,
                'folio'           => $operacionElegida->pedimento,
                'referencia'      => $operacionElegida->pedimento,
                'folio_factura'   => $facturaOpStr ? ($this->normalizarFolioFactura($facturaOpStr) ?: null) : null,
                'monto_cfdi'      => round($montoCfdiOp, 2),
                'monto_gpc'       => 0,
                'flete'           => round($montoCfdiOp, 2),
                'anticipo'        => 0,
                'factura_flete'   => $facturaOpStr,
                'proveedor_flete' => 'INTSHIPPERTS',
            ];
        }

        $almanFleteTotal = 0;
        try {
            $sheetIdZlo = '1yOcPGlvycRBCg5KpWs5-b8EmLQrUNPgh4aqurXQT1Uo';
            $csvUrl = "https://docs.google.com/spreadsheets/d/{$sheetIdZlo}/gviz/tq?tqx=out:csv&sheet=ALMAN";

            $response = Http::withoutVerifying()->timeout(15)->get($csvUrl);

            if ($response->successful()) {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, $response->body());
                rewind($stream);

                $headersLeidos = false;
                $ultimoPedimento = '';

                while (($cols = fgetcsv($stream)) !== false) {
                    if (!$headersLeidos) {
                        $headersLeidos = true;
                        continue;
                    }

                    $montoCelda = isset($cols[2]) ? trim($cols[2]) : '0';
                    $pedimentoCelda = isset($cols[4]) ? trim($cols[4]) : '';

                    if ($pedimentoCelda !== '') {
                        $ultimoPedimento = $pedimentoCelda;
                    } else {
                        $pedimentoCelda = $ultimoPedimento;
                    }

                    if ($montoCelda !== '' && $montoCelda !== '0') {
                        foreach ($pedimentosLimpios as $pedLimpio) {
                            if (str_contains($pedimentoCelda, $pedLimpio)) {
                                $montoLimpio = (float) str_replace(['$', ',', ' '], '', $montoCelda);
                                $almanFleteTotal += $montoLimpio;

                                foreach ($resultados['operaciones'] as &$op) {
                                    if (str_contains($op['folio'], $pedLimpio)) {
                                        $op['anticipo'] += $montoLimpio;
                                        break;
                                    }
                                }
                                unset($op);

                                break;
                            }
                        }
                    }
                }
                fclose($stream);
            }
        } catch (\Exception $e) {
            Log::error('Error leyendo ALMAN: ' . $e->getMessage());
        }

        $resultados['anticipo']   = round($almanFleteTotal, 2);
        $resultados['flete']      = round($totalFacturasXML, 2);
        $resultados['honorarios'] = round($totalFacturasXML, 2);

        if ($totalFacturasXML == 0 && $almanFleteTotal == 0) {
            return response()->json(['error' => 'No se logró extraer facturas de Intshipperts ni registros en ALMAN.'], 404);
        }

        $resultados['pedimento_detectado'] = implode(', ', array_unique($resultados['pedimento_detectado']));
        $resultados['folio_sc'] = implode(', ', array_unique(array_filter($resultados['folio_sc'])));
        $resultados['operaciones'] = collect($resultados['operaciones'])->unique(function ($op) {
            return $op['type'] . '-' . $op['id'];
        })->values()->all();

        return response()->json($resultados);
    }

    /**
     * Archivos de la operación y de su operación padre (las facturas pueden estar en cualquiera de las dos).
     */
    private function archivosOperacionIntshipperts(string $tipoApi, $idOp, $idPadre = null): array
    {
        $archivos = [];

        foreach (array_filter([$idOp, $idPadre]) as $id) {
            try {
                $resp = Http::withoutVerifying()->timeout(10)
                    ->get("https://sistema.intactics.com/v3/operaciones/{$tipoApi}/{$id}/get-files-momentaneo");
                if ($resp->successful() && is_array($resp->json())) {
                    $archivos = array_merge($archivos, $resp->json());
                }
            } catch (\Throwable $e) {
                Log::warning('[INTSHIPPERTS] No se pudieron leer los archivos de la operación', ['id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $archivos;
    }

    /**
     * El emisor es Intshipperts (por nombre, con o sin espacios, o por RFC si se configura en services.intshipperts_rfc).
     */
    private function esEmisorIntshipperts(string $emisor, string $rfc = ''): bool
    {
        $nombre = strtoupper(preg_replace('/[^A-Za-z]/', '', $emisor));
        if (str_contains($nombre, 'INTSHIPP')) {
            return true;
        }

        $rfcIntshipperts = strtoupper(trim((string) config('services.intshipperts_rfc', '')));
        return $rfcIntshipperts !== '' && strtoupper(trim($rfc)) === $rfcIntshipperts;
    }
    /**
     * Extrae información del XML utilizando SimpleXML y Regex como respaldo,
     * conectándose al CDN de DigitalOcean si el archivo original no existe.
     * Incluye detección interna de Serie y Descripción para clasificar GPC vs CFDI.
     */
    private function extraerDatosXML(?string $rutaXml): array
    {
        $defaultReturn = [
            'total'       => 0,
            'moneda'      => 'N/A',
            'emisor'      => '',
            'fecha'       => null,
            'folio'       => null,
            'serie'       => '',
            'descripcion' => '',
            'es_gpc'      => false,
            'metodo_pago' => null,
        ];

        if (!$rutaXml) {
            return $defaultReturn;
        }

        try {
            // Usamos el motor HTTP de Laravel (cURL) en lugar de file_get_contents
            $headers = ['User-Agent' => 'Mozilla/5.0'];
            $response = Http::withoutVerifying()->withHeaders($headers)->timeout(10)->get($rutaXml);
            $xmlString = $response->successful() ? $response->body() : null;

            // Si falla o da error 404, intentamos la ruta alternativa
            if (!$xmlString) {
                $rutaAlternativa = 'https://intactics.nyc3.cdn.digitaloceanspaces.com/production/uploads/' . basename($rutaXml);
                $respAlt = Http::withoutVerifying()->withHeaders($headers)->timeout(10)->get($rutaAlternativa);
                $xmlString = $respAlt->successful() ? $respAlt->body() : null;
            }

            if (!$xmlString) {
                Log::warning("No se pudo descargar el XML de ninguna ruta: {$rutaXml}");
                return $defaultReturn;
            }

            $total = null;
            $moneda = null;
            $emisor = null;
            $fecha = null;
            $folio = null;
            $serie = null;
            $descripcion = '';
            $metodo_pago = null;

            // INTENTO 1: Lector XML Nativo de PHP
            try {
                $xmlObj = @simplexml_load_string($xmlString);
                if ($xmlObj !== false) {
                    $total = isset($xmlObj['Total']) ? (float) $xmlObj['Total'] : null;
                    $moneda = isset($xmlObj['Moneda']) ? strtoupper((string) $xmlObj['Moneda']) : null;
                    $fecha = isset($xmlObj['Fecha']) ? explode('T', (string) $xmlObj['Fecha'])[0] : null;
                    if (isset($xmlObj['MetodoPago'])) {
                        $metodoPago = strtoupper(trim((string) $xmlObj['MetodoPago']));
                    }

                    if (isset($xmlObj['Serie'])) {
                        $serie = strtoupper((string) $xmlObj['Serie']);
                    }

                    if (isset($xmlObj['Folio'])) {
                        $folioRaw = (string) $xmlObj['Folio'];
                        $folio = str_contains($folioRaw, '_') ? last(explode('_', $folioRaw)) : $folioRaw;
                    }

                    $namespaces = $xmlObj->getNamespaces(true);
                    if (isset($namespaces['cfdi'])) {
                        $cfdiChildren = $xmlObj->children($namespaces['cfdi']);
                        
                        if (isset($cfdiChildren->Emisor['Nombre'])) {
                            $emisor = trim((string) $cfdiChildren->Emisor['Nombre']);
                        }

                        if (isset($cfdiChildren->Conceptos)) {
                            foreach ($cfdiChildren->Conceptos->Concepto as $concepto) {
                                if (isset($concepto['Descripcion'])) {
                                    $descripcion .= ' ' . strtoupper((string) $concepto['Descripcion']);
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $th) {
                // Fallo silencioso, pasamos a Regex
            }

            // INTENTO 2: Fallback Regex (Busca en cabecera del Comprobante)
            if (preg_match('/<[^:]*:?Comprobante([^>]+)>/is', $xmlString, $comprobanteMatch)) {
                $comprobanteAttrs = $comprobanteMatch[1];

                if ($total === null && preg_match('/Total=["\']([0-9\,\.]+)["\']/is', $comprobanteAttrs, $mTotal)) {
                    $total = (float) str_replace(',', '', $mTotal[1]);
                }

                if ($fecha === null && preg_match('/Fecha=["\']([^"\']+)["\']/is', $comprobanteAttrs, $mFecha)) {
                    $fecha = explode('T', $mFecha[1])[0];
                }

                if ($metodoPago === null && preg_match('/MetodoPago=["\'](PUE|PPD)["\']/is', $comprobanteAttrs, $mMetodo)) {
                    $metodoPago = strtoupper($mMetodo[1]);
                }

                if ($moneda === null && preg_match('/Moneda=["\']([A-Z]{3})["\']/is', $comprobanteAttrs, $mMoneda)) {
                    $moneda = strtoupper($mMoneda[1]);
                }

                if ($serie === null && preg_match('/Serie=["\']([^"\']+)["\']/is', $comprobanteAttrs, $mSerie)) {
                    $serie = strtoupper($mSerie[1]);
                }

                if ($folio === null && preg_match('/Folio=["\']([^"\']+)["\']/is', $comprobanteAttrs, $mFolio)) {
                    $folioRaw = $mFolio[1];
                    $folio = str_contains($folioRaw, '_') ? last(explode('_', $folioRaw)) : $folioRaw;
                }
            }

            // Regex del Emisor
            if (empty($emisor) && preg_match('/Emisor[^>]+Nombre=["\']([^"\']+)["\']/is', $xmlString, $mEmisor)) {
                $emisor = trim($mEmisor[1]);
            }

            // Regex de Conceptos
            if (empty($descripcion) && preg_match_all('/Concepto[^>]+Descripcion=["\']([^"\']+)["\']/is', $xmlString, $mDesc)) {
                $descripcion = strtoupper(implode(' ', $mDesc[1]));
            }

            // Clasificación por atributos internos (Detecta si es Nota de Cargo o GPC)
            $serieUpper = $serie ?? '';
            $esGpc = str_contains($serieUpper, 'NC') 
                  || str_contains($serieUpper, 'GPC') 
                  || str_contains($serieUpper, 'ND') 
                  || str_contains($descripcion, 'GASTOS POR CUENTA') 
                  || str_contains($descripcion, 'NOTA DE CARGO') 
                  || str_contains($descripcion, 'GPC') 
                  || str_contains($descripcion, 'REEMBOLSO');

            return [
                'total'       => (float) $total,
                'moneda'      => $moneda ?: 'MXN',
                'emisor'      => $emisor ?: '',
                'fecha'       => $fecha,
                'folio'       => $folio,
                'serie'       => $serieUpper,
                'descripcion' => trim($descripcion),
                'es_gpc'      => $esGpc,
                'metodo_pago' => in_array($metodoPago, ['PUE', 'PPD'], true) ? $metodoPago : null,
            ];
        } catch (\Throwable $e) {
            Log::error("Error parseando XML {$rutaXml}: " . $e->getMessage());
            return $defaultReturn;
        }
    }

    /**
     * Endpoint para detectar moneda y obtener Tipo de Cambio oficial del DOF.
     */
    public function obtenerTipoCambio(Request $request)
    {
        $banco = strtoupper(trim($request->input('banco', '')));
        $fecha = $request->input('fecha', date('Y-m-d'));

        $esDolares = str_contains($banco, 'DLLS') || str_contains($banco, 'USD') || str_contains($banco, 'DOLARES') || str_contains($banco, 'DLL');

        if (!$esDolares) {
            return response()->json([
                'es_dolares'  => false,
                'moneda_id'   => 1, // MXN en Contpaqi
                'tipo_cambio' => 1.0000
            ]);
        }

        $tipoCambio = $this->consultarDofTC($fecha);

        return response()->json([
            'es_dolares'  => true,
            'moneda_id'   => 2, // USD en Contpaqi
            'tipo_cambio' => $tipoCambio ? round($tipoCambio, 4) : 1.0000
        ]);
    }

    /**
     * Extrae el Tipo de Cambio oficial del DOF correspondiente al día hábil anterior.
     */
    private function consultarDofTC($fechaPago)
    {
        $fechaIngreso = Carbon::parse($fechaPago);
        $fechaDiaAnterior = $fechaIngreso->copy()->subDay();
        $cacheKey = "tc_dof_indicador_" . $fechaDiaAnterior->format('Y-m-d');

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $dfecha = $fechaDiaAnterior->copy()->subDays(7)->format('d/m/Y');
            $hfecha = $fechaDiaAnterior->format('d/m/Y');

            $url = "https://dof.gob.mx/indicadores_detalle.php";
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
                ])
                ->timeout(15)
                ->get($url, [
                    'cod_tipo_indicador' => 158,
                    'dfecha'             => $dfecha,
                    'hfecha'             => $hfecha,
                ]);

            if (!$response->successful()) {
                return null;
            }

            $html = $response->body();
            libxml_use_internal_errors(true);
            $dom = new \DOMDocument();
            $dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
            libxml_clear_errors();

            $xpath = new \DOMXPath($dom);
            $rows = $xpath->query("//tr");
            $ultimoTC = null;

            if ($rows) {
                foreach ($rows as $row) {
                    /** @var \DOMElement $row */
                    if (!$row instanceof \DOMElement) {
                        continue;
                    }

                    $cols = $row->getElementsByTagName('td');
                    if ($cols->length >= 2) {
                        $valorRaw = trim($cols->item(1)->nodeValue);

                        if (preg_match('/(\d{2}\.\d{2,4})/', $valorRaw, $matches)) {
                            $tcValor = (float) $matches[1];
                            if ($tcValor >= 10.0 && $tcValor <= 50.0) {
                                $ultimoTC = $tcValor;
                            }
                        }
                    }
                }
            }

            if ($ultimoTC !== null) {
                Cache::put($cacheKey, $ultimoTC, 86400);
            }

            return $ultimoTC;

        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Descarga en Excel los ingresos de un día o de un rango de fechas.
     * ?fecha_inicio=2026-12-01&fecha_fin=2026-12-15  (sin fecha_fin = solo ese día)
     */
    public function descargarReporteExcel(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'required|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ], [
            'fecha_inicio.required'  => 'Selecciona la fecha del reporte.',
            'fecha_fin.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
        ]);

        $inicio = Carbon::parse($request->input('fecha_inicio'))->format('Y-m-d');
        $fin = $request->filled('fecha_fin')
            ? Carbon::parse($request->input('fecha_fin'))->format('Y-m-d')
            : $inicio;

        $hayRegistros = IngresoConciliado::whereDate('fecha', '>=', $inicio)
            ->whereDate('fecha', '<=', $fin)
            ->exists();

        if (!$hayRegistros) {
            $periodo = $inicio === $fin ? "el {$inicio}" : "del {$inicio} al {$fin}";
            return response()->json(['error' => "No hay ingresos registrados {$periodo}."], 404);
        }

        $nombreArchivo = $inicio === $fin
            ? "reporte_ingresos_{$inicio}.xlsx"
            : "reporte_ingresos_{$inicio}_al_{$fin}.xlsx";

        Log::info('[REPORTE INGRESOS] Descarga', [
            'desde'   => $inicio,
            'hasta'   => $fin,
            'usuario' => optional(auth()->user())->email,
        ]);

        return Excel::download(new IngresosMensualesExport($inicio, $fin), $nombreArchivo);
    }

    /**
     * Desglose de un ingreso. Ya no se bloquea completo: si su complemento está timbrado
     * solo se bloquean los honorarios (la factura que salda el REP).
     */
    public function verDesglose($id)
    {
        try {
            $ingreso = $this->obtenerIngresoParaDesglose($id);

            $filas = $this->obtenerFilasDesglose($ingreso->id);

            return response()->json([
                'ingreso'               => $ingreso,
                'tipo'                  => $this->detectarTipoDesglose($ingreso->sucursal_origen, $ingreso->cliente_nombre),
                'bloqueado'             => $this->ingresoBloqueado($ingreso),
                'honorarios_bloqueados' => $this->honorariosBloqueados($ingreso),
                'moneda'                => $this->detectarMonedaIngreso($ingreso->banco_receptor),
                'filas'                 => $filas,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'El ingreso solicitado no existe.'], 404);
        } catch (\Exception $e) {
            Log::error('[verDesglose] ' . $e->getMessage(), ['ingreso_id' => $id]);
            return response()->json(['error' => 'Error interno al cargar el desglose: ' . $e->getMessage()], 500);
        }
    }

    /**
     * El ingreso se edita desde el desglose aunque esté enviado o timbrado.
     * Lo que se protege son los honorarios: ver honorariosBloqueados().
     */
    private function ingresoBloqueado($ingreso): bool
    {
        return false;
    }

    /**
     * Con un complemento timbrado no se pueden cambiar los honorarios del ingreso
     * (en Transportactics / Intshipperts, la factura de flete).
     * Con complementos por operación (Manzanillo) cada renglón enviado ya se bloquea solo,
     * así que aquí no se bloquea todo el ingreso.
     */
    private function honorariosBloqueados($ingreso): bool
    {
        if ($this->tieneComplementosPorOperacion($ingreso->id)) {
            return false;
        }

        return DB::table('complemento_pago')
            ->where('ingreso_conciliado_id', $ingreso->id)
            ->whereNotNull('ruta_xml')->where('ruta_xml', '<>', '')
            ->whereNotNull('ruta_pdf')->where('ruta_pdf', '<>', '')
            ->exists();
    }
 
    /**
     * Guarda los cambios del desglose (editar, agregar y quitar filas) y,
     * si se solicita, recalcula los totales del ingreso y su saldo a favor / en contra.
     */
    public function actualizarDesglose(Request $request, $id)
    {
        $request->validate([
            'filas'                       => 'present|array',
            'filas.*.referencia'          => 'required|string|distinct',
            'filas.*.referencia_original' => 'nullable|string',
            'recalcular_totales'          => 'nullable|boolean',
            'desglose_anticipo'           => 'nullable|boolean',
            'filas.*.detalle_maniobras' => 'nullable|array',
            'filas.*.fecha'               => 'nullable|date',
            'filas.*.enviar_complemento'  => 'nullable|boolean',
            'filas.*.operacion_id'        => 'nullable|integer',
            'filas.*.operacion_type'      => 'nullable|string|max:255',
            'filas.*.folio_factura'       => 'nullable|string|max:50',
            'filas.*.honorarios_facturado' => 'nullable|numeric|min:0',
            'filas.*.gpc_facturado'        => 'nullable|numeric|min:0',
            'filas.*.pagos_directos'       => 'nullable|array',
            // Datos del ingreso (antes en ModalEditarIngreso)
            'encabezado'                      => 'nullable|array',
            'encabezado.sucursal_origen'      => 'nullable|string|max:100',
            'encabezado.fecha'                => 'nullable|date',
            'encabezado.banco_receptor'       => 'nullable|string|max:255',
            'encabezado.monto_deposito'       => 'nullable|numeric',
            'encabezado.tipo_comprobante'     => 'nullable|string|max:50',
            'encabezado.cliente_id'           => 'nullable',
            'encabezado.nuevo_cliente_nombre' => 'nullable|string|max:255',
            'encabezado.metodo_pago'          => 'nullable|string|in:PPD,PUE,ppd,pue',
        ], [
            'filas.*.referencia.required' => 'Todas las operaciones necesitan una referencia.',
            'filas.*.referencia.distinct' => 'Hay referencias repetidas en el desglose.',
        ]);
 
        $ingreso = IngresoConciliado::find($id);
        if (!$ingreso) {
            return response()->json(['error' => 'El ingreso solicitado no existe.'], 404);
        }
 
        // Con complemento timbrado el ingreso se puede editar, menos los honorarios (la factura que salda el REP)
        $honorariosBloqueados = $this->honorariosBloqueados($ingreso);
 
        // Nombre del cliente (catálogo o captura manual)
        $clienteNombre = '';
        if (!empty($ingreso->cliente_id)) {
            $empresa = Empresas::find($ingreso->cliente_id);
            $clienteNombre = $empresa ? (string) $empresa->nombre : '';
        } else {
            $clienteNombre = (string) ($ingreso->getRawOriginal('cliente') ?? '');
        }
 
        $tipo = $this->detectarTipoDesglose($ingreso->sucursal_origen, $clienteNombre);
 
        $camposNumericos = [
            'monto_cfdi', 'anticipo', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras',
            'llc', 'garantias', 'desglose_naviera', 'pago_proveedor', 'ganancia',
            'monto_llc_usd' // Informativo: no forma parte del GPC
        ];
 
        $camposTexto = [
            'proveedor_maniobras', 'factura_maniobras',
            'proveedor_flete', 'factura_flete',
            'proveedor_muestras', 'factura_muestras',
            'proveedor_llc', 'factura_llc'
        ];
 
        // Estatus de pago al proveedor por concepto (NULL = pendiente)
        $camposEstatus = [
            'estatus_pago_maniobras',
            'estatus_pago_flete',
            'estatus_pago_muestras',
            'estatus_pago_llc'
        ];
        $estatusPermitidos = ['PAGADO', 'PAGADO POR ANT', 'PAGO DIRECTO', 'HONORARIOS'];
        $pagosDirectosPorConcepto = []; // se descuentan de los totales del ingreso
 
        $conceptosGpcPorTipo = [
            'manzanillo'      => ['anticipo', 'garantias', 'desglose_naviera', 'impuestos', 'flete'],
            'intshipperts'    => ['anticipo', 'garantias', 'desglose_naviera', 'impuestos', 'flete'],
            'transportactics' => [],
            'general'         => ['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc'],
        ];
        $conceptosGpc = $conceptosGpcPorTipo[$tipo];

        // Columnas de la factura que salda el REP: no cambian con complemento timbrado
        $camposFactura = in_array($tipo, ['transportactics', 'intshipperts'], true)
            ? ['flete', 'monto_cfdi']
            : ['monto_cfdi'];
 
        $convertir = function ($valor) {
            if ($valor === null || $valor === '') {
                return 0.0;
            }
            if (is_int($valor) || is_float($valor)) {
                return (float) $valor;
            }
            $limpio = str_replace(['$', ',', ' '], '', (string) $valor);
            return is_numeric($limpio) ? (float) $limpio : 0.0;
        };
 
        DB::beginTransaction();
        try {
            $filas = (array) $request->input('filas', []);
            $ahora = now();

            // 0. Datos del ingreso: fecha, banco, cliente, depósito y tipo de comprobante
            $depositoAnterior = round((float) $ingreso->monto_deposito, 2);
            $encabezado = (array) $request->input('encabezado', []);
            if (!empty($encabezado)) {
                // Sucursal y tipo de operación ("NOGALES IMPO", "MANZANILLO"...). Con complemento timbrado no se cambia:
                // la serie y el concepto del REP dependen de la sucursal.
                $sucursalNueva = strtoupper(trim((string) ($encabezado['sucursal_origen'] ?? '')));
                if ($sucursalNueva !== '' && $sucursalNueva !== strtoupper((string) $ingreso->sucursal_origen)) {
                    if ($honorariosBloqueados) {
                        DB::rollBack();
                        return response()->json(['error' => 'El complemento de este ingreso ya está timbrado; no se puede cambiar la sucursal.'], 422);
                    }
                    $ingreso->sucursal_origen = $sucursalNueva;
                }
                if (!empty($encabezado['fecha'])) {
                    $ingreso->fecha = \Carbon\Carbon::parse($encabezado['fecha'])->toDateString();
                }
                if (array_key_exists('banco_receptor', $encabezado)) {
                    $ingreso->banco_receptor = $encabezado['banco_receptor'] ?: null;
                }
                if (isset($encabezado['monto_deposito']) && $encabezado['monto_deposito'] !== '') {
                    $ingreso->monto_deposito = round($convertir($encabezado['monto_deposito']), 2);
                }
                if (!empty($encabezado['tipo_comprobante'])) {
                    $ingreso->tipo_comprobante = $encabezado['tipo_comprobante'];
                }
                // Método de pago (PPD / PUE): el TXT del REP lo necesita. Vacío = se deja el que tenía.
                $metodoPago = strtoupper(trim((string) ($encabezado['metodo_pago'] ?? '')));
                if (in_array($metodoPago, ['PPD', 'PUE'], true)) {
                    $ingreso->metodo_pago = $metodoPago;
                }
                // Cliente: del catálogo o capturado a mano (misma regla que update())
                if (!empty($encabezado['cliente_id']) && is_numeric($encabezado['cliente_id'])) {
                    $ingreso->cliente_id = (int) $encabezado['cliente_id'];
                    $ingreso->cliente = null;
                    $empresa = Empresas::find($ingreso->cliente_id);
                    $clienteNombre = $empresa ? (string) $empresa->nombre : $clienteNombre;
                } elseif (!empty($encabezado['nuevo_cliente_nombre'])) {
                    $ingreso->cliente_id = null;
                    $ingreso->cliente = strtoupper(trim($encabezado['nuevo_cliente_nombre']));
                    $clienteNombre = $ingreso->cliente;
                }
                $ingreso->save();
            }
            $depositoCambio = abs(round((float) $ingreso->monto_deposito, 2) - $depositoAnterior) > 0.004;

            // Montos de factura ya guardados (para respetarlos si hay complemento timbrado)
            $facturaGuardada = DB::table('ingreso_operacion')
                ->where('ingreso_id', $ingreso->id)
                ->get()
                ->keyBy(function ($f) {
                    return trim((string) $f->referencia);
                });

            // Check "Desglose de anticipo": solo Manzanillo
            if ($tipo === 'manzanillo' && $request->has('desglose_anticipo')) {
                DB::table('ingresos_conciliados')
                    ->where('id', $ingreso->id)
                    ->update(['desglose_anticipo' => $request->boolean('desglose_anticipo') ? 1 : 0]);
            }

            // Renglones con complemento ya generado: no se modifican ni se borran
            $referenciasBloqueadas = DB::table('ingreso_operacion')
                ->where('ingreso_id', $ingreso->id)
                ->whereNotNull('complemento_pago_id')
                ->pluck('referencia')
                ->map(function ($ref) {
                    return trim((string) $ref);
                })
                ->all();
 
            // 1. Quitar las filas que el usuario eliminó en el modal
            $referenciasOriginales = collect($filas)
                ->pluck('referencia_original')
                ->filter(function ($ref) {
                    return $ref !== null && trim((string) $ref) !== '';
                })
                ->values()
                ->all();
 
            $consultaBorrar = DB::table('ingreso_operacion')
                ->where('ingreso_id', $ingreso->id)
                ->whereNull('complemento_pago_id');
            if ($honorariosBloqueados) {
                // Una operación con factura en el REP timbrado no se puede quitar
                foreach ($camposFactura as $campoFactura) {
                    $consultaBorrar->where(function ($q) use ($campoFactura) {
                        $q->whereNull($campoFactura)->orWhere($campoFactura, 0);
                    });
                }
            }
            if (!empty($referenciasOriginales)) {
                $consultaBorrar->whereNotIn('referencia', $referenciasOriginales);
            }
            $consultaBorrar->delete();
 
            // 2. Actualizar las existentes e insertar las nuevas
            foreach ($filas as $fila) {
                $referenciaOriginal = isset($fila['referencia_original']) ? trim((string) $fila['referencia_original']) : '';

                // Ya se mandó a complemento: se deja tal cual
                if ($referenciaOriginal !== '' && in_array($referenciaOriginal, $referenciasBloqueadas, true)) {
                    continue;
                }

                $datos = [
                    'referencia'         => trim((string) $fila['referencia']),
                    // Complemento por operación: solo Manzanillo
                    'enviar_complemento' => ($tipo === 'manzanillo' && !empty($fila['enviar_complemento'])) ? 1 : 0,
                    'updated_at'         => $ahora,
                ];

                // La fecha del renglón solo se usa en Manzanillo; las demás sucursales no la tocan
                if ($tipo === 'manzanillo') {
                    $datos['fecha'] = !empty($fila['fecha'])
                        ? \Carbon\Carbon::parse($fila['fecha'])->toDateString()
                        : $ahora->toDateString();
                }

                // Operación y folio que vienen de la referencia del Google Sheet.
                // El folio es el que liga el abono con su factura de honorarios y su nota de cargo.
                $operacionId = isset($fila['operacion_id']) && is_numeric($fila['operacion_id']) ? (int) $fila['operacion_id'] : null;
                $operacionType = trim((string) ($fila['operacion_type'] ?? ''));
                $datos['operacion_id']   = $operacionId;
                $datos['operacion_type'] = $operacionId && $operacionType !== '' ? $operacionType : 'GENERICO';

                $folioFactura = $this->normalizarFolioFactura($fila['folio_factura'] ?? '');
                $datos['folio_factura'] = ($folioFactura !== '' && strlen($folioFactura) !== 7) ? $folioFactura : null;

                // Total facturado del folio (para calcular lo pendiente). Si no viene, se deja el que ya tenía.
                $honorariosFacturado = round((float) ($fila['honorarios_facturado'] ?? 0), 2);
                $gpcFacturado = round((float) ($fila['gpc_facturado'] ?? 0), 2);
                if ($honorariosFacturado > 0) {
                    $datos['honorarios_facturado'] = $honorariosFacturado;
                }
                if ($gpcFacturado > 0) {
                    $datos['gpc_facturado'] = $gpcFacturado;
                }
 
                foreach ($camposNumericos as $campo) {
                    $datos[$campo] = round($convertir($fila[$campo] ?? 0), 2);
                }
 
                foreach ($camposTexto as $campo) {
                    $valorTexto = isset($fila[$campo]) ? trim((string) $fila[$campo]) : '';
                    $datos[$campo] = $valorTexto === '' ? null : $valorTexto;
                }
 
                foreach ($camposEstatus as $campo) {
                    $valorEstatus = isset($fila[$campo]) ? strtoupper(trim((string) $fila[$campo])) : '';
                    $datos[$campo] = in_array($valorEstatus, $estatusPermitidos, true) ? $valorEstatus : null;
                }
                $detalle = $this->normalizarDetalleManiobras($fila['detalle_maniobras'] ?? null);

                if (!empty($detalle)) {
                    // La columna maniobras siempre es la suma de sus conceptos
                    $datos['maniobras'] = round(array_sum(array_column($detalle, 'monto')), 2);

                    // Proveedor/factura "principal" para vistas que solo leen una columna
                    $conProveedor = array_values(array_filter($detalle, fn($l) => !empty($l['proveedor'])));
                    $datos['proveedor_maniobras'] = $conProveedor[0]['proveedor'] ?? null;
                    $conFactura = array_values(array_filter($detalle, fn($l) => !empty($l['factura'])));
                    $datos['factura_maniobras'] = $conFactura[0]['factura'] ?? null;

                    // Estatus general: solo si todas las líneas tienen el mismo
                    $estatusUnicos = array_values(array_unique(array_map(fn($l) => $l['estatus'] ?? '', $detalle)));
                    $datos['estatus_pago_maniobras'] = (count($estatusUnicos) === 1 && $estatusUnicos[0] !== '') ? $estatusUnicos[0] : null;
                }

                $datos['detalle_maniobras'] = empty($detalle) ? null : json_encode($detalle, JSON_UNESCAPED_UNICODE);

                // Pago directo / honorarios del Sheet: informativo, no suma al GPC ni a los totales
                $pagosDirectos = $this->normalizarPagosDirectos($fila['pagos_directos'] ?? null);
                $datos['pagos_directos'] = empty($pagosDirectos) ? null : json_encode($pagosDirectos, JSON_UNESCAPED_UNICODE);

                // Complemento timbrado: la factura (honorarios / flete) y su folio se quedan como estaban
                if ($honorariosBloqueados) {
                    $guardada = $referenciaOriginal !== '' ? $facturaGuardada->get($referenciaOriginal) : null;
                    foreach ($camposFactura as $campoFactura) {
                        $datos[$campoFactura] = $guardada ? round((float) $guardada->{$campoFactura}, 2) : 0.0;
                    }
                    if ($guardada) {
                        $datos['folio_factura'] = $guardada->folio_factura;
                        if ((float) $guardada->monto_cfdi > 0) {
                            $datos['operacion_id']   = $guardada->operacion_id;
                            $datos['operacion_type'] = $guardada->operacion_type;
                        }
                    }
                }

                // Intshipperts: lo cobrado en la operación es la factura más el ALMAN
                if ($tipo === 'intshipperts') {
                    $datos['monto_cfdi'] = round($datos['flete'] + $datos['anticipo'], 2);
                }

                // Pago directo / honorarios: se ve en su concepto pero no suma al GPC
                $pdFila = [];
                foreach ($pagosDirectos as $pd) {
                    $clavePd = $this->clavePagoDirecto($pd);
                    if ($clavePd !== null) {
                        $pdFila[$clavePd] = ($pdFila[$clavePd] ?? 0) + (float) $pd['monto'];
                        $pagosDirectosPorConcepto[$clavePd] = ($pagosDirectosPorConcepto[$clavePd] ?? 0) + (float) $pd['monto'];
                    }
                }

                $gpcFila = 0;
                foreach ($conceptosGpc as $concepto) {
                    $gpcFila += $datos[$concepto] - ($pdFila[$concepto] ?? 0);
                }
                $datos['monto_gpc'] = round($gpcFila, 2);

                // Sin honorarios no hay factura que saldar: no puede ir al complemento
                if ($datos['monto_cfdi'] <= 0) {
                    $datos['enviar_complemento'] = 0;
                }
 
                if ($referenciaOriginal !== '') {
                    DB::table('ingreso_operacion')
                        ->where('ingreso_id', $ingreso->id)
                        ->where('referencia', $referenciaOriginal)
                        ->whereNull('complemento_pago_id')
                        ->update($datos);
                } else {
                    DB::table('ingreso_operacion')->insert(array_merge($datos, [
                        'ingreso_id' => $ingreso->id,
                        'created_at' => $ahora,
                    ]));
                }
            }
 
            // 3. Recalcular totales del ingreso (opcional, activado por defecto)
            $filasGuardadas = DB::table('ingreso_operacion')->where('ingreso_id', $ingreso->id)->get();

            // Referencia y folios del ingreso = los de su desglose.
            // Si se registró como "ANTICIPO CLIENTE" y después se agregan pedimentos o folios, se suman a la referencia.
            if ($filasGuardadas->count() > 0) {
                $referenciasDesglose = $filasGuardadas
                    ->sortBy('created_at')
                    ->pluck('referencia')
                    ->map(function ($r) {
                        return trim((string) $r);
                    })
                    ->filter()
                    ->unique(function ($r) {
                        return mb_strtoupper($r);
                    })
                    ->values();

                $foliosDesglose = $filasGuardadas
                    ->pluck('folio_factura')
                    ->map(function ($f) {
                        return trim((string) $f);
                    })
                    ->filter()
                    ->unique()
                    ->values();

                $cambiosReferencia = [];
                if ($referenciasDesglose->isNotEmpty()) {
                    $cambiosReferencia['referencia'] = $referenciasDesglose->implode(', ');
                }
                if ($foliosDesglose->isNotEmpty()) {
                    $cambiosReferencia['folio_sc'] = $foliosDesglose->implode(', ');
                }
                if (!empty($cambiosReferencia)) {
                    DB::table('ingresos_conciliados')->where('id', $ingreso->id)->update($cambiosReferencia);
                    foreach ($cambiosReferencia as $columna => $valor) {
                        $ingreso->{$columna} = $valor;
                    }
                    // El modelo no debe volver a guardar estos campos con su valor anterior
                    if (method_exists($ingreso, 'syncOriginalAttributes')) {
                        $ingreso->syncOriginalAttributes(array_keys($cambiosReferencia));
                    }
                }
            }
            $totalesRecalculados = false;
 
            if ($request->boolean('recalcular_totales', true) && $filasGuardadas->count() > 0) {
                // Totales del ingreso sin el pago directo / honorarios
                $suma = function ($campo) use ($filasGuardadas, $pagosDirectosPorConcepto) {
                    return round((float) $filasGuardadas->sum($campo) - ($pagosDirectosPorConcepto[$campo] ?? 0), 2);
                };
 
                $ingreso->impuestos        = $suma('impuestos');
                $ingreso->eci              = $suma('eci');
                $ingreso->maniobras        = $suma('maniobras');
                $ingreso->flete            = $suma('flete');
                $ingreso->muestras         = $suma('muestras');
                $ingreso->llc              = $suma('llc');
                $ingreso->garantias        = $suma('garantias');
                $ingreso->desglose_naviera = $suma('desglose_naviera');
                $ingreso->pago_proveedor   = $suma('pago_proveedor');
 
                // Misma regla que store(): Almacenadoras nunca lleva anticipo
                $ingreso->anticipo = str_contains(strtoupper($clienteNombre), 'ALMACENADORA') ? 0 : $suma('anticipo');
 
                if ($tipo === 'transportactics') {
                    $ingreso->total_gpc = 0;
                    $ingreso->ganancia  = round($ingreso->flete - $ingreso->pago_proveedor, 2);
                } elseif ($tipo === 'manzanillo' || $tipo === 'intshipperts') {
                    $ingreso->honorarios = $suma('monto_cfdi');
                    $ingreso->total_gpc  = round(
                        $ingreso->anticipo + $ingreso->garantias + $ingreso->desglose_naviera + $ingreso->impuestos + $ingreso->flete,
                        2
                    );
                } else {
                    $ingreso->honorarios = $suma('monto_cfdi');
                    $ingreso->total_gpc  = round(
                        $ingreso->impuestos + $ingreso->eci + $ingreso->maniobras + $ingreso->flete + $ingreso->muestras + $ingreso->llc,
                        2
                    );
                }
 
                $ingreso->save();
                $this->sincronizarSaldoFavor($ingreso, true);
                $totalesRecalculados = true;
            } elseif ($depositoCambio) {
                // Cambió el depósito sin recalcular totales: el saldo a favor / en contra sí cambia
                $this->sincronizarSaldoFavor($ingreso, $filasGuardadas->count() > 0);
            }
 
            DB::commit();
 
            $ingresoActualizado = $this->obtenerIngresoParaDesglose($ingreso->id);
 
            return response()->json([
                'success'   => true,
                'message'   => $totalesRecalculados
                    ? 'Desglose guardado y totales del ingreso actualizados.'
                    : 'Desglose guardado. Los totales del ingreso no se modificaron.',
                'ingreso'   => $ingresoActualizado,
                'tipo'      => $tipo,
                'bloqueado' => $this->ingresoBloqueado($ingresoActualizado),
                'honorarios_bloqueados' => $this->honorariosBloqueados($ingresoActualizado),
                'moneda'    => $this->detectarMonedaIngreso($ingresoActualizado->banco_receptor),
                'filas'     => $this->obtenerFilasDesglose($ingreso->id),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[actualizarDesglose] ' . $e->getMessage(), [
                'ingreso_id' => $id,
                'archivo'    => $e->getFile(),
                'linea'      => $e->getLine(),
            ]);
            return response()->json(['error' => 'Error al guardar el desglose: ' . $e->getMessage()], 500);
        }
    }
 
    /**
     * Filas de ingreso_operacion con el número de pedimento de su operación vinculada.
     */
    private function obtenerFilasDesglose($ingresoId)
    {
        $filas = DB::table('ingreso_operacion')
            ->where('ingreso_id', $ingresoId)
            ->orderBy('created_at', 'asc')
            ->orderBy('referencia', 'asc')
            ->get();
 
        $idsImpo = [];
        $idsExpo = [];
        foreach ($filas as $fila) {
            if (empty($fila->operacion_id)) {
                continue;
            }
            $tipoOp = strtoupper((string) $fila->operacion_type);
            if (str_contains($tipoOp, 'IMPORTACION')) {
                $idsImpo[] = $fila->operacion_id;
            } elseif (str_contains($tipoOp, 'EXPORTACION')) {
                $idsExpo[] = $fila->operacion_id;
            }
        }
 
        $pedimentosImpo = empty($idsImpo) ? collect() : DB::table('operaciones_importacion')
            ->join('pedimiento', 'operaciones_importacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
            ->whereIn('operaciones_importacion.id_importacion', array_unique($idsImpo))
            ->pluck('pedimiento.num_pedimiento', 'operaciones_importacion.id_importacion');
 
        $pedimentosExpo = empty($idsExpo) ? collect() : DB::table('operaciones_exportacion')
            ->join('pedimiento', 'operaciones_exportacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
            ->whereIn('operaciones_exportacion.id_exportacion', array_unique($idsExpo))
            ->pluck('pedimiento.num_pedimiento', 'operaciones_exportacion.id_exportacion');
 
        return $filas->map(function ($fila) use ($pedimentosImpo, $pedimentosExpo) {
            $tipoOp = strtoupper((string) $fila->operacion_type);
            $fila->pedimento = null;
 
            if (!empty($fila->operacion_id)) {
                if (str_contains($tipoOp, 'IMPORTACION')) {
                    $fila->pedimento = $pedimentosImpo->get($fila->operacion_id);
                } elseif (str_contains($tipoOp, 'EXPORTACION')) {
                    $fila->pedimento = $pedimentosExpo->get($fila->operacion_id);
                }
            }
            $fila->detalle_maniobras = $this->normalizarDetalleManiobras($fila->detalle_maniobras ?? null);
            $fila->pagos_directos = $this->normalizarPagosDirectos($fila->pagos_directos ?? null);
            return $fila;
        })->values();
    }
 
    /**
     * Moneda del ingreso según la cuenta bancaria receptora (misma regla que obtenerTipoCambio).
     */
    private function detectarMonedaIngreso($banco): string
    {
        $bancoUpper = strtoupper((string) $banco);
        $esDolares = str_contains($bancoUpper, 'DLLS') || str_contains($bancoUpper, 'USD')
                  || str_contains($bancoUpper, 'DOLARES') || str_contains($bancoUpper, 'DLL');
 
        return $esDolares ? 'USD' : 'MXN';
    }
 
    /**
     * Ingreso con el nombre del cliente resuelto (catálogo o captura manual).
     */
    private function obtenerIngresoParaDesglose($id)
    {
        return IngresoConciliado::leftJoin('empresas', 'ingresos_conciliados.cliente_id', '=', 'empresas.id')
            ->select(
                'ingresos_conciliados.*',
                DB::raw('COALESCE(empresas.nombre, ingresos_conciliados.cliente) as cliente_nombre')
            )
            ->where('ingresos_conciliados.id', $id)
            ->firstOrFail();
    }
 
    /**
     * Determina qué columnas aplican al ingreso (mismo orden de prioridad que IngresoCard.vue).
     */
    private function detectarTipoDesglose($sucursal, $cliente = null): string
    {
        $sucursalUpper = strtoupper((string) $sucursal);

        if (str_contains($sucursalUpper, 'INTSHIPPERT')) {
            return 'intshipperts';
        }
        if (str_contains($sucursalUpper, 'TRANSPORTACTIC')) {
            return 'transportactics';
        }
        if (str_contains($sucursalUpper, 'MANZANILLO') || str_contains($sucursalUpper, 'ZLO')) {
            return 'manzanillo';
        }
        return 'general';
    }

    private function tieneComplementosPorOperacion($ingresoId): bool
    {
        return DB::table('ingreso_operacion')
            ->where('ingreso_id', $ingresoId)
            ->whereNotNull('complemento_pago_id')
            ->exists();
    }

    /**
     * Descarga en Excel la pestaña "Pagos a proveedores" del desglose de un ingreso.
     * GET /ingresos-conciliados/{id}/desglose/excel
     */
    public function exportarDesgloseExcel($id)
    {
        try {
            $ingreso = $this->obtenerIngresoParaDesglose($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'El ingreso solicitado no existe.'], 404);
        }

        try {
            if ($this->detectarTipoDesglose($ingreso->sucursal_origen) !== 'general') {
                return response()->json(['error' => 'Este ingreso no maneja pagos a proveedores.'], 422);
            }

            $filas      = $this->obtenerFilasDesglose($ingreso->id);
            $monedaBase = $this->detectarMonedaIngreso($ingreso->banco_receptor);
            $bloques    = $this->bloquesPagosProveedor($filas, $monedaBase);

            if (empty($bloques)) {
                return response()->json(['error' => 'No hay pagos a proveedores con monto o proveedor para descargar.'], 422);
            }

            $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $libro->getProperties()->setCreator('InTactics')->setTitle('Pagos a proveedores');

            $hoja = $libro->getActiveSheet();
            $hoja->setTitle('Pagos a proveedores');

            $azul       = 'FF2A3A4D';
            $grisBorde  = 'FFD1D5DB';
            $grisFuerte = 'FF9CA3AF';
            $formatoMonto = '#,##0.00';
            $tipoTexto  = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;

            $relleno = function ($argb) {
                return ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['argb' => $argb]];
            };
            $bordesFinos = [
                'allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['argb' => $grisBorde]],
            ];
            $bordeSuperiorGrueso = [
                'top' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM, 'color' => ['argb' => $grisFuerte]],
            ];
            $centro    = \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER;
            $derecha   = \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT;
            $enMedio   = \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER;

            // Anchos: A Sucursal, B Cliente, C Pedimento, D PXCC, E Proveedor, F Factura P., G Monto, H Moneda, I Factura SC, J Estatus
            $anchos = ['A' => 10, 'B' => 34, 'C' => 16, 'D' => 18, 'E' => 32, 'F' => 18, 'G' => 16, 'H' => 10, 'I' => 16, 'J' => 18];
            foreach ($anchos as $columna => $ancho) {
                $hoja->getColumnDimension($columna)->setWidth($ancho);
            }

            $sucursalCorta = $this->sucursalCortaDesglose($ingreso->sucursal_origen);
            $cliente       = (string) ($ingreso->cliente_nombre ?: 'Sin nombre');

            // Encabezado del reporte
            $hoja->mergeCells('A1:J1');
            $hoja->setCellValue('A1', 'Pagos a proveedores');
            $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setARGB($azul);

            $hoja->mergeCells('A2:J2');
            $hoja->setCellValue('A2', 'Cliente: ' . $cliente);
            $hoja->getStyle('A2')->getFont()->setBold(true)->setSize(12);

            $hoja->mergeCells('A3:J3');
            $hoja->setCellValue('A3', 'Sucursal: ' . ($ingreso->sucursal_origen ?: 'N/A')
                . '   ·   Fecha: ' . ($ingreso->fecha ?: '')
                . '   ·   Banco: ' . ($ingreso->banco_receptor ?: 'N/E'));

            $hoja->mergeCells('A4:J4');
            $hoja->setCellValueExplicit('A4', 'Ref: ' . ($ingreso->folio_sc ?: ($ingreso->referencia ?: 'N/A')), $tipoTexto);

            // Encabezados de la tabla (fila 6)
            $hoja->fromArray(['Sucursal', 'Cliente', 'Pedimento', 'PXCC', 'Proveedor', 'Factura P.', 'Monto', 'Moneda', 'Factura SC', 'Estatus'], null, 'A6');
            $hoja->getStyle('A6:J6')->applyFromArray([
                'font'      => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill'      => $relleno($azul),
                'alignment' => ['horizontal' => $centro, 'vertical' => $enMedio],
                'borders'   => $bordesFinos,
            ]);
            $hoja->getRowDimension(6)->setRowHeight(22);
            $hoja->freezePane('A7');

            // Detalle: una fila por concepto, agrupadas por operación
            $r = 7;
            foreach ($bloques as $indiceBloque => $bloque) {
                $inicio = $r;

                foreach ($bloque['lineas'] as $linea) {
                    $hoja->setCellValue("A{$r}", $sucursalCorta);
                    $hoja->setCellValue("B{$r}", $cliente);
                    $hoja->setCellValueExplicit("C{$r}", $bloque['pedimento'], $tipoTexto);
                    $hoja->setCellValue("D{$r}", $linea['concepto']);
                    $hoja->setCellValueExplicit("E{$r}", $linea['proveedor'], $tipoTexto);
                    $hoja->setCellValueExplicit("F{$r}", $linea['factura'], $tipoTexto);
                    $hoja->setCellValue("G{$r}", $linea['monto']);
                    $hoja->setCellValue("H{$r}", $linea['moneda']);
                    $hoja->setCellValueExplicit("I{$r}", $bloque['folio_sc'], $tipoTexto);
                    $hoja->setCellValue("J{$r}", $this->etiquetaEstatusPago($linea['estatus']));

                    $hoja->getStyle("A{$r}:J{$r}")->applyFromArray([
                        'alignment' => ['horizontal' => $centro, 'vertical' => $enMedio],
                        'borders'   => $bordesFinos,
                    ]);
                    $hoja->getStyle("B{$r}")->getAlignment()->setWrapText(true);
                    $hoja->getStyle("G{$r}")->applyFromArray([
                        'font'      => ['bold' => true],
                        'alignment' => ['horizontal' => $derecha],
                    ]);
                    $hoja->getStyle("G{$r}")->getNumberFormat()->setFormatCode($formatoMonto);
                    $hoja->getStyle("J{$r}")->getFont()->setBold(true);

                    if ($linea['es_detalle']) {
                        $hoja->getStyle("D{$r}:H{$r}")->applyFromArray(['fill' => $relleno('FFFFFBEB')]);
                    }

                    if ($linea['estatus'] === 'PAGADO') {
                        $hoja->getStyle("J{$r}")->applyFromArray([
                            'fill' => $relleno('FFDCFCE7'),
                            'font' => ['bold' => true, 'color' => ['argb' => 'FF166534']],
                        ]);
                    } elseif ($linea['estatus'] === 'PAGADO POR ANT') {
                        $hoja->getStyle("J{$r}")->applyFromArray(['fill' => $relleno('FFFDE047')]);
                    }

                    $r++;
                }

                $fin = $r - 1;

                // Sucursal, cliente, pedimento y factura SC combinados por operación
                if ($fin > $inicio) {
                    foreach (['A', 'B', 'C', 'I'] as $columna) {
                        $hoja->mergeCells("{$columna}{$inicio}:{$columna}{$fin}");
                    }
                }

                // Línea gruesa entre operaciones
                if ($indiceBloque > 0) {
                    $hoja->getStyle("A{$inicio}:J{$inicio}")->applyFromArray(['borders' => $bordeSuperiorGrueso]);
                }
            }

            // Subtotales por proveedor y totales por moneda
            $subtotales = [];
            $totales = [];
            foreach ($bloques as $bloque) {
                foreach ($bloque['lineas'] as $linea) {
                    if ($linea['monto'] == 0) {
                        continue;
                    }
                    $nombre = $linea['proveedor'] !== '' ? $linea['proveedor'] : 'Sin proveedor';
                    $llave  = $nombre . '|' . $linea['moneda'];
                    $pagado = !empty($linea['estatus']);

                    if (!isset($subtotales[$llave])) {
                        $subtotales[$llave] = ['proveedor' => $nombre, 'moneda' => $linea['moneda'], 'total' => 0, 'pendiente' => 0];
                    }
                    $subtotales[$llave]['total'] = round($subtotales[$llave]['total'] + $linea['monto'], 2);
                    if (!$pagado) {
                        $subtotales[$llave]['pendiente'] = round($subtotales[$llave]['pendiente'] + $linea['monto'], 2);
                    }

                    if (!isset($totales[$linea['moneda']])) {
                        $totales[$linea['moneda']] = ['moneda' => $linea['moneda'], 'total' => 0, 'pendiente' => 0, 'pagado' => 0];
                    }
                    $totales[$linea['moneda']]['total'] = round($totales[$linea['moneda']]['total'] + $linea['monto'], 2);
                    if ($pagado) {
                        $totales[$linea['moneda']]['pagado'] = round($totales[$linea['moneda']]['pagado'] + $linea['monto'], 2);
                    } else {
                        $totales[$linea['moneda']]['pendiente'] = round($totales[$linea['moneda']]['pendiente'] + $linea['monto'], 2);
                    }
                }
            }

            // MXN primero, después USD
            uasort($totales, function ($a, $b) {
                return ($a['moneda'] === 'MXN' ? 0 : 1) <=> ($b['moneda'] === 'MXN' ? 0 : 1);
            });

            $r++; // fila en blanco

            foreach ($subtotales as $sub) {
                $hoja->mergeCells("A{$r}:F{$r}");
                $hoja->mergeCells("I{$r}:J{$r}");
                $hoja->setCellValueExplicit("A{$r}", $sub['proveedor'], $tipoTexto);
                $hoja->setCellValue("G{$r}", $sub['total']);
                $hoja->setCellValue("H{$r}", $sub['moneda']);
                $hoja->setCellValue("I{$r}", $sub['pendiente'] > 0 ? 'Pendiente: $' . number_format($sub['pendiente'], 2) : 'Liquidado');

                $hoja->getStyle("A{$r}:J{$r}")->applyFromArray([
                    'fill'    => $relleno('FFEFF6FF'),
                    'borders' => $bordesFinos,
                ]);
                $hoja->getStyle("A{$r}")->applyFromArray(['font' => ['bold' => true], 'alignment' => ['horizontal' => $derecha]]);
                $hoja->getStyle("G{$r}")->getFont()->setBold(true);
                $hoja->getStyle("G{$r}")->getNumberFormat()->setFormatCode($formatoMonto);
                $hoja->getStyle("H{$r}")->getAlignment()->setHorizontal($centro);
                $hoja->getStyle("I{$r}")->getFont()->setBold(true)->getColor()->setARGB($sub['pendiente'] > 0 ? 'FFC2410C' : 'FF15803D');
                $r++;
            }

            foreach ($totales as $t) {
                $hoja->mergeCells("A{$r}:F{$r}");
                $hoja->mergeCells("I{$r}:J{$r}");
                $hoja->setCellValue("A{$r}", "Total a pagar al proveedor ({$t['moneda']})");
                $hoja->setCellValue("G{$r}", $t['total']);
                $hoja->setCellValue("H{$r}", $t['moneda']);
                $hoja->setCellValue("I{$r}", 'Pendiente: $' . number_format($t['pendiente'], 2) . '  ·  Pagado: $' . number_format($t['pagado'], 2));

                $hoja->getStyle("A{$r}:J{$r}")->applyFromArray([
                    'font'    => ['bold' => true],
                    'fill'    => $relleno('FFF3F4F6'),
                    'borders' => $bordesFinos,
                ]);
                $hoja->getStyle("A{$r}:J{$r}")->applyFromArray(['borders' => $bordeSuperiorGrueso]);
                $hoja->getStyle("A{$r}")->getAlignment()->setHorizontal($derecha);
                $hoja->getStyle("G{$r}")->getNumberFormat()->setFormatCode($formatoMonto);
                $hoja->getStyle("H{$r}")->getAlignment()->setHorizontal($centro);
                $r++;
            }

            // Nombre del archivo
            $limpiar = function ($texto) {
                $texto = \Illuminate\Support\Str::ascii((string) $texto);
                $texto = preg_replace('/[^A-Za-z0-9]+/', '_', $texto);
                return substr(trim($texto, '_'), 0, 40);
            };
            $nombreArchivo = implode('_', array_filter([
                'Pagos_proveedores',
                $limpiar($cliente),
                $limpiar($ingreso->fecha),
            ])) . '.xlsx';

            $escritor = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro);

            return response()->streamDownload(function () use ($escritor, $libro) {
                $escritor->save('php://output');
                $libro->disconnectWorksheets();
            }, $nombreArchivo, [
                'Content-Type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0, no-cache, no-store',
            ]);
        } catch (\Exception $e) {
            Log::error('[exportarDesgloseExcel] ' . $e->getMessage(), ['ingreso_id' => $id, 'linea' => $e->getLine()]);
            return response()->json(['error' => 'No se pudo generar el Excel: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Líneas de "Pagos a proveedores" por operación, en el mismo orden que el modal de desglose.
     * Las maniobras con detalle se separan en una línea por concepto. Se omiten las líneas sin monto ni proveedor.
     */
    private function bloquesPagosProveedor($filas, string $monedaBase): array
    {
        // [concepto, campo monto, campo proveedor, campo factura, campo estatus, campo monto USD]
        $conceptos = [
            ['Impuestos', 'impuestos', 'proveedor_impuestos', 'factura_impuestos', 'estatus_pago_impuestos', null],
            ['ECI',       'eci',       'proveedor_eci',       'factura_eci',       'estatus_pago_eci',       null],
            ['Maniobras', 'maniobras', 'proveedor_maniobras', 'factura_maniobras', 'estatus_pago_maniobras', null],
            ['Flete',     'flete',     'proveedor_flete',     'factura_flete',     'estatus_pago_flete',     null],
            ['Muestras',  'muestras',  'proveedor_muestras',  'factura_muestras',  'estatus_pago_muestras',  null],
            ['LLC',       'llc',       'proveedor_llc',       'factura_llc',       'estatus_pago_llc',       'monto_llc_usd'],
        ];

        $bloques = [];

        foreach ($filas as $fila) {
            $lineas = [];

            foreach ($conceptos as [$concepto, $campoMonto, $campoProveedor, $campoFactura, $campoEstatus, $campoUsd]) {

                // Maniobras desglosadas: una línea por concepto (ferroviarias, fumigación…)
                if ($campoMonto === 'maniobras' && !empty($fila->detalle_maniobras)) {
                    foreach ($fila->detalle_maniobras as $det) {
                        $linea = [
                            'concepto'   => strtoupper((string) ($det['concepto'] ?? 'MANIOBRAS')),
                            'proveedor'  => strtoupper(trim((string) ($det['proveedor'] ?? ''))),
                            'factura'    => trim((string) ($det['factura'] ?? '')),
                            'monto'      => round($this->aNumero($det['monto'] ?? 0), 2),
                            'moneda'     => $monedaBase,
                            'estatus'    => (string) ($det['estatus'] ?? ''),
                            'es_detalle' => true,
                        ];
                        if ($linea['monto'] != 0 || $linea['proveedor'] !== '') {
                            $lineas[] = $linea;
                        }
                    }
                    continue;
                }

                $monto  = round($this->aNumero($fila->{$campoMonto} ?? 0), 2);
                $moneda = $monedaBase;

                // La LLC se paga en dólares
                if ($campoUsd) {
                    $montoUsd = round($this->aNumero($fila->{$campoUsd} ?? 0), 2);
                    if ($montoUsd != 0) {
                        $monto  = $montoUsd;
                        $moneda = 'USD';
                    }
                }

                $linea = [
                    'concepto'   => strtoupper($concepto),
                    'proveedor'  => strtoupper(trim((string) ($fila->{$campoProveedor} ?? ''))),
                    'factura'    => trim((string) ($fila->{$campoFactura} ?? '')),
                    'monto'      => $monto,
                    'moneda'     => $moneda,
                    'estatus'    => (string) ($fila->{$campoEstatus} ?? ''),
                    'es_detalle' => false,
                ];

                if ($linea['monto'] != 0 || $linea['proveedor'] !== '') {
                    $lineas[] = $linea;
                }
            }

            if (empty($lineas)) {
                continue;
            }

            // La referencia suele venir como "FOLIO SC - PEDIMENTO - CLIENTE"; se toma solo el folio
            $referencia = trim((string) ($fila->referencia ?? ''));

            $bloques[] = [
                'pedimento' => (string) ($fila->pedimento ?: '—'),
                'folio_sc'  => $referencia !== '' ? trim(explode(' - ', $referencia)[0]) : '—',
                'lineas'    => $lineas,
            ];
        }

        return $bloques;
    }

    /**
     * Abreviatura de la sucursal para el reporte (NOGALES IMPO → NOG).
     */
    private function sucursalCortaDesglose($sucursal): string
    {
        $sucursal = strtoupper((string) $sucursal);
        $abreviaturas = [
            'NOGALES'    => 'NOG',
            'LAREDO'     => 'NLD',
            'TIJUANA'    => 'TIJ',
            'MEXICALI'   => 'MXL',
            'MANZANILLO' => 'ZLO',
            'VERACRUZ'   => 'VER',
            'ALTAMIRA'   => 'ALT',
            'ENSENADA'   => 'ENS',
        ];

        foreach ($abreviaturas as $ciudad => $corta) {
            if (str_contains($sucursal, $ciudad)) {
                return $corta;
            }
        }

        return $sucursal !== '' ? $sucursal : 'N/A';
    }

    /**
     * Texto del estatus de pago, igual que en el modal.
     */
    private function etiquetaEstatusPago($estatus): string
    {
        $estatus = strtoupper(trim((string) $estatus));

        if ($estatus === 'PAGADO') {
            return 'Pagado';
        }
        if ($estatus === 'PAGADO POR ANT') {
            return 'Pagado por ANT';
        }
        return 'Pendiente';
    }

    /**
     * Crea, actualiza o elimina el saldo a favor / en contra del ingreso.
     * Saldo = depósito - (GPC + honorarios).
     * El motivo opcional (saldo_favor_nota) se agrega al concepto.
     */
    private function sincronizarSaldoFavor($ingreso, bool $tieneOperaciones, ?string $nota = null)
    {
        $montoDeposito = round((float) $ingreso->monto_deposito, 2);
        $totalGpc      = round((float) $ingreso->total_gpc, 2);
        $honorarios    = round((float) $ingreso->honorarios, 2);
        $costoTotal    = round($totalGpc + $honorarios, 2);
        $diferencia    = round($montoDeposito - $costoTotal, 2);

        Log::info('[SALDO FAVOR] Cálculo', [
            'ingreso_id'        => $ingreso->id,
            'deposito'          => $montoDeposito,
            'total_gpc'         => $totalGpc,
            'honorarios'        => $honorarios,
            'costo_total'       => $costoTotal,
            'diferencia'        => $diferencia,
            'tiene_operaciones' => $tieneOperaciones,
            'nota'              => $nota,
        ]);

        if ($tieneOperaciones && $costoTotal > 0 && abs($diferencia) > 0.05) {
            $referenciaBase = trim((string) ($ingreso->referencia ?? $ingreso->folio_sc ?? ''));

            if ($referenciaBase === '') {
                $conceptoFinal = 'F - Sin Referencia';
            } else {
                $folios = array_filter(array_map('trim', explode(',', $referenciaBase)));
                $conceptoFinal = implode(', ', array_map(function ($folio) {
                    return 'F - ' . $folio;
                }, $folios));
            }

            $nota = trim((string) $nota);
            if ($nota !== '') {
                $conceptoFinal .= ' · ' . mb_substr($nota, 0, 150, 'UTF-8');
            }

            $saldo = SaldoFavor::updateOrCreate(
                ['ingreso_conciliado_id' => $ingreso->id],
                [
                    'cliente_id'      => $ingreso->cliente_id,
                    'cliente'         => $ingreso->getRawOriginal('cliente'),
                    'sucursal_origen' => $ingreso->sucursal_origen,
                    'monto'           => $diferencia,
                    'estatus'         => 'VIGENTE',
                    'fecha_deteccion' => $ingreso->fecha,
                    'concepto'        => $conceptoFinal,
                ]
            );

            Log::info('[SALDO FAVOR] Guardado', [
                'ingreso_id' => $ingreso->id,
                'saldo_id'   => $saldo->id,
                'monto'      => $diferencia,
                'concepto'   => $conceptoFinal,
            ]);
        } else {
            $eliminados = SaldoFavor::where('ingreso_conciliado_id', $ingreso->id)->delete();

            Log::info('[SALDO FAVOR] Sin saldo', [
                'ingreso_id' => $ingreso->id,
                'motivo'     => !$tieneOperaciones
                    ? 'El ingreso no tiene operaciones'
                    : ($costoTotal <= 0 ? 'El desglose está en 0' : 'La diferencia es menor a 5 centavos'),
                'eliminados' => $eliminados,
            ]);
        }
    }

    /**
     * Monto de la LLC en dólares que mandó el frontend para una operación.
     * Acepta varios nombres de llave. Devuelve null si el dato no vino.
     */
    private function obtenerMontoLlcUsd($op, Request $request, int $totalElementos): ?float
    {
        $claves = ['llc_usd', 'monto_llc_usd', 'llcUsd'];

        if (is_array($op)) {
            foreach ($claves as $clave) {
                if (array_key_exists($clave, $op) && $op[$clave] !== null && $op[$clave] !== '') {
                    return round((float) str_replace(['$', ','], '', $op[$clave]), 2);
                }
            }
        }

        // Si solo hay una operación, se toma el valor general del formulario
        if ($totalElementos === 1) {
            foreach ($claves as $clave) {
                if ($request->filled($clave)) {
                    return round((float) str_replace(['$', ','], '', $request->input($clave)), 2);
                }
            }
        }

        return null;
    }

    /**
     * Genera el TXT del Recibo Electrónico de Pago para SyncCOM.
     * Paso 1: bloque del cliente.
     * Con ?vista=1 regresa las líneas en JSON para revisarlas sin descargar.
     * Con ?ansi=1 genera el archivo en ANSI (Windows-1252) en lugar de UTF-8.
     */
    public function generarTxtRep(Request $request, $id)
    {
        $ingreso = IngresoConciliado::find($id);
        if (!$ingreso) {
            return response()->json(['error' => 'El ingreso solicitado no existe.'], 404);
        }

        if (strtoupper((string) $ingreso->metodo_pago) === 'PUE') {
            return response()->json(['error' => 'El ingreso es PUE: el complemento de pago solo aplica a facturas PPD.'], 422);
        }

        if (!in_array(strtoupper((string) $ingreso->metodo_pago), ['PUE', 'PPD'], true)) {
            return response()->json(['error' => 'No se identificó el método de pago de la factura. Edita el ingreso y vuelve a buscar para leerlo del XML.'], 422);
        }

        $generador = new GeneradorTxtRep();
        $moneda = $generador->monedaPorBanco($ingreso->banco_receptor);

        // Tipo de cambio: el que mande el modal o, para dólares, el del DOF
        $tipoCambio = $request->filled('tipo_cambio') ? (float) $request->input('tipo_cambio') : null;
        if ($moneda === 2 && (!$tipoCambio || $tipoCambio <= 1)) {
            $tipoCambio = $this->consultarDofTC($ingreso->fecha);
        }

        $opciones = [
            'moneda'      => $moneda,
            'tipo_cambio' => $moneda === 2 ? $tipoCambio : 1,
            'forma_pago'  => (string) $request->input('forma_pago', GeneradorTxtRep::FORMA_PAGO_DEFAULT),
            'folio_pago'  => (int) $request->input('folio_pago', 0),
            'timbrar'     => $request->boolean('timbrar', true),
        ];
        if ($request->filled('parcialidad')) {
            $opciones['parcialidad'] = (int) $request->input('parcialidad');
        }

        $lineas = $generador->generarDesdeIngreso($ingreso, $opciones);

        if ($generador->tieneErrores()) {
            return response()->json([
                'error'        => 'No se puede generar el REP con los datos actuales.',
                'faltantes'    => $generador->errores(),
                'advertencias' => $generador->advertencias(),
            ], 422);
        }

        $resumen = $generador->resumen();

        // Vista previa: líneas, advertencias y facturas a saldar
        if ($request->boolean('vista')) {
            return response()->json([
                'lineas'       => $lineas,
                'advertencias' => $generador->advertencias(),
                'cliente'      => $resumen['perfil'] ?? [],
                'por_operacion' => $generador->esPorOperacion(),
                'operaciones'  => DB::table('ingreso_operacion')
                    ->whereIn('id', $generador->filasIncluidas() ?: [0])
                    ->orderBy('fecha')
                    ->get(['id', 'fecha', 'referencia', 'monto_cfdi']),
                'documentos'   => collect($resumen['documentos'] ?? [])->map(function ($d) {
                    return [
                        'serie'   => $d['serie'] ?? '',
                        'folio'   => $d['folio'] ?? '',
                        'importe' => $d['importe'] ?? 0,
                        'uuid'    => $d['uuid'] ?? null,
                    ];
                })->values(),
            ]);
        }

        // Guardado del TXT
        $ansi = $request->boolean('ansi', true);
        $contenido = $generador->construirTexto($lineas, $ansi);

        // Nombre: REP_[serie de la sucursal][folio de la factura] → REP_NOG71081.txt
        $documentos = collect($resumen['documentos'] ?? []);

        // Serie: la de la factura (TIJ13844 → TIJ); si no viene, la abreviatura de la sucursal
        $serie = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($documentos->first()['serie'] ?? '')));
        if ($serie === '') {
            $serie = $this->sucursalCortaDesglose($ingreso->sucursal_origen);
        }

        // Folio(s) de las facturas que salda el REP; si son varias: REP_NOG71081-71082
        $folios = $documentos->pluck('folio')
            ->map(function ($folio) {
                return preg_replace('/[^0-9]/', '', (string) $folio);
            })
            ->filter()
            ->unique()
            ->values();

        $porOperacion = $generador->esPorOperacion();
        $filasIncluidas = $generador->filasIncluidas();

        // Por operación: cada REP es un registro nuevo; el nombre lleva el número de complemento
        // del ingreso (REP_ZLO6748_152_C2.txt) para no pisar los anteriores.
        // Normal: un solo REP por ingreso; si se vuelve a generar, se reemplaza.
        $sufijo = '';
        if ($porOperacion) {
            $numero = DB::table('complemento_pago')->where('ingreso_conciliado_id', $ingreso->id)->count() + 1;
            $sufijo = '_C' . $numero;
        }

        $nombreArchivo = 'REP_' . $serie . ($folios->isNotEmpty() ? $folios->implode('-') : 'SINFOLIO') . '_' . $ingreso->id . $sufijo . '.txt';
        $rutaTxt = $nombreArchivo;

        /** @var \Illuminate\Filesystem\FilesystemAdapter $discoPersonalizado */
        $discoPersonalizado = Storage::disk('storageOldProyect');
        $discoPersonalizado->put($rutaTxt, $contenido);

        // Registrar el TXT ligado al ingreso:
        // si el ingreso ya tiene complemento, se le agrega el TXT; si no, se crea el registro solo con el ingreso y el TXT
        $datosTxt = [
            'ruta_txt'   => $rutaTxt,
            'nombre_txt' => $nombreArchivo,
            'updated_at' => now(),
        ];

        DB::beginTransaction();
        try {
            if ($porOperacion) {
                // Un complemento nuevo por cada envío y sus renglones quedan bloqueados
                $complementoId = DB::table('complemento_pago')->insertGetId($datosTxt + [
                    'ingreso_conciliado_id' => $ingreso->id,
                    'timbrado'              => 0,
                    'created_at'            => now(),
                ]);

                DB::table('ingreso_operacion')
                    ->where('ingreso_id', $ingreso->id)
                    ->whereIn('id', $filasIncluidas)
                    ->whereNull('complemento_pago_id')
                    ->update([
                        'complemento_pago_id' => $complementoId,
                        'enviar_complemento'  => 0,
                        'updated_at'          => now(),
                    ]);
            } else {
                // Si el ingreso ya tiene un registro de complemento, se le agrega el TXT; si no, se crea
                $complementoId = DB::table('complemento_pago')
                    ->where('ingreso_conciliado_id', $ingreso->id)
                    ->orderBy('id', 'desc')
                    ->value('id');

                if ($complementoId) {
                    DB::table('complemento_pago')->where('id', $complementoId)->update($datosTxt);
                } else {
                    $complementoId = DB::table('complemento_pago')->insertGetId($datosTxt + [
                        'ingreso_conciliado_id' => $ingreso->id,
                        'timbrado'              => 0,
                        'created_at'            => now(),
                    ]);
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[REP] No se pudo registrar el complemento', ['ingreso_id' => $ingreso->id, 'error' => $e->getMessage()]);
            return response()->json(['error' => 'Se generó el TXT pero no se pudo registrar el complemento: ' . $e->getMessage()], 500);
        }

        $this->lanzarVerificacionTimbrado((int) $complementoId);

        // Confirmación de lo que quedó guardado
        $guardado = DB::table('complemento_pago')->where('id', $complementoId)->first(['ruta_txt', 'nombre_txt']);

        Log::info('[REP] TXT generado', [
            'ingreso_id'     => $ingreso->id,
            'complemento_id' => $complementoId,
            'ruta_txt'       => $guardado->ruta_txt ?? null,
            'nombre_txt'     => $guardado->nombre_txt ?? null,
            'timbrar'        => $opciones['timbrar'],
            'por_operacion'  => $porOperacion,
            'filas'          => $filasIncluidas,
            'usuario'        => optional(auth()->user())->email,
        ]);

        // Solo con ?descargar=1 se manda el archivo al navegador
        if ($request->boolean('descargar')) {
            return response($contenido, 200, [
                'Content-Type'                  => 'text/plain; charset=' . ($ansi ? 'windows-1252' : 'utf-8'),
                'Content-Disposition'           => 'attachment; filename="' . $nombreArchivo . '"',
                'Access-Control-Expose-Headers' => 'Content-Disposition',
            ]);
        }

        return response()->json([
            'success'        => true,
            'message'        => $porOperacion
                ? 'Complemento generado con ' . count($filasIncluidas) . " operación(es): {$nombreArchivo}. Esas operaciones quedaron bloqueadas en el desglose."
                : "Complemento generado y guardado: {$nombreArchivo}",
            'complemento_id' => $complementoId,
            'nombre_txt'     => $guardado->nombre_txt ?? $nombreArchivo,
            'ruta_txt'       => $guardado->ruta_txt ?? $rutaTxt,
            'por_operacion'  => $porOperacion,
            'filas_enviadas' => $porOperacion ? count($filasIncluidas) : null,
            'advertencias'   => $generador->advertencias(),
        ]);
    }

    /**
     * Lanza en segundo plano "php artisan rep:verificar-timbrado {id}" para que, N segundos después de
     * generar el TXT, se revise si el REP ya tiene XML y PDF. No espera a que termine: la respuesta
     * al navegador sale de inmediato. No usa la tabla jobs ni el programador de tareas.
     */
    private function lanzarVerificacionTimbrado(int $complementoId): void
    {
        try {
            $php = $this->rutaPhpCli();
            $artisan = base_path('artisan');
            $log = storage_path('logs/aviso_rep.log');

            if (DIRECTORY_SEPARATOR === '\\') {
                // Windows: "start /B" deja el proceso corriendo aunque termine la petición
                $comando = 'start "" /B ' . escapeshellarg($php) . ' ' . escapeshellarg($artisan)
                    . ' rep:verificar-timbrado ' . $complementoId
                    . ' >> ' . escapeshellarg($log) . ' 2>&1';
                pclose(popen('cmd /C "' . $comando . '"', 'r'));
            } else {
                $comando = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($artisan)
                    . ' rep:verificar-timbrado ' . $complementoId
                    . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
                exec($comando);
            }

            Log::info('[REP AVISO] Revisión lanzada', ['complemento_id' => $complementoId, 'php' => $php]);
        } catch (\Throwable $e) {
            // El TXT ya se guardó; si no se pudo lanzar la revisión solo se registra
            Log::warning('[REP AVISO] No se pudo lanzar la revisión del timbrado', [
                'complemento_id' => $complementoId,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ejecutable de PHP para línea de comandos. Con "php artisan serve" es PHP_BINARY;
     * con Apache (XAMPP) PHP_BINARY puede ser httpd.exe, así que se usa el de config/rep.php o el de XAMPP.
     */
    private function rutaPhpCli(): string
    {
        $configurado = (string) config('rep.aviso_sin_timbrar.php', '');
        if ($configurado !== '' && is_file($configurado)) {
            return $configurado;
        }

        $binario = (string) PHP_BINARY;
        if ($binario !== '' && preg_match('/php(\d+(\.\d+)*)?(\.exe)?$/i', basename($binario))) {
            return $binario;
        }

        foreach (['C:\\xampp\\php\\php.exe', '/usr/bin/php', '/usr/local/bin/php'] as $ruta) {
            if (is_file($ruta)) {
                return $ruta;
            }
        }

        return 'php';
    }

    public function generarComplemento(Request $request)
    {
        // 1. Validamos SOLAMENTE los datos del complemento
        $request->validate([
            'ingreso_id' => 'required|integer',
            'cliente_id' => 'required|integer',
            'sucursal' => 'required|string',
            'moneda' => 'required|integer',
            'tipo_cambio' => 'required|numeric',
            'referencia' => 'nullable|string',
            'observaciones' => 'nullable|string',
            'total' => 'required|numeric',
            'forma_pago' => 'required|string',
            'metodo_pago' => 'required|string',
        ]);

        try {
            $cliente = Empresas::findOrFail($request->cliente_id);
            $sucursalBuscada = strtoupper($request->sucursal);

            // Variables para Contpaqi (Código de cliente y Serie de la Factura)
            $columnaCodigo = 'codigo_de_cliente';
            $serieFactura = 'NOG'; // Por defecto

            if (str_contains($sucursalBuscada, 'LAREDO') || str_contains($sucursalBuscada, 'NL')) {
                $columnaCodigo = 'codigo_de_cliente_laredo';
                $serieFactura = 'NL';
            } elseif (str_contains($sucursalBuscada, 'TIJUANA') || str_contains($sucursalBuscada, 'TIJ')) {
                $columnaCodigo = 'codigo_de_cliente_tijuana';
                $serieFactura = 'TIJ';
            } elseif (str_contains($sucursalBuscada, 'MEXICALI') || str_contains($sucursalBuscada, 'MXL')) {
                $columnaCodigo = 'codigo_de_cliente_mexicali';
                $serieFactura = 'MXL';
            } elseif (str_contains($sucursalBuscada, 'MANZANILLO') || str_contains($sucursalBuscada, 'ZLO')) {
                $columnaCodigo = 'codigo_de_cliente_manzanillo';
                $serieFactura = 'ZLO';
            }

            $codigoContpaqi = $cliente->{$columnaCodigo};

            if (empty($codigoContpaqi)) {
                return response()->json(['error' => "El cliente no tiene configurado un código de Contpaqi para la sucursal {$sucursalBuscada}."], 400);
            }

            // Obtenemos el folio ANTES de crear nada
            $ingreso = IngresoConciliado::find($request->ingreso_id);
            $foliosFacturas = $ingreso && !empty($ingreso->folio_sc) ? $ingreso->folio_sc : $request->referencia;

            $fechaIngreso = $ingreso && $ingreso->fecha ? Carbon::parse($ingreso->fecha) : Carbon::now();
            $fechaIngresoIso = $fechaIngreso->toIso8601String();

            // Extraemos únicamente los números del folio
            preg_match('/[0-9]+/', $foliosFacturas, $matches);
            $folioFacturaLimpio = isset($matches[0]) ? (int) $matches[0] : 0;

            if ($folioFacturaLimpio === 0) {
                // Detenemos el proceso y mandamos la advertencia al frontend
                return response()->json([
                    'error' => "No se detectó un folio numérico válido en la referencia ('{$foliosFacturas}'). Por favor, valide en Contpaqi la existencia de la factura original y asegúrese de ingresarlo correctamente."
                ], 422);
            }

            // ==============================================================
            // PASO 1: CREAR EL COMPLEMENTO DE PAGO
            // ==============================================================
            $conceptoPagoCP = '100014.0';
            $conceptoFactura = '520174.0';

            $payloadCrear = [
                '$type' => 'CrearDocumentoRequest',
                'model' => [
                    'documento' => [
                        'concepto' => ['codigo' => $conceptoPagoCP],
                        'cliente' => ['codigo' => $codigoContpaqi],
                        'fecha' => $fechaIngresoIso,
                        'moneda' => ['id' => (int) $request->moneda],
                        'tipoCambio' => (float) $request->tipo_cambio,
                        'referencia' => $request->referencia ?? '',
                        'observaciones' => $request->observaciones ?? '',
                        'total' => (float) $request->total,
                        'formaPago' => $request->forma_pago,
                        'metodoPago' => $request->metodo_pago
                    ]
                ],
                'options' => [
                    'usarFechaDelDia' => false,
                    'buscarSiguienteFolio' => true,
                    'crearActualizarCatalogos' => false,
                    'crearActualizarCliente' => false,
                    'crearActualizarAgente' => false,
                    'crearActualizarProducto' => false,
                    'crearActualizarUnidadMedida' => false,
                    'crearActualizarAlmacen' => false,
                    'cargarDatosExtra' => false
                ]
            ];

            $responseCrear = Http::withoutVerifying()
                ->timeout(30)
                ->post('https://sistema.intactics.com/v3/contpaqi/api/requests', $payloadCrear);

            if (!$responseCrear->successful()) {
                return response()->json(['error' => 'Error de la API al crear el Complemento: ' . $responseCrear->body()], $responseCrear->status());
            }

            $resData = $responseCrear->json();
            $idRequest = $resData['data']['id'] ?? ($resData['id'] ?? null);

            // Extraemos los datos del Complemento devueltos por la API
            $folioComplemento = $resData['raw']['response']['contpaqiResponse']['model']['documento']['folio'] ?? null;
            $serieComplemento = $resData['raw']['response']['contpaqiResponse']['model']['documento']['serie'] ?? 'CP';

            ComplementoPago::create([
                'ingreso_conciliado_id' => $request->ingreso_id,
                'request_id' => $idRequest,
                'serie' => $serieComplemento,
                'folio_factura' => $foliosFacturas,
                'folio' => $folioComplemento,
                'fecha' => $fechaIngreso
            ]);

            // ==============================================================
            // PASO 2: SALDAR LA FACTURA AUTOMÁTICAMENTE
            // ==============================================================
            $resultadoSaldado = null;
            $mensajeSaldado = "Complemento creado exitosamente, pero no se saldó la factura.";
            $saldadoExitoso = false;

            if ($folioComplemento && $folioFacturaLimpio > 0) {
                $fechaAplicacion = $request->fecha_pago ? Carbon::parse($request->fecha_pago) : $fechaIngreso;
                $fechaIso = $fechaAplicacion->toIso8601String();

                $payloadSaldar = [
                    '$type' => 'SaldarDocumentoRequest',
                    'model' => [
                        'documentoAPagar' => [
                            'conceptoCodigo' => $conceptoFactura,
                            'serie'          => $serieFactura,
                            'folio'          => $folioFacturaLimpio
                        ],
                        'documentoPago' => [
                            'conceptoCodigo' => $conceptoPagoCP,
                            'serie'          => $serieComplemento,
                            'folio'          => (int) $folioComplemento
                        ],
                        'fecha'   => $fechaIso,
                        'importe' => (float) $request->total,
                        'monedaId' => (int) $request->moneda
                    ],
                    'options' => ['cargarDatosExtra' => false]
                ];

                $responseSaldar = Http::withoutVerifying()
                    ->timeout(30)
                    ->post('https://sistema.intactics.com/v3/contpaqi/api/requests', $payloadSaldar);

                if ($responseSaldar->successful()) {
                    $resultadoSaldado = $responseSaldar->json();
                    $isContpaqiSuccess = $resultadoSaldado['respuesta']['isSuccess'] ?? false;

                    if ($isContpaqiSuccess) {
                        $mensajeSaldado = "Complemento creado y factura saldada correctamente en Contpaqi. Listo para revisión y timbrado.";
                        $saldadoExitoso = true;
                    } else {
                        // Advertencia si Contpaqi no encuentra el folio
                        $errorContpaqi = $resultadoSaldado['respuesta']['errorMessage'] ?? 'Error desconocido al intentar saldar.';

                        if (str_contains($errorContpaqi, 'LlaveDocumento no existe')) {
                            $mensajeSaldado = "ADVERTENCIA: El complemento fue creado (Folio: {$folioComplemento}), pero la Factura Original (Serie: {$serieFactura} | Folio: {$folioFacturaLimpio}) NO EXISTE en Contpaqi. Por favor, valide en el sistema Contpaqi.";
                        } else {
                            $mensajeSaldado = "Complemento creado, pero NO se pudo saldar: " . $errorContpaqi;
                        }
                    }
                } else {
                    $mensajeSaldado = "Complemento creado, pero hubo un error de conexión al saldar: " . $responseSaldar->body();
                }
            }

            return response()->json([
                'success' => true,
                'saldado' => $saldadoExitoso,
                'message' => $mensajeSaldado,
                'serie'   => $serieComplemento,
                'folio'   => $folioComplemento,
                'data_complemento' => $resData,
                'data_saldado' => $resultadoSaldado
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error interno: ' . $e->getMessage()], 500);
        }
    }
    public function timbrarComplemento(Request $request)
    {
        // 1. Validamos los datos necesarios
        $request->validate([
            'serie' => 'required|string',
            'folio' => 'required|integer',
            'concepto_codigo' => 'nullable|string'
        ]);

        try {
            $folio = (int) $request->folio;

            // ==========================================
            // PASO 1: TIMBRAR EL DOCUMENTO
            // ==========================================
            $payloadTimbrar = [
                '$type' => 'TimbrarDocumentoRequest',
                'model' => [
                    'llaveDocumento' => [
                        'conceptoCodigo' => 'CP',
                        'serie'          => '100014.0',
                        'folio'          => $folio
                    ],
                    'contrasenaCertificado' => 'INT081028GF0'
                ],
                'options' => new \stdClass()
            ];

            $responseTimbrar = Http::withoutVerifying()
                ->timeout(60)
                ->post('https://sistema.intactics.com/v3/contpaqi/api/requests', $payloadTimbrar);

            // Validamos si falló la conexión al timbrar
            if (!$responseTimbrar->successful()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Error de conexión al intentar timbrar (Código ' . $responseTimbrar->status() . '). ' . $responseTimbrar->body(),
                    'request_timbre' => $payloadTimbrar // Agregado para auditoría
                ], $responseTimbrar->status());
            }

            $resultadoTimbre = $responseTimbrar->json();
            $isSuccessTimbre = $resultadoTimbre['respuesta']['isSuccess'] ?? false;

            // Si el PAC/SAT rechaza el timbrado, detenemos todo y avisamos
            if (!$isSuccessTimbre) {
                $errorTimbre = $resultadoTimbre['respuesta']['errorMessage'] ?? 'Error devuelto por el PAC/SAT.';
                return response()->json([
                    'success' => false,
                    'error' => 'Fallo al timbrar: ' . $errorTimbre,
                    'request_timbre' => $payloadTimbrar // Agregado para auditoría
                ], 400);
            }

            // ==========================================
            // PASO 2: GENERAR ARCHIVOS (SOLO SI EL TIMBRE FUE EXITOSO)
            // ==========================================

            $payloadPdf = [
                '$type' => 'GenerarDocumentoDigitalRequest',
                'model' => [
                    'llaveDocumento' => [
                        'conceptoCodigo' => 'CP',
                        'serie'          => '100014.0',
                        'folio'          => $folio
                    ]
                ],
                'options' => [
                    'tipo' => 'Pdf',
                    'nombrePlantilla' => 'REP Intactics.rdl'
                ]
            ];

            $payloadXml = [
                '$type' => 'GenerarDocumentoDigitalRequest',
                'model' => [
                    'llaveDocumento' => [
                        'conceptoCodigo' => 'CP',
                        'serie'          => '100014.0',
                        'folio'          => $folio
                    ]
                ],
                'options' => [
                    'tipo' => 'Xml',
                    'nombrePlantilla' => ''
                ]
            ];

            $responsePdf = Http::withoutVerifying()
                ->timeout(60)
                ->post('https://sistema.intactics.com/v3/contpaqi/api/requests', $payloadPdf);

            $responseXml = Http::withoutVerifying()
                ->timeout(60)
                ->post('https://sistema.intactics.com/v3/contpaqi/api/requests', $payloadXml);

            // Si falla HTTP en la generación de archivos, devolvemos éxito del timbre pero con aviso
            if (!$responsePdf->successful() || !$responseXml->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => '¡El Complemento fue TIMBRADO con éxito!, pero hubo un error de red al intentar descargar los archivos.',
                    'data_timbre' => $resultadoTimbre,
                    'request_timbre' => $payloadTimbrar,
                    'request_pdf' => $payloadPdf,
                    'request_xml' => $payloadXml
                ]);
            }

            $dataPdf = $responsePdf->json();
            $dataXml = $responseXml->json();

            $pdfSuccess = $dataPdf['raw']['response']['isSuccess'] ?? $dataPdf['respuesta']['isSuccess'] ?? false;
            $xmlSuccess = $dataXml['raw']['response']['isSuccess'] ?? $dataXml['respuesta']['isSuccess'] ?? false;

            if ($pdfSuccess && $xmlSuccess) {

                // ==========================================
                // PASO 3: EXTRAER Y GUARDAR LOS ARCHIVOS
                // ==========================================
                $base64Pdf = $dataPdf['raw']['response']['contpaqiResponse']['model']['documentoDigital']['contenido'] ?? null;
                $base64Xml = $dataXml['raw']['response']['contpaqiResponse']['model']['documentoDigital']['contenido'] ?? null;

                if ($base64Pdf && $base64Xml) {

                    $archivoPdf = base64_decode($base64Pdf);
                    $archivoXml = base64_decode($base64Xml);

                    $nombrePdf = "CP{$folio}.pdf";
                    $nombreXml = "CP{$folio}.xml";

                    /** @var \Illuminate\Filesystem\FilesystemAdapter $discoPersonalizado */
                    $discoPersonalizado = Storage::disk('storageOldProyect');

                    $discoPersonalizado->put($nombrePdf, $archivoPdf);
                    $discoPersonalizado->put($nombreXml, $archivoXml);

                    // Actualizamos la base de datos en la tabla complementos_pago
                    DB::table('complemento_pago')
                        ->where('serie', 'CP')
                        ->where('folio', $folio)
                        ->update([
                            'ruta_pdf'   => $nombrePdf,
                            'ruta_xml'   => $nombreXml,
                            'timbrado'   => true,
                            'updated_at' => Carbon::now()
                        ]);

                    // Opcional pero recomendado: Actualizar el estado de envío a ENVIADO o TIMBRADO
                    // en ingresos_conciliados si recibiste el ingreso_id en el request
                    if ($request->has('ingreso_id')) {
                        DB::table('ingresos_conciliados')
                            ->where('id', $request->ingreso_id)
                            ->update(['estado_envio' => 'ENVIADO']);
                    }

                    $urlPdf = $discoPersonalizado->url($nombrePdf);
                    $urlXml = $discoPersonalizado->url($nombreXml);

                    // Todo salió perfecto: Timbre y Archivos
                    return response()->json([
                        'success' => true,
                        'message' => '¡El Complemento fue TIMBRADO con éxito y los archivos fueron generados y guardados!',
                        'url_pdf' => $urlPdf,
                        'url_xml' => $urlXml,
                        'data_timbre' => $resultadoTimbre,
                        'request_timbre' => $payloadTimbrar,
                        'request_pdf' => $payloadPdf,
                        'request_xml' => $payloadXml
                    ]);
                }
            }

            // Si el PAC rechazó la generación del documento pero SÍ se timbró
            return response()->json([
                'success' => true,
                'message' => '¡El Complemento fue TIMBRADO con éxito!, pero Contpaqi no pudo devolver el PDF/XML en este momento.',
                'data_timbre' => $resultadoTimbre,
                'error_pdf' => $dataPdf['raw']['response']['errorMessage'] ?? 'N/A',
                'error_xml' => $dataXml['raw']['response']['errorMessage'] ?? 'N/A',
                'request_timbre' => $payloadTimbrar,
                'request_pdf' => $payloadPdf,
                'request_xml' => $payloadXml
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Error interno al procesar el timbrado y los archivos: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Complemento del ingreso con archivos: primero el que tiene PDF guardado; si no, el último con folio.
     */
    private function complementoConArchivos($id)
    {
        return ComplementoPago::where('ingreso_conciliado_id', $id)
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->whereNotNull('ruta_pdf')->where('ruta_pdf', '!=', '');
                })->orWhereNotNull('folio');
            })
            ->orderByRaw("CASE WHEN ruta_pdf IS NOT NULL AND ruta_pdf <> '' THEN 0 ELSE 1 END")
            ->orderBy('id', 'desc')
            ->first();
    }

    public function verComplementoPdf(Request $request, $id)
    {
        try {
            $complemento = $this->complementoConArchivos($id);

            if (!$complemento) {
                return response('<h1>Error 404</h1><p>No se encontró el Complemento.</p>', 404)->header('Content-Type', 'text/html');
            }

            $disposicion = $request->boolean('descargar') ? 'attachment' : 'inline';

            // 1. PDF guardado en storageOldProyect (el que dejó rep:buscar-xml o el timbrado)
            if (!empty($complemento->ruta_pdf)) {
                /** @var \Illuminate\Filesystem\FilesystemAdapter $disco */
                $disco = Storage::disk('storageOldProyect');

                if ($disco->exists($complemento->ruta_pdf)) {
                    return response($disco->get($complemento->ruta_pdf), 200)
                        ->header('Content-Type', 'application/pdf')
                        ->header('Content-Disposition', $disposicion . '; filename="' . basename($complemento->ruta_pdf) . '"');
                }

                Log::warning('[verComplementoPdf] El PDF registrado no está en el disco', [
                    'ingreso_id' => $id,
                    'ruta_pdf'   => $complemento->ruta_pdf,
                ]);
            }

            // 2. Sin PDF guardado: se pide a Contpaqi con la serie y el folio
            if (empty($complemento->folio)) {
                return response('<h1>Error 404</h1><p>El complemento todavía no tiene PDF.</p>', 404)->header('Content-Type', 'text/html');
            }

            $payloadPdf = [
                '$type' => 'GenerarDocumentoDigitalRequest',
                'model' => [
                    'llaveDocumento' => [
                        'conceptoCodigo' => '100014.0',
                        'serie'          => $complemento->serie ?? 'CP',
                        'folio'          => (int) $complemento->folio
                    ]
                ],
                'options' => [
                    'tipo' => 'Pdf',
                    'nombrePlantilla' => 'REP Intactics.rdl'
                ]
            ];

            $response = Http::withoutVerifying()
                ->timeout(60)
                ->post('https://sistema.intactics.com/v3/contpaqi/api/requests', $payloadPdf);

            if ($response->successful()) {
                $data = $response->json();
                $pdfBase64 = $data['raw']['response']['contpaqiResponse']['model']['documentoDigital']['contenido'] ?? null;

                if (!empty($pdfBase64)) {
                    return response(base64_decode($pdfBase64), 200)
                        ->header('Content-Type', 'application/pdf')
                        ->header('Content-Disposition', $disposicion . '; filename="Complemento_' . $complemento->serie . '_' . $complemento->folio . '.pdf"');
                }

                return response("<h1>Documento Timbrado, pero PDF no encontrado.</h1><pre>" . json_encode($data, JSON_PRETTY_PRINT) . "</pre>", 200)->header('Content-Type', 'text/html');
            }

            return response("<h1>Error de API ({$response->status()})</h1><pre>" . htmlspecialchars($response->body()) . "</pre>", $response->status())->header('Content-Type', 'text/html');
        } catch (\Exception $e) {
            return response('<h1>Error Interno</h1><p>' . $e->getMessage() . '</p>', 500)->header('Content-Type', 'text/html');
        }
    }

    /**
     * Descarga el XML guardado del complemento.
     */
    public function descargarComplementoXml($id)
    {
        $complemento = ComplementoPago::where('ingreso_conciliado_id', $id)
            ->whereNotNull('ruta_xml')
            ->where('ruta_xml', '!=', '')
            ->orderBy('id', 'desc')
            ->first();

        /** @var \Illuminate\Filesystem\FilesystemAdapter $disco */
        $disco = Storage::disk('storageOldProyect');

        if (!$complemento || !$disco->exists($complemento->ruta_xml)) {
            return response('<h1>Error 404</h1><p>El complemento todavía no tiene XML.</p>', 404)->header('Content-Type', 'text/html');
        }

        return $disco->download($complemento->ruta_xml, basename($complemento->ruta_xml), [
            'Content-Type' => 'application/xml',
        ]);
    }

    public function enviarCorreoComplemento(Request $request, $id)
    {
        $request->validate([
            'correos'   => 'required|array|min:1',
            'correos.*' => 'email'
        ]);

        try {
            $ingreso = IngresoConciliado::find($id);
            $complemento = $this->complementoConArchivos($id);

            if (!$ingreso || !$complemento) {
                return response()->json(['error' => 'No se encontró el Complemento para este ingreso.'], 404);
            }

            // ==========================================
            // 1. PDF Y XML: los guardados en storageOldProyect; si no hay, se piden a Contpaqi
            // ==========================================
            $archivos = $this->archivosComplemento($complemento);

            if (!$archivos['pdf'] || !$archivos['xml']) {
                return response()->json(['error' => $archivos['error'] ?? 'No se pudo obtener el PDF o el XML del complemento.'], 404);
            }

            // Serie, folio y fecha: los registrados o, si no hay, los del XML (Comprobante)
            $datosXml = $this->datosComprobanteXml($archivos['xml']);
            $serie = $complemento->serie ?: ($datosXml['serie'] ?: 'CP');
            $folio = $complemento->folio ?: $datosXml['folio'];
            $folioDocumento = $folio ? "{$serie}-{$folio}" : pathinfo((string) $complemento->ruta_xml, PATHINFO_FILENAME);

            $fechaBase = $complemento->fecha ?: ($datosXml['fecha'] ?: $complemento->created_at);
            $fechaDocumento = $fechaBase ? Carbon::parse($fechaBase)->format('d-m-Y') : date('d-m-Y');

            // ==========================================
            // 2. VARIABLES PARA LA VISTA DEL CORREO
            // ==========================================
            $variableEmpresa = $request->input('sucursal', '') ?: ($ingreso->sucursal_origen ?? '');

            $nombreEmpresaEmisora = 'InTactics';
            if (str_contains(strtoupper($variableEmpresa), 'TRANSPORTACTICS')) {
                $nombreEmpresaEmisora = 'Transportactics';
            } elseif (str_contains(strtoupper($variableEmpresa), 'INTSHIPPERTS')) {
                $nombreEmpresaEmisora = 'INTSHIPPERTS';
            }

            $remitente = app()->environment('production') ? auth()->user() : User::find(3);

            $nombreRemitente = $remitente->nombre ?? $remitente->name ?? 'Usuario No Identificado';
            $apellidosRemitente = $remitente->apellidos ?? $remitente->last_name ?? '';
            $nombreCompletoRemitente = trim($nombreRemitente . ' ' . $apellidosRemitente);

            $nombreArchivoFirma = ($remitente && $remitente->signature_image) ? $remitente->signature_image : 'firma_generica.png';
            $urlFirmaLista = "https://sistema.intactics.com/v3/storage/firmas_usuarios/{$nombreArchivoFirma}?v=" . time();

            // Nombre del cliente: catálogo o captura manual
            $nombreClienteFinal = 'Estimado Cliente';
            if (!empty($ingreso->cliente_id)) {
                $clienteDB = DB::table('empresas')->where('id', $ingreso->cliente_id)->first();
                $nombreClienteFinal = ($clienteDB && !empty($clienteDB->nombre))
                    ? $clienteDB->nombre
                    : ($ingreso->getRawOriginal('cliente') ?: 'Estimado Cliente');
            } else {
                $nombreClienteFinal = $ingreso->getRawOriginal('cliente') ?: 'Estimado Cliente';
            }

            $datosCorreo = [
                'folioDocumento'     => $folioDocumento,
                'fechaDocumento'     => $fechaDocumento,
                'nombreCliente'      => $nombreClienteFinal,
                'referencia'         => $ingreso->folio_sc ?? 'N/A',
                'empresaEmisora'     => $nombreEmpresaEmisora,
                'sucursalPura'       => $variableEmpresa,
                'urlFirma'           => $urlFirmaLista,
                'nombreUsuarioDebug' => $nombreCompletoRemitente,
                'emailUsuario'       => $remitente->email ?? 'no-reply@intactics.com'
            ];

            // ==========================================
            // 3. ENVÍO
            // ==========================================
            $correosDestino = app()->environment('production') ? $request->correos : 'carlos.perez@intactics.com';

            Log::info("Enviando Complemento de Pago (ingreso {$id})", [
                'complemento' => $folioDocumento,
                'origen'      => $archivos['origen'],
                'correos'     => $correosDestino,
            ]);

            $correo = Mail::to($correosDestino);
            if (app()->environment('production')) {
                $correo->cc('finanzas@intactics.com');
            }
            $correo->send(new ComplementoPagoMail(
                $ingreso,
                $datosCorreo,
                $archivos['pdf'],
                $archivos['xml'],
                $archivos['nombre_pdf'],
                $archivos['nombre_xml']
            ));

            $ingreso->estado_envio = 'ENVIADO';
            $ingreso->save();

            return response()->json([
                'success' => true,
                'message' => "El complemento {$folioDocumento} se envió con su PDF y XML a todos los destinatarios."
            ]);
        } catch (\Exception $e) {
            Log::error("ERROR al enviar complemento (ingreso {$id}): " . $e->getMessage(), [
                'archivo' => $e->getFile(),
                'linea'   => $e->getLine()
            ]);
            return response()->json(['error' => 'Ocurrió un error al enviar el correo. Revisa los logs para más detalles.'], 500);
        }
    }

    /**
     * Contenido del PDF y XML del complemento: primero los guardados en storageOldProyect,
     * si no están, se piden a Contpaqi con la serie y el folio.
     */
    private function archivosComplemento($complemento): array
    {
        /** @var \Illuminate\Filesystem\FilesystemAdapter $disco */
        $disco = Storage::disk('storageOldProyect');

        $pdf = (!empty($complemento->ruta_pdf) && $disco->exists($complemento->ruta_pdf)) ? $disco->get($complemento->ruta_pdf) : null;
        $xml = (!empty($complemento->ruta_xml) && $disco->exists($complemento->ruta_xml)) ? $disco->get($complemento->ruta_xml) : null;

        if ($pdf && $xml) {
            return [
                'pdf'        => $pdf,
                'xml'        => $xml,
                'nombre_pdf' => basename($complemento->ruta_pdf), // CP17332.pdf, tal como se guardó
                'nombre_xml' => basename($complemento->ruta_xml), // CP17332.xml
                'origen'     => 'storage',
            ];
        }

        if (empty($complemento->folio)) {
            return [
                'pdf' => null, 'xml' => null, 'origen' => null,
                'error' => 'El complemento todavía no tiene PDF y XML. Ejecuta rep:buscar-xml o espera a que se timbre.',
            ];
        }

        $pedir = function (string $tipo) use ($complemento) {
            $respuesta = Http::withoutVerifying()->timeout(60)->post('https://sistema.intactics.com/v3/contpaqi/api/requests', [
                '$type' => 'GenerarDocumentoDigitalRequest',
                'model' => [
                    'llaveDocumento' => [
                        'conceptoCodigo' => '100014.0',
                        'serie'          => $complemento->serie ?: 'CP',
                        'folio'          => (int) $complemento->folio,
                    ],
                ],
                'options' => [
                    'tipo'            => $tipo,
                    'nombrePlantilla' => $tipo === 'Pdf' ? 'REP Intactics.rdl' : '',
                ],
            ]);

            if (!$respuesta->successful()) {
                return null;
            }

            $base64 = $respuesta->json()['raw']['response']['contpaqiResponse']['model']['documentoDigital']['contenido'] ?? null;
            return $base64 ? base64_decode($base64) : null;
        };

        $pdf = $pdf ?: $pedir('Pdf');
        $xml = $xml ?: $pedir('Xml');

        // Si uno de los dos sí estaba guardado se conserva su nombre; el que viene de Contpaqi se nombra SERIE+FOLIO
        $base = ($complemento->serie ?: 'CP') . $complemento->folio;

        return [
            'pdf'        => $pdf,
            'xml'        => $xml,
            'nombre_pdf' => !empty($complemento->ruta_pdf) ? basename($complemento->ruta_pdf) : $base . '.pdf',
            'nombre_xml' => !empty($complemento->ruta_xml) ? basename($complemento->ruta_xml) : $base . '.xml',
            'origen'     => 'contpaqi',
            'error'      => (!$pdf || !$xml) ? 'No se pudo obtener el PDF o el XML desde Contpaqi.' : null,
        ];
    }

    /**
     * Serie, folio y fecha del CFDI de pago (atributos de cfdi:Comprobante, no los de DoctoRelacionado).
     */
    private function datosComprobanteXml(?string $xml): array
    {
        $datos = ['serie' => null, 'folio' => null, 'fecha' => null];

        if (!$xml || !preg_match('/<[^>]*Comprobante\b[^>]*>/i', $xml, $etiqueta)) {
            return $datos;
        }

        foreach (['serie' => 'Serie', 'folio' => 'Folio', 'fecha' => 'Fecha'] as $llave => $atributo) {
            if (preg_match('/\s' . $atributo . '="([^"]*)"/', $etiqueta[0], $m)) {
                $datos[$llave] = trim($m[1]);
            }
        }

        return $datos;
    }

    /**
     * Método de pago válido (PUE o PPD). Si no viene, se conserva el actual; si tampoco hay, queda vacío.
     */
    private function metodoPagoValido($valor, ?string $actual = null): ?string
    {
        $valor = strtoupper(trim((string) $valor));

        if (in_array($valor, ['PUE', 'PPD'], true)) {
            return $valor;
        }

        $actual = strtoupper(trim((string) $actual));
        return in_array($actual, ['PUE', 'PPD'], true) ? $actual : null;
    }

    public function store(Request $request)
    {
        DB::beginTransaction();
        Log::info('[STORE] Datos recibidos para LLC', [
            'llc_global'      => $request->input('llc'),
            'llc_usd_global'  => $request->input('llc_usd'),
            'metodo_pago'     => $request->input('metodo_pago'),
            'operaciones'     => collect((array) $request->input('operaciones', []))->map(function ($op) {
                return is_array($op) ? [
                    'referencia' => $op['referencia'] ?? $op['folio'] ?? $op['label'] ?? null,
                    'llc'        => $op['llc'] ?? 'NO VIENE',
                    'llc_usd'    => $op['llc_usd'] ?? 'NO VIENE',
                    'llaves'     => array_keys($op),
                ] : ['valor_texto' => $op];
            })->all(),
        ]);
        try {
            $sucursal = strtoupper($request->sucursal_origen ?? '');
            $this->validarAbonosFacturas($request->input('operaciones'), $request->sucursal_origen ?? '');
            $clienteId = $request->cliente_id;
            $clienteManual = null;
            $clienteNombre = '';

            if (empty($clienteId) && $request->filled('nuevo_cliente_nombre')) {
                $clienteManual = strtoupper(trim($request->nuevo_cliente_nombre));
                $clienteNombre = $clienteManual;
            } else {
                $empresa = Empresas::find($clienteId);
                $clienteNombre = $empresa ? strtoupper($empresa->nombre) : '';
            }

            $isTransportactics = str_contains($sucursal, 'TRANSPORTACTIC');
            $esManzanillo = str_contains($sucursal, 'MANZANILLO') || str_contains($sucursal, 'ZLO') || str_contains($sucursal, 'INTSHIPPERT');

            $fleteReal = (float) str_replace(['$', ','], '', $request->flete ?? 0);
            $pagoProvReal = (float) str_replace(['$', ','], '', $request->pago_proveedor ?? 0);
            $honorariosReal = (float) str_replace(['$', ','], '', $request->honorarios ?? 0);

            $gananciaFrontend = $request->ganancia ?? $request->ganancias ?? 0;
            $gananciaReal = (float) str_replace(['$', ','], '', $gananciaFrontend);

            $monto_gpc = 0;
            if ($isTransportactics) {
                $monto_gpc = 0;
            } elseif ($esManzanillo) {
                $monto_gpc = (float)($request->anticipo ?? 0) + (float)($request->garantias ?? 0) +
                    (float)($request->desglose_naviera ?? 0) + (float)($request->impuestos ?? 0) + $fleteReal;
            } else {
                $monto_gpc = (float)($request->impuestos ?? 0) + (float)($request->eci ?? 0) +
                    (float)($request->maniobras ?? 0) + $fleteReal +
                    (float)($request->muestras ?? 0) + (float)($request->llc ?? 0);
            }

            $ingreso = new IngresoConciliado();
            $ingreso->sucursal_origen = $request->sucursal_origen;
            $ingreso->banco_receptor = $request->banco_receptor;
            $ingreso->fecha = $request->fecha;

            $ingreso->cliente_id = $clienteId;
            $ingreso->cliente = $clienteManual;

            $ingreso->monto_deposito = (float) str_replace(['$', ','], '', $request->monto_deposito ?? 0);
            $ingreso->total_gpc = $monto_gpc;

            $ingreso->impuestos = (float)($request->impuestos ?? 0);
            $ingreso->eci = (float)($request->eci ?? 0);
            $ingreso->maniobras = (float)($request->maniobras ?? 0);
            $ingreso->flete = $fleteReal;
            $ingreso->muestras = (float)($request->muestras ?? 0);
            $ingreso->llc = (float)($request->llc ?? 0);

            if (str_contains($clienteNombre, 'ALMACENADORA')) {
                $ingreso->anticipo = 0;
            } else {
                $ingreso->anticipo = (float) ($request->anticipo ?? 0);
            }

            $ingreso->garantias = (float)($request->garantias ?? 0);
            $ingreso->desglose_naviera = (float)($request->desglose_naviera ?? 0);
            $ingreso->pago_proveedor = $pagoProvReal;
            $ingreso->honorarios = $honorariosReal;
            $ingreso->metodo_pago = $this->metodoPagoValido($request->input('metodo_pago'));

            if ($isTransportactics) {
                $ingreso->ganancia = $fleteReal - $pagoProvReal;
            } else {
                $ingreso->ganancia = $gananciaReal;
            }

            $pedimentoVal = $request->pedimento ?? $request->pedimento_detectado ?? null;
            $folioScVal   = $request->folio_sc ?? $request->referencia ?? null;
            $folioFinal = !empty($folioScVal) ? $folioScVal : $pedimentoVal;

            $ingreso->folio_sc         = $folioFinal;
            $ingreso->referencia       = $folioFinal;
            $ingreso->tipo_comprobante = $request->tipo_comprobante ?? 'CFDI';

            $ingreso->save();

            // PIVOTE (ingreso_operacion)
            $tieneOperaciones = $request->has('operaciones') && is_array($request->operaciones) && count($request->operaciones) > 0;

            if ($tieneOperaciones) {
                DB::table('ingreso_operacion')->where('ingreso_id', $ingreso->id)->delete();

                $pivotData = [];
                $totalElementos = count($request->operaciones);

                foreach ($request->operaciones as $op) {
                    $folioTexto = $op['referencia'] ?? $op['folio'] ?? $op['label'] ?? (is_string($op) ? $op : null);
                    if (!$folioTexto) {
                        continue;
                    }

                    // 🎯 EXTRACCIÓN ESTRICTA SIN NINGUNA DIVISIÓN
                    $montoOp = function($claveOp, $claveGlobal) use ($op, $request, $totalElementos) {
                        // 1. Si Vue mandó el valor específico para este pedimento, usarlo exacto:
                        if (array_key_exists($claveOp, $op) && $op[$claveOp] !== null && $op[$claveOp] !== '') {
                            return (float) str_replace(['$', ','], '', $op[$claveOp]);
                        }
                        // 2. Si solo hay 1 pedimento, asignarle el 100% del monto global
                        if ($totalElementos === 1) {
                            return (float) str_replace(['$', ','], '', $request->$claveGlobal ?? 0);
                        }
                        // 3. Si hay varios pedimentos y Vue no mandó monto, guardamos 0 para no alterar ni adivinar montos
                        return 0; 
                    };

                    $textoOp = function($claveOp, $claveGlobal) use ($op, $request, $totalElementos) {
                        if (!empty($op[$claveOp])) { return $op[$claveOp]; }
                        if ($totalElementos === 1 && !empty($request->$claveGlobal)) { return $request->$claveGlobal; }
                        return null;
                    };

                    $fleteOperacion = (float) str_replace(['$', ','], '', $op['monto_cfdi'] ?? $op['flete'] ?? 0);
                    $montoGpcVal    = (float) str_replace(['$', ','], '', $op['monto_gpc'] ?? $op['total_gpc'] ?? 0);

                    $opId = null;
                    if (isset($op['id']) && is_numeric($op['id'])) { 
                        $opId = (int) $op['id'];
                    } elseif (isset($op['operacion_id']) && is_numeric($op['operacion_id'])) { 
                        $opId = (int) $op['operacion_id'];
                    }

                    $opType = $op['type'] ?? $op['operacion_type'] ?? $op['operation_type'] ?? 'GENERICO';
                    
                    $valorHonorarios = $montoOp('honorarios', 'honorarios');
                    if ($valorHonorarios == 0 && $fleteOperacion > 0) {
                        $valorHonorarios = $fleteOperacion;
                    }

                    $pivotData[] = [
                        'ingreso_id'          => $ingreso->id,
                        'operacion_id'        => $opId,
                        'operacion_type'      => $opType,
                        'referencia'           => $folioTexto,
                        'folio_factura'        => $this->folioFacturaDeOperacion($op),
                        'honorarios_facturado' => round($this->aNumero($op['honorarios_facturado'] ?? 0), 2),
                        'gpc_facturado'        => round($this->aNumero($op['gpc_facturado'] ?? 0), 2),
                        'monto_cfdi'          => round($valorHonorarios, 2),
                        'monto_gpc'           => round($montoGpcVal, 2),
                        
                        'anticipo'            => $montoOp('anticipo', 'anticipo'),
                        'impuestos'           => $montoOp('impuestos', 'impuestos'),
                        'eci'                 => $montoOp('eci', 'eci'),
                        'maniobras'           => $montoOp('maniobras', 'maniobras'),
                        'flete'               => $montoOp('flete', 'flete'),
                        'muestras'            => $montoOp('muestras', 'muestras'),
                        'llc'                 => $montoOp('llc', 'llc'),
                        'monto_llc_usd'       => $this->obtenerMontoLlcUsd($op, $request, $totalElementos) ?? 0,
                        'garantias'           => $montoOp('garantias', 'garantias'),
                        'desglose_naviera'    => $montoOp('desglose_naviera', 'desglose_naviera'),
                        'pago_proveedor'      => $montoOp('pago_proveedor', 'pago_proveedor'),
                        'ganancia'            => $montoOp('ganancia', 'ganancia'),

                        'proveedor_maniobras' => $textoOp('proveedor_maniobras', 'proveedor_maniobras'),
                        'factura_maniobras'   => $textoOp('factura_maniobras', 'factura_maniobras'),
                        'detalle_maniobras' => $this->obtenerDetalleManiobras($op, $request, $totalElementos),
                        'pagos_directos'      => ($pd = $this->normalizarPagosDirectos($op['pagos_directos'] ?? null)) ? json_encode($pd, JSON_UNESCAPED_UNICODE) : null,
                        'proveedor_flete'     => $textoOp('proveedor_flete', 'proveedor_flete'),
                        'factura_flete'       => $textoOp('factura_flete', 'factura_flete'),
                        'proveedor_muestras'  => $textoOp('proveedor_muestras', 'proveedor_muestras'),
                        'factura_muestras'    => $textoOp('factura_muestras', 'factura_muestras'),
                        'proveedor_llc'       => $textoOp('proveedor_llc', 'proveedor_llc'),
                        'factura_llc'         => $textoOp('factura_llc', 'factura_llc'),
                        
                        'created_at'          => now(),
                        'updated_at'          => now()
                    ];
                }

                if (!empty($pivotData)) {
                    DB::table('ingreso_operacion')->insert($pivotData);
                }
            } else {
                DB::table('ingreso_operacion')->where('ingreso_id', $ingreso->id)->delete();
            }

            $this->sincronizarSaldoFavor($ingreso, $tieneOperaciones, $request->input('saldo_favor_nota'));

            // Control de Proveedores: maniobras, flete, muestras y LLC pasan a cuentas por pagar
            $avisoProveedores = $this->sincronizarCuentasPorPagar($ingreso->id);

            DB::commit();
            return response()->json(['message' => 'Ingreso guardado exitosamente' . $avisoProveedores, 'data' => $ingreso]);
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['error' => 'Error al guardar: ' . $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        DB::beginTransaction();
        try {
            $ingreso = IngresoConciliado::findOrFail($id);
            $this->validarAbonosFacturas($request->input('operaciones'), $request->sucursal_origen ?? $ingreso->sucursal_origen, $ingreso->id);
            $ingreso->sucursal_origen = $request->sucursal_origen ?? $ingreso->sucursal_origen;
            $ingreso->banco_receptor = $request->banco_receptor ?? $ingreso->banco_receptor;
            $ingreso->fecha = $request->fecha ?? $ingreso->fecha;

            $clienteNombre = '';
            if (empty($request->cliente_id) && $request->filled('nuevo_cliente_nombre')) {
                $ingreso->cliente_id = null;
                $ingreso->cliente = strtoupper(trim($request->nuevo_cliente_nombre));
                $clienteNombre = $ingreso->cliente;
            } elseif ($request->has('cliente_id') && !empty($request->cliente_id)) {
                $ingreso->cliente_id = $request->cliente_id;
                $ingreso->cliente = null;
                $empresa = Empresas::find($ingreso->cliente_id);
                $clienteNombre = $empresa ? strtoupper($empresa->nombre) : '';
            } else {
                if ($ingreso->cliente_id) {
                    $empresa = Empresas::find($ingreso->cliente_id);
                    $clienteNombre = $empresa ? strtoupper($empresa->nombre) : '';
                } else {
                    $clienteNombre = $ingreso->cliente ?? '';
                }
            }

            $sucursalUpper = strtoupper($ingreso->sucursal_origen ?? '');
            $isTransportactics = str_contains($sucursalUpper, 'TRANSPORTACTIC');
            $esManzanillo = str_contains($sucursalUpper, 'MANZANILLO') || str_contains($sucursalUpper, 'ZLO') || str_contains($sucursalUpper, 'INTSHIPPERT');

            $fleteReal = (float) str_replace(['$', ','], '', $request->flete ?? $ingreso->flete);
            $pagoProvReal = (float) str_replace(['$', ','], '', $request->pago_proveedor ?? $ingreso->pago_proveedor);
            $honorariosReal = (float) str_replace(['$', ','], '', $request->honorarios ?? $ingreso->honorarios);
            $gananciaReal = (float) str_replace(['$', ','], '', $request->ganancia ?? $request->ganancias ?? $ingreso->ganancia);

            $monto_gpc = 0;
            if ($isTransportactics) {
                $monto_gpc = 0;
            } elseif ($esManzanillo) {
                $monto_gpc = (float)($request->anticipo ?? $ingreso->anticipo ?? 0) + 
                             (float)($request->garantias ?? $ingreso->garantias ?? 0) +
                             (float)($request->desglose_naviera ?? $ingreso->desglose_naviera ?? 0) + 
                             (float)($request->impuestos ?? $ingreso->impuestos ?? 0) + $fleteReal;
            } else {
                $monto_gpc = (float)($request->impuestos ?? $ingreso->impuestos ?? 0) + 
                             (float)($request->eci ?? $ingreso->eci ?? 0) +
                             (float)($request->maniobras ?? $ingreso->maniobras ?? 0) + $fleteReal +
                             (float)($request->muestras ?? $ingreso->muestras ?? 0) + 
                             (float)($request->llc ?? $ingreso->llc ?? 0);
            }

            $ingreso->monto_deposito = (float) str_replace(['$', ','], '', $request->monto_deposito ?? $ingreso->monto_deposito);
            $ingreso->total_gpc = $monto_gpc;
            $ingreso->metodo_pago = $this->metodoPagoValido($request->input('metodo_pago'), $ingreso->metodo_pago);
            $ingreso->impuestos = (float)($request->impuestos ?? $ingreso->impuestos ?? 0);
            $ingreso->eci = (float)($request->eci ?? $ingreso->eci ?? 0);
            $ingreso->maniobras = (float)($request->maniobras ?? $ingreso->maniobras ?? 0);
            $ingreso->flete = $fleteReal;
            $ingreso->muestras = (float)($request->muestras ?? $ingreso->muestras ?? 0);
            $ingreso->llc = (float)($request->llc ?? $ingreso->llc ?? 0);

            if (str_contains($clienteNombre, 'ALMACENADORA')) {
                $ingreso->anticipo = 0;
            } else {
                $ingreso->anticipo = (float) ($request->anticipo ?? $ingreso->anticipo ?? 0);
            }

            $ingreso->garantias = (float)($request->garantias ?? $ingreso->garantias ?? 0);
            $ingreso->desglose_naviera = (float)($request->desglose_naviera ?? $ingreso->desglose_naviera ?? 0);
            $ingreso->pago_proveedor = $pagoProvReal;
            $ingreso->honorarios = $honorariosReal;

            if ($isTransportactics) {
                $ingreso->ganancia = $fleteReal - $pagoProvReal;
            } else {
                $ingreso->ganancia = $gananciaReal;
            }

            $pedimentoVal = $request->pedimento ?? $request->pedimento_detectado ?? null;
            $folioScVal   = $request->folio_sc ?? $request->referencia ?? null;
            $folioFinal = !empty($folioScVal) ? $folioScVal : ($pedimentoVal ?? $ingreso->folio_sc);

            $ingreso->referencia       = $folioFinal;
            $ingreso->folio_sc         = $folioFinal;
            $ingreso->tipo_comprobante = $request->tipo_comprobante ?? $ingreso->tipo_comprobante;

            $ingreso->save();

            // PIVOTE (ingreso_operacion)
            $tieneOperaciones = $request->has('operaciones') && is_array($request->operaciones) && count($request->operaciones) > 0;

            if ($tieneOperaciones) {
                
                if ($ingreso->exists) {
                    $foliosRecibidos = collect($request->operaciones)->map(function ($op) {
                        return $op['referencia'] ?? $op['folio'] ?? $op['label'] ?? (is_string($op) ? $op : null);
                    })->filter()->toArray();

                    DB::table('ingreso_operacion')
                        ->where('ingreso_id', $ingreso->id)
                        ->whereNotIn('referencia', $foliosRecibidos)
                        ->delete();
                }

                $totalElementos = count($request->operaciones);

                foreach ($request->operaciones as $op) {
                    
                    $folioTexto = $op['referencia'] ?? $op['folio'] ?? $op['label'] ?? (is_string($op) ? $op : null);
                    
                    if (!$folioTexto) {
                        continue;
                    }

                    // Extracción estricta sin división
                    $montoOp = function($claveOp, $claveGlobal) use ($op, $request, $totalElementos) {
                        if (array_key_exists($claveOp, $op) && $op[$claveOp] !== null && $op[$claveOp] !== '') {
                            return (float) str_replace(['$', ','], '', $op[$claveOp]);
                        }
                        if ($totalElementos === 1) {
                            return (float) str_replace(['$', ','], '', $request->$claveGlobal ?? 0);
                        }
                        return 0; 
                    };

                    $textoOp = function($claveOp, $claveGlobal) use ($op, $request, $totalElementos) {
                        if (!empty($op[$claveOp])) {
                            return $op[$claveOp];
                        }
                        if ($totalElementos === 1 && !empty($request->$claveGlobal)) {
                            return $request->$claveGlobal;
                        }
                        return null;
                    };

                    $fleteOperacion = (float) str_replace(['$', ','], '', $op['monto_cfdi'] ?? $op['flete'] ?? 0);
                    $montoGpcVal    = (float) str_replace(['$', ','], '', $op['monto_gpc'] ?? $op['total_gpc'] ?? 0);

                    $opId = null;
                    if (isset($op['id']) && is_numeric($op['id'])) {
                        $opId = (int) $op['id']; 
                    } elseif (isset($op['operacion_id']) && is_numeric($op['operacion_id'])) {
                        $opId = (int) $op['operacion_id'];
                    }

                    $opType = $op['type'] ?? $op['operacion_type'] ?? $op['operation_type'] ?? 'GENERICO';
                    
                    $valorHonorarios = $montoOp('honorarios', 'honorarios');
                    if ($valorHonorarios == 0 && $fleteOperacion > 0) {
                        $valorHonorarios = $fleteOperacion;
                    }

                    $dataInsert = [
                        'operacion_id'        => $opId,
                        'operacion_type'      => $opType,
                        'referencia'           => $folioTexto,
                        'folio_factura'        => $this->folioFacturaDeOperacion($op),
                        'honorarios_facturado' => round($this->aNumero($op['honorarios_facturado'] ?? 0), 2),
                        'gpc_facturado'        => round($this->aNumero($op['gpc_facturado'] ?? 0), 2),
                        'monto_cfdi'          => round($valorHonorarios, 2),
                        
                        'anticipo'            => $montoOp('anticipo', 'anticipo'),
                        'impuestos'           => $montoOp('impuestos', 'impuestos'),
                        'eci'                 => $montoOp('eci', 'eci'),
                        'maniobras'           => $montoOp('maniobras', 'maniobras'),
                        'flete'               => $montoOp('flete', 'flete'),
                        'muestras'            => $montoOp('muestras', 'muestras'),
                        'llc'                 => $montoOp('llc', 'llc'),
                        'monto_llc_usd'       => $this->obtenerMontoLlcUsd($op, $request, $totalElementos) ?? 0,
                        'garantias'           => $montoOp('garantias', 'garantias'),
                        'desglose_naviera'    => $montoOp('desglose_naviera', 'desglose_naviera'),
                        'pago_proveedor'      => $montoOp('pago_proveedor', 'pago_proveedor'),
                        'ganancia'            => $montoOp('ganancia', 'ganancia'),

                        'proveedor_maniobras' => $textoOp('proveedor_maniobras', 'proveedor_maniobras'),
                        'factura_maniobras'   => $textoOp('factura_maniobras', 'factura_maniobras'),
                        'detalle_maniobras'   => $this->obtenerDetalleManiobras($op, $request, $totalElementos),
                        'proveedor_flete'     => $textoOp('proveedor_flete', 'proveedor_flete'),
                        'factura_flete'       => $textoOp('factura_flete', 'factura_flete'),
                        'proveedor_muestras'  => $textoOp('proveedor_muestras', 'proveedor_muestras'),
                        'factura_muestras'    => $textoOp('factura_muestras', 'factura_muestras'),
                        'proveedor_llc'       => $textoOp('proveedor_llc', 'proveedor_llc'),
                        'factura_llc'         => $textoOp('factura_llc', 'factura_llc'),
                        
                        'updated_at'          => now()
                    ];

                    $montoLlcUsd = $this->obtenerMontoLlcUsd($op, $request, $totalElementos);
                    if ($montoLlcUsd !== null) {
                        $dataInsert['monto_llc_usd'] = $montoLlcUsd;
                    }

                    DB::table('ingreso_operacion')->updateOrInsert(
                        ['ingreso_id' => $ingreso->id, 'referencia' => $folioTexto],
                        array_merge($dataInsert, ['created_at' => now()])
                    );
                }
            } else {
                DB::table('ingreso_operacion')->where('ingreso_id', $ingreso->id)->delete();
            }

            $this->sincronizarSaldoFavor($ingreso, $tieneOperaciones, $request->input('saldo_favor_nota'));

            // Control de Proveedores: actualiza las cuentas por pagar con el desglose nuevo
            $avisoProveedores = $this->sincronizarCuentasPorPagar($ingreso->id);

            DB::commit();
            return response()->json(['message' => 'Ingreso guardado exitosamente' . $avisoProveedores, 'data' => $ingreso]);
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['error' => 'Error al guardar: ' . $e->getMessage()], 500);
        }
    }
    public function destroy($id)
    {
        DB::beginTransaction();
        try {
            $ingreso = IngresoConciliado::findOrFail($id);

            // 0. Control de Proveedores: no se borra si ya hay pagos a proveedores en una orden de pago
            $cxp = app(CuentasPorPagarService::class);
            $enOrden = $cxp->cuentasEnOrden($ingreso->id);
            if ($enOrden > 0) {
                DB::rollBack();
                return response()->json([
                    'error' => "No se puede eliminar: {$enOrden} pago(s) a proveedores de este ingreso ya están en una orden de pago. "
                        . 'Quítalos de la orden en Control de Proveedores antes de eliminar el ingreso.',
                ], 422);
            }
            $cxp->eliminarCuentasLibres($ingreso->id);

            // 1. Elimina automáticamente cualquier saldo (a favor o en contra) vinculado a este ingreso
            SaldoFavor::where('ingreso_conciliado_id', $ingreso->id)->delete();

            // 2. Elimina las operaciones de la tabla pivote (y con ellas sus abonos a facturas de honorarios)
            DB::table('ingreso_operacion')->where('ingreso_id', $ingreso->id)->delete();

            // 3. Elimina el registro del ingreso
            $ingreso->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Ingreso y sus saldos asociados eliminados correctamente.'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[UPDATE] Error al actualizar el ingreso ' . $id . ': ' . $e->getMessage(), ['linea' => $e->getLine()]);
            return response()->json(['error' => 'No se pudo actualizar el ingreso: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Pasa el desglose del ingreso a Control de Proveedores (cuentas por pagar).
     * Si algo falla aquí, el ingreso se guarda igual: se registra en el log y se puede
     * volver a sincronizar con  php artisan cuentas-pagar:sincronizar --ingreso=ID
     * Devuelve un aviso para el mensaje de respuesta (vacío si no hay nada que avisar).
     */
    private function sincronizarCuentasPorPagar(int $ingresoId): string
    {
        try {
            $resumen = app(CuentasPorPagarService::class)->sincronizarIngreso($ingresoId);

            if (($resumen['por_revisar'] ?? 0) > 0) {
                return " Atención: {$resumen['por_revisar']} pago(s) a proveedores de este ingreso ya están en una orden de pago; "
                    . 'el cambio quedó marcado para revisión en Control de Proveedores.';
            }
            return '';
        } catch (\Throwable $e) {
            Log::error('[INGRESOS → CONTROL PROVEEDORES] No se sincronizaron las cuentas por pagar: ' . $e->getMessage(), [
                'ingreso_id' => $ingresoId,
                'linea'      => $e->getLine(),
            ]);
            return ' (No se pudieron actualizar los pagos a proveedores; revisa el log.)';
        }
    }

    // =====================================================================
    // MÉTODOS PARA: SALDOS A FAVOR
    // =====================================================================

    public function indexSaldos()
    {
        $saldos = SaldoFavor::leftJoin('empresas', 'saldos_favor.cliente_id', '=', 'empresas.id')
            ->select(
                'saldos_favor.*',
                DB::raw('COALESCE(empresas.nombre, saldos_favor.cliente) as cliente')
            )
            ->orderBy('saldos_favor.created_at', 'desc')
            ->get();

        return response()->json($saldos);
    }

    public function storeSaldo(Request $request)
    {
        $request->validate([
            'cliente_id' => 'required|integer',
            'monto' => 'required|numeric',
            'sucursal' => 'required|string'
        ]);

        // Whitelisting: solo tomamos los campos que el modelo espera para evitar
        // que cualquier key extra en el request rompa el INSERT (SaldoFavor tiene
        // $guarded = [] así que cualquier campo se intenta insertar como columna).
        $data = $request->only(['cliente_id', 'monto', 'sucursal', 'fecha_deteccion', 'concepto']);

        $data['sucursal_origen'] = $data['sucursal'];
        unset($data['sucursal']);

        $data['fecha_deteccion'] = $data['fecha_deteccion'] ?? now()->toDateString();
        $data['estatus'] = 'VIGENTE';

        $saldo = SaldoFavor::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Saldo a favor registrado correctamente',
            'data' => $saldo
        ]);
    }

    public function marcarAplicadoSaldo($id)
    {
        $saldo = SaldoFavor::findOrFail($id);
        $saldo->estatus = 'APLICADO';
        $saldo->save();

        return response()->json(['success' => true]);
    }

    public function reactivarSaldo($id)
    {
        $saldo = SaldoFavor::findOrFail($id);
        $saldo->estatus = 'VIGENTE';
        $saldo->save();

        return response()->json(['success' => true]);
    }

    public function updateSaldo(Request $request, $id)
    {
        $saldo = SaldoFavor::findOrFail($id);

        // Whitelisting: solo tomamos los campos que el modelo espera para evitar
        // que cualquier key extra en el request rompa el UPDATE (SaldoFavor tiene
        // $guarded = [] así que cualquier campo se intenta actualizar como columna).
        $data = $request->only(['cliente_id', 'monto', 'sucursal', 'fecha_deteccion', 'concepto']);

        if ($request->has('sucursal')) {
            $data['sucursal_origen'] = $data['sucursal'];
            unset($data['sucursal']);
        }

        $saldo->update($data);

        return response()->json(['success' => true]);
    }
    public function notificarCliente(Request $request, $id)
    {
        // 1. Buscamos el saldo con su cliente
        $saldo = SaldoFavor::with('cliente')->findOrFail($id);

        // Tomamos siempre al usuario logueado en el sistema
        if (app()->environment('production')) {
            $remitente = auth()->user();
        } else {
            $remitente = User::find(3);
        }

        // Hacemos un pequeño truco por si tu base de datos usa "name" en lugar de "nombre"
        $nombreRemitente = $remitente->nombre ?? $remitente->name ?? '';
        $apellidosRemitente = $remitente->apellidos ?? $remitente->last_name ?? '';

        $nombreUsuarioLogueado = $remitente ? trim($nombreRemitente . ' ' . $apellidosRemitente) : 'Usuario No Identificado';

        $nombreArchivoFirma = ($remitente && $remitente->signature_image) ? $remitente->signature_image : 'firma_generica.png';
        $urlFirmaLista = "https://sistema.intactics.com/v3/storage/firmas_usuarios/{$nombreArchivoFirma}?v=" . time();

        // Empaquetamos los datos de la firma y el debug para la vista
        $datosFirma = [
            'urlFirma'           => $urlFirmaLista,
            'nombreUsuarioDebug' => $nombreUsuarioLogueado,
            'emailUsuario'       => $remitente->email ?? 'no-reply@intactics.com'
        ];

        // 2. Recibimos los correos desde el SweetAlert (frontend)
        $correosString = $request->input('correos');

        // (Protección) Si por alguna razón llega vacío, usamos el del cliente por defecto
        if (empty($correosString) && $saldo->cliente) {
            $correosString = $saldo->cliente->email;
        }

        // 3. Convertimos el string separado por comas en un arreglo
        $destinatarios = array_map('trim', explode(',', $correosString));
        $destinatarios = array_filter($destinatarios); // Quitamos espacios en blanco accidentales

        if (empty($destinatarios)) {
            Log::warning("Intento de envío fallido: No hay destinatarios válidos para el Saldo (ID {$id}).");
            return response()->json(['error' => 'No hay correos válidos para enviar'], 400);
        }

        // ==========================================
        // 4. DETECCIÓN DEL TIPO DE SALDO (A FAVOR / EN CONTRA)
        // ==========================================
        $montoNum = (float) $saldo->monto;
        $conceptoUpper = strtoupper($saldo->concepto ?? '');
        $tipoSaldoStr = strtoupper($saldo->tipo ?? '');

        // Validamos si es Negativo, dice "MENOS" o tiene la columna tipo en "EN CONTRA"
        $esSaldoEnContra = $montoNum < 0 || str_contains($conceptoUpper, 'MENOS') || str_contains($conceptoUpper, 'CONTRA') || $tipoSaldoStr === 'EN CONTRA';

        $etiquetaLog = $esSaldoEnContra ? 'EN CONTRA' : 'A FAVOR';

        // ==========================================
        // 5. INICIO DE LOGS Y ENVÍO DE CORREO
        // ==========================================

        Log::info("Iniciando envío de correo de saldo {$etiquetaLog} (ID: {$id}).", [
            'cliente'       => $saldo->cliente->nombre ?? $saldo->cliente ?? 'Desconocido',
            'destinatarios' => $destinatarios,
            'emailUsuario'  => $remitente->email ?? 'no-reply@intactics.com'
        ]);
        Log::info('Datos empaquetados para la vista del correo:', $datosFirma);

        try {
            // Decidimos la plantilla basándonos en la validación
            if ($esSaldoEnContra) {
                // Instanciamos el Mail de Saldo en Contra que creamos
                Mail::to($destinatarios)->send(new NotificacionSaldoContraMail($saldo, $datosFirma));
            } else {
                // Instanciamos tu Mail original de Saldo a Favor
                Mail::to($destinatarios)->send(new NotificacionSaldoFavorMail($saldo, $datosFirma));
            }

            // Si llega a esta línea, significa que Laravel entregó el correo al servidor SMTP con éxito
            Log::info("EXITO: El correo de saldo {$etiquetaLog} (ID: {$id}) fue procesado y enviado a los destinatarios correctamente.");

            return response()->json([
                'success' => true,
                'message' => 'Correo enviado correctamente'
            ]);
        } catch (\Exception $e) {
            // Si el servidor de correos falla (credenciales inválidas, rechazo de spam, etc.), lo atrapamos aquí
            Log::error("ERROR CRÍTICO al enviar correo de saldo {$etiquetaLog} (ID: {$id}): " . $e->getMessage(), [
                'destinatarios' => $destinatarios,
                'archivo_error' => $e->getFile(),
                'linea_error' => $e->getLine()
            ]);

            return response()->json([
                'success' => false,
                'error' => 'El servidor de correos rechazó el envío. Revisa los logs de Laravel para más detalles.'
            ], 500);
        }
    }
    public function destroySaldo($id)
    {
        SaldoFavor::destroy($id);
        return response()->json(['success' => true]);
    }
}
