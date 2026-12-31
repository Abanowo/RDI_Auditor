<?php

namespace App\Http\Controllers;

use App\Models\CuentaPorPagar;
use App\Models\FacturaProveedor;
use App\Models\OrdenPago;
use App\Models\OrdenPagoAprobacion;
use App\Models\Sucursales;
use App\Models\User;
use App\Services\OrdenPago\AuditoriaFacturasService;
use App\Services\OrdenPago\CuentasPorPagarService;
use App\Services\OrdenPago\OrdenesPagoService;
use App\Services\OrdenPago\PaqueteOrdenPagoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Control de Proveedores.
 * Las cuentas por pagar salen del desglose de Ingresos (ver CuentasPorPagarService::sincronizarIngreso),
 * se agrupan por proveedor en órdenes de pago y cada orden necesita N aprobaciones (3 por defecto).
 */
class ControlProveedoresController extends Controller
{
    /**
     * Sucursales para la barra de la pantalla, desde la tabla de sucursales.
     * Mismo criterio que el módulo de ingresos: las de config pagos_proveedores.sucursales_ids
     * más las marítimas por nombre, sin las eliminadas. Se devuelven en mayúsculas, ordenadas por id.
     */
    private function sucursalesDisponibles(): array
    {
        try {
            $ids = (array) config('pagos_proveedores.sucursales_ids', [1, 2, 3, 4, 5, 11, 12]);
            $porNombre = (array) config('pagos_proveedores.sucursales_por_nombre', ['ALTAMIRA', 'VERACRUZ', 'ENSENADA']);

            return Sucursales::query()
                ->whereNull('deleted_at')
                ->where(function ($q) use ($ids, $porNombre) {
                    $q->whereIn('id', $ids);
                    foreach ($porNombre as $nombre) {
                        $q->orWhere('nombre', 'like', '%' . $nombre . '%');
                    }
                })
                ->orderBy('id')
                ->pluck('nombre')
                ->map(fn($n) => mb_strtoupper(trim($n), 'UTF-8'))
                ->filter()
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            Log::warning('[CONTROL PROVEEDORES] No se pudieron leer las sucursales: ' . $e->getMessage());
            return [];
        }
    }

    /** Resumen de auditoría de facturas ya calculado por orden (index) */
    private array $resumenAuditoria = [];

    public function __construct(
        private CuentasPorPagarService $cuentasService,
        private OrdenesPagoService $ordenesService
    ) {
    }

    // =====================================================================
    // LISTADO
    // =====================================================================

    public function index(Request $request)
    {
        try {
            $concepto      = strtoupper($request->input('concepto', 'GENERAL'));
            $tipoOperacion = strtoupper($request->input('tipo_operacion', 'TODOS'));
            $sucursal      = strtoupper($request->input('sucursal', 'TODAS'));

            $query = CuentaPorPagar::query()
                ->join('ingresos_conciliados as i', 'i.id', '=', 'cuentas_por_pagar_proveedores.ingreso_id')
                ->leftJoin('empresas as e', 'e.id', '=', 'i.cliente_id')
                ->leftJoin('ordenes_pago as o', 'o.id', '=', 'cuentas_por_pagar_proveedores.orden_pago_id')
                ->where('cuentas_por_pagar_proveedores.estatus', '!=', CuentaPorPagar::PAGADA_FUERA)
                ->select(
                    'cuentas_por_pagar_proveedores.*',
                    DB::raw('COALESCE(e.nombre, i.cliente) as cliente_nombre'),
                    'i.fecha as fecha_ingreso',
                    'o.folio as orden_folio'
                );

            if (array_key_exists($concepto, CuentasPorPagarService::CONCEPTOS)) {
                $query->where('cuentas_por_pagar_proveedores.concepto', $concepto);
            } elseif ($concepto !== 'GENERAL') {
                // Concepto desconocido: no se muestra nada
                $query->whereRaw('1 = 0');
            }

            if (in_array($tipoOperacion, ['IMPO', 'EXPO'], true)) {
                $query->where('cuentas_por_pagar_proveedores.tipo_operacion', $tipoOperacion);
            }

            if ($sucursal !== 'TODAS' && $sucursal !== '') {
                $query->where('cuentas_por_pagar_proveedores.sucursal', 'LIKE', "%{$sucursal}%");
            }

            if ($request->filled('pedimento')) {
                $texto = trim($request->pedimento);
                $query->where(function ($q) use ($texto) {
                    $q->where('cuentas_por_pagar_proveedores.pedimento', 'LIKE', "%{$texto}%")
                        ->orWhere('cuentas_por_pagar_proveedores.referencia', 'LIKE', "%{$texto}%")
                        ->orWhere('cuentas_por_pagar_proveedores.folio_sc', 'LIKE', "%{$texto}%");
                });
            }

            if ($request->filled('fInte')) {
                $texto = trim($request->fInte);
                $query->where(function ($q) use ($texto) {
                    $q->where('cuentas_por_pagar_proveedores.factura_proveedor', 'LIKE', "%{$texto}%")
                        ->orWhere('cuentas_por_pagar_proveedores.factura_interna', 'LIKE', "%{$texto}%")
                        ->orWhere('cuentas_por_pagar_proveedores.folio_sc', 'LIKE', "%{$texto}%");
                });
            }

            if ($request->filled('proveedor')) {
                $query->where('cuentas_por_pagar_proveedores.proveedor', mb_strtoupper(trim($request->proveedor), 'UTF-8'));
            }

            // facturado / sin_facturar = la agencia ya emitió su factura de honorarios (folio SC)
            if ($request->input('status') === 'facturado') {
                $query->whereNotNull('cuentas_por_pagar_proveedores.folio_sc')->where('cuentas_por_pagar_proveedores.folio_sc', '!=', '');
            } elseif ($request->input('status') === 'sin_facturar') {
                $query->where(function ($q) {
                    $q->whereNull('cuentas_por_pagar_proveedores.folio_sc')->orWhere('cuentas_por_pagar_proveedores.folio_sc', '');
                });
            }

            // Por defecto, solo lo de los ingresos registrados hoy
            $this->filtrarFechaRegistro($query, $request);

            $cuentas = $query
                ->orderBy('i.created_at', 'desc')
                ->orderBy('cuentas_por_pagar_proveedores.id', 'desc')
                ->limit(500)
                ->get()
                ->map(fn($c) => $this->filaCuenta($c));

            $userId = Auth::id();

            $ordenesQuery = OrdenPago::with(['aprobaciones', 'cuentas:id,orden_pago_id,factura_proveedor'])
                ->when($sucursal !== 'TODAS' && $sucursal !== '', fn($q) => $q->where('sucursal', 'LIKE', "%{$sucursal}%"))
                ->when($request->filled('proveedor'), fn($q) => $q->where('proveedor', mb_strtoupper(trim($request->proveedor), 'UTF-8')));

            $abiertas = (clone $ordenesQuery)
                ->whereIn('estatus', [OrdenPago::EN_APROBACION, OrdenPago::AUTORIZADA])
                ->orderBy('created_at', 'desc')
                ->get();

            $pagadas = (clone $ordenesQuery)
                ->where('estatus', OrdenPago::PAGADA)
                ->orderBy('fecha_pago', 'desc')
                ->limit(200)
                ->get();

            // Estado de auditoría de facturas de todas las órdenes con una sola consulta
            $this->resumenAuditoria = app(AuditoriaFacturasService::class)->resumenOrdenes($abiertas->concat($pagadas));

            $ordenesAbiertas = $abiertas->map(fn($o) => $this->filaOrden($o, $userId));
            $ordenesPagadas = $pagadas->map(fn($o) => $this->filaOrden($o, $userId));

            return response()->json([
                'controlFleteData' => $cuentas->values(),
                'tableData'        => $cuentas->where('estatus', CuentaPorPagar::PENDIENTE)->values(),
                'orderData'        => $ordenesAbiertas->values(),
                'paidOrders'       => $ordenesPagadas->values(),
                'providers'        => CuentaPorPagar::whereNotNull('proveedor')->distinct()->orderBy('proveedor')->pluck('proveedor'),
                'aprobacionesRequeridas' => (int) config('pagos_proveedores.aprobaciones_requeridas', 2),
                'sucursales'       => $this->sucursalesDisponibles(),
            ]);
        } catch (\Exception $e) {
            Log::error('[CONTROL PROVEEDORES] ' . $e->getMessage(), ['linea' => $e->getLine()]);
            return response()->json(['error' => 'Hubo un error en la BD: ' . $e->getMessage()], 500);
        }
    }

    // =====================================================================
    // CUENTAS POR PAGAR
    // =====================================================================

    /**
     * Edición desde el modal (ModalEditarOperacion).
     * Proveedor y factura se escriben también en el desglose del ingreso.
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'transportista'  => 'nullable|string|max:255',
            'fProveedor'     => 'nullable|string|max:255',
            'facturaInterna' => 'nullable|string|max:255',
            'fecha'          => 'nullable|date',
            'pagadaCliente'  => 'nullable|boolean',
            'comentario'     => 'nullable|string|max:2000',
        ]);

        $cuenta = CuentaPorPagar::find($id);
        if (!$cuenta) {
            return response()->json(['error' => 'La cuenta por pagar no existe.'], 404);
        }

        try {
            DB::transaction(function () use ($request, $cuenta) {
                $cambiosDesglose = [];

                if ($request->has('transportista') || $request->has('fProveedor')) {
                    if ($cuenta->estatus !== CuentaPorPagar::PENDIENTE) {
                        throw new \DomainException('El proveedor y la factura solo se pueden cambiar mientras la cuenta está pendiente (no en una orden).');
                    }

                    $proveedor = trim((string) $request->input('transportista', $cuenta->proveedor));
                    $proveedor = ($proveedor === '' || strtoupper($proveedor) === 'SIN ASIGNAR') ? null : mb_strtoupper($proveedor, 'UTF-8');

                    $factura = trim((string) $request->input('fProveedor', $cuenta->factura_proveedor));
                    $factura = ($factura === '' || $factura === '--') ? null : $factura;

                    if ($proveedor !== $cuenta->proveedor) {
                        $cambiosDesglose['proveedor'] = $proveedor;
                        $cuenta->proveedor = $proveedor;
                    }
                    if ($factura !== $cuenta->factura_proveedor) {
                        $cambiosDesglose['factura'] = $factura;
                        $cuenta->factura_proveedor = $factura;
                    }
                }

                if ($request->has('facturaInterna')) {
                    $cuenta->factura_interna = $request->input('facturaInterna') ?: null;
                }
                if ($request->has('fecha')) {
                    $cuenta->fecha_programada = $request->input('fecha') ?: null;
                }
                if ($request->has('pagadaCliente')) {
                    $cuenta->pagada_cliente = $request->boolean('pagadaCliente');
                }
                if ($request->has('comentario')) {
                    $cuenta->comentario = $request->input('comentario');
                }

                $cuenta->save();

                if (!empty($cambiosDesglose)) {
                    $this->cuentasService->escribirEnDesglose($cuenta, $cambiosDesglose);
                }
            });

            return response()->json(['success' => true, 'cuenta' => $this->filaCuenta($cuenta->fresh())]);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('[CONTROL PROVEEDORES] update ' . $e->getMessage(), ['cuenta_id' => $id]);
            return response()->json(['error' => 'No se pudo guardar: ' . $e->getMessage()], 500);
        }
    }

    // =====================================================================
    // ÓRDENES DE PAGO
    // =====================================================================

    /**
     * POST /control-proveedores/ordenes   { cuentas: [ids] }
     * Agrupa por proveedor y genera (o completa) las órdenes.
     */
    public function generarOrdenes(Request $request)
    {
        $request->validate([
            'cuentas'   => 'required|array|min:1',
            'cuentas.*' => 'integer',
        ]);

        return $this->responder(function () use ($request) {
            $ordenes = $this->ordenesService->crearDesdeCuentas($request->input('cuentas'), $this->idUsuarioActual());
            return [
                'success' => true,
                'message' => ($ordenes->count() === 1
                    ? "Se generó la orden {$ordenes->first()->folio} con {$ordenes->first()->num_facturas} folio(s)."
                    : 'Se generaron ' . $ordenes->count() . ' órdenes: ' . $ordenes->pluck('folio')->implode(', ') . '.')
                    . $this->avisoFoliosCompletados(),
                'ordenes' => $ordenes->map(fn($o) => $this->filaOrden($o->load('aprobaciones'), Auth::id()))->values(),
            ];
        });
    }

    /**
     * POST /control-proveedores/{id}/enviar-orden  (una sola cuenta; se agrupa con la orden abierta de su proveedor)
     */
    public function enviarOrden($id)
    {
        return $this->responder(function () use ($id) {
            $orden = $this->ordenesService->crearDesdeCuentas([(int) $id], $this->idUsuarioActual())->first();
            return [
                'success' => true,
                'message' => "La cuenta se agregó a la orden {$orden->folio}." . $this->avisoFoliosCompletados(),
                'orden'   => $this->filaOrden($orden->load('aprobaciones'), Auth::id()),
            ];
        });
    }

    /**
     * Detalle de la orden agrupado por folio (factura del proveedor), con el desglose de cada folio.
     */
    public function verOrden($id)
    {
        $orden = OrdenPago::with(['aprobaciones', 'cuentas:id,orden_pago_id,factura_proveedor'])->find($id);
        if (!$orden) {
            return response()->json(['error' => 'La orden no existe.'], 404);
        }

        $cuentas = CuentaPorPagar::query()
            ->join('ingresos_conciliados as i', 'i.id', '=', 'cuentas_por_pagar_proveedores.ingreso_id')
            ->leftJoin('empresas as e', 'e.id', '=', 'i.cliente_id')
            ->where('cuentas_por_pagar_proveedores.orden_pago_id', $orden->id)
            ->select('cuentas_por_pagar_proveedores.*', DB::raw('COALESCE(e.nombre, i.cliente) as cliente_nombre'), 'i.fecha as fecha_ingreso')
            ->orderBy('cuentas_por_pagar_proveedores.factura_proveedor')
            ->orderBy('i.fecha')
            ->get();

        $detalle = fn($c) => [
            'id'         => $c->id,
            'fecha'      => $c->fecha_ingreso,
            'cliente'    => $c->cliente_nombre ?: 'Sin Cliente',
            'pedimento'  => $c->pedimento ?: '--',
            'referencia' => $c->referencia,
            'concepto'   => $c->subconcepto ?: $c->concepto,
            'factura'    => $c->factura_proveedor ?: 'SIN FOLIO',
            'monto'      => (float) $c->monto,
            'moneda'     => $c->moneda,
            'revisar'    => (bool) $c->cambio_en_desglose,
        ];

        $folios = $cuentas
            ->groupBy(fn($c) => OrdenesPagoService::normalizarFolio($c->factura_proveedor) ?: 'SIN FOLIO')
            ->map(fn($grupo, $folio) => [
                'folio'       => $grupo->first()->factura_proveedor ?: 'SIN FOLIO',
                'operaciones' => $grupo->count(),
                'clientes'    => $grupo->pluck('cliente_nombre')->filter()->unique()->values(),
                'total'       => round((float) $grupo->sum('monto'), 2),
                'moneda'      => $grupo->first()->moneda,
                'revisar'     => $grupo->contains('cambio_en_desglose', true),
                'desglose'    => $grupo->map($detalle)->values(),
            ])
            ->values();

        return response()->json([
            'orden'   => $this->filaOrden($orden, Auth::id()),
            'folios'  => $folios,
            'cuentas' => $cuentas->map($detalle)->values(),
            'aprobaciones' => $orden->aprobaciones->map(fn($a) => [
                'usuario'    => $a->nombre_usuario,
                'decision'   => $a->decision,
                'comentario' => $a->comentario,
                'fecha'      => optional($a->created_at)->format('Y-m-d H:i'),
            ])->values(),
        ]);
    }

    public function actualizarOrden(Request $request, $id)
    {
        $request->validate([
            'iva'              => 'nullable|numeric|min:0',
            'retencion'        => 'nullable|numeric|min:0',
            'fecha_programada' => 'nullable|date',
            'comentario'       => 'nullable|string|max:2000',
        ]);

        return $this->responder(function () use ($request, $id) {
            $orden = OrdenPago::findOrFail($id);
            $orden = $this->ordenesService->actualizar($orden, $request->only(['iva', 'retencion', 'fecha_programada', 'comentario']));
            return ['success' => true, 'orden' => $this->filaOrden($orden->load('aprobaciones'), Auth::id())];
        });
    }

    public function aprobarOrden(Request $request, $id)
    {
        $request->validate([
            'comentario' => 'nullable|string|max:1000',
            'numero'     => 'nullable|integer|min:1|max:10', // botón de aprobación que se presionó
        ]);

        // Sin todas las facturas cargadas no se aprueba
        $porAprobar = OrdenPago::find($id);
        if ($porAprobar && ($bloqueo = $this->bloqueoPorFacturas($porAprobar, 'aprobar la orden'))) {
            return $bloqueo;
        }

        return $this->responder(function () use ($request, $id) {
            $orden = OrdenPago::findOrFail($id);
            $usuario = $this->usuarioActual($orden);
            $numero = $request->filled('numero') ? (int) $request->numero : null;
            $orden = $this->ordenesService->aprobar($orden, $usuario, $request->input('comentario'), $numero);

            $validas = $orden->aprobaciones->where('decision', 'APROBADA')->count();
            $quien = OrdenesPagoService::nombreUsuario($usuario);
            return [
                'success' => true,
                'message' => ($orden->estatus === OrdenPago::AUTORIZADA
                    ? "La orden {$orden->folio} quedó AUTORIZADA ({$validas}/{$orden->aprobaciones_requeridas})."
                    : "Aprobación registrada ({$validas}/{$orden->aprobaciones_requeridas}).")
                    . " Aprobó: {$quien}." . $this->avisoSimulacion(),
                'orden'   => $this->filaOrden($orden, $usuario->getKey()),
            ];
        });
    }

    public function rechazarOrden(Request $request, $id)
    {
        $request->validate(['motivo' => 'required|string|max:1000'], ['motivo.required' => 'Escribe el motivo del rechazo.']);

        return $this->responder(function () use ($request, $id) {
            $usuario = $this->usuarioActual();
            $orden = $this->ordenesService->rechazar(OrdenPago::findOrFail($id), $usuario, $request->input('motivo'));
            return [
                'success' => true,
                'message' => "La orden {$orden->folio} fue rechazada por " . OrdenesPagoService::nombreUsuario($usuario) . '; sus cuentas regresaron a Cuentas por pagar.' . $this->avisoSimulacion(),
                'orden'   => $this->filaOrden($orden, $usuario->getKey()),
            ];
        });
    }

    /**
     * POST /control-proveedores/ordenes/{id}/pagar   fecha_pago + comprobante (archivo opcional)
     */
    public function pagarOrden(Request $request, $id)
    {
        $request->validate([
            'fecha_pago'  => 'required|date',
            'comprobante' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ], ['fecha_pago.required' => 'Indica la fecha de pago.']);

        return $this->responder(function () use ($request, $id) {
            $usuario = $this->usuarioActual();
            $orden = OrdenPago::findOrFail($id);

            $ruta = null;
            if ($request->hasFile('comprobante')) {
                $archivo = $request->file('comprobante');
                $nombre = 'comprobante_' . $orden->folio . '_' . time() . '.' . $archivo->getClientOriginalExtension();
                $ruta = 'ordenes_pago/' . $nombre;
                Storage::disk(config('pagos_proveedores.disco_comprobantes', 'storageOldProyect'))
                    ->put($ruta, file_get_contents($archivo->getRealPath()));
            }

            $orden = $this->ordenesService->pagar($orden, $usuario, $request->input('fecha_pago'), $ruta);
            return [
                'success' => true,
                'message' => "La orden {$orden->folio} quedó PAGADA y el desglose de los ingresos se marcó como pagado." . $this->avisoSimulacion(),
                'orden'   => $this->filaOrden($orden, $usuario->getKey()),
            ];
        });
    }

    /**
     * GET /control-proveedores/ordenes/{id}/descargar[?regenerar=1]
     * ZIP con la orden de pago en PDF, las facturas del proveedor por folio y el comprobante de pago.
     * Se guarda una copia en storage/app/ordenes_pago/paquetes y se reutiliza mientras la orden no cambie.
     */
    public function descargarOrden(Request $request, $id)
    {
        $orden = OrdenPago::with('aprobaciones')->find($id);
        if (!$orden) {
            return response()->json(['error' => 'La orden no existe.'], 404);
        }

        // Sin todas las facturas cargadas no se descarga
        if ($bloqueo = $this->bloqueoPorFacturas($orden, 'descargar')) {
            return $bloqueo;
        }

        try {
            @set_time_limit(600);
            $paquete = app(PaqueteOrdenPagoService::class)->generar($orden, $request->boolean('regenerar'));

            return response()->download($paquete['ruta'], $paquete['nombre'], [
                'Content-Type'                  => 'application/zip',
                'X-Folios-Total'                => (string) $paquete['folios'],
                'X-Folios-Faltantes'            => (string) count($paquete['faltantes']),
                'X-Folios-Faltantes-Lista'      => rawurlencode(implode(', ', array_column($paquete['faltantes'], 'folio'))),
                'Access-Control-Expose-Headers' => 'X-Folios-Total, X-Folios-Faltantes, X-Folios-Faltantes-Lista, Content-Disposition',
            ]);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[CONTROL PROVEEDORES] descargar orden ' . $e->getMessage(), ['orden' => $orden->folio, 'linea' => $e->getLine()]);
            return response()->json(['error' => 'No se pudo generar el paquete de la orden: ' . $e->getMessage()], 500);
        }
    }

    /**
     * POST /control-proveedores/ordenes/{id}/enviar-correo
     *   usuarios[] · contactos[] (correos) · mensaje (opcional)
     * Envía el ZIP de la orden (orden + facturas + comprobante) por correo.
     * Igual que la descarga: sin todas las facturas cargadas no se envía.
     */
    public function enviarCorreoOrden(Request $request, $id)
    {
        $request->validate([
            'usuarios'    => 'nullable|array',
            'usuarios.*'  => 'email',
            'contactos'   => 'nullable|array',
            'contactos.*' => 'email',
            'mensaje'     => 'nullable|string|max:2000',
            // Archivos extra (orden pagada firmada, transferencia, etc.): solo con la orden PAGADA
            'adjuntos'    => 'nullable|array|max:10',
            'adjuntos.*'  => 'file|mimes:pdf,jpg,jpeg,png,xml,zip,xlsx,docx|max:10240',
        ], [
            'usuarios.*.email'  => 'Correo no válido: :input',
            'contactos.*.email' => 'Correo no válido: :input',
            'adjuntos.*.mimes'  => 'Tipo de archivo no permitido: solo PDF, imagen, XML, ZIP, Excel o Word.',
            'adjuntos.*.max'    => 'Cada archivo adjunto puede pesar máximo 10 MB.',
        ]);

        $orden = OrdenPago::with('aprobaciones')->find($id);
        if (!$orden) {
            return response()->json(['error' => 'La orden no existe.'], 404);
        }

        $destinatarios = collect($request->input('usuarios', []))
            ->merge($request->input('contactos', []))
            ->map(fn($c) => mb_strtolower(trim($c)))
            ->filter()
            ->unique()
            ->values();
        if ($destinatarios->isEmpty()) {
            return response()->json(['error' => 'Agrega al menos un correo.'], 422);
        }

        if ($bloqueo = $this->bloqueoPorFacturas($orden, 'enviar por correo')) {
            return $bloqueo;
        }

        $adjuntosExtra = array_values(array_filter((array) $request->file('adjuntos', [])));
        if (!empty($adjuntosExtra) && $orden->estatus !== OrdenPago::PAGADA) {
            return response()->json(['error' => 'Solo se pueden adjuntar archivos extra cuando la orden ya está pagada.'], 422);
        }

        try {
            @set_time_limit(600);
            $paquete = app(PaqueteOrdenPagoService::class)->generar($orden);

            $maxMb = (float) config('pagos_proveedores.correo_max_mb', 20);
            $mb = filesize($paquete['ruta']) / 1048576;
            $mbExtra = array_sum(array_map(fn($f) => (int) $f->getSize(), $adjuntosExtra)) / 1048576;
            if ($mb + $mbExtra > $maxMb) {
                return response()->json(['error' => sprintf(
                    'El correo pesaría %.1f MB (ZIP %.1f MB + adjuntos %.1f MB) y el límite es %s MB. Descárgalo y compártelo por otro medio.',
                    $mb + $mbExtra, $mb, $mbExtra, $maxMb
                )], 422);
            }

            $usuario = $this->usuarioActualOpcional();
            $datosCorreo = $this->datosCorreoOrden($orden, $paquete, $mb, $request->mensaje, $usuario);
            $datosCorreo['adjuntosExtra'] = array_map(fn($f) => $this->nombreAdjunto($f), $adjuntosExtra);
            $asunto = "Orden de pago {$orden->folio} · {$orden->proveedor}";

            $adjuntar = function ($m) use ($destinatarios, $asunto, $paquete, $adjuntosExtra) {
                $m->to($destinatarios->all())
                    ->subject($asunto)
                    ->attach($paquete['ruta'], ['as' => $paquete['nombre'], 'mime' => 'application/zip']);
                foreach ($adjuntosExtra as $archivo) {
                    $m->attach($archivo->getRealPath(), [
                        'as'   => $this->nombreAdjunto($archivo),
                        'mime' => $archivo->getMimeType() ?: 'application/octet-stream',
                    ]);
                }
            };

            if (view()->exists('orden_pago')) {
                Mail::send('orden_pago', $datosCorreo, $adjuntar);
            } else {
                // Sin la plantilla instalada se manda en texto
                Mail::raw(
                    "Orden de pago {$orden->folio}\nProveedor: {$orden->proveedor}\nTotal: $" . number_format((float) $orden->total, 2) . " {$orden->moneda}",
                    $adjuntar
                );
            }

            Log::info('[CONTROL PROVEEDORES] orden enviada por correo', [
                'orden'    => $orden->folio,
                'para'     => $destinatarios->all(),
                'adjuntos' => $datosCorreo['adjuntosExtra'],
                'usuario'  => $usuario ? $usuario->getKey() : null,
            ]);

            $extra = count($adjuntosExtra) ? ' y ' . count($adjuntosExtra) . ' archivo(s) adjunto(s)' : '';
            return response()->json([
                'success' => true,
                'message' => "Se envió {$paquete['nombre']}{$extra} a " . $destinatarios->implode(', ') . '.',
            ]);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[CONTROL PROVEEDORES] enviar correo ' . $e->getMessage(), ['orden' => $orden->folio, 'linea' => $e->getLine()]);
            return response()->json(['error' => 'No se pudo enviar el correo: ' . $e->getMessage()], 500);
        }
    }

    /** Nombre del archivo adjunto tal como lo subió el usuario, sin caracteres raros */
    private function nombreAdjunto($archivo): string
    {
        $base = $this->nombreSeguro(pathinfo($archivo->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'adjunto';
        return $base . '.' . strtolower($archivo->getClientOriginalExtension() ?: 'pdf');
    }

    /**
     * Datos para la plantilla del correo (resources/views/orden_pago.blade.php).
     * No se usa la variable $message: Laravel la reserva en las vistas de correo.
     */
    private function datosCorreoOrden(OrdenPago $orden, array $paquete, float $mb, ?string $mensaje, $usuario): array
    {
        $folios = app(AuditoriaFacturasService::class)->foliosDeOrden($orden);

        // Cliente de cada cuenta: el del ingreso (catálogo de empresas o capturado a mano)
        $idsIngreso = $folios->flatMap(fn($f) => $f['cuentas']->pluck('ingreso_id'))->filter()->unique()->values();
        $clientePorIngreso = $idsIngreso->isEmpty() ? collect() : DB::table('ingresos_conciliados as i')
            ->leftJoin('empresas as e', 'e.id', '=', 'i.cliente_id')
            ->whereIn('i.id', $idsIngreso)
            ->select('i.id as ingreso_id', DB::raw('COALESCE(e.nombre, i.cliente) as cliente_nombre'))
            ->pluck('cliente_nombre', 'ingreso_id');

        return [
            'orden'          => $orden,
            'mensajeUsuario' => $mensaje ? trim($mensaje) : null,
            'operaciones'    => $folios->sum(fn($f) => $f['cuentas']->count()),
            'folios'         => $folios->map(fn($f) => [
                'folio'       => $f['folio'],
                'clientes'    => $f['cuentas']->map(fn($c) => $clientePorIngreso->get($c->ingreso_id))->filter()->unique()->implode(', ') ?: 'Sin cliente',
                'operaciones' => $f['cuentas']->count(),
                'pedimentos'  => $f['cuentas']->pluck('pedimento')->filter()->unique()->implode(', '),
                'importe'     => round((float) $f['cuentas']->sum('monto'), 2),
            ])->values()->all(),
            'aprobaciones'   => $orden->aprobaciones
                ->where('decision', OrdenPagoAprobacion::APROBADA)
                ->sortBy('created_at')
                ->map(fn($a) => [
                    'nombre' => $a->nombre_usuario ?: 'Usuario ' . $a->user_id,
                    'fecha'  => optional($a->created_at)->format('d/m/Y H:i'),
                ])->values()->all(),
            'adjunto'        => [
                'nombre'   => $paquete['nombre'],
                'tamano'   => $mb >= 1 ? number_format($mb, 1) . ' MB' : max(1, round($mb * 1024)) . ' KB',
                'facturas' => $folios->sum(fn($f) => $f['archivos']->count()),
            ],
            'enviadoPor'     => $usuario ? OrdenesPagoService::nombreUsuario($usuario) : null,
            'fechaEnvio'     => now()->format('d/m/Y H:i'),
        ];
    }

    /**
     * Si la orden no tiene todas sus facturas cargadas, respuesta 422
     * con los folios pendientes; si está completa, null.
     */
    private function bloqueoPorFacturas(OrdenPago $orden, string $accion)
    {
        $folios = app(AuditoriaFacturasService::class)->foliosDeOrden($orden);
        $resumen = AuditoriaFacturasService::resumen($folios);
        if ($resumen['lista']) {
            return null;
        }

        $titulo = "No se puede {$accion}: faltan facturas por cargar.";

        return response()->json([
            'error'             => $titulo . "\n" . AuditoriaFacturasService::motivoNoLista($folios),
            'bloqueo_facturas'  => true,
            'resumen'           => $resumen,
            'folios_pendientes' => $folios->where('estado', AuditoriaFacturasService::SIN_ARCHIVOS)
                ->map(fn($f) => ['folio' => $f['folio'], 'estado' => $f['estado']])->values(),
        ], 422);
    }

    // =====================================================================
    // FACTURAS DEL PROVEEDOR (PDF / XML): SE SUBEN A MANO POR FOLIO
    // =====================================================================

    /**
     * GET /control-proveedores/ordenes/{id}/facturas
     * Folios de la orden con las facturas subidas.
     */
    public function facturasOrden($id)
    {
        $orden = OrdenPago::find($id);
        if (!$orden) {
            return response()->json(['error' => 'La orden no existe.'], 404);
        }

        $folios = app(AuditoriaFacturasService::class)->foliosDeOrden($orden);

        return response()->json([
            'orden'   => ['id' => $orden->id, 'op' => $orden->folio, 'proveedor' => $orden->proveedor, 'estatus' => $orden->estatus],
            'resumen' => AuditoriaFacturasService::resumen($folios),
            'folios'  => $folios->map(fn($f) => [
                'folio'       => $f['folio'],
                'folio_clave' => $f['folio_clave'],
                'estado'      => $f['estado'],
                'operaciones' => $f['cuentas']->count(),
                'pedimentos'  => $f['cuentas']->pluck('pedimento')->filter()->unique()->values(),
                'total'       => round((float) $f['cuentas']->sum('monto'), 2),
                'moneda'      => $f['cuentas']->first()->moneda,
                'archivos'    => $f['archivos']->map(fn($a) => $this->filaFactura($a))->values(),
            ])->values(),
        ]);
    }

    /**
     * POST /control-proveedores/facturas   (multipart) proveedor, folio, archivos[]
     * Guarda las facturas del proveedor para ese folio (solo PDF y XML).
     */
    public function subirFacturas(Request $request)
    {
        $request->validate([
            'proveedor'  => 'required|string|max:255',
            'folio'      => 'required|string|max:191',
            'archivos'   => 'required|array|min:1',
            'archivos.*' => 'file|max:10240',
        ], [
            'archivos.required' => 'Selecciona al menos un archivo.',
            'archivos.*.max'    => 'Cada archivo puede pesar máximo 10 MB.',
        ]);

        return $this->responder(function () use ($request) {
            $proveedor = mb_strtoupper(trim($request->proveedor), 'UTF-8');
            $folio = trim($request->folio);
            $clave = OrdenesPagoService::normalizarFolio($folio) ?: 'SIN FOLIO';
            $usuario = $this->usuarioActualOpcional();
            $disco = Storage::disk(FacturaProveedor::disco());
            $carpeta = 'facturas_proveedor/' . $this->nombreSeguro($proveedor) . '/' . $this->nombreSeguro($clave);

            $guardadas = [];
            $advertencias = [];

            foreach ($request->file('archivos') as $archivo) {
                $extension = strtolower($archivo->getClientOriginalExtension());
                if (!in_array($extension, ['pdf', 'xml'], true)) {
                    throw new \DomainException('Solo se aceptan archivos PDF o XML (' . $archivo->getClientOriginalName() . ').');
                }

                $base = $this->nombreSeguro(pathinfo($archivo->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'factura';
                $nombre = $base . '.' . $extension;
                $n = 1;
                while ($disco->exists($carpeta . '/' . $nombre)) {
                    $nombre = $base . '-' . $n++ . '.' . $extension;
                }

                $ruta = $disco->putFileAs($carpeta, $archivo, $nombre);

                // En XML se lee Serie+Folio para avisar si no corresponde al folio
                $folioXml = null;
                if ($extension === 'xml') {
                    $contenido = (string) file_get_contents($archivo->getRealPath());
                    $serie = preg_match('/\sSerie=["\']([^"\']*)["\']/i', $contenido, $m) ? $m[1] : '';
                    $num = preg_match('/\sFolio=["\']([^"\']*)["\']/i', $contenido, $m) ? $m[1] : '';
                    $folioXml = trim($serie . $num) ?: null;
                    $soloClave = preg_replace('/[^A-Z0-9]/', '', strtoupper($clave));
                    $soloXml = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $folioXml));
                    $soloNum = ltrim(preg_replace('/\D/', '', $num), '0');
                    if ($folioXml && !str_contains($soloXml, $soloClave) && !str_contains($soloClave, $soloXml)
                        && ($soloNum === '' || !str_contains($soloClave, $soloNum))) {
                        $advertencias[] = "{$archivo->getClientOriginalName()}: el XML trae el folio {$folioXml}, no {$folio}.";
                    }
                }

                $guardadas[] = FacturaProveedor::create([
                    'proveedor'      => $proveedor,
                    'folio'          => $folio,
                    'folio_clave'    => $clave,
                    'nombre_archivo' => $nombre,
                    'ruta'           => $ruta,
                    'extension'      => $extension,
                    'tamano'         => (int) $archivo->getSize(),
                    'folio_xml'      => $folioXml,
                    'subido_por'     => $usuario ? $usuario->getKey() : null,
                    'nombre_usuario' => $usuario ? OrdenesPagoService::nombreUsuario($usuario) : null,
                ]);
            }

            $this->marcarOrdenesDelFolio($proveedor, $clave);

            return [
                'success'      => true,
                'message'      => count($guardadas) . " archivo(s) guardado(s) en el folio {$folio}. ",
                'advertencias' => $advertencias,
                'archivos'     => collect($guardadas)->map(fn($a) => $this->filaFactura($a))->values(),
            ];
        });
    }

    /** GET /control-proveedores/facturas/{id}  — ver o descargar el archivo */
    public function verFactura($id)
    {
        $factura = FacturaProveedor::find($id);
        $disco = Storage::disk(FacturaProveedor::disco());
        if (!$factura || !$disco->exists($factura->ruta)) {
            return response()->json(['error' => 'El archivo no existe.'], 404);
        }

        return response($disco->get($factura->ruta), 200, [
            'Content-Type'        => $factura->extension === 'pdf' ? 'application/pdf' : 'application/xml',
            'Content-Disposition' => 'inline; filename="' . $factura->nombre_archivo . '"',
        ]);
    }

    /** DELETE /control-proveedores/facturas/{id} */
    public function eliminarFactura($id)
    {
        return $this->responder(function () use ($id) {
            $factura = FacturaProveedor::findOrFail($id);
            Storage::disk(FacturaProveedor::disco())->delete($factura->ruta);
            $factura->delete();
            $this->marcarOrdenesDelFolio($factura->proveedor, $factura->folio_clave);

            return ['success' => true, 'message' => "Se eliminó {$factura->nombre_archivo}."];
        });
    }

    private function filaFactura(FacturaProveedor $a): array
    {
        return [
            'id'        => $a->id,
            'nombre'    => $a->nombre_archivo,
            'extension' => $a->extension,
            'tamano'    => $a->tamano,
            'folio_xml' => $a->folio_xml,
            'subio'     => $a->nombre_usuario,
            'fecha'     => optional($a->created_at)->format('Y-m-d H:i'),
            'url'       => url('/control-proveedores/facturas/' . $a->id),
        ];
    }

    /**
     * Las órdenes con ese folio cambian de fecha de actualización,
     * así el ZIP guardado se vuelve a generar con las facturas nuevas.
     */
    private function marcarOrdenesDelFolio(string $proveedor, string $clave): void
    {
        $ordenes = CuentaPorPagar::where('proveedor', $proveedor)
            ->whereNotNull('orden_pago_id')
            ->get(['orden_pago_id', 'factura_proveedor'])
            ->filter(fn($c) => (OrdenesPagoService::normalizarFolio($c->factura_proveedor) ?: 'SIN FOLIO') === $clave)
            ->pluck('orden_pago_id')
            ->unique();

        if ($ordenes->isNotEmpty()) {
            OrdenPago::whereIn('id', $ordenes)->update(['updated_at' => now()]);
        }
    }

    /** Usuario para registrar quién subió el archivo, sin exigir sesión */
    private function usuarioActualOpcional()
    {
        try {
            return $this->usuarioActual();
        } catch (\DomainException $e) {
            return null;
        }
    }

    private function nombreSeguro(string $texto): string
    {
        $limpio = preg_replace('/[^A-Za-z0-9._-]/', '_', $texto);
        return trim(preg_replace('/_+/', '_', $limpio), '._');
    }

    // =====================================================================
    // SALDO POR PROVEEDOR (todo lo que se le debe, sin importar cliente u operación)
    // =====================================================================

    /**
     * GET /control-proveedores/resumen-proveedores
     *   desde · hasta (fecha de registro del ingreso; sin ellas, solo hoy) · sucursal · concepto · tipo_operacion
     *
     * Por proveedor: lo pendiente de ordenar + lo que ya está en una orden sin pagar = total adeudado.
     */
    public function resumenProveedores(Request $request)
    {
        try {
            $expProveedor = "COALESCE(NULLIF(cuentas_por_pagar_proveedores.proveedor, ''), 'SIN ASIGNAR')";
            $sinFactura = "(cuentas_por_pagar_proveedores.factura_proveedor IS NULL OR cuentas_por_pagar_proveedores.factura_proveedor = '')";

            $pendientes = $this->queryCuentas($request, [CuentaPorPagar::PENDIENTE])
                ->selectRaw("
                    {$expProveedor} as proveedor_grupo,
                    COUNT(*) as cuentas,
                    COUNT(DISTINCT COALESCE(i.cliente_id, i.cliente)) as clientes,
                    COUNT(DISTINCT cuentas_por_pagar_proveedores.ingreso_id, cuentas_por_pagar_proveedores.referencia) as operaciones,
                    COUNT(DISTINCT NULLIF(cuentas_por_pagar_proveedores.factura_proveedor, '')) as facturas,
                    SUM(CASE WHEN cuentas_por_pagar_proveedores.moneda = 'USD' THEN 0 ELSE cuentas_por_pagar_proveedores.monto END) as por_ordenar_mxn,
                    SUM(CASE WHEN cuentas_por_pagar_proveedores.moneda = 'USD' THEN cuentas_por_pagar_proveedores.monto ELSE 0 END) as por_ordenar_usd,
                    SUM(CASE WHEN {$sinFactura} THEN 1 ELSE 0 END) as sin_factura,
                    SUM(CASE WHEN {$sinFactura} AND cuentas_por_pagar_proveedores.moneda <> 'USD' THEN cuentas_por_pagar_proveedores.monto ELSE 0 END) as sin_factura_mxn,
                    SUM(CASE WHEN {$sinFactura} AND cuentas_por_pagar_proveedores.moneda = 'USD' THEN cuentas_por_pagar_proveedores.monto ELSE 0 END) as sin_factura_usd,
                    MIN(COALESCE(i.fecha, DATE(i.created_at))) as mas_antigua
                ")
                ->groupBy('proveedor_grupo')
                ->get()
                ->keyBy('proveedor_grupo');

            $enOrden = $this->queryCuentas($request, [CuentaPorPagar::EN_ORDEN, CuentaPorPagar::AUTORIZADA])
                ->selectRaw("
                    {$expProveedor} as proveedor_grupo,
                    COUNT(*) as cuentas,
                    SUM(CASE WHEN cuentas_por_pagar_proveedores.moneda = 'USD' THEN 0 ELSE cuentas_por_pagar_proveedores.monto END) as en_orden_mxn,
                    SUM(CASE WHEN cuentas_por_pagar_proveedores.moneda = 'USD' THEN cuentas_por_pagar_proveedores.monto ELSE 0 END) as en_orden_usd
                ")
                ->groupBy('proveedor_grupo')
                ->get()
                ->keyBy('proveedor_grupo');

            $requiereFactura = (bool) config('pagos_proveedores.requiere_factura_proveedor', true);
            $proveedores = $pendientes->keys()->merge($enOrden->keys())->unique();

            $filas = $proveedores->map(function ($nombre) use ($pendientes, $enOrden, $requiereFactura) {
                $p = $pendientes->get($nombre);
                $o = $enOrden->get($nombre);

                $porOrdenarMxn = round((float) ($p->por_ordenar_mxn ?? 0), 2);
                $porOrdenarUsd = round((float) ($p->por_ordenar_usd ?? 0), 2);
                $enOrdenMxn = round((float) ($o->en_orden_mxn ?? 0), 2);
                $enOrdenUsd = round((float) ($o->en_orden_usd ?? 0), 2);
                $sinFacturaMxn = round((float) ($p->sin_factura_mxn ?? 0), 2);
                $sinFacturaUsd = round((float) ($p->sin_factura_usd ?? 0), 2);

                $listasMxn = $requiereFactura ? $porOrdenarMxn - $sinFacturaMxn : $porOrdenarMxn;
                $listasUsd = $requiereFactura ? $porOrdenarUsd - $sinFacturaUsd : $porOrdenarUsd;

                return [
                    'proveedor'        => $nombre,
                    'asignado'         => $nombre !== 'SIN ASIGNAR',
                    'cuentas'          => (int) ($p->cuentas ?? 0),
                    'cuentas_en_orden' => (int) ($o->cuentas ?? 0),
                    'clientes'         => (int) ($p->clientes ?? 0),
                    'operaciones'      => (int) ($p->operaciones ?? 0),
                    'facturas'         => (int) ($p->facturas ?? 0),
                    'sin_factura'      => (int) ($p->sin_factura ?? 0),
                    'sin_factura_mxn'  => $sinFacturaMxn,
                    'sin_factura_usd'  => $sinFacturaUsd,
                    'por_ordenar_mxn'  => $porOrdenarMxn,
                    'por_ordenar_usd'  => $porOrdenarUsd,
                    'listas_mxn'       => round($listasMxn, 2),
                    'listas_usd'       => round($listasUsd, 2),
                    'en_orden_mxn'     => $enOrdenMxn,
                    'en_orden_usd'     => $enOrdenUsd,
                    'total_mxn'        => round($porOrdenarMxn + $enOrdenMxn, 2),
                    'total_usd'        => round($porOrdenarUsd + $enOrdenUsd, 2),
                    'mas_antigua'      => $p->mas_antigua ?? null,
                ];
            })
                // Mayor adeudo primero; SIN ASIGNAR al final
                ->sort(function ($a, $b) {
                    if ($a['asignado'] !== $b['asignado']) {
                        return $a['asignado'] ? -1 : 1;
                    }
                    return ($b['total_mxn'] + $b['total_usd']) <=> ($a['total_mxn'] + $a['total_usd']);
                })
                ->values();

            return response()->json([
                'corte'       => $this->rangoFechas($request)[1],
                'desde'       => $this->rangoFechas($request)[0],
                'proveedores' => $filas,
                'totales'     => [
                    'por_ordenar_mxn' => round($filas->sum('por_ordenar_mxn'), 2),
                    'por_ordenar_usd' => round($filas->sum('por_ordenar_usd'), 2),
                    'en_orden_mxn'    => round($filas->sum('en_orden_mxn'), 2),
                    'en_orden_usd'    => round($filas->sum('en_orden_usd'), 2),
                    'total_mxn'       => round($filas->sum('total_mxn'), 2),
                    'total_usd'       => round($filas->sum('total_usd'), 2),
                    'proveedores'     => $filas->where('asignado', true)->count(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('[CONTROL PROVEEDORES] resumen ' . $e->getMessage(), ['linea' => $e->getLine()]);
            return response()->json(['error' => 'No se pudo calcular el saldo por proveedor: ' . $e->getMessage()], 500);
        }
    }

    /**
     * GET /control-proveedores/resumen-proveedores/detalle?proveedor=...  (mismos filtros que el resumen)
     */
    public function detalleProveedor(Request $request)
    {
        $request->validate(['proveedor' => 'required|string']);

        $query = $this->queryCuentas($request, [CuentaPorPagar::PENDIENTE, CuentaPorPagar::EN_ORDEN, CuentaPorPagar::AUTORIZADA]);
        $this->filtrarProveedor($query, $request->proveedor);

        $cuentas = $query
            ->leftJoin('empresas as e', 'e.id', '=', 'i.cliente_id')
            ->leftJoin('ordenes_pago as o', 'o.id', '=', 'cuentas_por_pagar_proveedores.orden_pago_id')
            ->select(
                'cuentas_por_pagar_proveedores.*',
                DB::raw('COALESCE(e.nombre, i.cliente) as cliente_nombre'),
                'i.fecha as fecha_ingreso',
                'o.folio as orden_folio'
            )
            ->orderBy('i.fecha')
            ->orderBy('cuentas_por_pagar_proveedores.id')
            ->get();

        $requiereFactura = (bool) config('pagos_proveedores.requiere_factura_proveedor', true);

        return response()->json([
            'proveedor' => $request->proveedor,
            'cuentas'   => $cuentas->map(fn($c) => [
                'id'          => $c->id,
                'fecha'       => $c->fecha_ingreso,
                'cliente'     => $c->cliente_nombre ?: 'Sin Cliente',
                'pedimento'   => $c->pedimento ?: '--',
                'referencia'  => $c->referencia,
                'concepto'    => $c->subconcepto ?: $c->concepto,
                'factura'     => $c->factura_proveedor ?: '--',
                'monto'       => (float) $c->monto,
                'moneda'      => $c->moneda,
                'estatus'     => $c->estatus,
                'orden_folio' => $c->orden_folio,
                'lista'       => $c->estatus === CuentaPorPagar::PENDIENTE
                    && !empty($c->proveedor)
                    && (!$requiereFactura || !empty($c->factura_proveedor)),
            ])->values(),
        ]);
    }

    /**
     * POST /control-proveedores/ordenes/por-proveedor   { proveedor, hasta, desde, sucursal, concepto, tipo_operacion }
     * Toma las cuentas pendientes y listas del proveedor en el rango de fechas mostrado y genera su orden
     * (una por moneda si tiene MXN y USD).
     */
    public function generarOrdenPorProveedor(Request $request)
    {
        $request->validate(['proveedor' => 'required|string|max:255']);

        return $this->responder(function () use ($request) {
            $proveedor = mb_strtoupper(trim($request->proveedor), 'UTF-8');
            if ($proveedor === 'SIN ASIGNAR') {
                throw new \DomainException('Asigna un proveedor a esas cuentas antes de generar la orden.');
            }

            $requiereFactura = (bool) config('pagos_proveedores.requiere_factura_proveedor', true);

            $pendientes = $this->queryCuentas($request, [CuentaPorPagar::PENDIENTE])
                ->where('cuentas_por_pagar_proveedores.proveedor', $proveedor)
                ->select('cuentas_por_pagar_proveedores.id', 'cuentas_por_pagar_proveedores.factura_proveedor')
                ->get();

            $listas = $pendientes->filter(fn($c) => !$requiereFactura || !empty($c->factura_proveedor));
            $sinFactura = $pendientes->count() - $listas->count();

            if ($listas->isEmpty()) {
                throw new \DomainException($sinFactura > 0
                    ? "{$proveedor} tiene {$sinFactura} cuenta(s) pendientes pero ninguna tiene factura del proveedor."
                    : "{$proveedor} no tiene cuentas pendientes en el rango de fechas.");
            }

            $ordenes = $this->ordenesService->crearDesdeCuentas($listas->pluck('id')->all(), $this->idUsuarioActual());

            $mensaje = $ordenes->count() === 1
                ? "Se generó la orden {$ordenes->first()->folio} con {$listas->count()} cuenta(s) por $" . number_format($ordenes->first()->total, 2) . " {$ordenes->first()->moneda}."
                : 'Se generaron ' . $ordenes->count() . ' órdenes (una por moneda): '
                    . $ordenes->map(fn($o) => "{$o->folio} $" . number_format($o->total, 2) . " {$o->moneda}")->implode(', ') . '.';
            $mensaje .= $this->avisoFoliosCompletados();
            if ($sinFactura > 0) {
                $mensaje .= " Quedaron fuera {$sinFactura} cuenta(s) sin factura del proveedor.";
            }

            return [
                'success'          => true,
                'message'          => $mensaje,
                'excluidas'        => $sinFactura,
                'ordenes'          => $ordenes->map(fn($o) => $this->filaOrden($o->load('aprobaciones'), Auth::id()))->values(),
            ];
        });
    }

    /**
     * Cuentas por estatus con los filtros del resumen (rango por fecha de registro del ingreso).
     */
    /**
     * Rango de fechas en que se registró el ingreso: desde / hasta (Y-m-d).
     *  - Sin desde ni hasta en la petición → solo hoy (pantalla de inicio).
     *  - desde y hasta vacíos → todas las fechas.
     *  - fecha (compatibilidad) → ese día.
     * La columna se elige en config pagos_proveedores.fecha_registro.
     */
    private function filtrarFechaRegistro($query, Request $request): void
    {
        [$desde, $hasta] = $this->rangoFechas($request);
        $columna = $this->columnaFechaRegistro();

        if ($desde) {
            $query->whereRaw("{$columna} >= ?", [$desde]);
        }
        if ($hasta) {
            $query->whereRaw("{$columna} <= ?", [$hasta]);
        }
    }

    /** @return array{0:?string,1:?string} */
    private function rangoFechas(Request $request): array
    {
        if ($request->filled('fecha')) {
            return [$request->fecha, $request->fecha];
        }
        if (!$request->has('desde') && !$request->has('hasta')) {
            $hoy = now()->toDateString();
            return [$hoy, $hoy];
        }

        $valida = fn($f) => ($f && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) ? $f : null;
        $desde = $valida($request->input('desde'));
        $hasta = $valida($request->input('hasta'));
        if ($desde && $hasta && $desde > $hasta) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        return [$desde, $hasta];
    }

    private function columnaFechaRegistro(): string
    {
        // 'created_at' = día en que se capturó el ingreso en el sistema
        // 'fecha'      = fecha capturada en el ingreso (si no tiene, la de registro)
        return config('pagos_proveedores.fecha_registro', 'created_at') === 'fecha'
            ? 'DATE(COALESCE(i.fecha, i.created_at))'
            : 'DATE(i.created_at)';
    }

    private function queryCuentas(Request $request, array $estatus)
    {
        $concepto = strtoupper($request->input('concepto', 'GENERAL'));
        $tipoOperacion = strtoupper($request->input('tipo_operacion', 'TODOS'));
        $sucursal = strtoupper($request->input('sucursal', 'TODAS'));
        $query = CuentaPorPagar::query()
            ->join('ingresos_conciliados as i', 'i.id', '=', 'cuentas_por_pagar_proveedores.ingreso_id')
            ->whereIn('cuentas_por_pagar_proveedores.estatus', $estatus);

        $this->filtrarFechaRegistro($query, $request);

        return $query
            ->when(array_key_exists($concepto, CuentasPorPagarService::CONCEPTOS), fn($q) => $q->where('cuentas_por_pagar_proveedores.concepto', $concepto))
            ->when(!array_key_exists($concepto, CuentasPorPagarService::CONCEPTOS) && $concepto !== 'GENERAL', fn($q) => $q->whereRaw('1 = 0'))
            ->when(in_array($tipoOperacion, ['IMPO', 'EXPO'], true), fn($q) => $q->where('cuentas_por_pagar_proveedores.tipo_operacion', $tipoOperacion))
            ->when($sucursal !== 'TODAS' && $sucursal !== '', fn($q) => $q->where('cuentas_por_pagar_proveedores.sucursal', 'LIKE', "%{$sucursal}%"));
    }

    private function filtrarProveedor($query, string $proveedor): void
    {
        $proveedor = mb_strtoupper(trim($proveedor), 'UTF-8');
        if ($proveedor === 'SIN ASIGNAR') {
            $query->where(fn($q) => $q->whereNull('cuentas_por_pagar_proveedores.proveedor')->orWhere('cuentas_por_pagar_proveedores.proveedor', ''));
        } else {
            $query->where('cuentas_por_pagar_proveedores.proveedor', $proveedor);
        }
    }

    // =====================================================================
    // AUXILIARES
    // =====================================================================

    private function filaCuenta($c): array
    {
        $proveedor = $c->proveedor ?: 'SIN ASIGNAR';
        $folioSc = $c->folio_sc ?: '--';

        return [
            'id'                => $c->id,
            'ingreso_id'        => $c->ingreso_id,
            'tipo_operacion'    => $c->tipo_operacion ?: '--',
            'tipo'              => $c->concepto,
            'subconcepto'       => $c->subconcepto,
            'cliente'           => $c->cliente_nombre ?? optional($c->ingreso)->cliente ?? 'Sin Cliente',
            'op'                => $c->referencia,
            'pedimento'         => $c->pedimento ?: '--',
            'transportista'     => $proveedor,
            'proveedor'         => $c->proveedor,
            'fProveedor'        => $c->factura_proveedor ?: '--',
            'costo'             => (float) $c->monto,
            // Nota de cargo: al cliente se le cobra lo mismo que se le paga al proveedor
            'venta'             => (float) $c->monto,
            'ganancia'          => 0,
            'moneda'            => $c->moneda,
            'fInTactics'        => $folioSc,
            'status'            => $folioSc !== '--' ? 'facturado' : 'sin_facturar',
            'estatus'           => $c->estatus,
            'orden_folio'       => $c->orden_folio ?? optional($c->orden)->folio,
            'revisar'           => (bool) $c->cambio_en_desglose,
            'facturaInterna'    => $c->factura_interna,
            'fecha'             => $c->fecha_programada,
            'fecha_ingreso'     => $c->fecha_ingreso ?? null,
            'pagadaCliente'     => (bool) $c->pagada_cliente,
            'comentario'        => $c->comentario,
            'hasAnticipo'       => false,
        ];
    }

    private function filaOrden(OrdenPago $o, $userId): array
    {
        $aprobaciones = $o->relationLoaded('aprobaciones') ? $o->aprobaciones : $o->aprobaciones()->get();
        $validas = $aprobaciones->where('decision', 'APROBADA');

        return [
            'id'                      => $o->id,
            'op'                      => $o->folio,
            'proveedor'               => $o->proveedor,
            'sucursal'                => $o->sucursal,
            'moneda'                  => $o->moneda,
            'facturas'                => $o->num_facturas,
            'folios'                  => ($o->relationLoaded('cuentas') ? $o->cuentas : $o->cuentas()->get(['id', 'orden_pago_id', 'factura_proveedor']))
                ->pluck('factura_proveedor')
                ->filter()
                ->unique(fn($f) => OrdenesPagoService::normalizarFolio($f))
                ->sort()
                ->values(),
            'subtotal'                => (float) $o->subtotal,
            'iva'                     => (float) $o->iva,
            'retencion'               => (float) $o->retencion,
            'total'                   => (float) $o->total,
            'estatus'                 => $o->estatus,
            'fecha'                   => $o->estatus === OrdenPago::PAGADA ? $o->fecha_pago : ($o->fecha_programada ?: null),
            'aprobaciones'            => $validas->count(),
            'aprobaciones_requeridas' => $o->aprobaciones_requeridas,
            'aprobadores'             => $validas->sortBy('created_at')->pluck('nombre_usuario')->values(),
            // Quién aprobó y cuándo
            'aprobaciones_detalle'    => $validas->sortBy('created_at')->map(fn($a) => [
                'numero'     => $a->numero,
                'usuario'    => $a->nombre_usuario,
                'fecha'      => optional($a->created_at)->format('Y-m-d H:i'),
                'comentario' => $a->comentario,
            ])->values(),
            'autorizada_at'           => optional($o->autorizada_at)->format('Y-m-d H:i'),
            'ya_aprobe'               => $userId ? $aprobaciones->contains('user_id', $userId) : false,
            'comprobante'             => $o->comprobante_pago,
            // Facturas del proveedor: aprobar, descargar y enviar solo con todos los folios cargados
            'auditoria'               => $this->resumenAuditoria[$o->id] ?? app(AuditoriaFacturasService::class)->resumenOrden($o),
        ];
    }

    private function avisoFoliosCompletados(): string
    {
        $n = (int) ($this->ordenesService->agregadasPorFolio ?? 0);
        return $n > 0 ? " Se agregaron {$n} cuenta(s) más para completar los folios." : '';
    }

    /**
     * Usuario que aprueba, rechaza, paga o genera la orden.
     *
     * Producción: el usuario con sesión iniciada (obligatorio).
     * Desarrollo: se simula, en este orden:
     *   1. ?simular_usuario_id=N en la petición, para probar con un usuario específico.
     *   2. Al aprobar una orden: el primer usuario que aún no la aprueba y que no la creó,
     *      así se prueban las 2 aprobaciones con dos clics.
     *   3. El usuario con sesión, si hay uno.
     *   4. El usuario de desarrollo (config pagos_proveedores.usuario_desarrollo, 3 por defecto).
     */
    private function usuarioActual(?OrdenPago $ordenPorAprobar = null)
    {
        if (app()->environment('production')) {
            $usuario = Auth::user();
            if (!$usuario) {
                throw new \DomainException('Inicia sesión para aprobar o pagar órdenes.');
            }
            return $usuario;
        }

        $usuario = null;

        if (request()->filled('simular_usuario_id')) {
            $usuario = User::find((int) request('simular_usuario_id'));
            if (!$usuario) {
                throw new \DomainException('El usuario a simular (' . request('simular_usuario_id') . ') no existe.');
            }
        } elseif ($ordenPorAprobar) {
            $excluir = $ordenPorAprobar->aprobaciones()->pluck('user_id');
            if (!config('pagos_proveedores.creador_puede_aprobar', false) && $ordenPorAprobar->creado_por) {
                $excluir->push($ordenPorAprobar->creado_por);
            }
            $aprobadores = (array) config('pagos_proveedores.aprobadores', []);

            // La llave la define el modelo (en este proyecto: usuario.id_usuario)
            $llave = (new User)->getKeyName();
            $usuario = User::query()
                ->whereNotIn($llave, $excluir->filter()->unique()->all())
                ->when(!empty($aprobadores), fn($q) => $q->whereIn($llave, $aprobadores))
                ->orderBy($llave)
                ->first();

            if (!$usuario) {
                throw new \DomainException('No hay otro usuario disponible para simular la aprobación de esta orden.');
            }
        } else {
            $usuario = Auth::user() ?: User::find((int) config('pagos_proveedores.usuario_desarrollo', 3)) ?: User::orderBy((new User)->getKeyName())->first();
        }

        if (!$usuario) {
            throw new \DomainException('No hay usuarios en la base de datos para simular.');
        }

        $this->usuarioSimulado = $usuario;
        Log::info('[CONTROL PROVEEDORES] Usuario simulado (entorno ' . app()->environment() . ')', [
            'user_id' => $usuario->getKey(),
            'nombre'  => OrdenesPagoService::nombreUsuario($usuario),
        ]);

        return $usuario;
    }

    /** Id del usuario actual (creado_por de las órdenes) */
    private function idUsuarioActual(): ?int
    {
        try {
            return (int) $this->usuarioActual()->getKey();
        } catch (\DomainException $e) {
            return null;
        }
    }

    /** Usuario simulado en esta petición (solo fuera de producción) */
    private $usuarioSimulado = null;

    private function avisoSimulacion(): string
    {
        return $this->usuarioSimulado ? ' [Desarrollo: usuario simulado #' . $this->usuarioSimulado->getKey() . ']' : '';
    }

    /** Respuesta uniforme: 422 para reglas de negocio, 500 para lo demás */
    private function responder(callable $accion)
    {
        try {
            return response()->json($accion());
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'El registro solicitado no existe.'], 404);
        } catch (\Exception $e) {
            Log::error('[CONTROL PROVEEDORES] ' . $e->getMessage(), ['archivo' => $e->getFile(), 'linea' => $e->getLine()]);
            return response()->json(['error' => 'Error interno: ' . $e->getMessage()], 500);
        }
    }
}
