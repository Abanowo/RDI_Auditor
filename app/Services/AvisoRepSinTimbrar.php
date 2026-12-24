<?php

namespace App\Services;

use App\Mail\RepSinTimbrarMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Complementos de pago (REP) con TXT generado a los que les falta el XML o el PDF timbrados.
 * Lo usa el comando rep:avisar-sin-timbrar:
 *   - a mano: todos los pendientes
 *   - --automatico (programado cada minuto): solo los TXT generados hace más de N segundos que aún no se avisan
 * No usa la tabla jobs: lo ya avisado se recuerda en la caché de Laravel.
 */
class AvisoRepSinTimbrar
{
    /** Destinatarios de config/rep.php → aviso_sin_timbrar.correos (o los que se pasen) */
    public function correos(?string $lista = null): array
    {
        $valor = trim((string) $lista) !== ''
            ? preg_split('/[,;]+/', $lista)
            : (array) config('rep.aviso_sin_timbrar.correos', []);

        return array_values(array_filter(array_map('trim', $valor), function ($c) {
            return filter_var($c, FILTER_VALIDATE_EMAIL) !== false;
        }));
    }

    /**
     * Renglones del aviso: complementos con TXT y sin XML o sin PDF.
     * $ids = null → todos; si no, solo esos complementos.
     */
    public function pendientes(?array $ids = null, ?Carbon $generadosAntesDe = null, ?Carbon $generadosDespuesDe = null): Collection
    {
        $consulta = DB::table('complemento_pago as cp')
            ->join('ingresos_conciliados as ic', 'ic.id', '=', 'cp.ingreso_conciliado_id')
            ->whereNotNull('cp.ruta_txt')
            ->where('cp.ruta_txt', '<>', '')
            ->where(function ($q) {
                $q->whereNull('cp.ruta_xml')->orWhere('cp.ruta_xml', '')
                  ->orWhereNull('cp.ruta_pdf')->orWhere('cp.ruta_pdf', '');
            });

        if ($ids !== null) {
            $consulta->whereIn('cp.id', $ids);
        }
        // El TXT se generó (o regeneró) en updated_at; rep:buscar-xml también lo cambia, pero entonces ya no está pendiente
        if ($generadosAntesDe !== null) {
            $consulta->whereRaw('COALESCE(cp.updated_at, cp.created_at) <= ?', [$generadosAntesDe]);
        }
        if ($generadosDespuesDe !== null) {
            $consulta->whereRaw('COALESCE(cp.updated_at, cp.created_at) >= ?', [$generadosDespuesDe]);
        }

        $pendientes = $consulta
            ->orderByRaw('COALESCE(cp.updated_at, cp.created_at)')
            ->select([
                'cp.id',
                'cp.ingreso_conciliado_id',
                'cp.nombre_txt',
                'cp.ruta_xml',
                'cp.ruta_pdf',
                DB::raw('COALESCE(cp.updated_at, cp.created_at) as generado_at'),
                'ic.sucursal_origen',
                'ic.referencia',
                'ic.folio_sc',
                'ic.fecha',
                'ic.monto_deposito',
                'ic.cliente_id',
                'ic.cliente',
            ])
            ->get();

        if ($pendientes->isEmpty()) {
            return collect();
        }

        $idsClientes = $pendientes->pluck('cliente_id')->filter()->unique()->values();
        $nombresClientes = $idsClientes->isEmpty()
            ? collect()
            : DB::table('empresas')->whereIn('id', $idsClientes)->pluck('nombre', 'id');

        return $pendientes->map(function ($p) use ($nombresClientes) {
            // Referencias: las operaciones ligadas (REP por operación) o las del ingreso
            $referenciasOperacion = DB::table('ingreso_operacion')
                ->where('complemento_pago_id', $p->id)
                ->pluck('referencia')
                ->filter()
                ->values();

            $referencias = $referenciasOperacion->isNotEmpty()
                ? $referenciasOperacion->all()
                : array_values(array_filter(array_map('trim', explode(',', (string) $p->referencia))));

            $falta = [];
            if (trim((string) $p->ruta_xml) === '') {
                $falta[] = 'XML';
            }
            if (trim((string) $p->ruta_pdf) === '') {
                $falta[] = 'PDF';
            }

            return [
                'id'          => $p->id,
                'marca'       => (string) $p->generado_at,
                'ingreso_id'  => $p->ingreso_conciliado_id,
                'sucursal'    => $p->sucursal_origen,
                'cliente'     => $nombresClientes[$p->cliente_id] ?? ($p->cliente ?: 'Sin cliente'),
                'referencias' => $referencias,
                'folios'      => $p->folio_sc,
                'txt'         => $p->nombre_txt,
                'deposito'    => (float) $p->monto_deposito,
                'fecha'       => $p->fecha,
                'generado'    => $p->generado_at ? Carbon::parse($p->generado_at)->format('d/m/Y H:i:s') : '—',
                'falta'       => implode(' y ', $falta),
            ];
        })->values();
    }

    /**
     * Para el aviso automático: TXT generados hace más de $segundos (y dentro de las últimas $horas)
     * que todavía no tienen XML/PDF y de los que no se ha mandado aviso.
     */
    public function pendientesNuevos(int $segundos, int $horas = 24): Collection
    {
        $renglones = $this->pendientes(null, Carbon::now()->subSeconds($segundos), Carbon::now()->subHours($horas));

        return $renglones->reject(function ($r) {
            return Cache::has($this->llaveAviso($r));
        })->values();
    }

    /** Recuerda que ya se avisó de esos TXT (si el TXT se regenera cambia la marca y se puede volver a avisar) */
    public function marcarAvisados(Collection $renglones): void
    {
        foreach ($renglones as $r) {
            Cache::put($this->llaveAviso($r), true, now()->addDays(7));
        }
    }

    private function llaveAviso(array $renglon): string
    {
        return 'rep_aviso_sin_timbrar_' . $renglon['id'] . '_' . md5($renglon['marca'] ?? '');
    }

    /** Manda el correo con los renglones; regresa true si se envió */
    public function enviar(Collection $renglones, array $correos): bool
    {
        if ($renglones->isEmpty() || empty($correos)) {
            return false;
        }

        Mail::to($correos)->send(new RepSinTimbrarMail($renglones));

        Log::info('[REP AVISO] Aviso enviado', [
            'complementos' => $renglones->pluck('id')->all(),
            'correos'      => $correos,
        ]);

        return true;
    }
}