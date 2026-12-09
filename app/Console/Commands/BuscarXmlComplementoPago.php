<?php

namespace App\Console\Commands;

use App\Models\ComplementoPago;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Busca en una carpeta los XML de complementos de pago (REP) timbrados y los liga a su registro
 * en complemento_pago según el Folio del DoctoRelacionado.
 *
 * - Copia el XML y su PDF (mismo nombre) a la raíz del disco storageOldProyect.
 * - Guarda los nombres en ruta_xml y ruta_pdf.
 * - NO borra los archivos de la carpeta de origen.
 * - Los XML que ya están guardados en complemento_pago.ruta_xml se omiten (no se leen).
 *
 * Uso:
 *   php artisan rep:buscar-xml
 *   php artisan rep:buscar-xml 71534
 *   php artisan rep:buscar-xml --dir="C:/Users/carlos.perez/Documents/REP pruebas"
 */
class BuscarXmlComplementoPago extends Command
{
    protected $signature = 'rep:buscar-xml {folio? : Folio de la factura a buscar (opcional)} {--dir= : Carpeta donde están los XML y PDF}';

    protected $description = 'Liga los XML y PDF de complementos de pago (REP) con su registro, sin borrar los archivos de la carpeta';

    /** Nombres (en minúsculas) de los XML ya guardados en complemento_pago o asignados en esta corrida */
    private array $xmlYaGuardados = [];

    /** Contenido de los XML leídos en esta corrida: nombre => texto */
    private array $cacheXml = [];

    public function handle()
    {
        $directorio = $this->option('dir')
            ?: config('services.rep_xml_dir')
            ?: 'C:/Users/carlos.perez/Documents/REP pruebas';

        $directorio = rtrim(str_replace('\\', '/', trim((string) $directorio)), '/');

        if ($directorio === '' || !is_dir($directorio) || !is_readable($directorio)) {
            $this->error("La carpeta no existe o no es accesible: {$directorio}");
            return 1;
        }

        // 1. XML que ya están guardados: no se vuelven a leer en caso de que ya se haya guardado en complemento_pago.ruta_xml
        $this->xmlYaGuardados = ComplementoPago::query()
            ->whereNotNull('ruta_xml')
            ->where('ruta_xml', '<>', '')
            ->whereDate('created_at', '>=', now()->subMonths(3)->format("Y-m-d"))
            ->pluck('ruta_xml')
            ->map(function ($ruta) {
                return strtolower(basename(str_replace('\\', '/', (string) $ruta)));
            })
            ->flip()
            ->all();

        // 2. XML de la carpeta que todavía no se han guardado
        $xmlDisponibles = $this->xmlDisponibles($directorio);

        if (empty($xmlDisponibles)) {
            $this->info('No hay XML nuevos en la carpeta (los que hay ya fueron guardados).');
            return 0;
        }

        $this->line('XML nuevos en la carpeta: ' . count($xmlDisponibles));

        // 3. Registros pendientes: con TXT generado y sin XML
        $folioBuscado = $this->argument('folio') !== null ? $this->soloFolio($this->argument('folio')) : null;

        $pendientes = ComplementoPago::query()
            ->whereNotNull('ruta_txt')
            ->where('ruta_txt', '<>', '')
            ->whereDate('created_at', '>=', now()->subMonths(3)->format("Y-m-d"))
            ->where(function ($q) {
                $q->whereNull('ruta_xml')->orWhere('ruta_xml', '');
            })
            ->orderBy('id')
            ->get();

        if ($pendientes->isEmpty()) {
            $this->info('No hay REP pendientes de XML.');
            return 0;
        }

        $ligados = 0;

        foreach ($pendientes as $complemento) {
            $folios = $this->foliosDelComplemento($complemento);

            if ($folioBuscado !== null) {
                if (!in_array($folioBuscado, $folios, true)) {
                    continue;
                }
                $folios = [$folioBuscado];
            }

            if (empty($folios)) {
                $this->warn("Complemento #{$complemento->id}: no se pudo obtener el folio de la factura.");
                continue;
            }

            $importes = $this->importesPorFolio($complemento->ingreso_conciliado_id);
            $encontrado = null;

            foreach ($folios as $folio) {
                $encontrado = $this->buscarXmlDelFolio($directorio, $xmlDisponibles, $folio, $importes[$folio] ?? null);
                if ($encontrado !== null) {
                    break;
                }
            }

            if ($encontrado === null) {
                $this->line("Complemento #{$complemento->id}: sin XML para los folios " . implode(', ', $folios) . '.');
                continue;
            }

            $nombreXml = $encontrado;
            $rutaXmlOrigen = $directorio . '/' . $nombreXml;
            $nombrePdf = $this->pdfDelXml($directorio, $nombreXml);

            if ($nombrePdf === null) {
                $this->warn("Complemento #{$complemento->id}: se encontró {$nombreXml} pero no su PDF; se omite.");
                continue;
            }

            $rutaPdfOrigen = $directorio . '/' . $nombrePdf;

            // 4. Copia a la raíz del disco (los originales se quedan en la carpeta)
            $disco = Storage::disk('storageOldProyect');

            try {
                $disco->put($nombreXml, file_get_contents($rutaXmlOrigen));
                $disco->put($nombrePdf, file_get_contents($rutaPdfOrigen));
            } catch (\Throwable $e) {
                $this->error("Complemento #{$complemento->id}: no se pudieron copiar los archivos: {$e->getMessage()}");
                continue;
            }

            ComplementoPago::where('id', $complemento->id)->update([
                'ruta_xml'   => $nombreXml,
                'ruta_pdf'   => $nombrePdf,
                'updated_at' => now(),
            ]);

            // No se vuelve a usar en esta corrida
            $this->xmlYaGuardados[strtolower($nombreXml)] = true;
            $xmlDisponibles = array_values(array_filter($xmlDisponibles, function ($n) use ($nombreXml) {
                return strcasecmp($n, $nombreXml) !== 0;
            }));

            Log::info('[REP] XML y PDF ligados al complemento', [
                'complemento_id' => $complemento->id,
                'ingreso_id'     => $complemento->ingreso_conciliado_id,
                'xml'            => $nombreXml,
                'pdf'            => $nombrePdf,
            ]);

            $this->info("Complemento #{$complemento->id}: {$nombreXml} / {$nombrePdf}");
            $ligados++;
        }

        if ($folioBuscado !== null && $ligados === 0) {
            $this->warn("No se ligó ningún XML para la factura {$folioBuscado}.");
        }

        $this->info("Listo. Complementos ligados: {$ligados}.");
        return 0;
    }

    // =====================================================================
    // ARCHIVOS DE LA CARPETA
    // =====================================================================

    /**
     * Nombres de los XML de la carpeta que no están guardados en complemento_pago.
     */
    private function xmlDisponibles(string $directorio): array
    {
        $nombres = [];

        foreach (scandir($directorio) ?: [] as $archivo) {
            if ($archivo === '.' || $archivo === '..') {
                continue;
            }
            if (strtolower(pathinfo($archivo, PATHINFO_EXTENSION)) !== 'xml') {
                continue;
            }
            if (!is_file($directorio . '/' . $archivo)) {
                continue;
            }
            if (isset($this->xmlYaGuardados[strtolower($archivo)])) {
                continue; // Ya guardado con anterioridad: no se lee
            }
            $nombres[] = $archivo;
        }

        sort($nombres);
        return $nombres;
    }

    /**
     * PDF con el mismo nombre que el XML (sin importar mayúsculas en la extensión).
     */
    private function pdfDelXml(string $directorio, string $nombreXml): ?string
    {
        $base = pathinfo($nombreXml, PATHINFO_FILENAME);

        foreach (scandir($directorio) ?: [] as $archivo) {
            if (strtolower(pathinfo($archivo, PATHINFO_EXTENSION)) !== 'pdf') {
                continue;
            }
            if (strcasecmp(pathinfo($archivo, PATHINFO_FILENAME), $base) === 0) {
                return $archivo;
            }
        }

        return null;
    }

    private function contenidoXml(string $directorio, string $nombre): string
    {
        if (!array_key_exists($nombre, $this->cacheXml)) {
            $texto = @file_get_contents($directorio . '/' . $nombre);
            $this->cacheXml[$nombre] = $texto === false ? '' : $texto;
        }

        return $this->cacheXml[$nombre];
    }

    // =====================================================================
    // FOLIOS E IMPORTES
    // =====================================================================

    /**
     * Folios de factura del complemento: del nombre del TXT (REP_ZLO6748-6749_123.txt)
     * o, si no se pueden leer, de las operaciones del ingreso.
     */
    private function foliosDelComplemento($complemento): array
    {
        $folios = [];

        $nombreTxt = (string) ($complemento->nombre_txt ?: basename((string) $complemento->ruta_txt));
        if (preg_match('/^REP_[A-Z]*([0-9][0-9\-]*)_\d+\.txt$/i', $nombreTxt, $m)) {
            foreach (explode('-', $m[1]) as $parte) {
                $folio = $this->soloFolio($parte);
                if ($folio !== '') {
                    $folios[] = $folio;
                }
            }
        }

        if (empty($folios) && !empty($complemento->ingreso_conciliado_id)) {
            $folios = DB::table('ingreso_operacion')
                ->where('ingreso_id', $complemento->ingreso_conciliado_id)
                ->whereNotNull('folio_factura')
                ->pluck('folio_factura')
                ->map(function ($f) {
                    return $this->soloFolio($f);
                })
                ->filter(function ($f) {
                    return $f !== '' && strlen($f) !== 7; // 7 dígitos es pedimento, no folio
                })
                ->values()
                ->all();
        }

        return array_values(array_unique($folios));
    }

    /**
     * Importe abonado por folio en el ingreso (sirve para elegir entre varios XML del mismo folio).
     */
    private function importesPorFolio($ingresoId): array
    {
        if (empty($ingresoId)) {
            return [];
        }

        $importes = [];
        $filas = DB::table('ingreso_operacion')
            ->where('ingreso_id', $ingresoId)
            ->get(['folio_factura', 'monto_cfdi']);

        foreach ($filas as $fila) {
            $folio = $this->soloFolio($fila->folio_factura);
            if ($folio === '') {
                continue;
            }
            $importes[$folio] = round(($importes[$folio] ?? 0) + (float) $fila->monto_cfdi, 2);
        }

        return $importes;
    }

    /**
     * Busca entre los XML disponibles el que tenga un DoctoRelacionado con ese Folio.
     * Si hay varios, se elige el que tenga el ImpPagado más cercano al importe del ingreso.
     */
    private function buscarXmlDelFolio(string $directorio, array $xmlDisponibles, string $folio, ?float $importe): ?string
    {
        $coincidencias = [];

        foreach ($xmlDisponibles as $nombre) {
            if (isset($this->xmlYaGuardados[strtolower($nombre)])) {
                continue;
            }

            $docto = $this->doctoDelFolio($this->contenidoXml($directorio, $nombre), $folio);
            if ($docto !== null) {
                $coincidencias[] = ['nombre' => $nombre, 'imp_pagado' => $docto['imp_pagado']];
            }
        }

        if (empty($coincidencias)) {
            return null;
        }

        if (count($coincidencias) > 1 && $importe !== null && $importe > 0) {
            usort($coincidencias, function ($a, $b) use ($importe) {
                return abs(($a['imp_pagado'] ?? 0) - $importe) <=> abs(($b['imp_pagado'] ?? 0) - $importe);
            });
        }

        return $coincidencias[0]['nombre'];
    }

    /**
     * Lee como texto los DoctoRelacionado del XML y regresa el del folio buscado.
     */
    private function doctoDelFolio(string $xml, string $folio): ?array
    {
        if ($xml === '' || !preg_match_all('/<[A-Za-z0-9]*:?DoctoRelacionado\b([^>]*)>/i', $xml, $tags)) {
            return null;
        }

        foreach ($tags[1] as $atributos) {
            if (!preg_match('/\bFolio\s*=\s*["\']([^"\']*)["\']/i', $atributos, $mFolio)) {
                continue;
            }
            if ($this->soloFolio($mFolio[1]) !== $folio) {
                continue;
            }

            $impPagado = null;
            if (preg_match('/\bImpPagado\s*=\s*["\']([0-9\.\,]+)["\']/i', $atributos, $mImp)) {
                $impPagado = (float) str_replace(',', '', $mImp[1]);
            }

            return ['folio' => $folio, 'imp_pagado' => $impPagado];
        }

        return null;
    }

    private function soloFolio($valor): string
    {
        return ltrim(preg_replace('/[^0-9]/', '', (string) $valor), '0');
    }
}