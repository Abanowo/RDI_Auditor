<?php

namespace App\Console\Commands;

use App\Services\OrdenPago\CuentasPorPagarService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga inicial / reproceso de cuentas por pagar desde el desglose de los ingresos.
 *   php artisan cuentas-pagar:sincronizar                 (todos los ingresos)
 *   php artisan cuentas-pagar:sincronizar --ingreso=152   (uno solo)
 *   php artisan cuentas-pagar:sincronizar --desde=2026-11-01
 */
class SincronizarCuentasPorPagar extends Command
{
    protected $signature = 'cuentas-pagar:sincronizar {--ingreso=} {--desde=}';

    protected $description = 'Genera/actualiza las cuentas por pagar a proveedores a partir del desglose de ingresos';

    public function handle(CuentasPorPagarService $servicio)
    {
        $query = DB::table('ingresos_conciliados')->orderBy('id');

        if ($this->option('ingreso')) {
            $query->where('id', (int) $this->option('ingreso'));
        }
        if ($this->option('desde')) {
            $query->whereDate('fecha', '>=', $this->option('desde'));
        }

        $totales = ['creadas' => 0, 'actualizadas' => 0, 'eliminadas' => 0, 'por_revisar' => 0];
        $barra = $this->output->createProgressBar((clone $query)->count());

        $query->select('id')->chunk(200, function ($ingresos) use ($servicio, &$totales, $barra) {
            foreach ($ingresos as $ingreso) {
                DB::transaction(function () use ($servicio, $ingreso, &$totales) {
                    foreach ($servicio->sincronizarIngreso($ingreso->id) as $k => $v) {
                        $totales[$k] += $v;
                    }
                });
                $barra->advance();
            }
        });

        $barra->finish();
        $this->newLine(2);
        $this->table(['Creadas', 'Actualizadas', 'Eliminadas', 'Por revisar'], [array_values($totales)]);

        return self::SUCCESS;
    }
}
