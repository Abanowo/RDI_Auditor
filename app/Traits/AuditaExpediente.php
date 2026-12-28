<?php

namespace App\Traits;

use App\Models\Exportacion;
use App\Models\Importacion;
use App\Models\Pedimento;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Smalot\PdfParser\Config as PdfConfig;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

trait AuditaExpediente
{
    // =====================================================================
    // Reglas y catálogos (propiedades estáticas: funcionan en cualquier versión de PHP 8)
    // Para agregar un proveedor, un apartado o una regla, solo se modifica esta sección.
    // =====================================================================

    protected static $CDN_RESPALDO = 'https://intactics.nyc3.cdn.digitaloceanspaces.com/production/uploads/';
    protected static $COLUMNA_FECHA = 'created_at';

    /**
     * Tipo de operación por sucursal. Se compara con el nombre de la sucursal (tabla sucursales),
     * sin acentos y en mayúsculas, así que "Laredo, NL" o "Veracruz" también coinciden.
     */
    protected static $SUCURSALES_TERRESTRES = ['NOGALES', 'TIJUANA', 'LAREDO', 'MEXICALI', 'REYNOSA'];
    protected static $SUCURSALES_MARITIMAS = ['MANZANILLO', 'VERACRUZ', 'ENSENADA', 'ALTAMIRA'];

    /** Respaldo por id de sucursal (mismos ids que el controlador) si la operación no tiene la relación cargada */
    protected static $SUCURSALES_POR_ID = [
        1  => 'terrestre', // Nogales
        2  => 'terrestre', // Tijuana
        3  => 'terrestre', // Laredo
        4  => 'terrestre', // Mexicali
        5  => 'maritimo',  // Manzanillo
        11 => 'terrestre', // Reynosa
        12 => 'maritimo',  // Veracruz
    ];


    /**
     * Apartados que SOLO existen en EXPEDIENTE INTERNOS (no se envían al cliente).
     * BL MASTER, PACKING LIST, ETIQUETA, CERTIFICADO SANITARIO y OTROS no van aquí:
     * también están en Expediente marítimo u Operación, y esos sí se envían al cliente.
     */
    protected static $APARTADOS_INTERNOS = [
        'PAGO DE MUESTRAS',
        'MANIOBRAS EN ROJO',
        'EEI',
        'PROVEEDORES',
        'OTROS INTERNOS',
        'CHECKLIST',
        'CARTA DE INSTRUCCIONES',
        'PRUEBA DE ENTREGA',
        'HONORARIOS LLC INTERNO',
        'CARTA PORTE',
    ];

    /** Apartados cuyo XML se emite AL CLIENTE: ahí el Receptor debe ser el cliente */
    protected static $TIPOS_FACTURADOS_AL_CLIENTE = ['sc', 'muestras', 'maniobras'];

    /** Apartados que solo deben tener facturas */
    protected static $APARTADOS_DE_FACTURA = ['sc', 'llc', 'flete', 'muestras', 'maniobras'];

    /** Palabras en el nombre que indican un documento que no es factura */
    protected static $PALABRAS_OTRO_DOCUMENTO = [
        'CERTIFICADO',
        'ORIGEN',
        'COMERCIAL',
        'PACKING',
        'EMPAQUE',
        'BILL OF LADING',
        'MANIFESTACION',
        'COVE',
        'DODA',
        'PROFORMA',
    ];

    /** En PAGOS DE DERECHOS solo van comprobantes de pago; estas palabras indican otro documento */
    protected static $PALABRAS_NO_PAGO_DERECHO = ['CARTA', 'INSTRUCCIONES', 'FACTURA'];

    /** Texto que trae un comprobante de pago de derechos (mismos formatos que parsearPdfPagoDeDerecho) */
    protected static $MARCAS_PAGO_DERECHO = '/Llave\s*de\s*Pago|\|40008=|Creando\s+Oportunidades/i';

    /** En FACTURA MUESTRA un PDF sin XML es válido si es el comprobante de pago */
    protected static $PDF_PAGO_MUESTRA = '/PAGO|COMPROBANTE|TICKET/';

    /** Etiquetas del TXT que, si traen un pedimento, debe ser el de la operación */
    protected static $TAGS_TXT_PEDIMENTO = '/OBSERVACION|PEDIMENTO/i';
    /** Etiquetas del TXT que, si traen un nombre, debe ser el del cliente */
    protected static $TAGS_TXT_RAZON_SOCIAL = '/^cte.*(NOMBRE|RAZON)/i';

    /**
     * Número de contenedor ISO 6346: 3 letras del dueño + U/J/Z + 6 dígitos + dígito verificador.
     * Ej. CSNU5865579, MSKU 123456-7. El (?!\d) evita cortar un BL como COSU6472809560.
     */
    protected static $PATRON_CONTENEDOR = '/[A-Z]{3}[UJZ][\s\-]?\d{6}[\s\-]?\d(?!\d)/i';

    protected static $MSG_PEDIMENTO = 'Número de pedimento no coincide con el de la operación';
    protected static $MSG_RAZON_SOCIAL = 'Razón social no coincide con la del pedimento';
    protected static $MSG_CONTENEDOR = 'Contenedor no coincide con el de la operación';

    protected static $COINCIDE = 'Coincide';
    protected static $NO_COINCIDE = 'No coincide';

    protected static $OK = 'OK';
    protected static $CON_DISCREPANCIAS = 'CON_DISCREPANCIAS';
    protected static $INCOMPLETO = 'INCOMPLETO';
    protected static $ERROR_API = 'ERROR_API';

    /** Apartados cajón de sastre o muy variables donde no se evalúa si el tipo de documento corresponde */
    protected static $APARTADOS_SIN_VALIDAR_TIPO = [
        'OTROS',
        'OTROS INTERNOS',
        'OTROS MARITIMOS',
        'CHECKLIST',
        'RRNA',
        'EIR',
        'DANOS',
        'DAÑOS',
        'VACIOS',
        'DPFL',
        'ANTICIPO CLIENTE',
        'GARANTIA',
        'CORTE DEMORAS',
        'SADER',
        'FACTURA SADER',
        'PROVEEDORES',
        'INCREMENTABLE',
        'MANIOBRAS EN ROJO',
        'PAGO DE MUESTRAS',
        'SOLICITUD ORDEN SERVICIO',
        'SOLICITUD LIBERACION MANIOBRAS DESPACHO',
        'SOLICITUD ACCESO CAJA',
        'SOLICITUD MANIOBRAS VACIO',
        'NAVIERA',
        'ETIQUETA',
        'INSTRUCCIONES AL CAPITAN',
        'CARTA DE CALIBRACION',
        'FOTO NUMERO DE SERIE CONTENEDOR',
        'EVIDENCIA CONTENEDOR DE ORIGEN',
        'PEDIMENTO NULO',
        'DESPACHO ADUANERO',
    ];

    /** Apartados donde no vale la pena mandar el archivo a Gemini */
    protected static $APARTADOS_OMITIR_IA = [
        'etiqueta',
        'eir',
        'danos',
        'daños',
        'vacios',
        'solicitud acceso caja',
        'solicitud maniobras vacio',
        'checklist',
    ];

    /**
     * Proveedores autorizados por apartado. Se reconocen por nombre o por RFC
     * (el XML trae la razón social legal, que casi nunca dice "SAFINSA" o "GISENA").
     */
    protected static $PROVEEDORES_POR_TIPO = [
        'maniobras' => [
            'SAFINSA'      => ['nombre' => '/\bSAFINSA\b/',        'rfc' => ['SAF010702U54']],
            'KANSAS'       => ['nombre' => '/\bKANSAS\b|KCSM/',    'rfc' => []],
            'MANIOBRAS NL' => ['nombre' => '/\bMANIOBRAS\s+NL\b/', 'rfc' => ['MSN1410164Q4']],
            'SANMOL'       => ['nombre' => '/\bSANMOL\b/',         'rfc' => ['FSA030920NT1']],
        ],
        'muestras' => [
            'LAPAN'  => ['nombre' => '/\bLAPAN\b|LABORATORIOS\s+DE\s+ANALISIS\s+DE\s+PRODUCTOS\s+AGROPECUARIOS/', 'rfc' => []],
            'GISENA' => ['nombre' => '/\bGISENA\b|SERVICIOS\s+FITOSANITARIOS\s+ENA/',                            'rfc' => ['GIS981112GUA']],
            'IFA'    => ['nombre' => '/\bIFA\b/',                                                                 'rfc' => []],
        ],
    ];

    /**
     * Reglas "hasta donde tope" para apartados con documento identificable.
     * - nombre_ok: palabras en el nombre que confirman el apartado sin leer el archivo.
     * - texto_ok: palabras en el texto del PDF que confirman el apartado.
     * - ia_ok: valores de tipo_documento de Gemini válidos para este apartado.
     */
    protected static $REGLAS_APARTADO = [
        'PEDIMENTO' => [
            'nombre_ok' => '/PEDIMENTO|ADP_/i',
            'texto_ok'  => '/PEDIMENTO\s+(NORMAL|COMPLEMENTARIO|RECTIFICACION)|CLAVE\s+DE\s+PEDIMENTO/i',
            'ia_ok'     => ['Pedimento', 'Pedimento Simplificado'],
        ],
        'PEDIMENTO SIMPLIFICADO' => [
            'nombre_ok' => '/SIMPLIFICADO|PEDIMENTO/i',
            'texto_ok'  => '/PEDIMENTO\s+SIMPLIFICADO|PEDIMENTO/i',
            'ia_ok'     => ['Pedimento Simplificado', 'Pedimento'],
        ],
        'FACTURA COMERCIAL' => [
            'nombre_ok' => '/FACTURA|INVOICE|\bINV\b|FSSA/i',
            'texto_ok'  => '/COMMERCIAL\s+INVOICE|FACTURA\s+COMERCIAL|INVOICE\s+(NO|NUMBER|#)|Comprobante/i',
            'ia_ok'     => ['Factura Comercial', 'Factura CFDI'],
        ],
        'CERTIFICADO DE ORIGEN' => [
            'nombre_ok' => '/CERTIFICADO|ORIGEN|TMEC|USMCA/i',
            'texto_ok'  => '/CERTIFICADO\s+DE\s+ORIGEN|CERTIFICATE\s+OF\s+ORIGIN|T-?MEC|USMCA/i',
            'ia_ok'     => ['Certificado de Origen'],
        ],
        'MVE' => [
            'nombre_ok' => '/\bMVE\b|MANIFESTACION/i',
            'texto_ok'  => '/MANIFESTACI[OÓ]N\s+DE\s+VALOR|HOJA\s+DE\s+C[AÁ]LCULO/i',
            'ia_ok'     => ['MVE'],
        ],
        'CARTA PROTESTA' => [
            'nombre_ok' => '/PROTESTA|\bCP\b/i',
            'texto_ok'  => '/BAJO\s+PROTESTA\s+DE\s+DECIR\s+VERDAD|CARTA\s+PROTESTA/i',
            'ia_ok'     => ['Carta Protesta'],
        ],
        'CARTA DE INSTRUCCIONES' => [
            'nombre_ok' => '/INSTRUCCIONES|\bCI\b/i',
            'texto_ok'  => '/CARTA\s+DE\s+INSTRUCCIONES|INSTRUCCIONES\s+DE\s+EMBARQUE/i',
            'ia_ok'     => ['Carta de Instrucciones'],
        ],
        'BL MASTER' => [
            'nombre_ok' => '/\bBL\b|BILL\s+OF\s+LADING|CONOCIMIENTO|\b[A-Z]{4}\d{8,12}\b/i',
            'texto_ok'  => '/BILL\s+OF\s+LADING|CONOCIMIENTO\s+DE\s+EMBARQUE|SHIPPER.*CONSIGNEE/is',
            'ia_ok'     => ['Bill of Lading'],
        ],
        'BLS' => [
            'nombre_ok' => '/\bBL\b|BILL\s+OF\s+LADING|\b[A-Z]{4}\d{8,12}\b/i',
            'texto_ok'  => '/BILL\s+OF\s+LADING|CONOCIMIENTO\s+DE\s+EMBARQUE/i',
            'ia_ok'     => ['Bill of Lading'],
        ],
        'PACKING LIST' => [
            'nombre_ok' => '/PACKING|EMPAQUE|\bPL\b/i',
            'texto_ok'  => '/PACKING\s+LIST|LISTA\s+DE\s+EMPAQUE/i',
            'ia_ok'     => ['Packing List'],
        ],
        'CERTIFICADO SANITARIO' => [
            'nombre_ok' => '/SANITARIO|FITO|ZOO|SENASICA/i',
            'texto_ok'  => '/FITOSANITARIO|ZOOSANITARIO|CERTIFICADO\s+SANITARIO|SENASICA/i',
            'ia_ok'     => ['Certificado Sanitario'],
        ],
        'REVALIDACION' => [
            'nombre_ok' => '/REVALIDACI[OÓ]N|\bR$|\b[A-Z]{4}\d{8,12}\b/i',
            'texto_ok'  => '/REVALIDACI[OÓ]N|REVALIDAD[OA]|ORDEN\s+DE\s+ENTREGA|DELIVERY\s+ORDER|LIBERACI[OÓ]N|RELEASE|ENTREGA\s+DE\s+CONOCIMIENTO/i',
            'ia_ok'     => ['Revalidacion', 'Bill of Lading'],
        ],
        'TERMINAL' => [
            'nombre_ok' => '/TERMINAL|CONTECON|HUTCHISON|SSA|ICAVE|APM/i',
            'texto_ok'  => '/RECIBO\s+DE\s+TERMINAL|MANIOBRAS\s+PORTUARIAS|CONTECON|TARJA/i',
            'ia_ok'     => ['Recibo Terminal'],
        ],
        'DODA' => [
            'nombre_ok' => '/\bDODA\b|\bPITA\b/i',
            'texto_ok'  => '/DOCUMENTO\s+DE\s+OPERACI[OÓ]N\s+PARA\s+DESPACHO\s+ADUANERO|\bDODA\b/i',
            'ia_ok'     => ['DODA'],
        ],
        'ENTRY' => [
            'nombre_ok' => '/ENTRY|CF[\s_]?7501|CBP/i',
            'texto_ok'  => '/ENTRY\s+SUMMARY|CBP\s+FORM\s+7501|DEPARTMENT\s+OF\s+HOMELAND\s+SECURITY/i',
            'ia_ok'     => ['US Entry'],
        ],
        'EEI' => [
            'nombre_ok' => '/\bEEI\b|\bSED\b|\bAES\b|\bITN\b/i',
            'texto_ok'  => '/ELECTRONIC\s+EXPORT\s+INFORMATION|INTERNAL\s+TRANSACTION\s+NUMBER|\bITN\b|AESDIRECT/i',
            'ia_ok'     => ['EEI'],
        ],
        'CARTA PORTE' => [
            'nombre_ok' => '/CARTA\s*PORTE|\bCP\b/i',
            'texto_ok'  => '/CARTA\s+PORTE|Complemento\s+CartaPorte/i',
            'ia_ok'     => ['Carta Porte', 'Factura CFDI'],
        ],
        'PRUEBA DE ENTREGA' => [
            'nombre_ok' => '/ENTREGA|\bPOD\b|ACUSE/i',
            'texto_ok'  => '/PRUEBA\s+DE\s+ENTREGA|PROOF\s+OF\s+DELIVERY|RECIB[IÍ]\s+DE\s+CONFORMIDAD/i',
            'ia_ok'     => ['Prueba de Entrega'],
        ],
        'MANIFIESTO' => [
            'nombre_ok' => '/MANIFIESTO|MANIFEST/i',
            'texto_ok'  => '/MANIFIESTO\s+DE\s+CARGA|CARGO\s+MANIFEST/i',
            'ia_ok'     => ['Manifiesto'],
        ],
        'MANIOBRAS' => [
            'nombre_ok' => '/MANIOBRA|SAFINSA|KANSAS|SANMOL/i',
            'texto_ok'  => '/MANIOBRAS|SAFINSA|KANSAS|SANMOL/i',
            'ia_ok'     => ['Factura CFDI', 'Factura Comercial', 'Recibo Terminal'],
        ],
        'MANIOBRAS EN ROJO' => [
            'nombre_ok' => '/MANIOBRA|ROJO|SAFINSA|KANSAS|SANMOL/i',
            'texto_ok'  => '/MANIOBRAS|PREVIO|ROJO|SAFINSA|KANSAS|SANMOL/i',
            'ia_ok'     => ['Factura CFDI', 'Factura Comercial', 'Recibo Terminal'],
        ],
        'PAGO DE MUESTRAS' => [
            'nombre_ok' => '/MUESTRA|LAPAN|GISENA|\bIFA\b/i',
            'texto_ok'  => '/MUESTRA|ANALISIS|LABORATORIO|LAPAN|GISENA|\bIFA\b/i',
            'ia_ok'     => ['Factura CFDI', 'Factura Comercial', 'Comprobante de Pago de Derechos'],
        ],
        'FACTURA MUESTRA' => [
            'nombre_ok' => '/MUESTRA|LAPAN|GISENA|\bIFA\b/i',
            'texto_ok'  => '/MUESTRA|ANALISIS|LABORATORIO|LAPAN|GISENA|\bIFA\b/i',
            'ia_ok'     => ['Factura CFDI', 'Factura Comercial'],
        ],
    ];

    protected array $auditoriaOpciones = [];
    protected array $auditoriaTraza = [];

    // =====================================================================
    // API pública
    // =====================================================================

    /** ¿El modelo que usa el trait es una importación? */
    public static function esImportacionExpediente(): bool
    {
        return new static instanceof Importacion;
    }

    /** ¿El modelo que usa el trait es una exportación? */
    public static function esExportacionExpediente(): bool
    {
        return new static instanceof Exportacion;
    }

    /** "terrestre", "maritimo" o null si la sucursal no está clasificada. */
    public function tipoTransporteExpediente(): ?string
    {
        $this->loadMissing('getSucursal');

        $nombre = ' ' . Str::upper(Str::ascii((string) optional($this->getSucursal)->nombre)) . ' ';
        $buscar = fn (array $lista) => collect($lista)->contains(fn ($s) => str_contains($nombre, $s));

        return match (true) {
            $buscar(static::$SUCURSALES_MARITIMAS) => 'maritimo',
            $buscar(static::$SUCURSALES_TERRESTRES) => 'terrestre',
            default => static::$SUCURSALES_POR_ID[(int) $this->getAttribute('sucursal')] ?? null,
        };
    }

    public function esMaritimaExpediente(): bool
    {
        return $this->tipoTransporteExpediente() === 'maritimo';
    }

    public function esTerrestreExpediente(): bool
    {
        return $this->tipoTransporteExpediente() === 'terrestre';
    }

    /** "importacion" o "exportacion" según el modelo. */
    public static function tipoApiExpediente(): string
    {
        return match (true) {
            static::esImportacionExpediente() => 'importacion',
            static::esExportacionExpediente() => 'exportacion',
            default => throw new \LogicException(static::class . ' no es una Importacion ni una Exportacion; no puede usar AuditaExpediente.'),
        };
    }

    /** Segmento de la API: /v3/operaciones/{importaciones|exportaciones}/{id}/get-files-momentaneo */
    public static function segmentoApiExpediente(): string
    {
        return match (true) {
            static::esImportacionExpediente() => 'importaciones',
            static::esExportacionExpediente() => 'exportaciones',
            default => throw new \LogicException(static::class . ' no es una Importacion ni una Exportacion; no puede usar AuditaExpediente.'),
        };
    }

    /**
     * IDs de la operación más reciente de cada pedimento, con los filtros del comando.
     * En importación se ignoran las operaciones hijas (igual que el mapeo del controlador).
     */
    public static function idsParaAuditoria(?array $idsPedimento = null, ?string $desde = null, ?string $hasta = null, int $limit = 0): Collection
    {
        $llave = (new static)->getKeyName();
        $query = static::query()->whereNotNull('id_pedimiento');

        if (static::esImportacionExpediente()) {
            $query->whereNull('parent');
        }
        if ($idsPedimento !== null) {
            $query->whereIn('id_pedimiento', $idsPedimento);
        }
        if ($desde) {
            $query->whereDate(static::$COLUMNA_FECHA, '>=', $desde);
        }
        if ($hasta) {
            $query->whereDate(static::$COLUMNA_FECHA, '<=', $hasta);
        }

        $ids = $query->groupBy('id_pedimiento')
            ->selectRaw("MAX({$llave}) as id")
            ->pluck('id')
            ->sortDesc()
            ->values();

        return $limit > 0 ? $ids->take($limit) : $ids;
    }

    /**
     * Busca pedimentos por número (consecutivo de 7 dígitos o completo) y se queda con el más reciente.
     * "Más reciente": año escrito en el pedimento -> fecha de su operación -> created_at -> id.
     *
     * Devuelve ['ids' => [id_pedimiento => num_pedimiento], 'avisos' => [texto, ...]]
     */
    public static function buscarPedimentosAuditoria(array $pedimentos, int $anios = 1, bool $todosLosAnios = false): array
    {
        $pedimentos = collect($pedimentos)
            ->map(fn ($p) => static::soloDigitos((string) $p))
            ->filter(fn ($p) => strlen($p) >= 7)
            ->unique()
            ->values()
            ->all();

        $ids = [];
        $avisos = [];

        if (! $pedimentos) {
            return ['ids' => $ids, 'avisos' => $avisos];
        }

        $consecutivos = array_unique(array_map(fn ($p) => substr($p, -7), $pedimentos));

        $coincidencias = Pedimento::query()
            ->select(['id_pedimiento', 'num_pedimiento', 'created_at'])
            ->where(function ($w) use ($consecutivos) {
                foreach ($consecutivos as $c) {
                    $w->orWhere('num_pedimiento', 'LIKE', "%{$c}%");
                }
            })
            ->get();

        $fechasOperacion = static::fechasDeOperacionAuditoria($coincidencias->pluck('id_pedimiento')->all());

        $coincidencias = $coincidencias->map(function ($ped) use ($fechasOperacion) {
            $fechas = array_filter([
                $fechasOperacion[$ped->id_pedimiento] ?? null,
                optional($ped->created_at)->format('Y-m-d H:i:s'),
            ]);
            $fecha = $fechas ? max($fechas) : null;

            // El año escrito en el pedimento manda; si no lo trae, el de la fecha
            $ped->anio_ref = static::anioDelPedimento($ped->num_pedimiento) ?? ($fecha ? (int) substr($fecha, 0, 4) : null);
            $ped->fecha_ref = $fecha;

            return $ped;
        })->sortByDesc(fn ($ped) => sprintf('%04d|%s|%012d', $ped->anio_ref ?? 0, $ped->fecha_ref ?? '', $ped->id_pedimiento));

        $anioMinimo = $anios > 0 ? (int) now()->year - $anios : null;

        foreach ($pedimentos as $p) {
            $deEste = $coincidencias->filter(function ($ped) use ($p) {
                $num = (string) $ped->num_pedimiento;

                if (! in_array(substr($p, -7), static::consecutivosDe($num), true)) {
                    return false;
                }

                return strlen($p) < 15 || str_contains(static::soloDigitos($num), $p);
            });

            if ($deEste->isEmpty()) {
                $avisos[] = "El pedimento {$p} no existe en la tabla de pedimentos";
                continue;
            }

            // Filtro de antigüedad (los que no tienen año ni fecha se conservan)
            if ($anioMinimo !== null) {
                $vigentes = $deEste->filter(fn ($ped) => $ped->anio_ref === null || $ped->anio_ref >= $anioMinimo);
                $descartados = $deEste->count() - $vigentes->count();

                if ($vigentes->isEmpty()) {
                    $masReciente = $deEste->first();
                    $avisos[] = sprintf(
                        'El pedimento %s solo existe en años anteriores a %d (el más reciente es %s, año %s). Usa --anios=0 para incluirlo.',
                        $p,
                        $anioMinimo,
                        static::unaLinea($masReciente->num_pedimiento),
                        $masReciente->anio_ref ?? 'N/D'
                    );
                    continue;
                }

                if ($descartados > 0) {
                    $avisos[] = "{$p}: se descartaron {$descartados} registro(s) anteriores a {$anioMinimo}";
                }

                $deEste = $vigentes;
            }

            if (! $todosLosAnios) {
                $reciente = $deEste->first();

                if ($deEste->count() > 1) {
                    $avisos[] = sprintf(
                        '%s tiene %d coincidencias; se usa la más reciente: %s (id %s, año %s, última operación %s)',
                        $p,
                        $deEste->count(),
                        static::unaLinea($reciente->num_pedimiento),
                        $reciente->getKey(),
                        $reciente->anio_ref ?? 'N/D',
                        $reciente->fecha_ref ? substr($reciente->fecha_ref, 0, 10) : 'sin fecha'
                    );
                }

                $deEste = collect([$reciente]);
            }

            foreach ($deEste as $ped) {
                $ids[$ped->getKey()] = $ped->num_pedimiento;
            }
        }

        return ['ids' => $ids, 'avisos' => $avisos];
    }

    /** [id_pedimiento => fecha más reciente de una operación de importación o exportación] */
    protected static function fechasDeOperacionAuditoria(array $idsPedimento): array
    {
        $fechas = [];

        if (! $idsPedimento) {
            return $fechas;
        }

        foreach ([Importacion::class, Exportacion::class] as $modelo) {
            $porPedimento = $modelo::query()
                ->whereIn('id_pedimiento', $idsPedimento)
                ->groupBy('id_pedimiento')
                ->selectRaw('id_pedimiento, MAX(' . static::$COLUMNA_FECHA . ') as fecha')
                ->pluck('fecha', 'id_pedimiento');

            foreach ($porPedimento as $id => $fecha) {
                if ($fecha && (! isset($fechas[$id]) || $fecha > $fechas[$id])) {
                    $fechas[$id] = (string) $fecha;
                }
            }
        }

        return $fechas;
    }

    /**
     * Audita la operación más reciente de cada pedimento de este modelo.
     * Devuelve los resultados uno por uno (LazyCollection), conforme se van auditando.
     *
     * $filtros: desde, hasta (Y-m-d) y limit.
     */
    public static function auditarOperaciones(?array $idsPedimento = null, array $opciones = [], array $filtros = []): LazyCollection
    {
        return LazyCollection::make(function () use ($idsPedimento, $opciones, $filtros) {
            $llave = (new static)->getKeyName();

            $ids = static::idsParaAuditoria(
                $idsPedimento,
                $filtros['desde'] ?? null,
                $filtros['hasta'] ?? null,
                (int) ($filtros['limit'] ?? 0)
            );

            foreach ($ids->chunk(100) as $bloque) {
                $operaciones = static::query()
                    ->with(['pedimento', 'cliente', 'getSucursal'])
                    ->whereIn($llave, $bloque->all())
                    ->get();

                foreach ($operaciones as $operacion) {
                    yield $operacion->auditarExpediente($opciones);
                }
            }
        });
    }

    /** Fila del resumen por operación (para tablas o reportes). */
    public static function filaResumenAuditoria(array $r): array
    {
        $op = $r['operacion'];

        return [
            'tipo' => $op['tipo'],
            'operacion_id' => $op['operacion_id'],
            'pedimento' => $op['pedimento'],
            'razon_social' => $op['razon_social'],
            'archivos_compatibles' => $r['compatibles'],
            'estatus' => $r['estatus'],
            'mensaje' => $r['error'] ?? (implode(' | ', array_merge($r['mensajes'], $r['avisos'])) ?: null),
        ];
    }

    /** Filas de detalle por archivo + campo (evidencias y posibles errores) para un CSV. */
    public static function filasDetalleAuditoria(array $r): array
    {
        $op = $r['operacion'];
        $base = [
            'tipo' => $op['tipo'],
            'operacion_id' => $op['operacion_id'],
            'pedimento_operacion' => $op['pedimento'],
            'razon_social_operacion' => $op['razon_social'],
        ];

        $filas = array_map(fn ($e) => [...$base, ...$e], $r['evidencias']);

        foreach ($r['sospechosos'] as $s) {
            foreach ($s['motivos'] as $motivo) {
                $filas[] = [
                    ...$base,
                    'apartado' => $s['apartado'],
                    'archivo' => $s['archivo'],
                    'tipo_archivo' => '',
                    'formato' => $s['formatos'],
                    'dato' => 'Archivo',
                    'campo' => 'Revisión',
                    'valor' => $motivo,
                    'resultado' => 'Posible error',
                    'url' => $s['url'],
                ];
            }
        }

        return $filas;
    }

    /** Archivos donde no se encontró ningún dato de la operación ni se marcó error. */
    public static function archivosSinDatosAuditoria(array $r): array
    {
        $marcados = array_flip(array_map(fn ($e) => $e['apartado'] . '|' . $e['archivo'], $r['evidencias']));
        foreach ($r['sospechosos'] as $s) {
            $marcados[$s['apartado'] . '|' . $s['archivo']] = true;
        }

        return array_values(array_filter($r['archivos'], fn ($a) => ! isset($marcados[$a['apartado'] . '|' . $a['nombre']])));
    }

    /**
     * Audita el expediente de esta operación.
     *
     * Devuelve:
     *   operacion       Datos de la operación usados para comparar.
     *   archivos        Archivos auditados (agrupados PDF + XML por apartado).
     *   omitidos        Archivos de Expediente internos que no se auditaron (marítimo).
     *   evidencias      Una fila por archivo + campo donde se encontró algo.
     *   sospechosos     Archivos posiblemente erróneos con sus motivos.
     *   mensajes        Resumen de discrepancias.
     *   avisos          Datos que ningún archivo trajo.
     *   estatus         OK | CON_DISCREPANCIAS | INCOMPLETO | ERROR_API
     *   ok              true si el estatus es OK.
     *   compatibles     Cuántos archivos traen datos de la operación.
     *   error           Mensaje si no se pudo consultar el expediente.
     *   traza           En qué paso se aprobó o marcó cada archivo (para -v).
     */
    public function auditarExpediente(array $opciones = []): array
    {
        $this->auditoriaOpciones = $opciones + ['sin_ia' => false, 'con_pdf' => false, 'incluir_internos' => false];
        $this->auditoriaTraza = [];
        $this->loadMissing(['pedimento', 'cliente', 'getSucursal']);

        $op = $this->datosOperacionAuditoria();

        $resultado = [
            'operacion' => $op,
            'archivos' => [],
            'omitidos' => [],
            'evidencias' => [],
            'sospechosos' => [],
            'mensajes' => [],
            'avisos' => [],
            'estatus' => static::$OK,
            'ok' => false,
            'compatibles' => 0,
            'error' => null,
            'traza' => [],
        ];

        try {
            $archivos = $this->agruparArchivosExpediente($this->archivosDelExpediente());
        } catch (Throwable $e) {
            Log::error('Auditoría expediente: error al consultar get-files-momentaneo', [
                'tipo' => $op['tipo'],
                'operacion_id' => $op['operacion_id'],
                'error' => $e->getMessage(),
            ]);

            return array_merge($resultado, ['estatus' => static::$ERROR_API, 'error' => $e->getMessage()]);
        }

        // Expediente marítimo: solo Facturación, Operación y Expediente marítimo
        if ($op['maritimo'] && ! $this->auditoriaOpciones['incluir_internos']) {
            $resultado['omitidos'] = array_values(array_filter($archivos, fn ($a) => $this->esApartadoInterno($a['apartado'])));
            $archivos = array_values(array_filter($archivos, fn ($a) => ! $this->esApartadoInterno($a['apartado'])));
        }

        $evidencias = [];
        $sospechosos = [];

        foreach ($archivos as $archivo) {
            $delArchivo = $this->evidenciasUnicas($this->revisarArchivo($archivo, $op));
            array_push($evidencias, ...$delArchivo);

            if ($motivos = $this->motivosDeSospecha($archivo, $op, $delArchivo)) {
                $sospechosos[] = [
                    'apartado' => $archivo['apartado'],
                    'archivo' => $archivo['nombre'],
                    'formatos' => implode(', ', array_unique($archivo['extensiones'])),
                    'motivos' => $motivos,
                    'url' => $archivo['pdf'] ?? $archivo['xml'] ?? $archivo['otro'],
                ];
            }
        }

        $compatibles = array_filter($evidencias, fn ($e) => $e['resultado'] === static::$COINCIDE);
        $incompatibles = array_filter($evidencias, fn ($e) => $e['resultado'] === static::$NO_COINCIDE);

        $mensajes = [];
        foreach ($incompatibles as $e) {
            $mensajes[match ($e['dato']) {
                'Pedimento' => static::$MSG_PEDIMENTO,
                'Contenedor' => static::$MSG_CONTENEDOR,
                default => static::$MSG_RAZON_SOCIAL,
            }] = true;
        }
        if ($sospechosos) {
            $mensajes[count($sospechosos) . ' archivo(s) posiblemente erróneo(s)'] = true;
        }

        $avisos = [];
        if (! collect($compatibles)->contains('dato', 'Pedimento')) {
            $avisos[] = 'Ningún archivo trae el pedimento de la operación';
        }
        if (! collect($compatibles)->contains(fn ($e) => in_array($e['dato'], ['Razón social', 'RFC'], true))) {
            $avisos[] = 'Ningún archivo trae la razón social del cliente';
        }
        if ($op['transporte'] === null) {
            $avisos[] = 'La sucursal ' . ($op['sucursal'] ?? $this->getAttribute('sucursal')) . ' no está clasificada como terrestre ni marítima';
        }

        $estatus = match (true) {
            ! empty($incompatibles) || ! empty($sospechosos) => static::$CON_DISCREPANCIAS,
            ! empty($avisos) => static::$INCOMPLETO,
            default => static::$OK,
        };

        if ($sospechosos) {
            Log::warning('Auditoría expediente: archivos posiblemente erróneos', [
                'operacion' => "{$op['tipo']} #{$op['operacion_id']}",
                'archivos' => $sospechosos,
            ]);
        }

        return array_merge($resultado, [
            'archivos' => $archivos,
            'evidencias' => $evidencias,
            'sospechosos' => $sospechosos,
            'mensajes' => array_keys($mensajes),
            'avisos' => $avisos,
            'estatus' => $estatus,
            'ok' => $estatus === static::$OK,
            'compatibles' => count(array_unique(array_column($compatibles, 'archivo'))),
            'traza' => $this->auditoriaTraza,
        ]);
    }

    // =====================================================================
    // Respuestas para las rutas
    // =====================================================================

    /**
     * Auditoría de esta operación en JSON.
     * Parámetros (query): sin_ia, con_pdf, incluir_internos, sin_coincidencias, traza (1/0).
     */
    public function respuestaAuditoriaExpediente()
    {
        @set_time_limit(0); // la lectura de PDFs y Gemini puede tardar

        $r = $this->auditarExpediente(static::opcionesAuditoriaDesdeRequest());

        return static::jsonAuditoria(static::formatoRespuestaAuditoria($r));
    }

    /**
     * Auditoría por pedimento(s) o por rango de fechas, en JSON o CSV.
     * Parámetros (query):
     *   pedimentos         6005292,6005517 o pedimentos[]=6005292&pedimentos[]=6005517
     *   tipo               importacion | exportacion | ambos (por defecto ambos)
     *   desde, hasta       Y-m-d (fecha de la operación)
     *   limit              máximo de operaciones por tipo (por defecto 50 si no se indican pedimentos)
     *   anios              antigüedad máxima del pedimento (por defecto 1; 0 = sin límite)
     *   todos_los_anios    1 para no quedarse solo con el más reciente
     *   solo_errores       1 para devolver solo las operaciones que no están OK
     *   formato            json (por defecto) | csv
     *   sin_ia, con_pdf, incluir_internos, sin_coincidencias, traza
     */
    public static function respuestaAuditoriaPorPedimento()
    {
        @set_time_limit(0);

        $req = request();

        $pedimentos = $req->input('pedimentos', []);
        $pedimentos = is_array($pedimentos) ? $pedimentos : preg_split('/[\s,;]+/', (string) $pedimentos, -1, PREG_SPLIT_NO_EMPTY);

        $modelos = ['importacion' => Importacion::class, 'exportacion' => Exportacion::class];
        $tipo = strtolower((string) $req->input('tipo', 'ambos'));

        if ($tipo !== 'ambos' && ! isset($modelos[$tipo])) {
            return static::jsonAuditoria(['message' => 'tipo debe ser importacion, exportacion o ambos.'], 422);
        }
        if (! $pedimentos && ! $req->filled('desde')) {
            return static::jsonAuditoria(['message' => 'Indica uno o más pedimentos, o un rango de fechas (desde / hasta).'], 422);
        }

        $modelos = $tipo === 'ambos' ? $modelos : [$tipo => $modelos[$tipo]];
        $avisos = [];
        $idsPedimento = null;

        // 1) Pedimentos -> id_pedimiento (el más reciente de cada uno)
        if ($pedimentos) {
            $busqueda = static::buscarPedimentosAuditoria(
                $pedimentos,
                (int) $req->input('anios', 1),
                $req->boolean('todos_los_anios')
            );
            $avisos = $busqueda['avisos'];

            if (empty($busqueda['ids'])) {
                return static::jsonAuditoria(['avisos' => $avisos, 'resultados' => [], 'totales' => []]);
            }

            $idsPedimento = array_keys($busqueda['ids']);
        }

        $opciones = static::opcionesAuditoriaDesdeRequest();
        $filtros = [
            'desde' => $req->input('desde'),
            'hasta' => $req->input('hasta'),
            'limit' => (int) $req->input('limit', $pedimentos ? 0 : 50),
        ];

        // 2) Auditoría de cada operación
        $resultados = [];
        $conOperacion = [];

        foreach ($modelos as $modelo) {
            foreach ($modelo::auditarOperaciones($idsPedimento, $opciones, $filtros) as $r) {
                $conOperacion[] = $r['operacion']['id_pedimiento'];
                $resultados[] = $r;
            }
        }

        foreach (array_diff($idsPedimento ?? [], $conOperacion) as $id) {
            $avisos[] = "El pedimento con id {$id} no está ligado a ninguna operación";
        }

        if ($req->boolean('solo_errores')) {
            $resultados = array_values(array_filter($resultados, fn ($r) => ! $r['ok']));
        }

        // CSV con el detalle por archivo
        if (strtolower((string) $req->input('formato')) === 'csv') {
            $filas = array_merge([], ...array_map(fn ($r) => static::filasDetalleAuditoria($r), $resultados));

            return response()->streamDownload(function () use ($filas) {
                $fp = fopen('php://output', 'w');
                fwrite($fp, "\xEF\xBB\xBF"); // BOM para que Excel respete acentos
                if ($filas) {
                    fputcsv($fp, array_keys($filas[0]));
                    foreach ($filas as $fila) {
                        fputcsv($fp, $fila);
                    }
                }
                fclose($fp);
            }, 'auditoria_expediente_' . now()->format('Ymd_His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return static::jsonAuditoria([
            'avisos' => $avisos,
            'totales' => collect($resultados)->countBy('estatus')->all(),
            'resultados' => array_map(fn ($r) => static::formatoRespuestaAuditoria($r), $resultados),
        ]);
    }

    protected static function opcionesAuditoriaDesdeRequest(): array
    {
        $req = request();

        return [
            'sin_ia' => $req->boolean('sin_ia'),
            'con_pdf' => $req->boolean('con_pdf'),
            'incluir_internos' => $req->boolean('incluir_internos'),
        ];
    }

    /** Lo que se devuelve por operación: lo necesario para revisar, sin datos internos. */
    protected static function formatoRespuestaAuditoria(array $r): array
    {
        $req = request();

        $salida = [
            'resumen' => static::filaResumenAuditoria($r),
            'sucursal' => $r['operacion']['sucursal'],
            'transporte' => $r['operacion']['transporte'],
            'compatibles' => array_values(array_filter($r['evidencias'], fn ($e) => $e['resultado'] === static::$COINCIDE)),
            'discrepancias' => array_values(array_filter($r['evidencias'], fn ($e) => $e['resultado'] === static::$NO_COINCIDE)),
            'sospechosos' => $r['sospechosos'],
            'mensajes' => $r['mensajes'],
            'avisos' => $r['avisos'],
            'omitidos' => array_map(fn ($a) => ['apartado' => $a['apartado'], 'archivo' => $a['nombre']], $r['omitidos']),
            'error' => $r['error'],
        ];

        if ($req->boolean('sin_coincidencias')) {
            $salida['sin_datos'] = array_map(
                fn ($a) => ['apartado' => $a['apartado'], 'archivo' => $a['nombre'], 'formatos' => array_values(array_unique($a['extensiones']))],
                static::archivosSinDatosAuditoria($r)
            );
        }
        if ($req->boolean('traza')) {
            $salida['traza'] = $r['traza'];
        }

        return $salida;
    }

    protected static function jsonAuditoria(array $datos, int $status = 200)
    {
        return response()->json($datos, $status, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // =====================================================================
    // Datos de la operación
    // =====================================================================

    protected function datosOperacionAuditoria(): array
    {
        $numPedimento = (string) ($this->pedimento->num_pedimiento ?? '');
        $cliente = $this->cliente;

        return [
            'tipo' => static::tipoApiExpediente(),
            'operacion_id' => $this->getKey(),
            'id_pedimiento' => $this->getAttribute('id_pedimiento'),
            'pedimento' => static::unaLinea($numPedimento),
            'consecutivos' => static::consecutivosDe($numPedimento),
            'razon_social' => $cliente->nombre ?? null,
            'razon_norm' => static::normalizarRazonSocial($cliente->nombre ?? null),
            'rfc' => strtoupper(trim((string) ($cliente?->getAttribute('rfc')))),
            'contenedores' => static::contenedoresDe((string) $this->getAttribute('contenedor')),
            'bl' => static::compacto($this->getAttribute('bol')),
            'sucursal' => optional($this->getSucursal)->nombre,
            'transporte' => $transporte = $this->tipoTransporteExpediente(),
            'maritimo' => $transporte === 'maritimo',
        ];
    }

    // =====================================================================
    // Revisión de un archivo (nombre, XML, TXT, PDF e IA)
    // =====================================================================

    protected function revisarArchivo(array $archivo, array $op): array
    {
        $ev = [];
        $agregar = function (string $formato, string $dato, string $campo, string $valor, bool $coincide) use (&$ev, $archivo) {
            $ev[] = [
                'apartado' => $archivo['apartado'],
                'archivo' => $archivo['nombre'],
                'tipo_archivo' => $archivo['tipo'],
                'formato' => $formato,
                'dato' => $dato,
                'campo' => $campo,
                'valor' => static::unaLinea($valor),
                'resultado' => $coincide ? static::$COINCIDE : static::$NO_COINCIDE,
                'url' => $archivo['xml'] ?? $archivo['pdf'] ?? $archivo['otro'] ?? null,
            ];
        };

        // 1) Nombre del archivo (solo se reporta si coincide)
        if (array_intersect(static::consecutivosDe($archivo['nombre']), $op['consecutivos'])) {
            $agregar('Nombre', 'Pedimento', 'Nombre del archivo', $archivo['nombre'], true);
        }

        // 1b) Contenedor y BL en el nombre del archivo
        if ($op['contenedores']) {
            foreach (static::contenedoresDe($archivo['nombre']) as $contenedor) {
                $agregar('Nombre', 'Contenedor', 'Nombre del archivo', $contenedor, in_array($contenedor, $op['contenedores'], true));
            }
        }
        if (strlen($op['bl']) >= 6 && str_contains(static::compacto($archivo['nombre']), $op['bl'])) {
            $agregar('Nombre', 'BL', 'Nombre del archivo', $op['bl'], true);
        }

        // 2) XML (CFDI)
        if ($archivo['xml'] && ($xml = $this->descargarArchivo($archivo['xml']))) {
            $this->revisarXml($xml, $archivo, $op, $agregar);
        }

        // 3) TXT (SC, flete y LLC)
        if ($txtUrl = $this->rutaTxt($archivo)) {
            $txt = $this->descargarArchivo($txtUrl);
            if ($txt && str_contains($txt, '[')) {
                $this->revisarTxt($txt, $op, $agregar);
            }
        }

        $criteriosNombreOk = $this->nombreCumpleCriterios($archivo, $op);
        $yaValidoPorXmlOTxt = collect($ev)->contains('resultado', static::$COINCIDE);
        $requiereInspeccion = ! $criteriosNombreOk && ! $yaValidoPorXmlOTxt;

        // 4) PDF: PHP intenta leerlo primero; si es un escaneo sin texto, entra Gemini
        if (($this->auditoriaOpciones['con_pdf'] || $requiereInspeccion) && $archivo['pdf']) {
            $this->revisarPdf($archivo['pdf'], $archivo, $op, $agregar);
        }

        // 5) Imágenes sueltas (JPG, PNG, WEBP): PHP no puede leerlas, entran directo a Gemini
        if ($requiereInspeccion && $archivo['otro'] && $this->iaDisponible()
            && ($mime = $this->mimeImagen($archivo['otro']))) {
            $this->revisarConGemini($archivo['otro'], $mime, 'Imagen (OCR Gemini)', $op, $agregar);
        }

        // 6) Proveedor autorizado (maniobras/muestras) encontrado fuera del XML
        $busqueda = $this->buscarProveedor($archivo);
        if ($busqueda['proveedor'] && $busqueda['fuente'] !== 'XML (Emisor)') {
            $agregar($busqueda['fuente'], 'Proveedor apartado', $busqueda['fuente'], $busqueda['proveedor'], true);
        }

        return $ev;
    }

    protected function evidenciasUnicas(array $evidencias): array
    {
        return collect($evidencias)
            ->unique(fn ($e) => $e['campo'] . '|' . $e['dato'] . '|' . $e['valor'])
            ->values()
            ->all();
    }

    protected function nombreCumpleCriterios(array $archivo, array $op): bool
    {
        $nombreOriginal = $archivo['nombre'];
        $nombreNorm = static::nombreParaBuscar($nombreOriginal);

        // 1) Si trae un número de pedimento distinto al de la operación, no cumple
        $enNombre = static::numerosDe(str_replace(['-', '_'], ' ', $nombreOriginal));
        if ($enNombre && ! array_intersect($enNombre, $op['consecutivos'])) {
            return false;
        }

        // 2) En apartados de factura, si el nombre sugiere otro tipo de documento, no cumple
        if (in_array($archivo['tipo'], static::$APARTADOS_DE_FACTURA, true)
            && static::palabrasEnNombre($nombreNorm, static::$PALABRAS_OTRO_DOCUMENTO)) {
            return false;
        }

        // 3) En pagos de derechos, si el nombre sugiere carta/factura, no cumple
        if ($archivo['tipo'] === 'pago_derecho') {
            $prohibidas = array_merge(static::$PALABRAS_OTRO_DOCUMENTO, static::$PALABRAS_NO_PAGO_DERECHO);
            if (static::palabrasEnNombre($nombreNorm, $prohibidas)) {
                return false;
            }
        }

        // 4) Cumple únicamente si el nombre contiene el consecutivo del pedimento
        return (bool) array_intersect(static::consecutivosDe($nombreOriginal), $op['consecutivos']);
    }

    protected function revisarXml(string $xml, array $archivo, array $op, callable $agregar): void
    {
        // 1) Pedimento en el complemento aduanero del concepto: debe ser el de la operación
        if (preg_match_all('/<(?:\w+:)?InformacionAduanera\b[^>]*\sNumeroPedimento=["\']([^"\']+)["\']/s', $xml, $m)) {
            foreach ($m[1] as $valor) {
                $coincide = (bool) array_intersect(static::consecutivosDe($valor), $op['consecutivos']);
                $agregar('XML', 'Pedimento', 'InformacionAduanera @NumeroPedimento', $valor, $coincide);
            }
        }

        // 2) Pedimento escrito en la descripción de los conceptos (solo si coincide)
        if (preg_match_all('/<(?:\w+:)?Concepto\b[^>]*\sDescripcion=["\']([^"\']*)["\']/s', $xml, $m)) {
            foreach ($m[1] as $valor) {
                $valor = html_entity_decode($valor, ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (array_intersect(static::numerosDe($valor), $op['consecutivos'])) {
                    $agregar('XML', 'Pedimento', 'Concepto @Descripcion', $valor, true);
                }
            }
        }

        // 3) Emisor:
        //    - En exportación, la Factura Comercial la emite el cliente mexicano.
        //    - En maniobras y muestras, puede emitirla un proveedor autorizado.
        $esFacturaDeProveedor = false;

        if (preg_match('/<(?:\w+:)?Emisor\b[^>]*>/s', $xml, $emisorTag)) {
            $rfcEmisor = preg_match('/\sRfc=["\']([^"\']+)["\']/', $emisorTag[0], $re) ? strtoupper(trim($re[1])) : '';

            if (preg_match('/\sNombre=["\']([^"\']+)["\']/', $emisorTag[0], $n)) {
                $nombreEmisor = html_entity_decode($n[1], ENT_QUOTES | ENT_XML1, 'UTF-8');

                if ($op['tipo'] === 'exportacion' && $archivo['tipo'] === 'factura comercial') {
                    $coincide = $op['razon_norm'] !== '' && static::normalizarRazonSocial($nombreEmisor) === $op['razon_norm'];
                    $agregar('XML', 'Razón social', 'Emisor @Nombre', $nombreEmisor, $coincide);
                }

                if ($proveedor = $this->proveedorDe($archivo['tipo'], $nombreEmisor . ' ' . $rfcEmisor)) {
                    $esFacturaDeProveedor = true;
                    $agregar('XML', 'Proveedor apartado', 'Emisor @Nombre / @Rfc', "{$nombreEmisor} ({$proveedor})", true);
                }
            }

            if ($op['tipo'] === 'exportacion' && $archivo['tipo'] === 'factura comercial'
                && $rfcEmisor !== '' && $op['rfc'] !== '') {
                $agregar('XML', 'RFC', 'Emisor @Rfc', $rfcEmisor, $rfcEmisor === $op['rfc']);
            }
        }

        // 4) Receptor:
        //    - En las facturas emitidas al cliente debe ser el cliente.
        //    - Si la factura la emitió un proveedor autorizado a nombre de la agencia,
        //      solo se reporta si coincide con el cliente para no marcar falso error.
        if (preg_match('/<(?:\w+:)?Receptor\b[^>]*>/s', $xml, $etiqueta)) {
            $alCliente = in_array($archivo['tipo'], static::$TIPOS_FACTURADOS_AL_CLIENTE, true) && ! $esFacturaDeProveedor;

            if (preg_match('/\sNombre=["\']([^"\']+)["\']/', $etiqueta[0], $n)) {
                $nombre = html_entity_decode($n[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                $coincide = $op['razon_norm'] !== '' && static::normalizarRazonSocial($nombre) === $op['razon_norm'];

                if ($coincide || $alCliente) {
                    $agregar('XML', 'Razón social', 'Receptor @Nombre', $nombre, $coincide);
                }
            }

            if (preg_match('/\sRfc=["\']([^"\']+)["\']/', $etiqueta[0], $r)) {
                $rfc = strtoupper(trim($r[1]));
                $coincide = $op['rfc'] !== '' && $rfc === $op['rfc'];

                if ($coincide || ($alCliente && $op['rfc'] !== '')) {
                    $agregar('XML', 'RFC', 'Receptor @Rfc', $rfc, $coincide);
                }
            }
        }
    }

    protected function revisarTxt(string $txt, array $op, callable $agregar): void
    {
        // [etiqueta]valor (el valor puede ocupar varias líneas hasta la siguiente etiqueta)
        preg_match_all('/\[(\w+)\]([^\[]*)/', $txt, $m, PREG_SET_ORDER);

        foreach ($m as [, $tag, $valor]) {
            $valor = trim($valor);
            if ($valor === '') {
                continue;
            }

            // Pedimento
            $numeros = static::numerosDe($valor);
            if ($numeros) {
                $coincide = (bool) array_intersect($numeros, $op['consecutivos']);
                if ($coincide || preg_match(static::$TAGS_TXT_PEDIMENTO, $tag)) {
                    $agregar('TXT', 'Pedimento', "[{$tag}]", $valor, $coincide);
                }
            }

            // Razón social
            $coincide = $op['razon_norm'] !== '' && static::normalizarRazonSocial($valor) === $op['razon_norm'];
            if ($coincide || preg_match(static::$TAGS_TXT_RAZON_SOCIAL, $tag)) {
                $agregar('TXT', 'Razón social', "[{$tag}]", $valor, $coincide);
            }

            // RFC
            if ($op['rfc'] !== '' && strtoupper($valor) === $op['rfc']) {
                $agregar('TXT', 'RFC', "[{$tag}]", $valor, true);
            }
        }
    }

    /** Solo reporta coincidencias: el texto de un PDF no dice en qué campo está cada dato. */
    protected function revisarPdf(string $url, array $archivo, array $op, callable $agregar): void
    {
        $texto = $this->textoPdf($url);

        // Intento 1: PHP logra leer el texto del PDF (documento digital nativo)
        if (static::textoLegible($texto)) {
            $textoLimpio = trim($texto);

            $encontrados = array_intersect(static::numerosDe($textoLimpio), $op['consecutivos']);
            if ($encontrados) {
                $agregar('PDF', 'Pedimento', 'Texto del PDF', implode(', ', $encontrados), true);
            }

            $textoNorm = preg_replace('/[^A-Z0-9&]/', '', Str::upper(Str::ascii($textoLimpio)));
            if ($op['razon_norm'] !== '' && str_contains($textoNorm, $op['razon_norm'])) {
                $agregar('PDF', 'Razón social', 'Texto del PDF', $op['razon_social'], true);
            }

            if ($op['rfc'] !== '' && str_contains(Str::upper($textoLimpio), $op['rfc'])) {
                $agregar('PDF', 'RFC', 'Texto del PDF', $op['rfc'], true);
            }

            foreach (array_intersect(static::contenedoresDe($textoLimpio), $op['contenedores']) as $contenedor) {
                $agregar('PDF', 'Contenedor', 'Texto del PDF', $contenedor, true);
            }

            if (strlen($op['bl']) >= 6 && str_contains(static::compacto($textoLimpio), $op['bl'])) {
                $agregar('PDF', 'BL', 'Texto del PDF', $op['bl'], true);
            }

            return;
        }

        // Intento 2: PHP no pudo leerlo (escaneo o PDF generado como imagen) -> Gemini
        if (! $this->iaDisponible()) {
            return;
        }

        $apartadoNorm = Str::lower(Str::ascii($archivo['apartado']));
        if (in_array($apartadoNorm, static::$APARTADOS_OMITIR_IA, true)) {
            return;
        }

        if (str_contains(Str::lower($archivo['nombre']), 'glosa')) {
            return;
        }

        $this->revisarConGemini($url, 'application/pdf', 'PDF Escaneado (Gemini)', $op, $agregar);
    }

    // =====================================================================
    // Archivos sospechosos y validación del apartado
    // =====================================================================

    /**
     * Por qué un archivo parece no pertenecer a la operación o a su apartado.
     * Devuelve una lista de motivos (vacía si el archivo está bien).
     */
    protected function motivosDeSospecha(array $archivo, array $op, array $evidencias): array
    {
        $motivos = [];
        $pedimentoConfirmado = collect($evidencias)->contains(
            fn ($e) => $e['dato'] === 'Pedimento' && $e['resultado'] === static::$COINCIDE
        );

        // 1) Algún campo dentro del archivo trae otro pedimento, otro cliente u otro contenedor
        foreach ($evidencias as $e) {
            if ($e['resultado'] === static::$NO_COINCIDE) {
                $motivos[] = "{$e['dato']} distinto en {$e['campo']}: " . Str::limit($e['valor'], 50);
            }
        }

        // 2) El nombre trae un número de pedimento distinto y el contenido no confirmó el de la operación
        $enNombre = static::numerosDe(str_replace(['-', '_'], ' ', $archivo['nombre']));
        if ($enNombre && ! array_intersect($enNombre, $op['consecutivos']) && ! $pedimentoConfirmado) {
            $motivos[] = 'El nombre trae otro número de pedimento (' . implode(', ', $enNombre) . ') y no se confirmó el de la operación en el contenido';
        }

        // 3) Documento que no corresponde a un apartado de facturas
        if (in_array($archivo['tipo'], static::$APARTADOS_DE_FACTURA, true)) {
            $proveedorConfirmado = $this->buscarProveedor($archivo)['proveedor'] !== null;
            $nombre = static::nombreParaBuscar($archivo['nombre']);

            if (! $proveedorConfirmado) {
                $palabras = static::palabrasEnNombre($nombre, static::$PALABRAS_OTRO_DOCUMENTO);
                if ($palabras) {
                    $motivos[] = 'Por su nombre parece otro documento (' . implode(', ', $palabras) . '), no una factura de ' . $archivo['apartado'];
                }
            }

            $esPagoMuestra = $archivo['tipo'] === 'muestras' && preg_match(static::$PDF_PAGO_MUESTRA, $nombre);

            if (! $archivo['xml'] && $archivo['pdf'] && $archivo['tipo'] !== 'llc' && ! $esPagoMuestra && ! $proveedorConfirmado) {
                $motivos[] = 'PDF sin XML: no parece una factura (CFDI)';
            }
        }

        // 4) PAGOS DE DERECHOS: solo comprobantes de pago (verificando primero el contenido real)
        if ($archivo['tipo'] === 'pago_derecho') {
            $nombre = static::nombreParaBuscar($archivo['nombre']);
            $palabras = static::palabrasEnNombre($nombre, array_merge(static::$PALABRAS_OTRO_DOCUMENTO, static::$PALABRAS_NO_PAGO_DERECHO));

            if (! $archivo['pdf']) {
                $motivos[] = 'No es PDF: el comprobante de pago de derechos debe ser PDF';
            } else {
                $texto = $this->textoPdf($archivo['pdf']);
                $esPagoPorTexto = $texto !== null && preg_match(static::$MARCAS_PAGO_DERECHO, $texto);
                $ia = (! $esPagoPorTexto && ! static::textoLegible($texto) && $this->iaDisponible())
                    ? $this->datosGemini($archivo['pdf'], 'application/pdf')
                    : null;
                $esPagoPorIa = (bool) ($ia['es_pago_derechos'] ?? false);

                if ($esPagoPorTexto || $esPagoPorIa) {
                    // El contenido confirmó que sí es un comprobante de pago de derechos
                } elseif ($palabras) {
                    $motivos[] = 'Por su nombre parece otro documento (' . implode(', ', $palabras) . '), no un comprobante de pago de derechos';
                } elseif ($texto === null) {
                    $motivos[] = 'No se pudo descargar o abrir el PDF';
                } elseif (! static::textoLegible($texto) && ! $ia) {
                    $motivos[] = 'El PDF es una imagen (sin texto); no se pudo confirmar que sea un comprobante de pago';
                } elseif ($ia && ! $esPagoPorIa) {
                    $motivos[] = "El PDF escaneado parece ser '" . ($ia['tipo_documento'] ?? 'otro documento') . "', no un comprobante de pago de derechos";
                } else {
                    $motivos[] = 'El PDF no es un comprobante de pago de derechos (no trae "Llave de Pago")';
                }
            }
        }

        // 5) Verificar si el documento corresponde al apartado donde se subió (hasta donde tope)
        if ($motivoApartado = $this->validarApartadoCorrecto($archivo, $op, $evidencias)) {
            $motivos[] = $motivoApartado;
        }

        return $motivos;
    }

    /**
     * ¿El archivo corresponde al apartado? Se evalúa hasta donde tope:
     * proveedor (maniobras/muestras) -> BL -> nombre -> texto del PDF -> Gemini -> datos de la operación.
     * Si nada se pudo leer, no se marca error.
     */
    protected function validarApartadoCorrecto(array $archivo, array $op, array $evidencias = []): ?string
    {
        $apartado = $archivo['apartado'];
        $traza = function (string $paso) use ($apartado, $archivo) {
            $this->auditoriaTraza[] = "[{$apartado}] {$archivo['nombre']}: {$paso}";
        };

        // 1) Maniobras y muestras: lo que decide es el proveedor
        if ($catalogo = static::$PROVEEDORES_POR_TIPO[$archivo['tipo']] ?? null) {
            $busqueda = $this->buscarProveedor($archivo);

            if ($busqueda['proveedor']) {
                $traza("proveedor {$busqueda['proveedor']} ({$busqueda['fuente']})");
                return null;
            }

            if ($busqueda['leido']) {
                $tipo = $archivo['tipo'] === 'maniobras' ? 'maniobras' : 'muestras';
                return "No es de un proveedor de {$tipo} (" . implode(', ', array_keys($catalogo)) . '): no aparece en el nombre ni en el contenido';
            }
        }

        // 2) Apartados abiertos o variables
        if (in_array($apartado, static::$APARTADOS_SIN_VALIDAR_TIPO, true)) {
            $traza('apartado sin validación de tipo');
            return null;
        }

        // 3) Regla del apartado
        $regla = $this->reglaDelApartado($archivo);
        if (! $regla) {
            $traza('sin regla para este apartado');
            return null;
        }

        // 4) ZIP del pedimento (ej. ADP_6005392.ZIP)
        if ($apartado === 'PEDIMENTO' && in_array('zip', $archivo['extensiones'], true)) {
            $traza('ZIP del pedimento');
            return null;
        }

        $texto = $archivo['pdf'] ? $this->textoPdf($archivo['pdf']) : null;
        $legible = static::textoLegible($texto);

        // 4b) Revalidación / BL: el BL de la operación en el nombre o en el texto
        if (preg_match('/REVALIDACION|\bBL\b|\bBLS\b/', $apartado) && strlen($op['bl'] ?? '') >= 6
            && str_contains(static::compacto($archivo['nombre'] . ' ' . $texto), $op['bl'])) {
            $traza('BL de la operación');
            return null;
        }

        // 5) Nombre del archivo
        $nombre = trim(static::nombreParaBuscar($archivo['nombre']));
        if (preg_match($regla['nombre_ok'], $nombre)) {
            $traza("nombre \"{$nombre}\"");
            return null;
        }

        // 6) Texto del PDF
        if ($legible && preg_match($regla['texto_ok'], $texto)) {
            $traza('texto del PDF');
            return null;
        }

        // 7) Gemini: solo escaneados e imágenes
        $ia = $this->datosIaDelArchivo($archivo);
        $tipoDetectado = $ia['tipo_documento'] ?? null;

        if ($tipoDetectado && $tipoDetectado !== 'Otro') {
            $traza("Gemini: {$tipoDetectado}");

            return in_array($tipoDetectado, $regla['ia_ok'], true)
                ? null
                : "El documento parece ser '{$tipoDetectado}', no corresponde al apartado {$apartado}";
        }

        // 8) Sin indicios del apartado: si trae datos de la operación, se acepta
        $datosOperacion = collect($evidencias)
            ->where('resultado', static::$COINCIDE)
            ->whereIn('dato', ['Pedimento', 'RFC', 'Razón social', 'Contenedor', 'BL'])
            ->pluck('dato')
            ->unique()
            ->values()
            ->all();

        if ($datosOperacion) {
            $traza('sin indicios del apartado, pero trae datos de la operación: ' . implode(', ', $datosOperacion));
            return null;
        }

        // 9) Ni indicios del apartado ni datos de la operación
        if ($legible || $ia) {
            $traza("sin indicios ni datos de la operación (nombre revisado: \"{$nombre}\")");
            return "No se encontró ningún indicio de que sea un documento de {$apartado} ni datos de la operación (pedimento, RFC o razón social)";
        }

        $traza('no se pudo leer');
        return null;
    }

    /**
     * Regla del apartado aunque el nombre no sea idéntico a la llave
     * (ej. "FACTURA MANIOBRAS EN ALMACEN FISCALIZADO" -> MANIOBRAS).
     */
    protected function reglaDelApartado(array $archivo): ?array
    {
        $apartado = $archivo['apartado'];

        if (isset(static::$REGLAS_APARTADO[$apartado])) {
            return static::$REGLAS_APARTADO[$apartado];
        }

        $porTipo = ['maniobras' => 'MANIOBRAS', 'muestras' => 'FACTURA MUESTRA'];
        if (isset($porTipo[$archivo['tipo']])) {
            return static::$REGLAS_APARTADO[$porTipo[$archivo['tipo']]];
        }

        // La llave más larga contenida en el nombre del apartado
        $llaves = array_keys(static::$REGLAS_APARTADO);
        usort($llaves, fn ($a, $b) => strlen($b) - strlen($a));

        foreach ($llaves as $llave) {
            if (str_contains($apartado, $llave)) {
                return static::$REGLAS_APARTADO[$llave];
            }
        }

        return null;
    }

    // =====================================================================
    // Proveedores autorizados (maniobras y muestras)
    // =====================================================================

    /**
     * Busca, hasta donde tope, un proveedor autorizado para el apartado:
     * nombre del archivo -> XML (Emisor) -> texto del PDF -> Gemini (escaneados e imágenes).
     *
     * Devuelve ['proveedor' => ?string, 'fuente' => ?string, 'leido' => bool]
     * 'leido' indica si se pudo revisar el contenido (para no marcar error en lo que no se pudo leer).
     */
    protected function buscarProveedor(array $archivo): array
    {
        static $cache = [];

        $llave = $archivo['apartado'] . '|' . $archivo['nombre'] . '|' . ($archivo['pdf'] ?? $archivo['xml'] ?? $archivo['otro']);
        if (isset($cache[$llave])) {
            return $cache[$llave];
        }

        $resultado = function (?string $p, ?string $fuente, bool $leido) use (&$cache, $llave) {
            return $cache[$llave] = ['proveedor' => $p, 'fuente' => $fuente, 'leido' => $leido];
        };

        if (! isset(static::$PROVEEDORES_POR_TIPO[$archivo['tipo']])) {
            return $resultado(null, null, false);
        }

        // 1) Nombre del archivo (ej. "SAF010702U54_GS072673", "PAGO-MUESTRA-GISENA")
        if ($p = $this->proveedorDe($archivo['tipo'], $archivo['nombre'])) {
            return $resultado($p, 'Nombre del archivo', true);
        }

        $leido = false;

        // 2) XML: nombre y RFC del Emisor
        if ($archivo['xml'] && ($xml = $this->descargarArchivo($archivo['xml']))
            && preg_match('/<(?:\w+:)?Emisor\b[^>]*>/s', $xml, $emisor)) {
            $leido = true;
            preg_match('/\sNombre=["\']([^"\']+)["\']/', $emisor[0], $n);
            preg_match('/\sRfc=["\']([^"\']+)["\']/', $emisor[0], $r);
            $datosEmisor = html_entity_decode(($n[1] ?? '') . ' ' . ($r[1] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');

            if ($p = $this->proveedorDe($archivo['tipo'], $datosEmisor)) {
                return $resultado($p, 'XML (Emisor)', true);
            }
        }

        // 3) Texto del PDF (si PHP lo puede leer)
        $texto = $archivo['pdf'] ? $this->textoPdf($archivo['pdf']) : null;

        if (static::textoLegible($texto)) {
            $leido = true;
            if ($p = $this->proveedorDe($archivo['tipo'], $texto)) {
                return $resultado($p, 'Texto del PDF', true);
            }
        } elseif ($ia = $this->datosIaDelArchivo($archivo)) {
            // 4) Escaneado o imagen: lo que leyó Gemini
            $leido = true;
            $leidoPorIa = implode(' ', array_merge($ia['razones_sociales'] ?? [], $ia['rfcs'] ?? []));

            if ($p = $this->proveedorDe($archivo['tipo'], $leidoPorIa)) {
                return $resultado($p, 'IA (Gemini)', true);
            }
        }

        return $resultado(null, null, $leido);
    }

    /** Proveedor del catálogo que aparece en un texto, por nombre o por RFC. */
    protected function proveedorDe(string $tipo, ?string $texto): ?string
    {
        $catalogo = static::$PROVEEDORES_POR_TIPO[$tipo] ?? [];
        if (! $catalogo || trim((string) $texto) === '') {
            return null;
        }

        $norm = ' ' . preg_replace('/\s+/', ' ', str_replace(['.', ',', '-', '_', '/'], ' ', Str::upper(Str::ascii((string) $texto)))) . ' ';
        $compacto = str_replace(' ', '', $norm);

        foreach ($catalogo as $nombre => $proveedor) {
            if (preg_match($proveedor['nombre'], $norm)) {
                return $nombre;
            }
            foreach ($proveedor['rfc'] as $rfc) {
                if (str_contains($compacto, $rfc)) {
                    return $nombre;
                }
            }
        }

        return null;
    }

    // =====================================================================
    // IA (Gemini): solo para PDF escaneados e imágenes
    // =====================================================================

    protected function iaDisponible(): bool
    {
        return ! ($this->auditoriaOpciones['sin_ia'] ?? false) && filled(config('services.gemini.api_key'));
    }

    /** Lo que Gemini leyó del archivo (PDF escaneado o imagen), o null si no aplica / no está disponible. */
    protected function datosIaDelArchivo(array $archivo): ?array
    {
        if (! $this->iaDisponible()) {
            return null;
        }

        if ($archivo['pdf']) {
            // Solo PDF escaneados: si PHP puede leer el texto, no se usa la IA
            return static::textoLegible($this->textoPdf($archivo['pdf']))
                ? null
                : $this->datosGemini($archivo['pdf'], 'application/pdf');
        }

        if ($archivo['otro'] && ($mime = $this->mimeImagen($archivo['otro']))) {
            return $this->datosGemini($archivo['otro'], $mime);
        }

        return null;
    }

    protected function revisarConGemini(string $url, string $mimeType, string $formato, array $op, callable $agregar): void
    {
        $datos = $this->datosGemini($url, $mimeType);
        if (! $datos) {
            return;
        }

        $tipoDoc = $datos['tipo_documento'] ?? 'Documento';

        // 1) Pedimentos detectados (coincidencia o discrepancia)
        foreach ($datos['pedimentos'] ?? [] as $pedDetectado) {
            $consecutivos = static::consecutivosDe((string) $pedDetectado);
            if (empty($consecutivos)) {
                continue;
            }

            $coincide = (bool) array_intersect($consecutivos, $op['consecutivos']);
            $agregar($formato, 'Pedimento', "IA ({$tipoDoc})", (string) $pedDetectado, $coincide);
        }

        // 2) RFCs detectados (se reporta cuando coincide con el cliente)
        if ($op['rfc'] !== '') {
            foreach ($datos['rfcs'] ?? [] as $rfcDetectado) {
                $rfcNorm = strtoupper(trim((string) $rfcDetectado));
                if ($rfcNorm === $op['rfc']) {
                    $agregar($formato, 'RFC', "IA ({$tipoDoc})", $rfcNorm, true);
                }
            }
        }

        // 3) Razones sociales detectadas (coincide si alguna corresponde al cliente)
        if ($op['razon_norm'] !== '') {
            foreach ($datos['razones_sociales'] ?? [] as $razonDetectada) {
                $razonTexto = trim((string) $razonDetectada);
                $norm = static::normalizarRazonSocial($razonTexto);

                if ($norm !== '' && ($norm === $op['razon_norm'] || str_contains($norm, $op['razon_norm']))) {
                    $agregar($formato, 'Razón social', "IA ({$tipoDoc})", $razonTexto, true);
                }
            }
        }
    }

    protected function datosGemini(string $url, string $mimeType): ?array
    {
        static $cache = [];

        if (array_key_exists($url, $cache)) {
            return $cache[$url];
        }

        $binario = $this->descargarArchivo($url);
        if (! $binario) {
            return $cache[$url] = null;
        }

        return $cache[$url] = app(\App\Services\GeminiAuditorService::class)
            ->extraerDatosDocumento($binario, $mimeType);
    }

    protected function mimeImagen(string $url): ?string
    {
        return match (strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            default       => null,
        };
    }

    // =====================================================================
    // Archivos del expediente
    // =====================================================================

    /** Archivos de la operación y, si tiene, de su operación padre. */
    protected function archivosDelExpediente(): array
    {
        $archivos = $this->obtenerArchivosExpediente($this->getKey());

        if ($parent = $this->getAttribute('parent')) {
            try {
                $archivos = array_merge($archivos, $this->obtenerArchivosExpediente($parent));
            } catch (Throwable $e) {
                Log::warning("Auditoría expediente: no se pudieron leer los archivos del padre #{$parent}: " . $e->getMessage());
            }
        }

        return $archivos;
    }

    protected function obtenerArchivosExpediente(int|string $id): array
    {
        $ruta = '/v3/operaciones/' . static::segmentoApiExpediente() . "/{$id}/get-files-momentaneo";
        $response = $this->httpIntactics()->get($ruta);

        if ($response->failed()) {
            throw new RuntimeException("HTTP {$response->status()} en {$ruta}");
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /** Junta el PDF y el XML que tienen el mismo nombre dentro del mismo apartado. */
    protected function agruparArchivosExpediente(array $archivos): array
    {
        $grupos = [];

        foreach ($archivos as $archivo) {
            $nombre = (string) ($archivo['name'] ?? '');
            $url = data_get($archivo, 'url.normal');

            if ($nombre === '' || ! $url) {
                continue;
            }

            $base = pathinfo($nombre, PATHINFO_FILENAME);
            $extension = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            $pivot = (string) data_get($archivo, 'pivot.type', '');

            // Mismo nombre en apartados distintos = archivos distintos
            $llave = $pivot . '|' . $base;

            $grupos[$llave] ??= [
                'nombre' => $base,
                'apartado' => $this->nombreApartado($pivot),
                'tipo' => $this->tipoArchivo($pivot),
                'extensiones' => [],
                'xml' => null,
                'pdf' => null,
                'otro' => null,
            ];

            $grupos[$llave]['extensiones'][] = $extension;

            match ($extension) {
                'xml' => $grupos[$llave]['xml'] = $url,
                'pdf' => $grupos[$llave]['pdf'] = $url,
                default => $grupos[$llave]['otro'] = $url,
            };
        }

        return array_values($grupos);
    }

    /** Nombre del apartado tal como se ve en el expediente: "FACTURA-MUESTRA" -> "FACTURA MUESTRA". */
    protected function nombreApartado(string $pivot): string
    {
        $nombre = trim(preg_replace('/\s+/', ' ', str_replace(['-', '_'], ' ', $pivot)));

        return $nombre !== '' ? Str::upper($nombre) : 'SIN APARTADO';
    }

    protected function esApartadoInterno(string $apartado): bool
    {
        return in_array(Str::upper(Str::ascii($apartado)), static::$APARTADOS_INTERNOS, true);
    }

    /** Mismas reglas de pivot.type que construirIndiceFacturasParaMapeo(). */
    protected function tipoArchivo(string $pivot): string
    {
        $t = strtolower(str_replace([' ', '-', '_'], '', $pivot));

        return match (true) {
            $t === 'honorariosllc' || str_contains($t, 'llc') => 'llc',
            $t === 'honorariossc' || $t === 'sc' || str_contains($t, 'honorario')
                || str_contains($t, 'facturasc') || str_contains($t, 'cuentadegastos') || str_contains($t, 'cuentagastos') => 'sc',
            str_contains($t, 'transportactics') || str_contains($t, 'flete') => 'flete',
            str_contains($t, 'pagosdederecho') => 'pago_derecho',
            str_contains($t, 'muestra') || str_contains($t, 'mensajeria') => 'muestras',
            str_contains($t, 'maniobra') && ! str_contains($t, 'solicitud') => 'maniobras',
            $t === 'facturacomercial' => 'factura comercial',
            default => $pivot !== '' ? strtolower($pivot) : 'sin tipo',
        };
    }

    protected function rutaTxt(array $archivo): ?string
    {
        $nombre = rawurlencode($archivo['nombre']);

        return match ($archivo['tipo']) {
            'sc', 'flete' => $this->baseUrlIntactics() . "/v2/uploads/{$nombre}.txt",
            'llc' => $this->baseUrlIntactics() . "/v2/uploads/llc-{$nombre}.txt",
            default => null,
        };
    }

    // =====================================================================
    // HTTP
    // =====================================================================

    protected function baseUrlIntactics(): string
    {
        return rtrim(config('services.intactics.base_url') ?: 'https://sistema.intactics.com', '/');
    }

    protected function httpIntactics(): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrlIntactics())
            ->withoutVerifying()
            ->timeout(20)
            ->retry(2, 500, throw: false);

        if ($token = config('services.intactics.token')) {
            $request->withToken($token);
        }

        return $request;
    }

    /** Texto de un PDF (una vez por corrida). null si no se pudo descargar o abrir. */
    protected function textoPdf(string $url): ?string
    {
        static $cache = [];

        if (array_key_exists($url, $cache)) {
            return $cache[$url];
        }

        $contenido = $this->descargarArchivo($url);
        if (! $contenido) {
            return $cache[$url] = null;
        }

        try {
            $config = new PdfConfig();
            $config->setRetainImageContent(false);

            return $cache[$url] = (string) (new PdfParser([], $config))->parseContent($contenido)->getText();
        } catch (Throwable $e) {
            Log::warning("Auditoría expediente: no se pudo leer el PDF {$url}: " . $e->getMessage());
            return $cache[$url] = null;
        }
    }

    /** Descarga un archivo con respaldo en DigitalOcean (una vez por corrida). */
    protected function descargarArchivo(string $url): ?string
    {
        static $cache = [];

        if (array_key_exists($url, $cache)) {
            return $cache[$url];
        }

        $candidatas = [$url, static::$CDN_RESPALDO . basename((string) parse_url($url, PHP_URL_PATH))];

        foreach ($candidatas as $candidata) {
            try {
                $resp = Http::withoutVerifying()->timeout(20)->get($candidata);
                if ($resp->successful() && trim($resp->body()) !== '') {
                    return $cache[$url] = $resp->body();
                }
            } catch (Throwable $e) {
                // siguiente candidata
            }
        }

        return $cache[$url] = null;
    }

    // =====================================================================
    // Utilidades de normalización (sin estado)
    // =====================================================================

    /** En CFDI 4.0 el nombre va sin régimen societario, por eso se quita de los dos lados. */
    protected static function normalizarRazonSocial(?string $valor): string
    {
        $t = Str::upper(Str::ascii(html_entity_decode((string) $valor)));
        $t = preg_replace('/[.,]/', '', $t);
        $t = trim(preg_replace('/\s+/', ' ', $t));
        $t = preg_replace('/\s+(SAPI|SAB|SA|S DE RL|SRL|SPR DE RL|SPR DE RI|SC|AC|S EN C)(\s+DE\s+CV)?$/', '', $t);

        return preg_replace('/[^A-Z0-9&]/', '', $t);
    }

    /** Consecutivos de 7 dígitos en un num_pedimiento o un NumeroPedimento del XML. */
    protected static function consecutivosDe(?string $texto): array
    {
        $texto = static::quitarContenedores((string) $texto);
        preg_match_all('/(?<!\d)[4-7]\d{6}(?!\d)/', $texto, $m);
        $encontrados = $m[0] ?? [];

        // Pedimento completo con o sin espacios: "26  47  3456  6001234" o "264734566001234"
        $sinEspacios = preg_replace('/[\s\-]+/', '', $texto);
        preg_match_all('/(?<!\d)\d{15}(?!\d)/', $sinEspacios, $completos);
        foreach ($completos[0] ?? [] as $c) {
            $encontrados[] = substr($c, -7);
        }

        return array_values(array_unique($encontrados));
    }

    /** Posibles pedimentos dentro de un texto libre, ignorando importes (6001234.00) y contenedores. */
    protected static function numerosDe(string $texto): array
    {
        preg_match_all('/(?<![\d.])[4-7]\d{6}(?![\d.])/', static::quitarContenedores($texto), $m);

        return array_values(array_unique($m[0] ?? []));
    }

    /**
     * Año del pedimento según su propio número: "26 16 3711 6005292" -> 2026.
     * Si el registro trae varios pedimentos (ej. original y R1), toma el más reciente.
     * null si solo trae el consecutivo de 7 dígitos.
     */
    protected static function anioDelPedimento(?string $num): ?int
    {
        $sinEspacios = preg_replace('/[\s\-]+/', '', static::quitarContenedores((string) $num));
        preg_match_all('/(?<!\d)\d{15}(?!\d)/', $sinEspacios, $m);

        $anios = array_map(fn ($c) => 2000 + (int) substr($c, 0, 2), $m[0] ?? []);

        // Un año en el futuro indica un número mal capturado: se ignora
        $anios = array_filter($anios, fn ($a) => $a <= (int) now()->year + 1);

        return $anios ? max($anios) : null;
    }

    protected static function quitarContenedores(string $texto): string
    {
        return preg_replace(static::$PATRON_CONTENEDOR, ' ', $texto);
    }

    /** Contenedores normalizados ("CSNU5865579") que aparecen en un texto. */
    protected static function contenedoresDe(?string $texto): array
    {
        preg_match_all(static::$PATRON_CONTENEDOR, (string) $texto, $m);

        return array_values(array_unique(array_map(
            fn ($c) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)),
            $m[0] ?? []
        )));
    }

    /** Solo letras y números en mayúsculas, para buscar un BL dentro de un nombre o texto. */
    protected static function compacto(?string $texto): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $texto));
    }

    protected static function textoLegible(?string $texto): bool
    {
        return $texto !== null && mb_strlen(trim($texto)) >= 40;
    }

    /** " FACTURA COMERCIAL M09601 " (mayúsculas, sin acentos ni guiones) para buscar palabras completas. */
    protected static function nombreParaBuscar(string $nombre): string
    {
        return ' ' . preg_replace('/\s+/', ' ', Str::upper(Str::ascii(str_replace(['-', '_', '.'], ' ', $nombre)))) . ' ';
    }

    protected static function palabrasEnNombre(string $nombre, array $palabras): array
    {
        return array_values(array_filter(array_unique($palabras), fn ($p) => str_contains($nombre, " {$p} ")));
    }

    protected static function soloDigitos(?string $valor): string
    {
        return preg_replace('/\D/', '', (string) $valor);
    }

    protected static function unaLinea(?string $valor): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) $valor));
    }
}