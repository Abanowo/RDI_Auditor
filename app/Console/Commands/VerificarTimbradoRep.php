<?php

namespace App\Console\Commands;

use App\Services\AvisoRepSinTimbrar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lo lanza generarTxtRep en segundo plano justo después de guardar el TXT:
 * espera N segundos y, si el complemento todavía no tiene XML y PDF, manda el aviso por correo.
 *
 *   php artisan rep:verificar-timbrado 29             (espera config rep.aviso_sin_timbrar.segundos)
 *   php artisan rep:verificar-timbrado 29 --esperar=0 (revisa en ese momento)
 */
class VerificarTimbradoRep extends Command
{
    protected $signature = 'rep:verificar-timbrado
                            {complemento : id de complemento_pago}
                            {--esperar= : Segundos de espera antes de revisar}';

    protected $description = 'Revisa N segundos después de generar el TXT si el REP ya tiene XML y PDF; si no, manda el aviso';

    public function handle(AvisoRepSinTimbrar $aviso)
    {
        $complementoId = (int) $this->argument('complemento');
        $esperar = $this->option('esperar') !== null
            ? (int) $this->option('esperar')
            : (int) config('rep.aviso_sin_timbrar.segundos', 30);

        Log::info('[REP AVISO] Revisión programada', ['complemento_id' => $complementoId, 'segundos' => $esperar]);

        if ($esperar > 0) {
            sleep($esperar);
        }

        $renglones = $aviso->pendientes([$complementoId]);

        if ($renglones->isEmpty()) {
            Log::info('[REP AVISO] Complemento timbrado a tiempo', ['complemento_id' => $complementoId]);
            $this->info("El REP {$complementoId} ya tiene su XML y su PDF.");
            return 0;
        }

        $correos = $aviso->correos();
        if (empty($correos)) {
            Log::warning('[REP AVISO] Sin correos en config/rep.php → aviso_sin_timbrar.correos', ['complemento_id' => $complementoId]);
            $this->error('No hay correos en config/rep.php → aviso_sin_timbrar.correos.');
            return 1;
        }

        try {
            $aviso->enviar($renglones, $correos);
        } catch (\Throwable $e) {
            Log::error('[REP AVISO] No se pudo mandar el correo', ['complemento_id' => $complementoId, 'error' => $e->getMessage()]);
            $this->error('No se pudo mandar el correo: ' . $e->getMessage());
            return 1;
        }

        $this->info("Aviso enviado del REP {$complementoId} a " . implode(', ', $correos) . '.');
        return 0;
    }
}
