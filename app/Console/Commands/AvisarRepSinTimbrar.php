<?php

namespace App\Console\Commands;

use App\Services\AvisoRepSinTimbrar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Revisa todos los complementos de pago con TXT y avisa por correo de los que no tienen XML o PDF.
 *   php artisan rep:avisar-sin-timbrar
 *   php artisan rep:avisar-sin-timbrar --probar
 *   php artisan rep:avisar-sin-timbrar --para=a@intactics.com,b@intactics.com
 *   php artisan rep:avisar-sin-timbrar --automatico   (lo corre el programador cada minuto: solo TXT nuevos
 *                                                     generados hace más de aviso_sin_timbrar.segundos, una vez cada uno)
 */
class AvisarRepSinTimbrar extends Command
{
    protected $signature = 'rep:avisar-sin-timbrar
                            {--probar : Solo muestra los pendientes; no manda correo}
                            {--para= : Correos separados por coma (si no, los de config/rep.php)}
                            {--automatico : Solo TXT generados hace más de N segundos que aún no se avisan}';

    protected $description = 'Avisa por correo de los REP con TXT generado a los que les falta el XML o el PDF';

    public function handle(AvisoRepSinTimbrar $aviso)
    {
        $probar = (bool) $this->option('probar');
        $correos = $aviso->correos($this->option('para'));

        if (empty($correos) && !$probar) {
            $this->error('No hay correos en config/rep.php → aviso_sin_timbrar.correos (o usa --para=).');
            return 1;
        }

        $automatico = (bool) $this->option('automatico');

        $renglones = $automatico
            ? $aviso->pendientesNuevos((int) config('rep.aviso_sin_timbrar.segundos', 30), (int) config('rep.aviso_sin_timbrar.horas', 24))
            : $aviso->pendientes();

        if ($renglones->isEmpty()) {
            $this->info($automatico ? 'Sin TXT nuevos pendientes de timbrar.' : 'Todos los REP con TXT ya tienen su XML y su PDF.');
            return 0;
        }

        $this->table(
            ['REP', 'Ingreso', 'Sucursal', 'Cliente', 'Referencias', 'TXT', 'Generado', 'Falta'],
            $renglones->map(function ($r) {
                return [$r['id'], $r['ingreso_id'], $r['sucursal'], $r['cliente'], implode(', ', $r['referencias']), $r['txt'], $r['generado'], $r['falta']];
            })->all()
        );

        if ($probar) {
            $this->warn('Modo prueba: no se mandó el correo.');
            return 0;
        }

        try {
            $aviso->enviar($renglones, $correos);
            if ($automatico) {
                $aviso->marcarAvisados($renglones);
            }
        } catch (\Throwable $e) {
            Log::error('[REP AVISO] No se pudo mandar el correo', ['error' => $e->getMessage()]);
            $this->error('No se pudo mandar el correo: ' . $e->getMessage());
            return 1;
        }

        $this->info('Aviso enviado a ' . implode(', ', $correos) . ' (' . $renglones->count() . ' REP).');
        return 0;
    }
}