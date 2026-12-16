<?php

namespace App\Exports;

use App\Models\IngresoConciliado;
use App\Models\SaldoFavor;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\Exportable;

class IngresosMensualesExport implements WithMultipleSheets
{
    use Exportable;

    protected $fechaInicio;
    protected $fechaFin;

    public function __construct($fechaInicio, $fechaFin)
    {
        $this->fechaInicio = $fechaInicio;
        $this->fechaFin = $fechaFin;
    }

    public function sheets(): array
    {
        $sheets = [];

        // Consultamos todos los ingresos del periodo
        $ingresos = IngresoConciliado::with('cliente')
            ->whereDate('fecha', '>=', $this->fechaInicio)
            ->whereDate('fecha', '<=', $this->fechaFin)
            ->orderBy('fecha', 'asc')
            ->get();

        // Saldo a favor / en contra de cada ingreso (tabla saldos_favor, una sola consulta)
        $saldos = SaldoFavor::whereIn('ingreso_conciliado_id', $ingresos->pluck('id'))
            ->get()
            ->keyBy('ingreso_conciliado_id');

                foreach ($ingresos as $ingreso) {
            $saldo = $saldos->get($ingreso->id);
            $monto = $saldo ? round((float) $saldo->monto, 2) : 0.0;

            // Texto de la columna DIFERENCIA (vacío si no hay saldo)
            $diferencia = '';
            if ($monto > 0.005) {
                $diferencia = 'A favor $' . number_format($monto, 2);
            } elseif ($monto < -0.005) {
                $diferencia = 'En contra $' . number_format(abs($monto), 2);
            }

            // Atributos de solo lectura para el reporte (no se guardan)
            $ingreso->setAttribute('reporte_diferencia', $diferencia);
            $ingreso->setAttribute('reporte_diferencia_tipo', $monto > 0.005 ? 'FAVOR' : ($monto < -0.005 ? 'CONTRA' : ''));
        }

        // 1. Agrupamos por SUCURSAL BASE (ej. 'NOGALES' en lugar de 'NOGALES IMPO')
        $ingresosPorSucursalBase = $ingresos->groupBy(function ($item) {
            $sucursalRaw = strtoupper(trim($item->sucursal_origen ?: 'SIN SUCURSAL'));
            // Quitamos la terminación IMPO/EXPO para obtener la ciudad real
            return trim(str_replace([' IMPO', ' EXPO'], '', $sucursalRaw));
        });

        foreach ($ingresosPorSucursalBase as $sucursalBase => $ingresosSucursal) {

            // 2. Dentro de esa Sucursal Base, agrupamos por TIPO DE OPERACIÓN
            $porTipoOperacion = $ingresosSucursal->groupBy(function ($item) {
                $sucursalRaw = strtoupper(trim($item->sucursal_origen ?: 'SIN SUCURSAL'));
                if (str_contains($sucursalRaw, 'IMPO')) {
                    return 'IMPORTACIÓN';
                }
                if (str_contains($sucursalRaw, 'EXPO')) {
                    return 'EXPORTACIÓN';
                }
                return 'GENERAL';
            });

            // Creamos la pestaña de la Sucursal Base enviando la data segmentada por operación
            $sheets[] = new SucursalIngresosExport($sucursalBase, $porTipoOperacion, $this->fechaInicio, $this->fechaFin);
        }

        return $sheets;
    }
}