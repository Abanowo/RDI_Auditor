<?php

namespace App\Services\OrdenPago;

use App\Models\CuentaPorPagar;
use App\Models\FacturaProveedor;
use App\Models\OrdenPago;
use Illuminate\Support\Collection;

/**
 * Estado de las facturas del proveedor por folio y por orden.
 *
 * Estados de un folio:
 *   SIN_ARCHIVOS  nadie ha subido la factura
 *   CARGADO       ya tiene al menos un archivo (PDF o XML) subido
 *
 * Una orden se puede aprobar, descargar (ZIP) y enviar por correo solo cuando
 * todos sus folios están CARGADO.
 */
class AuditoriaFacturasService
{
    public const SIN_ARCHIVOS = 'SIN_ARCHIVOS';
    public const CARGADO = 'CARGADO';

    public static function claveFolio($folio): string
    {
        return OrdenesPagoService::normalizarFolio($folio) ?: 'SIN FOLIO';
    }

    /** Estado de un folio a partir de sus archivos */
    public static function estadoFolio(Collection $archivos): string
    {
        return $archivos->isEmpty() ? self::SIN_ARCHIVOS : self::CARGADO;
    }

    /**
     * Folios de una orden con sus archivos y estado.
     * @return Collection de ['folio','folio_clave','cuentas','archivos','estado']
     */
    public function foliosDeOrden(OrdenPago $orden): Collection
    {
        $cuentas = CuentaPorPagar::where('orden_pago_id', $orden->id)->get();
        $claves = $cuentas->map(fn($c) => self::claveFolio($c->factura_proveedor))->unique()->values();

        $archivos = FacturaProveedor::where('proveedor', $orden->proveedor)
            ->whereIn('folio_clave', $claves)
            ->orderBy('created_at')
            ->get()
            ->groupBy('folio_clave');

        return $cuentas
            ->groupBy(fn($c) => self::claveFolio($c->factura_proveedor))
            ->map(function ($grupo, $clave) use ($archivos) {
                $delFolio = $archivos->get($clave) ?? collect();
                return [
                    'folio'       => $grupo->first()->factura_proveedor ?: 'SIN FOLIO',
                    'folio_clave' => $clave,
                    'cuentas'     => $grupo,
                    'archivos'    => $delFolio,
                    'estado'      => self::estadoFolio($delFolio),
                ];
            })
            ->sortBy('folio')
            ->values();
    }

    /** Conteos de una orden a partir de sus folios */
    public static function resumen(Collection $folios): array
    {
        $total = $folios->count();
        $cargados = $folios->where('estado', self::CARGADO)->count();

        return [
            'folios'       => $total,
            'cargados'     => $cargados,
            'sin_archivos' => $total - $cargados,
            'lista'        => $total > 0 && $cargados === $total,
        ];
    }

    public function resumenOrden(OrdenPago $orden): array
    {
        return self::resumen($this->foliosDeOrden($orden));
    }

    /**
     * Resumen de varias órdenes con una sola consulta de facturas
     * (las órdenes deben traer cargada la relación cuentas con factura_proveedor).
     * @return array [orden_id => resumen]
     */
    public function resumenOrdenes(Collection $ordenes): array
    {
        if ($ordenes->isEmpty()) {
            return [];
        }

        $conArchivos = FacturaProveedor::whereIn('proveedor', $ordenes->pluck('proveedor')->unique()->values())
            ->get(['proveedor', 'folio_clave'])
            ->mapWithKeys(fn($a) => [$a->proveedor . '|' . $a->folio_clave => true]);

        $resultado = [];
        foreach ($ordenes as $orden) {
            $cuentas = $orden->relationLoaded('cuentas') ? $orden->cuentas : $orden->cuentas()->get(['id', 'orden_pago_id', 'factura_proveedor']);
            $folios = $cuentas
                ->map(fn($c) => self::claveFolio($c->factura_proveedor))
                ->unique()
                ->map(fn($clave) => ['estado' => isset($conArchivos[$orden->proveedor . '|' . $clave]) ? self::CARGADO : self::SIN_ARCHIVOS])
                ->values();
            $resultado[$orden->id] = self::resumen($folios);
        }
        return $resultado;
    }

    /** Texto con los folios que todavía no tienen factura */
    public static function motivoNoLista(Collection $folios): string
    {
        $lineas = $folios
            ->where('estado', self::SIN_ARCHIVOS)
            ->map(fn($f) => '• ' . $f['folio'] . ': sin factura cargada')
            ->implode("\n");

        return "Faltan facturas por cargar en estos folios:\n" . $lineas;
    }
}
