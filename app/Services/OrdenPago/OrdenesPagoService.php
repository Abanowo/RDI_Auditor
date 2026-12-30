<?php

namespace App\Services\OrdenPago;

use App\Models\CuentaPorPagar;
use App\Models\OrdenPago;
use App\Models\OrdenPagoAprobacion;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Órdenes de pago a proveedores:
 *  crear (agrupando por proveedor) → aprobar (N aprobaciones distintas) → pagar
 *  rechazar en cualquier momento antes del pago: las cuentas regresan a PENDIENTE.
 */
class OrdenesPagoService
{
    /** Cuentas que se agregaron solas en la última llamada para completar un folio */
    public int $agregadasPorFolio = 0;

    public function __construct(private CuentasPorPagarService $cuentas)
    {
    }

    /** Folio comparable: sin espacios a los lados y en mayúsculas */
    public static function normalizarFolio($folio): string
    {
        return mb_strtoupper(trim((string) $folio), 'UTF-8');
    }

    /**
     * Mete las cuentas en órdenes agrupadas por proveedor + moneda (+ sucursal si está configurado).
     * Si ya existe una orden de ese grupo en aprobación y sin aprobaciones, las cuentas se agregan a ella.
     *
     * @return Collection<OrdenPago>
     */
    public function crearDesdeCuentas(array $ids, ?int $userId): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            throw new \DomainException('Selecciona al menos una cuenta por pagar.');
        }

        return DB::transaction(function () use ($ids, $userId) {
            $cuentas = CuentaPorPagar::whereIn('id', $ids)->lockForUpdate()->get();

            if ($cuentas->count() !== count($ids)) {
                throw new \DomainException('Algunas cuentas ya no existen. Actualiza la pantalla e inténtalo de nuevo.');
            }

            $errores = [];
            foreach ($cuentas as $c) {
                $etiqueta = trim(($c->pedimento ?: $c->referencia) . ' · ' . $c->concepto);
                if ($c->estatus !== CuentaPorPagar::PENDIENTE) {
                    $errores[] = "{$etiqueta}: ya está {$c->estatus}.";
                } elseif (empty($c->proveedor)) {
                    $errores[] = "{$etiqueta}: no tiene proveedor.";
                } elseif (config('pagos_proveedores.requiere_factura_proveedor', true) && empty($c->factura_proveedor)) {
                    $errores[] = "{$etiqueta}: no tiene factura del proveedor.";
                }
            }
            if (!empty($errores)) {
                throw new \DomainException("No se pudo generar la orden:\n" . implode("\n", $errores));
            }

            // Cada folio del proveedor entra completo a una sola orden
            $this->agregadasPorFolio = 0;
            $cuentas = $this->completarFolios($cuentas);

            $porSucursal = (bool) config('pagos_proveedores.agrupar_por_sucursal', true);
            $grupos = $cuentas->groupBy(function ($c) use ($porSucursal) {
                return implode('|', [$c->proveedor, $c->moneda, $porSucursal ? (string) $c->sucursal : '']);
            });

            $ordenes = collect();

            foreach ($grupos as $grupo) {
                $primera = $grupo->first();
                if ($porSucursal) {
                    $sucursal = $primera->sucursal ?: null;
                } else {
                    // Sin agrupar por sucursal: se anota solo si todas las cuentas son de la misma
                    $sucursales = $grupo->pluck('sucursal')->filter()->unique();
                    $sucursal = $sucursales->count() === 1 ? $sucursales->first() : null;
                }

                // Orden abierta del mismo grupo que nadie ha aprobado todavía
                $orden = OrdenPago::where('proveedor', $primera->proveedor)
                    ->where('moneda', $primera->moneda)
                    ->where('estatus', OrdenPago::EN_APROBACION)
                    ->when($porSucursal, fn($q) => $sucursal ? $q->where('sucursal', $sucursal) : $q->whereNull('sucursal'))
                    ->whereDoesntHave('aprobaciones')
                    ->lockForUpdate()
                    ->first();

                if (!$orden) {
                    $orden = OrdenPago::create([
                        'folio'                   => $this->siguienteFolio($sucursal),
                        'proveedor'               => $primera->proveedor,
                        'moneda'                  => $primera->moneda,
                        'sucursal'                => $sucursal,
                        'estatus'                 => OrdenPago::EN_APROBACION,
                        'aprobaciones_requeridas' => max(1, (int) config('pagos_proveedores.aprobaciones_requeridas', 2)),
                        'creado_por'              => $userId,
                    ]);
                }

                CuentaPorPagar::whereIn('id', $grupo->pluck('id'))->update([
                    'estatus'       => CuentaPorPagar::EN_ORDEN,
                    'orden_pago_id' => $orden->id,
                    'updated_at'    => now(),
                ]);

                $this->recalcularTotales($orden);
                $ordenes->push($orden->fresh());
            }

            Log::info('[ORDEN PAGO] Cuentas enviadas a orden', [
                'cuentas' => $cuentas->pluck('id')->all(),
                'agregadas_por_folio' => $this->agregadasPorFolio,
                'ordenes' => $ordenes->pluck('folio')->all(),
                'usuario' => $userId,
            ]);

            return $ordenes;
        });
    }

    /**
     * Un folio (factura del proveedor) puede cubrir varias operaciones. Para que la orden pague el folio completo:
     *  - Las demás cuentas PENDIENTES del mismo proveedor y folio se agregan solas.
     *  - Si alguna ya está en una orden que tiene aprobaciones (o autorizada), no se parte el folio: error.
     *  - Si está en una orden abierta sin aprobaciones, la misma orden la recibe (se agrupa por proveedor).
     */
    private function completarFolios(Collection $cuentas): Collection
    {
        $ids = $cuentas->pluck('id')->all();

        $porFolio = $cuentas
            ->filter(fn($c) => self::normalizarFolio($c->factura_proveedor) !== '')
            ->groupBy(fn($c) => $c->proveedor . '|' . self::normalizarFolio($c->factura_proveedor));

        foreach ($porFolio as $grupo) {
            $primera = $grupo->first();
            $folio = self::normalizarFolio($primera->factura_proveedor);

            $hermanas = CuentaPorPagar::with('orden')
                ->where('proveedor', $primera->proveedor)
                ->whereRaw('UPPER(TRIM(factura_proveedor)) = ?', [$folio])
                ->whereNotIn('id', $ids)
                ->whereIn('estatus', [CuentaPorPagar::PENDIENTE, CuentaPorPagar::EN_ORDEN, CuentaPorPagar::AUTORIZADA])
                ->lockForUpdate()
                ->get();

            foreach ($hermanas as $hermana) {
                if ($hermana->estatus === CuentaPorPagar::PENDIENTE) {
                    $cuentas->push($hermana);
                    $ids[] = $hermana->id;
                    $this->agregadasPorFolio++;
                    continue;
                }

                $orden = $hermana->orden;
                $ordenAbierta = $orden
                    && $orden->estatus === OrdenPago::EN_APROBACION
                    && !$orden->aprobaciones()->exists();

                if (!$ordenAbierta) {
                    $folioOrden = $orden ? $orden->folio : 'otra orden';
                    throw new \DomainException(
                        "El folio {$primera->factura_proveedor} de {$primera->proveedor} ya tiene operaciones en la orden {$folioOrden}, "
                        . 'que ya tiene aprobaciones. Para no partir el folio, rechaza esa orden y genérala de nuevo con todo el folio.'
                    );
                }
            }
        }

        return $cuentas;
    }

    /**
     * Cambios a una orden en aprobación: IVA y retención solo si nadie la ha aprobado.
     */
    public function actualizar(OrdenPago $orden, array $datos): OrdenPago
    {
        return DB::transaction(function () use ($orden, $datos) {
            $orden = OrdenPago::lockForUpdate()->findOrFail($orden->id);

            if (in_array($orden->estatus, [OrdenPago::PAGADA, OrdenPago::RECHAZADA, OrdenPago::CANCELADA], true)) {
                throw new \DomainException("La orden {$orden->folio} está {$orden->estatus} y ya no se puede modificar.");
            }

            $tocaMontos = array_key_exists('iva', $datos) || array_key_exists('retencion', $datos);
            if ($tocaMontos && $orden->aprobaciones()->exists()) {
                throw new \DomainException('El IVA y la retención ya no se pueden cambiar: la orden tiene aprobaciones.');
            }

            foreach (['iva', 'retencion'] as $campo) {
                if (array_key_exists($campo, $datos)) {
                    $orden->{$campo} = round((float) $datos[$campo], 2);
                }
            }
            if (array_key_exists('fecha_programada', $datos)) {
                $orden->fecha_programada = $datos['fecha_programada'] ?: null;
            }
            if (array_key_exists('comentario', $datos)) {
                $orden->comentario = $datos['comentario'];
            }
            $orden->save();

            $this->recalcularTotales($orden);
            return $orden->fresh();
        });
    }

    /**
     * Registra una aprobación. Con las requeridas, la orden queda AUTORIZADA.
     */
    /**
     * Registra una aprobación. $numero es el botón que se presionó (1, 2...); las aprobaciones
     * se pueden dar en cualquier orden. Sin número se toma el primero libre.
     */
    public function aprobar(OrdenPago $orden, User $usuario, ?string $comentario = null, ?int $numero = null): OrdenPago
    {
        return DB::transaction(function () use ($orden, $usuario, $comentario, $numero) {
            $orden = OrdenPago::lockForUpdate()->findOrFail($orden->id);

            if ($orden->estatus !== OrdenPago::EN_APROBACION) {
                throw new \DomainException("La orden {$orden->folio} está {$orden->estatus}; no se puede aprobar.");
            }

            $aprobadores = (array) config('pagos_proveedores.aprobadores', []);
            if (!empty($aprobadores) && !in_array((int) $usuario->getKey(), $aprobadores, true)) {
                throw new \DomainException('Tu usuario no está autorizado para aprobar órdenes de pago.');
            }

            if (!config('pagos_proveedores.creador_puede_aprobar', false) && (int) $orden->creado_por === (int) $usuario->getKey()) {
                throw new \DomainException('Quien generó la orden no puede aprobarla.');
            }

            if ($orden->aprobaciones()->where('user_id', $usuario->getKey())->exists()) {
                throw new \DomainException('Ya registraste tu aprobación en esta orden.');
            }

            $requeridas = max(1, (int) $orden->aprobaciones_requeridas);
            $validas = $orden->aprobacionesValidas()->get(['id', 'numero']);
            // Las aprobaciones viejas sin número ocupan los primeros lugares libres
            $ocupados = $validas->pluck('numero')->filter()->map(fn($n) => (int) $n)->all();
            foreach ($validas->whereNull('numero') as $sinNumero) {
                for ($n = 1; $n <= $requeridas; $n++) {
                    if (!in_array($n, $ocupados, true)) { $ocupados[] = $n; break; }
                }
            }

            if ($numero !== null) {
                if ($numero < 1 || $numero > $requeridas) {
                    throw new \DomainException("La orden solo lleva {$requeridas} aprobaciones.");
                }
                if (in_array($numero, $ocupados, true)) {
                    throw new \DomainException("La aprobación {$numero} ya se registró; actualiza la pantalla.");
                }
            } else {
                for ($n = 1; $n <= $requeridas; $n++) {
                    if (!in_array($n, $ocupados, true)) { $numero = $n; break; }
                }
            }

            $orden->aprobaciones()->create([
                'user_id'        => $usuario->getKey(),
                'nombre_usuario' => self::nombreUsuario($usuario),
                'decision'       => OrdenPagoAprobacion::APROBADA,
                'numero'         => $numero,
                'comentario'     => $comentario,
            ]);

            $total = $orden->aprobacionesValidas()->count();

            if ($total >= $orden->aprobaciones_requeridas) {
                $orden->estatus = OrdenPago::AUTORIZADA;
                $orden->autorizada_at = now();
                $orden->save();

                $orden->cuentas()->update(['estatus' => CuentaPorPagar::AUTORIZADA, 'updated_at' => now()]);
            }

            Log::info('[ORDEN PAGO] Aprobación', [
                'orden'        => $orden->folio,
                'usuario'      => $usuario->getKey(),
                'numero'       => $numero,
                'aprobaciones' => "{$total}/{$orden->aprobaciones_requeridas}",
            ]);

            return $orden->fresh(['aprobaciones']);
        });
    }

    /**
     * Rechaza la orden: queda RECHAZADA y sus cuentas regresan a PENDIENTE para corregirlas y volver a enviarlas.
     */
    public function rechazar(OrdenPago $orden, User $usuario, string $motivo): OrdenPago
    {
        return DB::transaction(function () use ($orden, $usuario, $motivo) {
            $orden = OrdenPago::lockForUpdate()->findOrFail($orden->id);

            if (!in_array($orden->estatus, [OrdenPago::EN_APROBACION, OrdenPago::AUTORIZADA], true)) {
                throw new \DomainException("La orden {$orden->folio} está {$orden->estatus}; no se puede rechazar.");
            }

            OrdenPagoAprobacion::updateOrCreate(
                ['orden_pago_id' => $orden->id, 'user_id' => $usuario->getKey()],
                [
                    'nombre_usuario' => self::nombreUsuario($usuario),
                    'decision'       => OrdenPagoAprobacion::RECHAZADA,
                    'comentario'     => $motivo,
                ]
            );

            $orden->estatus = OrdenPago::RECHAZADA;
            $orden->motivo_rechazo = $motivo;
            $orden->save();

            $orden->cuentas()->update([
                'estatus'       => CuentaPorPagar::PENDIENTE,
                'orden_pago_id' => null,
                'updated_at'    => now(),
            ]);

            Log::info('[ORDEN PAGO] Rechazada', ['orden' => $orden->folio, 'usuario' => $usuario->getKey(), 'motivo' => $motivo]);

            return $orden->fresh(['aprobaciones']);
        });
    }

    /**
     * Marca la orden como pagada y escribe PAGADO en el desglose del ingreso de cada cuenta.
     */
    public function pagar(OrdenPago $orden, User $usuario, string $fechaPago, ?string $rutaComprobante = null): OrdenPago
    {
        return DB::transaction(function () use ($orden, $usuario, $fechaPago, $rutaComprobante) {
            $orden = OrdenPago::lockForUpdate()->findOrFail($orden->id);

            if ($orden->estatus !== OrdenPago::AUTORIZADA) {
                throw new \DomainException("La orden {$orden->folio} debe estar AUTORIZADA para marcarla como pagada (está {$orden->estatus}).");
            }

            $orden->estatus = OrdenPago::PAGADA;
            $orden->fecha_pago = $fechaPago;
            $orden->pagado_por = $usuario->getKey();
            if ($rutaComprobante) {
                $orden->comprobante_pago = $rutaComprobante;
            }
            $orden->save();

            foreach ($orden->cuentas()->get() as $cuenta) {
                $cuenta->estatus = CuentaPorPagar::PAGADA;
                $cuenta->save();
                $this->cuentas->escribirEnDesglose($cuenta, ['estatus' => 'PAGADO']);
            }

            Log::info('[ORDEN PAGO] Pagada', ['orden' => $orden->folio, 'usuario' => $usuario->getKey(), 'fecha' => $fechaPago]);

            return $orden->fresh(['aprobaciones']);
        });
    }

    public function recalcularTotales(OrdenPago $orden): void
    {
        $cuentas = CuentaPorPagar::where('orden_pago_id', $orden->id)->get(['monto', 'factura_proveedor']);

        $total = round((float) $cuentas->sum('monto'), 2);
        $orden->total = $total;
        $orden->num_facturas = $cuentas->map(fn($c) => self::normalizarFolio($c->factura_proveedor))->filter()->unique()->count();
        // Los montos del desglose son totales; el subtotal se despeja con lo capturado de IVA y retención
        $orden->subtotal = round($total - (float) $orden->iva + (float) $orden->retencion, 2);
        $orden->save();
    }

    /**
     * OP + inicial de la sucursal + AAMMDD + consecutivo del día: OPN261218001
     */
    private function siguienteFolio(?string $sucursal): string
    {
        $inicial = $sucursal ? strtoupper(substr(trim($sucursal), 0, 1)) : 'G';
        $prefijo = 'OP' . $inicial . now()->format('ymd');

        $ultimo = OrdenPago::where('folio', 'LIKE', $prefijo . '%')->lockForUpdate()->orderBy('folio', 'desc')->value('folio');
        $consecutivo = $ultimo ? ((int) substr($ultimo, strlen($prefijo))) + 1 : 1;

        return $prefijo . str_pad((string) $consecutivo, 3, '0', STR_PAD_LEFT);
    }

    public static function nombreUsuario($usuario): string
    {
        if (!$usuario) {
            return 'Usuario no identificado';
        }
        $nombre = $usuario->nombre ?? $usuario->name ?? '';
        $apellidos = $usuario->apellidos ?? $usuario->last_name ?? '';
        $completo = trim($nombre . ' ' . $apellidos);
        return $completo !== '' ? $completo : ($usuario->email ?? ('Usuario ' . $usuario->getKey()));
    }
}
