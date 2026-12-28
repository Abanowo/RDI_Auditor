<?php

namespace App\Models;

use App\Traits\AuditaExpediente;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Importacion extends Model
{
    use HasFactory, AuditaExpediente;

    protected $table = 'operaciones_importacion';
    protected $primaryKey = 'id_importacion';

    /** Detalle de la última lectura de la hoja (no se guarda en BD) */
    protected array $diagnosticoHoja = [];

    /** Detalle de la detección de pestañas */
    protected array $diagnosticoPestanas = [];

    /** Operaciones de la hoja ya leídas en esta petición (evita descargarla dos veces) */
    protected ?array $operacionesHojaMemo = null;

    /** Desglose de servicios complementarios ya calculado en esta petición */
    protected ?array $desgloseComplementariosMemo = null;

    const URL_PREFACTURAS = 'https://sistema.intactics.com/v3/operaciones/%s/%s/prefacturas-momentaneo';
    /** Rutas para descargar una pestaña como CSV; se intentan en este orden */
    const URLS_HOJA_CSV = [
        'export' => 'https://docs.google.com/spreadsheets/d/%s/export?format=csv',
        'gviz'   => 'https://docs.google.com/spreadsheets/d/%s/gviz/tq?tqx=out:csv&headers=1',
    ];

    /** Páginas de donde se detectan las pestañas (nombre y gid) de la hoja */
    const URLS_HOJA_PESTANAS = [
        'htmlview' => 'https://docs.google.com/spreadsheets/d/%s/htmlview',
        'edit'     => 'https://docs.google.com/spreadsheets/d/%s/edit',
    ];

    const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
    const TIPO_API        = 'importaciones';

    /**
     * ID de la hoja de pagos a naviera por ambiente.
     * Las pestañas (gid) se detectan solas; solo se leen las que tienen
     * el encabezado Pedimento / Contenedor / Moneda.
     */
    const HOJA_NAVIERA = [
        'production'  => '18-5okzV-vw35V0Ugjn5KjNcWgHyZ9Qfc6pf5w4VU-2I',
        'development' => '1zHUYpViLZyu_KPkNCUEx37WjoK0lVt7F0bC1B9Jo8s0',
    ];

    /** IVA en los montos de la nota, por tipo de servicio */
    const COMPLEMENTARIOS_CON_IVA = false;
    const EXTRAORDINARIOS_CON_IVA = false;

    /** Códigos de concepto que se consideran servicios extraordinarios */
    const CODIGOS_EXTRAORDINARIOS = ['ZLO310'];

    /** Valores de la columna "Moneda" que se consideran dólares */
    const MONEDAS_USD = ['USD', 'US', 'DLLS', 'DLS', 'DOLARES', 'DÓLARES'];

    /**
     * Conceptos de naviera que se toman en cuenta (columna "Pago de").
     * Se compara por raíz, sin acentos ni mayúsculas, para cubrir variantes:
     * "Garantias", "Flete"/"Fletes", "Locales"/"Pagos Locales", "Daños"/"Danos", etc.
     */
    const CONCEPTOS_NAVIERA = [
        'garantia' => 'Garantías',
        'demora'   => 'Demoras',
        'flete'    => 'Fletes',
        'local'    => 'Locales',
        'dano'     => 'Daños',
    ];

    public function pedimento()
    {
        return $this->belongsTo(Pedimento::class, 'id_pedimiento');
    }

    public function cliente()
    {
        return $this->belongsTo(Empresas::class, 'id_cliente');
    }

    public function auditorias()
    {
        return $this->morphMany(Auditoria::class, 'operacion', 'operation_type', 'operacion_id');
    }

    /**
     * Obtiene solo la auditoría más reciente para cada tipo de documento
     * asociada a ESTA importación específica.
     */
    public function auditoriasRecientes()
    {
        $maxAuditsSubquery = DB::table('auditorias')
            ->select(
                'tipo_documento',
                DB::raw('MAX(updated_at) as max_updated_at')
            )
            ->where('operacion_id', $this->id_importacion)
            ->where('operation_type', self::class)
            ->groupBy('tipo_documento');

        return $this->morphMany(Auditoria::class, 'operacion', 'operation_type', 'operacion_id')
            ->joinSub($maxAuditsSubquery, 'max_audits', function ($join) {
                $join->on('auditorias.tipo_documento', '=', 'max_audits.tipo_documento')
                     ->on('auditorias.updated_at', '=', 'max_audits.max_updated_at');
            });
    }

    public function auditoriasTotalSC()
    {
        return $this->morphOne(AuditoriaTotalSC::class, 'operacion', 'operation_type', 'operacion_id');
    }

    public function getSucursal()
    {
        return $this->belongsTo(Sucursales::class, "sucursal");
    }

    /* ==========================================================
     |  PREFACTURAS (API Intactics)
     * ========================================================== */

    public function llaveOperacion(): string
    {
        return self::TIPO_API . '-' . $this->id_importacion;
    }

    public function urlPrefacturas(): string
    {
        return sprintf(self::URL_PREFACTURAS, self::TIPO_API, $this->id_importacion);
    }

    /**
     * Splits de la prefactura desde la API.
     * [0] = importadora, [1] = comercializadora.
     */
    public function prefacturas(bool $refrescar = false): array
    {
        $cacheKey = 'prefacturas:' . $this->llaveOperacion();

        if (! $refrescar && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $request = Http::acceptJson()->timeout(15);

            if ($token = config('services.intactics.token')) {
                $request = $request->withToken($token);
            }

            $response = $request->get($this->urlPrefacturas());
        } catch (\Throwable $e) {
            Log::warning('Error al consultar prefacturas', [
                'operacion' => $this->llaveOperacion(),
                'error'     => $e->getMessage(),
            ]);
            return [];
        }

        if ($response->failed()) {
            Log::warning('Respuesta fallida de prefacturas', [
                'operacion' => $this->llaveOperacion(),
                'status'    => $response->status(),
            ]);
            return [];
        }

        $data   = $response->json();
        $splits = (is_array($data) && isset($data['data']) && is_array($data['data'])) ? $data['data'] : $data;
        $splits = is_array($splits) ? array_values($splits) : [];

        Cache::put($cacheKey, $splits, now()->addMinutes(5));

        return $splits;
    }

    /* ==========================================================
     |  PAGOS NAVIERA (Google Sheet)
     * ========================================================== */

    /**
     * Bloque de la operación encontrado en la hoja de naviera:
     * ['cliente', 'pedimento', 'contenedor', 'bl', 'pagos' => [[fecha, concepto, monto, moneda], ...]]
     * Se busca por contenedor y pedimento (últimos 7 dígitos).
     */
    public function operacionHojaNaviera(?array $datos = null, bool $refrescar = false): ?array
    {
        if ($datos === null) {
            $splits = $this->prefacturas();
            $datos  = $this->datosOperacion($splits[0] ?? $splits[1] ?? null);
            $datos['pedimento'] = $datos['pedimento'] ?? data_get($splits, '0.encabezado.pedimento');
        }

        $contenedor = $this->normalizarContenedor($datos['contenedor'] ?? '');
        $pedimento  = $this->pedimentoCorto($datos['pedimento'] ?? '');

        if ($contenedor === '' && $pedimento === '') {
            return null;
        }

        $operaciones = $this->operacionesHojaNaviera($refrescar);

        // 1. Coincidencia estricta: contenedor y pedimento (cuando ambos existen)
        foreach ($operaciones as $op) {
            $comparoContenedor = $contenedor !== '' && $op['contenedor_norm'] !== '';
            $comparoPedimento  = $pedimento !== '' && $op['pedimento_corto'] !== '';

            if (! $comparoContenedor && ! $comparoPedimento) {
                continue;
            }
            if ($comparoContenedor && ! Str::contains($op['contenedor_norm'], $contenedor)) {
                continue;
            }
            if ($comparoPedimento && $op['pedimento_corto'] !== $pedimento) {
                continue;
            }

            return $op + ['coincidencia' => 'contenedor_y_pedimento'];
        }

        // 2. Respaldo: solo contenedor, la ocurrencia más reciente (más abajo en la hoja)
        if ($contenedor !== '') {
            foreach (array_reverse($operaciones) as $op) {
                if ($op['contenedor_norm'] !== '' && Str::contains($op['contenedor_norm'], $contenedor)) {
                    return $op + ['coincidencia' => 'solo_contenedor'];
                }
            }
        }

        return null;
    }

    /**
     * Diagnóstico de la lectura de la hoja (para el endpoint /pagos-naviera).
     */
    public function diagnosticoHojaNaviera(): array
    {
        $splits = $this->prefacturas(true);
        $datos  = $this->datosOperacion($splits[0] ?? $splits[1] ?? null);
        $datos['pedimento'] = $datos['pedimento'] ?? data_get($splits, '0.encabezado.pedimento');

        $this->diagnosticoHoja = [];
        $hoja = $this->operacionHojaNaviera($datos, true);

        // Operaciones de la hoja con el mismo contenedor o pedimento (para revisar el cruce)
        $contenedor = $this->normalizarContenedor($datos['contenedor'] ?? '');
        $pedimento  = $this->pedimentoCorto($datos['pedimento'] ?? '');
        $parecidas  = array_values(array_filter(
            $this->operacionesHojaNaviera(),
            fn ($op) => ($contenedor !== '' && Str::contains($op['contenedor_norm'], $contenedor))
                     || ($pedimento !== '' && $op['pedimento_corto'] === $pedimento)
        ));

        return [
            'busqueda' => [
                'contenedor'      => $datos['contenedor'] ?? null,
                'pedimento'       => $datos['pedimento'] ?? null,
                'contenedor_norm' => $contenedor,
                'pedimento_corto' => $pedimento,
            ],
            'hoja' => [
                'ambiente'       => app()->environment(),
                'spreadsheet_id'     => $this->hojaNaviera(),
                'deteccion_pestanas' => $this->diagnosticoPestanas,
                'pestanas'           => $this->diagnosticoHoja,
            ],
            'encontrada'   => (bool) $hoja,
            'operacion'    => $hoja,
            'pagos_usd'    => $this->pagosNavieraUsd($hoja),
            'coincidencias_parciales' => array_slice($parecidas, 0, 5),
        ];
    }

    /**
     * Pagos en dólares de la operación en la hoja de naviera,
     * solo de los conceptos en CONCEPTOS_NAVIERA.
     * El concepto se devuelve con su nombre estándar (Garantías, Demoras, ...).
     */
    public function pagosNavieraUsd(?array $operacionHoja = null): array
    {
        $operacionHoja = $operacionHoja ?? $this->operacionHojaNaviera();

        $pagos = [];

        foreach ($operacionHoja['pagos'] ?? [] as $p) {
            if (! in_array($p['moneda'], self::MONEDAS_USD, true)) {
                continue;
            }

            $concepto = $this->conceptoNaviera($p['concepto']);
            if ($concepto === null) {
                continue;
            }

            $pagos[] = array_merge($p, [
                'concepto_hoja' => $p['concepto'],
                'concepto'      => $concepto,
            ]);
        }

        return $pagos;
    }

    /**
     * Devuelve el nombre estándar del concepto o null si no se toma en cuenta.
     */
    protected function conceptoNaviera(?string $concepto): ?string
    {
        $normalizado = Str::of((string) $concepto)->lower()->ascii()->toString();

        foreach (self::CONCEPTOS_NAVIERA as $raiz => $nombre) {
            if (Str::contains($normalizado, $raiz)) {
                return $nombre;
            }
        }

        return null;
    }

    /**
     * Lee todas las pestañas de la hoja que tengan el encabezado esperado
     * y devuelve sus operaciones agrupadas.
     */
    protected function operacionesHojaNaviera(bool $refrescar = false): array
    {
        if (! $refrescar && $this->operacionesHojaMemo !== null) {
            return $this->operacionesHojaMemo;
        }

        $id = $this->hojaNaviera();

        $pestanas = $this->pestanasHojaNaviera($id, $refrescar);

        // Si no se pudieron detectar, se lee la primera pestaña de la hoja
        if (empty($pestanas)) {
            $pestanas = [['gid' => null, 'nombre' => '(primera pestaña)']];
        }

        $operaciones = [];
        foreach ($pestanas as $pestana) {
            foreach ($this->leerPestanaNaviera($id, $pestana['gid'], $pestana['nombre'], $refrescar) as $op) {
                $operaciones[] = $op + ['pestana' => $pestana['nombre'] ?? $pestana['gid']];
            }
        }

        return $this->operacionesHojaMemo = $operaciones;
    }

    /** ID de la hoja según el ambiente. */
    public function hojaNaviera(): string
    {
        return app()->environment('production')
            ? self::HOJA_NAVIERA['production']
            : self::HOJA_NAVIERA['development'];
    }

    /**
     * Detecta las pestañas de la hoja: [['gid' => '123', 'nombre' => 'ZLO'], ...]
     * Se guarda en caché 1 hora.
     */
    protected function pestanasHojaNaviera(string $id, bool $refrescar = false): array
    {
        $cacheKey = "hoja_naviera_pestanas:{$id}";

        if (! $refrescar && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $this->diagnosticoPestanas = [];
        $pestanas = [];

        foreach (self::URLS_HOJA_PESTANAS as $metodo => $plantilla) {
            $intento = ['metodo' => $metodo, 'url' => sprintf($plantilla, $id)];

            try {
                $response = Http::timeout(30)
                    ->withHeaders(['User-Agent' => self::USER_AGENT])
                    ->get($intento['url']);
            } catch (\Throwable $e) {
                $intento['error']            = $e->getMessage();
                $this->diagnosticoPestanas[] = $intento;
                continue;
            }

            $intento['status'] = $response->status();

            if ($response->successful()) {
                $pestanas = $this->extraerPestanas($response->body());
            }

            $intento['pestanas_detectadas'] = count($pestanas);
            $this->diagnosticoPestanas[]    = $intento;

            if (! empty($pestanas)) {
                break;
            }
        }

        if (! empty($pestanas)) {
            Cache::put($cacheKey, $pestanas, now()->addHour());
        } else {
            Log::warning('No se detectaron pestañas en la hoja de naviera', $this->diagnosticoPestanas);
        }

        return $pestanas;
    }

    /**
     * Saca nombre y gid de las pestañas del HTML de Google Sheets.
     */
    protected function extraerPestanas(string $html): array
    {
        $encontradas = [];

        // htmlview: items.push({name: "ZLO", pageUrl: "...", gid: "123", ...})
        if (preg_match_all('/name:\s*"((?:[^"\\\\]|\\\\.)*)"[^}]*?gid:\s*"(\d+)"/s', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $encontradas[(string) $x[2]] = stripcslashes($x[1]);
            }
        }

        // Respaldo genérico: cualquier gid que aparezca en la página
        if (empty($encontradas) && preg_match_all('/(?:[?&#]gid=|\\\\?"gid\\\\?"\s*:\s*\\\\?"?)(\d+)/', $html, $m)) {
            foreach (array_unique($m[1]) as $gid) {
                $encontradas[(string) $gid] = null;
            }
        }

        $pestanas = [];
        foreach ($encontradas as $gid => $nombre) {
            $pestanas[] = ['gid' => (string) $gid, 'nombre' => $nombre];
        }

        return $pestanas;
    }

    protected function leerPestanaNaviera(string $id, ?string $gid, ?string $nombre, bool $refrescar): array
    {
        $cacheKey = "hoja_naviera:{$id}:" . ($gid ?? 'primera');

        if (! $refrescar && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $info = ['pestana' => $nombre, 'gid' => $gid, 'intentos' => []];
        $csv  = null;

        foreach (self::URLS_HOJA_CSV as $metodo => $plantilla) {
            $url     = sprintf($plantilla, $id) . ($gid !== null ? '&gid=' . $gid : '');
            $intento = ['metodo' => $metodo, 'url' => $url];

            try {
                $response = Http::timeout(60)
                    ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'text/csv,*/*'])
                    ->get($url);
            } catch (\Throwable $e) {
                $intento['error']   = $e->getMessage();
                $info['intentos'][] = $intento;
                continue;
            }

            $intento['status']       = $response->status();
            $intento['content_type'] = (string) $response->header('Content-Type');
            $intento['bytes']        = strlen($response->body());

            $esHtml = Str::contains($intento['content_type'], 'text/html')
                   || Str::startsWith(ltrim($response->body()), ['<!DOCTYPE', '<html']);

            if ($response->successful() && ! $esHtml) {
                $intento['ok']      = true;
                $info['intentos'][] = $intento;
                $csv                = $response->body();
                break;
            }

            // Título de la página de error de Google, para saber qué pasó
            if (preg_match('/<title>(.*?)<\/title>/is', $response->body(), $m)) {
                $intento['titulo_respuesta'] = trim(html_entity_decode(strip_tags($m[1])));
            }
            $info['intentos'][] = $intento;
        }

        if ($csv === null) {
            $info['error'] = 'No se pudo descargar la pestaña como CSV. Revisa que la hoja tenga acceso '
                           . '"Cualquier persona con el enlace puede ver" y que no esté desactivada la descarga para lectores.';
            $this->diagnosticoHoja[] = $info;
            Log::warning('Pestaña de naviera no accesible como CSV', $info);
            return [];
        }

        $filas               = $this->parsearCsv($csv);
        $info['filas']       = count($filas);
        $operaciones         = $this->agruparOperacionesHoja($filas, $info);
        $info['operaciones'] = count($operaciones);

        // Las pestañas sin el encabezado esperado se ignoran
        if (empty($operaciones) && isset($info['error'])) {
            $info['ignorada'] = true;
        }

        $this->diagnosticoHoja[] = $info;

        // Se cachea toda descarga exitosa (incluidas las pestañas ignoradas)
        Cache::put($cacheKey, $operaciones, now()->addMinutes(10));

        return $operaciones;
    }

    protected function parsearCsv(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);

        $filas = [];
        while (($fila = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $filas[] = $fila;
        }
        fclose($handle);

        return $filas;
    }

    /**
     * Ubica el encabezado por nombre de columna y agrupa las filas:
     * una fila con pedimento o contenedor abre una operación,
     * las siguientes son sus pagos y una fila vacía la cierra.
     */
    protected function agruparOperacionesHoja(array $filas, array &$info = []): array
    {
        $buscadores = [
            'fecha'      => fn ($c) => Str::contains($c, 'fecha'),
            'cliente'    => fn ($c) => Str::contains($c, 'cliente'),
            'pedimento'  => fn ($c) => Str::contains($c, 'pedimento'),
            'contenedor' => fn ($c) => Str::contains($c, 'contenedor'),
            'bl'         => fn ($c) => in_array($c, ['bl', 'b/l', 'bl master'], true),
            'concepto'   => fn ($c) => Str::contains($c, 'pago de') || $c === 'concepto',
            'monto'      => fn ($c) => Str::contains($c, 'monto'),
            'moneda'     => fn ($c) => Str::contains($c, 'moneda'),
        ];

        // 1. Encontrar fila de encabezado
        $inicio = null;
        $col    = [];
        foreach ($filas as $i => $fila) {
            $norm = array_map(fn ($c) => Str::of((string) $c)->lower()->ascii()->squish()->toString(), $fila);

            $encontradas = [];
            foreach ($buscadores as $campo => $cond) {
                foreach ($norm as $idx => $celda) {
                    if ($celda !== '' && $cond($celda)) {
                        $encontradas[$campo] = $idx;
                        break;
                    }
                }
            }

            if (isset($encontradas['pedimento'], $encontradas['contenedor'], $encontradas['moneda'])) {
                $inicio = $i + 1;
                $col    = $encontradas;
                // La fecha suele ir en la columna A sin encabezado
                if (! isset($col['fecha']) && ! in_array(0, $col, true)) {
                    $col['fecha'] = 0;
                }
                break;
            }
        }

        if ($inicio === null) {
            $info['error'] = 'No se encontró la fila de encabezado (Pedimento, Contenedor, Moneda).';
            Log::warning('No se encontró el encabezado en la hoja de naviera');
            return [];
        }

        $info['fila_encabezado'] = $inicio;   // número de fila en la hoja (1 = primera)
        $info['columnas']        = array_map(fn ($i) => self::letraColumna($i), $col);

        // 2. Agrupar
        $operaciones = [];
        $actual      = null;

        foreach (array_slice($filas, $inicio) as $fila) {
            $v = fn ($campo) => isset($col[$campo]) ? trim((string) ($fila[$col[$campo]] ?? '')) : '';

            if (trim(implode('', $fila)) === '') {
                if ($actual) $operaciones[] = $actual;
                $actual = null;
                continue;
            }

            if ($v('pedimento') !== '' || $v('contenedor') !== '') {
                if ($actual) $operaciones[] = $actual;
                $actual = [
                    'cliente'         => $v('cliente'),
                    'pedimento'       => $v('pedimento'),
                    'contenedor'      => $v('contenedor'),
                    'bl'              => $v('bl'),
                    'pedimento_corto' => $this->pedimentoCorto($v('pedimento')),
                    'contenedor_norm' => $this->normalizarContenedor($v('contenedor')),
                    'pagos'           => [],
                ];
            }

            if ($actual && $v('monto') !== '') {
                $actual['pagos'][] = [
                    'fecha'    => $v('fecha'),
                    'concepto' => $v('concepto'),
                    'monto'    => $this->parsearMonto($v('monto')),
                    'moneda'   => Str::upper($v('moneda')),
                ];
            }
        }

        if ($actual) $operaciones[] = $actual;

        return $operaciones;
    }

    protected static function letraColumna(int $indice): string
    {
        $letra = '';
        for ($n = $indice + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letra = chr(65 + ($n - 1) % 26) . $letra;
        }

        return $letra;
    }

    protected function parsearMonto(string $valor): float
    {
        $negativo = Str::startsWith(trim($valor), '(') || Str::contains($valor, '-');
        $numero   = (float) preg_replace('/[^0-9.]/', '', $valor);

        return $negativo ? -$numero : $numero;
    }

    protected function normalizarContenedor(?string $contenedor): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $contenedor));
    }

    /**
     * Número de pedimento de 7 dígitos.
     *  "3711-6032954\nZLO7953 / ZLOI1428" => "6032954"
     *  "26 47 3711 6030423"               => "6030423"
     *  "6030423"                          => "6030423"
     * Toma el primer grupo de 7 o más dígitos (ignora referencias ZLO, patente, etc.).
     */
    protected function pedimentoCorto(?string $pedimento): string
    {
        preg_match_all('/\d+/', (string) $pedimento, $grupos);

        foreach ($grupos[0] as $grupo) {
            if (strlen($grupo) >= 7) {
                return substr($grupo, -7);
            }
        }

        return '';
    }

    /* ==========================================================
     |  TEXTO DEL CORREO
     * ========================================================== */

    public function textoCorreo(bool $refrescar = false): string
    {
        $splits = $this->prefacturas($refrescar);

        if (empty($splits)) {
            return 'No fue posible obtener la información de la prefactura de la operación ' . $this->llaveOperacion() . '.';
        }

        $importadora      = $splits[0] ?? null;
        $comercializadora = $splits[1] ?? null;

        $fmt = fn ($n) => '$' . number_format((float) $n, 2);

        // --- Datos de la operación + hoja de naviera ---
        $datos = $this->datosOperacion($importadora ?? $comercializadora);
        $datos['pedimento'] = $datos['pedimento'] ?? data_get($importadora, 'encabezado.pedimento');

        $hoja     = $this->operacionHojaNaviera($datos);
        $pagosUsd = $this->pagosNavieraUsd($hoja);

        $bl = $datos['bl'] ?? ($hoja['bl'] ?? null);

        $referencia = implode(' / ', array_filter([
            $datos['pedimento'] ?? null,
            $datos['contenedor'] ?? null,
            $bl ? 'BL ' . $bl : null,
        ]));

        // --- Montos ---
        $anticipo = (float) data_get($importadora, 'totales.anticipo', 0)
                  + (float) data_get($comercializadora, 'totales.anticipo', 0);

        $saldos = array_filter([
            'Importadora'      => $importadora ? (float) data_get($importadora, 'totales.total_a_pagar', 0) : null,
            'Comercializadora' => $comercializadora ? (float) data_get($comercializadora, 'totales.total_a_pagar', 0) : null,
        ], fn ($v) => $v !== null && $v > 0);

        // --- Texto ---
        $l   = [];
        $l[] = 'Buen día Equipo,';
        $l[] = '';
        $l[] = 'Compartimos factura y expediente correspondiente a la operación ' . $referencia;
        $l[] = '';

        if ($anticipo > 0) {
            $l[] = 'Se recibió un anticipo de ' . $fmt($anticipo);
            $l[] = '';
        }

        // Pagos a naviera en USD agrupados por concepto (Garantías, Demoras, Fletes, Locales, Daños)
        $navieraUsd = [];
        foreach ($pagosUsd as $p) {
            $navieraUsd[$p['concepto']] = ($navieraUsd[$p['concepto']] ?? 0) + $p['monto'];
        }
        $totalNavieraUsd = array_sum($navieraUsd);

        if (! empty($saldos) || $totalNavieraUsd > 0) {
            $l[] = 'Cuentan con un saldo pendiente de pago';

            foreach ($saldos as $nombre => $monto) {
                $l[] = "{$nombre} = " . $fmt($monto);
            }

            if ($totalNavieraUsd > 0) {
                // Naviera
                //    - Locales = $166.00 USD
                $l[] = 'Naviera';
                foreach ($navieraUsd as $concepto => $monto) {
                    $l[] = "   - {$concepto} = " . $fmt($monto) . ' USD';
                }
            }
        } else {
            $l[] = 'No cuentan con saldo pendiente de pago.';
        }

        $l[] = 'Cualquier duda quedamos a la orden,';
        $l[] = '';
        $l[] = 'Saludos!';

        // --- Nota: servicios complementarios y extraordinarios por empresa ---
        // Desglose de complementarios con las facturas del expediente
        // (Reacomodo, Entrega no realizada, Incumplimiento, Logipuerto, Reprogramacion, Almacenaje).
        // Va en la empresa cuya prefactura trae la sección de complementarios; si ninguna la trae, en la Importadora.
        $desgloseCompleto = $this->desgloseServiciosComplementarios($refrescar);
        $desglose         = $desgloseCompleto['conceptos'];
        $maniobrasNota    = $desgloseCompleto['maniobras'];

        $empresas = ['Importadora' => $importadora, 'Comercializadora' => $comercializadora];

        $empresaDesglose = null;
        if (! empty($desglose) || ! empty($maniobrasNota)) {
            foreach ($empresas as $empresa => $split) {
                if ($split && ! empty($this->serviciosComplementarios($split))) {
                    $empresaDesglose = $empresa;
                    break;
                }
            }
            $empresaDesglose = $empresaDesglose ?? ($importadora ? 'Importadora' : 'Comercializadora');
        }

        $notas = [];
        foreach ($empresas as $empresa => $split) {
            if (! $split) {
                continue;
            }

            $esEmpresaDesglose = $empresa === $empresaDesglose;

            $complementarios = $esEmpresaDesglose && ! empty($desglose)
                ? $desglose
                : $this->serviciosComplementarios($split);   // respaldo: partidas de la prefactura

            $grupos = array_filter([
                'Maniobras'                  => $esEmpresaDesglose ? $maniobrasNota : [],
                'Servicios Complementarios'  => $complementarios,
                'Servicios Extraordinarios'  => $this->serviciosExtraordinarios($split),
            ]);

            if (! empty($grupos)) {
                $notas[$empresa] = $grupos;
            }
        }

        if (! empty($notas)) {
            $l[] = '';
            $l[] = '**Nota:';

            $primera = true;
            foreach ($notas as $empresa => $grupos) {
                if (! $primera) {
                    $l[] = '';
                }
                $primera = false;

                $l[] = $empresa;
                foreach ($grupos as $titulo => $servicios) {
                    $l[] = "{$titulo}:";
                    foreach ($servicios as $s) {
                        $l[] = "- {$s['descripcion']} = " . $fmt($s['monto']) . ' MXN';
                    }
                }
            }
        }

        return implode("\n", $l);
    }

    /* ==========================================================
     |  DESGLOSE DE SERVICIOS COMPLEMENTARIOS (facturas del expediente)
     * ========================================================== */

    const URL_ARCHIVOS_EXPEDIENTE = 'https://sistema.intactics.com/v3/operaciones/%s/%s/get-files-momentaneo';
    const URL_RESPALDO_UPLOADS    = 'https://intactics.nyc3.cdn.digitaloceanspaces.com/production/uploads/';

    /** Conceptos del desglose, en el orden en que aparecen en el correo */
    const CONCEPTOS_COMPLEMENTARIOS = [
        'reacomodo'      => 'Reacomodo',
        'entrega'        => 'Entrega no realizada',
        'incumplimiento' => 'Incumplimiento',
        'logipuerto'     => 'Logipuerto',
        'reprogramacion' => 'Reprogramacion',
        'almacenaje'     => 'Almacenaje',
    ];

    /** El desglose usa el importe de cada renglón sin IVA (true = con IVA) */
    const DESGLOSE_CON_IVA = false;
    const TASA_IVA = 0.16;

    /**
     * Conceptos FIJOS de las facturas de terminal. No son complementarios:
     * cualquier renglón de una factura de terminal que no coincida aquí
     * se cuenta como servicio complementario.
     *  clave => [nombre, expresión sobre la descripción normalizada (mayúsculas, sin acentos)]
     */
    const CONCEPTOS_FIJOS_TERMINAL = [
        'maniobras'          => ['Maniobras',          '/RECARGO\s*(DE\s*)?SEGURIDAD|MUELLAJE|ENTREGA\s*LLENO|MUELLE\s*PATIO/'],
        'control_documental' => ['Control documental', '/CONTROL\s*(ELECTRONICO|DOCUMENTAL)/'],
        'conexion'           => ['Conexion',           '/CONEXION/'],
    ];

    /**
     * Renglones de maniobras de terminal y el nombre con el que salen en la nota.
     * La factura que trae MUELLAJE es la entrega original: sus maniobras se suman
     * como "Maniobras en Terminal". Las maniobras de cualquier otra factura
     * (por reprogramación, reingreso, etc.) se listan aparte con estos nombres.
     */
    const CONCEPTOS_MANIOBRAS_TERMINAL = [
        'muellaje'      => ['Muellaje',             '/MUELLAJE/'],
        'recargo'       => ['Recargo de Seguridad', '/RECARGO\s*(DE\s*)?SEGURIDAD/'],
        'entrega_lleno' => ['Entrega Lleno',        '/ENTREGA\s*LLENO/'],
        'muelle_patio'  => ['Muelle - Patio',       '/MUELLE\s*PATIO/'],
    ];

    /**
     * Emisores que siempre son terminal. Además, cualquier factura que traiga renglones
     * de Control documental o Maniobras de terminal se trata como factura de terminal,
     * sin importar la carpeta del expediente donde esté guardada.
     */
    const EMISORES_TERMINAL = ['SSA MEXICO'];

    /**
     * Nombres cortos para complementarios que no están en CONCEPTOS_COMPLEMENTARIOS.
     * expresión sobre la descripción normalizada => nombre a mostrar
     */
    const NOMBRES_COMPLEMENTARIOS_TERMINAL = [
        '/SERVICIO\s*DE\s*ADMINISTRACI/' => 'Serv. de Admin y Ctrl',
        '/RECEPCION\s*LLENO/'            => 'Recepcion Lleno',
    ];

    /** Conceptos cuya factura se divide entre los contenedores (igual que en el GPC) */
    const COMPLEMENTARIOS_POR_CONTENEDOR = ['incumplimiento', 'entrega', 'reprogramacion', 'almacenaje'];

    /**
     * Desglose de servicios complementarios a partir de las facturas del expediente.
     *
     * Facturas de TERMINAL: cada renglón se clasifica por exclusión.
     *   - Si es un concepto fijo (CONCEPTOS_FIJOS_TERMINAL) va a Maniobras / Control documental / Conexion.
     *   - Cualquier otro renglón es servicio complementario: con su nombre conocido
     *     (Reacomodo, Reprogramacion, ...) o con la descripción del renglón si es nuevo.
     * Facturas de PROVEEDORES / MANIOBRAS: solo los conceptos conocidos (Logipuerto, Reacomodo, ...).
     *
     *  'conceptos'          => [['descripcion' => 'Reacomodo', 'monto' => 3136.61], ...]
     *  'conceptos_terminal' => [['descripcion' => 'Maniobras', 'monto' => 9115.44], ...]
     *  'facturas'           => detalle de cada renglón revisado (para diagnóstico)
     */
    public function desgloseServiciosComplementarios(bool $refrescar = false): array
    {
        if (! $refrescar && $this->desgloseComplementariosMemo !== null) {
            return $this->desgloseComplementariosMemo;
        }

        $tipoCambio     = (float) data_get($this->prefacturas(), '0.encabezado.tipo_cambio_comercial', 0);
        $contsOperacion = $this->cantidadContenedoresOperacion();

        $detalle    = [];
        $uuids      = [];
        $sumas      = [];   // clave => monto (complementarios)
        $nombres    = [];   // clave => nombre a mostrar
        $sumasFijas = [];   // clave fija => monto (maniobras, control documental, conexión)
        $maniobrasPorFactura = [];   // [['es_base' => bool, 'renglones' => [[clave, monto], ...]], ...]

        foreach ($this->facturasExpediente($refrescar) as $factura) {
            $flags = $this->carpetaFlags($factura['carpeta']);
            if (! $flags['prov'] && ! $flags['term'] && ! $flags['man']) {
                continue;
            }

            $xml        = $this->leerXmlFactura($factura['ruta_xml']);
            $esTerminal = $this->esFacturaTerminal($flags, $xml);

            $base = [
                'archivo'  => $factura['nombre'],
                'carpeta'  => $factura['carpeta'],
                'uuid'     => $xml['uuid'],
                'ruta_xml' => $factura['ruta_xml'],
                'ruta_pdf' => $factura['ruta_pdf'],
            ];

            // --- Renglones de la factura ---
            $partidas = [];
            $nombre   = $this->textoNormalizado($factura['nombre']);
            $emisor   = $this->textoNormalizado($xml['emisor']);

            if ($flags['prov'] && preg_match('/LOGI\s?PUERTO/', $nombre . ' ' . $emisor)) {
                // Logipuerto: la factura completa
                $partidas[] = ['tipo' => 'complementario', 'concepto' => 'logipuerto', 'renglon' => '(factura completa)', 'monto' => null];
            } else {
                foreach ($xml['conceptos'] as $renglon) {
                    $texto = $this->textoNormalizado($renglon['descripcion']);
                    $monto = $this->importeRenglon($renglon);

                    if ($esTerminal) {
                        // 1. Concepto fijo de terminal
                        $fijo = $this->conceptoFijoTerminal($texto);
                        if ($fijo) {
                            $partidas[] = [
                                'tipo'      => 'fijo',
                                'concepto'  => $fijo,
                                'maniobra'  => $fijo === 'maniobras' ? $this->conceptoManiobraTerminal($texto) : null,
                                'renglon'   => $renglon['descripcion'],
                                'monto'     => $monto,
                            ];
                            continue;
                        }

                        // 2. Todo lo demás es complementario (conocido o nuevo)
                        $concepto = $this->conceptoDeTexto($texto, $flags, true) ?? $this->claveConceptoNuevo($renglon['descripcion']);
                        $partidas[] = ['tipo' => 'complementario', 'concepto' => $concepto, 'renglon' => $renglon['descripcion'], 'monto' => $monto];
                        continue;
                    }

                    // Proveedores / Maniobras: solo conceptos conocidos
                    $concepto = $this->conceptoDeTexto($texto, $flags, true);
                    if ($concepto) {
                        $partidas[] = ['tipo' => 'complementario', 'concepto' => $concepto, 'renglon' => $renglon['descripcion'], 'monto' => $monto];
                    }
                }

                // Sin renglones legibles (sin XML): por el nombre del archivo, factura completa
                if (empty($xml['conceptos'])) {
                    $concepto = $this->conceptoDeTexto($nombre, $flags, false);
                    if ($concepto) {
                        $partidas[] = ['tipo' => 'complementario', 'concepto' => $concepto, 'renglon' => '(factura completa, por nombre de archivo)', 'monto' => null];
                    }
                }
            }

            if (empty($partidas)) {
                continue;
            }

            // Factura repetida (mismo UUID)
            if ($xml['uuid'] && isset($uuids[$xml['uuid']])) {
                $detalle[] = $base + ['omitida' => 'factura repetida'];
                continue;
            }
            if ($xml['uuid']) {
                $uuids[$xml['uuid']] = true;
            }

            // Contenedores de la factura (para la división)
            $contsFactura = count($this->contenedoresEnTexto(implode(' ', array_column($xml['conceptos'], 'descripcion'))));

            $maniobrasFactura = ['es_base' => false, 'renglones' => []];

            foreach ($partidas as $partida) {
                $clave      = $partida['concepto'];
                $claveSuma  = $clave;   // almacenaje se suma por tramo de días

                if ($partida['tipo'] === 'fijo') {
                    $nombreConcepto = self::CONCEPTOS_FIJOS_TERMINAL[$clave][0];
                } else {
                    $nombreConcepto = self::CONCEPTOS_COMPLEMENTARIOS[$clave]
                        ?? $this->nombreConceptoNuevo($partida['renglon']);

                    if ($clave === 'almacenaje' && $partida['monto'] !== null) {
                        [$claveSuma, $nombreConcepto] = $this->tramoAlmacenaje($partida['renglon']);
                    }

                    $nombres[$claveSuma] = $nombres[$claveSuma] ?? $nombreConcepto;
                }

                $registro = $base + [
                    'tipo'     => $partida['tipo'] === 'fijo' ? 'concepto fijo de terminal' : 'servicio complementario',
                    'concepto' => $nombreConcepto,
                    'renglon'  => $partida['renglon'],
                ];

                $monto  = $partida['monto'];
                $origen = 'XML (renglón)';
                if ($monto === null) {
                    [$monto, $origen] = $this->montoFactura($xml, $factura['ruta_pdf']);
                }

                if (! $monto || $monto <= 0) {
                    $detalle[] = $registro + ['omitida' => 'sin monto legible'];
                    continue;
                }

                // Moneda
                $montoMxn = $monto;
                if ($xml['moneda'] === 'USD') {
                    if ($tipoCambio > 1) {
                        $montoMxn = round($monto * $tipoCambio, 2);
                    } else {
                        Log::warning('Complementarios: factura en USD sin tipo de cambio', $registro);
                    }
                }

                // División entre contenedores (solo conceptos conocidos que así se cobran)
                $divisor = 1;
                if ($partida['tipo'] === 'complementario' && in_array($clave, self::COMPLEMENTARIOS_POR_CONTENEDOR, true)) {
                    // Almacenaje se divide solo por los contenedores de la factura (igual que en el GPC)
                    $divisor = max(1, $contsFactura, $clave === 'almacenaje' ? 0 : $contsOperacion);
                }

                $montoFinal = round($montoMxn / $divisor, 2);

                // Nota de crédito: resta
                if ($xml['nota_credito']) {
                    $montoFinal = -abs($montoFinal);
                }

                if ($partida['tipo'] === 'fijo') {
                    $sumasFijas[$clave] = ($sumasFijas[$clave] ?? 0) + $montoFinal;

                    if ($clave === 'maniobras' && $partida['maniobra']) {
                        $maniobrasFactura['renglones'][] = [$partida['maniobra'], $montoFinal];
                        if ($partida['maniobra'] === 'muellaje') {
                            $maniobrasFactura['es_base'] = true;
                        }
                    }
                } else {
                    $sumas[$claveSuma] = ($sumas[$claveSuma] ?? 0) + $montoFinal;
                }

                $detalle[] = $registro + [
                    'origen_monto' => $origen,
                    'moneda'       => $xml['moneda'],
                    'importe'      => $monto,
                    'contenedores' => $divisor,
                    'nota_credito' => $xml['nota_credito'],
                    'monto'        => $montoFinal,
                ];
            }

            if (! empty($maniobrasFactura['renglones'])) {
                $maniobrasPorFactura[] = $maniobrasFactura;
            }
        }

        // Complementarios: primero los nuevos (en el orden en que aparecieron), después los conocidos en su orden
        $conceptos = [];
        $esTramo   = fn ($c) => Str::startsWith($c, 'almacenaje:');
        $nuevos    = array_values(array_filter(array_keys($sumas), fn ($c) => ! isset(self::CONCEPTOS_COMPLEMENTARIOS[$c]) && ! $esTramo($c)));

        // Tramos de almacenaje: primero el normal y luego el reingreso, cada uno del tramo menor al mayor
        $tramos = array_values(array_filter(array_keys($sumas), $esTramo));
        sort($tramos);

        $orden = [];
        foreach (array_merge($nuevos, array_keys(self::CONCEPTOS_COMPLEMENTARIOS)) as $c) {
            $orden[] = $c;
            if ($c === 'almacenaje') {
                array_push($orden, ...$tramos);
            }
        }
        foreach (array_unique($orden) as $clave) {
            if (isset($sumas[$clave]) && round($sumas[$clave], 2) != 0.0) {
                $conceptos[] = ['descripcion' => $nombres[$clave], 'monto' => round($sumas[$clave], 2)];
            }
        }

        $conceptosTerminal = [];
        foreach (self::CONCEPTOS_FIJOS_TERMINAL as $clave => [$nombreFijo]) {
            if (isset($sumasFijas[$clave])) {
                $conceptosTerminal[] = ['descripcion' => $nombreFijo, 'monto' => round($sumasFijas[$clave], 2)];
            }
        }

        // Maniobras para la nota: la entrega original (factura con Muellaje) como "Maniobras en Terminal"
        // y las maniobras de las demás facturas por concepto.
        $maniobrasBase   = null;
        $maniobrasExtras = [];
        foreach ($maniobrasPorFactura as $f) {
            if ($f['es_base'] && $maniobrasBase === null) {
                $maniobrasBase = round(array_sum(array_column($f['renglones'], 1)), 2);
                continue;
            }
            foreach ($f['renglones'] as [$claveManiobra, $montoManiobra]) {
                $maniobrasExtras[$claveManiobra] = ($maniobrasExtras[$claveManiobra] ?? 0) + $montoManiobra;
            }
        }

        // Solo se muestran si hubo maniobras adicionales a la entrega original
        $maniobras = [];
        if (! empty($maniobrasExtras)) {
            if ($maniobrasBase !== null) {
                $maniobras[] = ['descripcion' => 'Maniobras en Terminal', 'monto' => $maniobrasBase];
            }
            foreach (self::CONCEPTOS_MANIOBRAS_TERMINAL as $claveManiobra => [$nombreManiobra]) {
                if (isset($maniobrasExtras[$claveManiobra]) && round($maniobrasExtras[$claveManiobra], 2) != 0.0) {
                    $maniobras[] = ['descripcion' => $nombreManiobra, 'monto' => round($maniobrasExtras[$claveManiobra], 2)];
                }
            }
        }

        return $this->desgloseComplementariosMemo = [
            'conceptos'          => $conceptos,
            'maniobras'          => $maniobras,
            'conceptos_terminal' => $conceptosTerminal,
            'facturas'           => $detalle,
        ];
    }

    /**
     * Una factura es de terminal si está en la carpeta TERMINAL, si el emisor es una terminal
     * conocida, o si trae renglones de Control documental o Maniobras de terminal
     * (aunque esté guardada en PROVEEDORES).
     */
    protected function esFacturaTerminal(array $flags, array $xml): bool
    {
        if ($flags['term'] && ! $flags['prov']) {
            return true;
        }

        $emisor = $this->textoNormalizado($xml['emisor']);
        foreach (self::EMISORES_TERMINAL as $nombre) {
            if ($emisor !== '' && Str::contains($emisor, $this->textoNormalizado($nombre))) {
                return true;
            }
        }

        foreach ($xml['conceptos'] as $renglon) {
            $clave = $this->conceptoFijoTerminal($this->textoNormalizado($renglon['descripcion']));
            // La conexión sola no basta: también la facturan proveedores
            if ($clave === 'maniobras' || $clave === 'control_documental') {
                return true;
            }
        }

        return false;
    }

    /**
     * Tramo de días de un renglón de almacenaje: [clave de suma, nombre a mostrar].
     *  "Almacenaje, lleno, impo, 1-3 DIA"  => ['almacenaje:0:0001', 'Almacenaje 1-3 dias']
     *  "Almacenaje, lleno, impo, 9-DIA"    => ['almacenaje:0:0009', 'Almacenaje 9 dias en adelante']
     *  "Almacenaje reingreso, im 1-3 DIA"  => ['almacenaje:1:0001', 'Almacenaje reingreso 1-3 dias']
     * Si el renglón no trae tramo, se suma como "Almacenaje" (o "Almacenaje reingreso").
     */
    protected function tramoAlmacenaje(string $descripcion): array
    {
        $reingreso = Str::contains($this->textoNormalizado($descripcion), 'REINGRESO');
        $nombre    = $reingreso ? 'Almacenaje reingreso' : 'Almacenaje';
        $prefijo   = 'almacenaje:' . ($reingreso ? '1' : '0') . ':';

        if (preg_match('/(\d+)\s*-\s*(\d*)\s*D[IÍ]AS?\b/iu', $descripcion, $m)) {
            $desde = (int) $m[1];
            $hasta = $m[2] !== '' ? (int) $m[2] : null;

            $texto = $hasta !== null ? "{$desde}-{$hasta} dias" : "{$desde} dias en adelante";

            return [$prefijo . str_pad((string) $desde, 4, '0', STR_PAD_LEFT), "{$nombre} {$texto}"];
        }

        return [$prefijo . '0000', $nombre];
    }

    /** Clave de CONCEPTOS_MANIOBRAS_TERMINAL del renglón de maniobras. */
    protected function conceptoManiobraTerminal(string $texto): ?string
    {
        foreach (self::CONCEPTOS_MANIOBRAS_TERMINAL as $clave => [, $expresion]) {
            if (preg_match($expresion, $texto)) {
                return $clave;
            }
        }

        return null;
    }

    /** Clave de CONCEPTOS_FIJOS_TERMINAL si el renglón es un concepto fijo de terminal. */
    protected function conceptoFijoTerminal(string $texto): ?string
    {
        foreach (self::CONCEPTOS_FIJOS_TERMINAL as $clave => [, $expresion]) {
            if (preg_match($expresion, $texto)) {
                return $clave;
            }
        }

        return null;
    }

    /**
     * Nombre a mostrar de un complementario que no está en CONCEPTOS_COMPLEMENTARIOS:
     * la descripción del renglón sin contenedores, fechas, medidas ni números.
     *  "Pesaje de contenedor 40' IKSU2537001"         => "Pesaje de contenedor"
     *  "Toma de temperatura, im 1-3 DIA HLBU6247219" => "Toma de temperatura"
     */
    protected function nombreConceptoNuevo(string $descripcion): string
    {
        $normalizado = $this->textoNormalizado($descripcion);
        foreach (self::NOMBRES_COMPLEMENTARIOS_TERMINAL as $expresion => $nombre) {
            if (preg_match($expresion, $normalizado)) {
                return $nombre;
            }
        }

        // Lo que va después de la primera coma es detalle (", im 1-3 DIA", ", impo")
        $t = trim(explode(',', $descripcion)[0]) !== '' ? explode(',', $descripcion)[0] : $descripcion;

        $t = preg_replace('/\b[A-Za-z]{4}\s?-?\d{7}\b/', ' ', $t);                 // contenedores
        $t = preg_replace('/\b\d+\s*-\s*\d+\s*(DIAS?)?\b/iu', ' ', $t);                  // rangos (1-3 DIA)
        $t = preg_replace('/\b\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}\b/', ' ', $t);       // fechas
        $t = preg_replace('/\b\d+([.,]\d+)?\s*(\'|"|PIES|FT|DIAS?)?(?=\s|$|[,.;])/iu', ' ', $t); // números / medidas
        $t = preg_replace('/\b(DI|DIA|DIAS|IM|IMPO|EXPO)\b\.?/iu', ' ', $t);           // abreviaturas sueltas
        $t = preg_replace('/\s+/', ' ', $t);
        $t = trim($t, " \t\n\r\0\x0B,.;:-'\"");

        if ($t === '') {
            $t = trim($descripcion);
        }

        return Str::ucfirst(mb_strtolower($t));
    }

    /**
     * Clave para un complementario que no está en CONCEPTOS_COMPLEMENTARIOS.
     * Los renglones con el mismo nombre limpio se suman juntos.
     */
    protected function claveConceptoNuevo(string $descripcion): string
    {
        return 'otro:' . $this->textoNormalizado($this->nombreConceptoNuevo($descripcion));
    }

    /** Importe de un renglón del CFDI: Importe - Descuento (+ IVA si DESGLOSE_CON_IVA). */
    protected function importeRenglon(array $renglon): float
    {
        $monto = $renglon['importe'] - $renglon['descuento'];

        if (self::DESGLOSE_CON_IVA) {
            $monto += $renglon['iva'];
        }

        return round($monto, 2);
    }

    /**
     * Monto de la factura completa (Logipuerto, o clasificada por nombre de archivo).
     * Sin IVA: SubTotal - Descuento. Con IVA: Total. Respaldo: total del PDF.
     * Devuelve [monto, origen].
     */
    protected function montoFactura(array $xml, ?string $rutaPdf): array
    {
        if (self::DESGLOSE_CON_IVA && $xml['total'] > 0) {
            return [$xml['total'], 'XML (Total)'];
        }
        if (! self::DESGLOSE_CON_IVA && $xml['subtotal'] > 0) {
            return [round($xml['subtotal'] - $xml['descuento'], 2), 'XML (SubTotal)'];
        }

        $totalPdf = $this->montoDesdePdf($rutaPdf);
        if (! $totalPdf) {
            return [null, 'sin monto'];
        }

        return self::DESGLOSE_CON_IVA
            ? [$totalPdf, 'PDF (Total)']
            : [round($totalPdf / (1 + self::TASA_IVA), 2), 'PDF (Total sin IVA estimado)'];
    }

    /**
     * Archivos PDF/XML del expediente (de la operación y de su operación padre),
     * agrupados por nombre: [['nombre', 'carpeta', 'ruta_pdf', 'ruta_xml'], ...]
     */
    public function facturasExpediente(bool $refrescar = false): array
    {
        $cacheKey = 'archivos_expediente:' . $this->llaveOperacion();

        if (! $refrescar && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $ids = array_unique(array_filter([$this->id_importacion, $this->getAttribute('parent')]));

        $archivos  = [];
        $respondio = false;

        foreach ($ids as $id) {
            $url = sprintf(self::URL_ARCHIVOS_EXPEDIENTE, self::TIPO_API, $id);

            try {
                $response = Http::withoutVerifying()->acceptJson()->timeout(20)->get($url);
            } catch (\Throwable $e) {
                Log::warning('Error al consultar archivos del expediente', ['url' => $url, 'error' => $e->getMessage()]);
                continue;
            }

            if ($response->successful() && is_array($response->json())) {
                $archivos  = array_merge($archivos, $response->json());
                $respondio = true;
            } else {
                Log::warning('Respuesta fallida de archivos del expediente', ['url' => $url, 'status' => $response->status()]);
            }
        }

        $grupos = [];
        foreach ($archivos as $archivo) {
            $tipo   = (string) ($archivo['pivot']['type'] ?? '');
            $url    = (string) ($archivo['url']['normal'] ?? '');
            $nombre = (string) ($archivo['name'] ?? basename((string) parse_url($url, PHP_URL_PATH)));

            if ($tipo === '' || $url === '') {
                continue;
            }

            $extension = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            if (! in_array($extension, ['pdf', 'xml'], true)) {
                continue;
            }

            $carpeta = strtolower(str_replace([' ', '-', '_'], '', $tipo));
            $base    = pathinfo($nombre, PATHINFO_FILENAME);
            $llave   = $carpeta . '|' . $base;

            $grupos[$llave] = $grupos[$llave] ?? ['nombre' => $base, 'carpeta' => $carpeta, 'ruta_pdf' => null, 'ruta_xml' => null];
            $grupos[$llave]['ruta_' . $extension] = $grupos[$llave]['ruta_' . $extension] ?? $url;
        }

        $facturas = array_values($grupos);

        if ($respondio) {
            Cache::put($cacheKey, $facturas, now()->addMinutes(10));
        }

        return $facturas;
    }

    /** Carpetas del expediente en las que aplica cada concepto (mismas reglas que el GPC). */
    protected function carpetaFlags(string $carpeta): array
    {
        return [
            'prov' => Str::contains($carpeta, 'proveedor'),
            'term' => Str::contains($carpeta, 'terminal'),
            'man'  => Str::contains($carpeta, 'maniobra'),
        ];
    }

    /**
     * Concepto complementario de un texto (descripción de un renglón o nombre de archivo).
     * Devuelve la clave de CONCEPTOS_COMPLEMENTARIOS o null.
     */
    protected function conceptoDeTexto(string $texto, array $flags, bool $esRenglon): ?string
    {
        if ($texto === '') {
            return null;
        }

        // Incumplimiento / Entrega no realizada / Reprogramación: PROVEEDORES o TERMINAL
        if ($flags['prov'] || $flags['term']) {
            $concepto = $this->conceptoIncumplimiento($texto);
            if ($concepto) {
                return $concepto;
            }
        }

        // Reacomodo: PROVEEDORES, TERMINAL o MANIOBRAS
        if (($flags['prov'] || $flags['term'] || $flags['man']) && Str::contains($texto, 'REACOMODO')) {
            return 'reacomodo';
        }

        // Almacenaje: PROVEEDORES o TERMINAL
        if (($flags['prov'] || $flags['term']) && preg_match('/ALMACEN|STORAGE/', $texto)) {
            $exclusiones = 'ACCESA|ACCESSA|REACOMODO|LIMPIEZA|LAVADO|CONEXION|RECONOCIMIENTO|LOGI\s?PUERTO|FISCALIZADO';
            if ($esRenglon) {
                $exclusiones .= '|MANIOBRA';   // "Maniobras en almacén" no es almacenaje
            }
            if (! preg_match('/' . $exclusiones . '/', $texto)) {
                return 'almacenaje';
            }
        }

        return null;
    }

    protected function conceptoIncumplimiento(string $texto): ?string
    {
        if (Str::contains($texto, 'INCUMPLIMIENTO')) {
            return 'incumplimiento';
        }
        if (preg_match('/ENTREGA\s*NO\s*(REALIZADA|EFECTUADA)|NO REALIZADA/', $texto)) {
            return 'entrega';
        }
        if (preg_match('/REPROGRAMACION|REPROGRAMADA|CAMBIO\s+(DE\s+)?(FECHA|HORA|HORARIO)/', $texto)) {
            return 'reprogramacion';
        }

        return null;
    }

    protected function textoNormalizado(?string $texto): string
    {
        $t = Str::upper(Str::ascii(str_replace(['-', '_', '.'], ' ', (string) $texto)));

        return trim(preg_replace('/\s+/', ' ', $t));
    }

    /**
     * Datos del CFDI: totales, moneda, emisor, UUID, renglones y si es nota de crédito.
     * 'conceptos' => [['descripcion', 'importe', 'descuento', 'iva'], ...]
     */
    protected function leerXmlFactura(?string $url): array
    {
        static $cache = [];

        $vacio = [
            'total' => null, 'subtotal' => null, 'descuento' => 0.0, 'moneda' => 'MXN',
            'emisor' => '', 'uuid' => null, 'conceptos' => [], 'nota_credito' => false,
        ];

        if (empty($url)) {
            return $vacio;
        }
        if (isset($cache[$url])) {
            return $cache[$url];
        }

        $xml = $this->descargarDocumento($url);
        if (! $xml) {
            return $cache[$url] = $vacio;
        }

        $atributo = function (string $etiqueta, string $nombre): ?string {
            return preg_match('/\s' . $nombre . '=["\']([^"\']*)["\']/', $etiqueta, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : null;
        };
        $numero = fn (?string $v) => $v === null ? null : (float) str_replace(',', '', $v);

        $d = $vacio;

        if (preg_match('/<(?:\w+:)?Comprobante\b[^>]*>/s', $xml, $m)) {
            $d['total']     = $numero($atributo($m[0], 'Total'));
            $d['subtotal']  = $numero($atributo($m[0], 'SubTotal'));
            $d['descuento'] = $numero($atributo($m[0], 'Descuento')) ?? 0.0;
            $d['moneda']    = strtoupper($atributo($m[0], 'Moneda') ?? 'MXN');
            if (strtoupper($atributo($m[0], 'TipoDeComprobante') ?? '') === 'E') {
                $d['nota_credito'] = true;
            }
        }
        if (preg_match('/<(?:\w+:)?Receptor\b[^>]*>/s', $xml, $m) && strtoupper($atributo($m[0], 'UsoCFDI') ?? '') === 'G02') {
            $d['nota_credito'] = true;
        }
        if (preg_match('/<(?:\w+:)?Emisor\b[^>]*>/s', $xml, $m)) {
            $d['emisor'] = $atributo($m[0], 'Nombre') ?? '';
        }
        if (preg_match('/TimbreFiscalDigital[^>]*\sUUID=["\']([0-9A-Fa-f\-]{36})["\']/s', $xml, $m)) {
            $d['uuid'] = strtoupper($m[1]);
        }

        // Renglones: <cfdi:Concepto .../> o <cfdi:Concepto ...> ... </cfdi:Concepto>
        if (preg_match_all('/<(?:\w+:)?Concepto\b([^>]*?)(?:\/>|>(.*?)<\/(?:\w+:)?Concepto>)/s', $xml, $renglones, PREG_SET_ORDER)) {
            foreach ($renglones as $r) {
                $atributos = ' ' . $r[1];
                $interior  = $r[2] ?? '';

                $iva = 0.0;
                if (preg_match_all('/<(?:\w+:)?Traslado\b[^>]*>/', $interior, $traslados)) {
                    foreach ($traslados[0] as $t) {
                        if ($atributo($t, 'Impuesto') === '002') {
                            $iva += (float) $numero($atributo($t, 'Importe'));
                        }
                    }
                }

                $d['conceptos'][] = [
                    'descripcion' => $atributo($atributos, 'Descripcion') ?? '',
                    'importe'     => (float) ($numero($atributo($atributos, 'Importe')) ?? 0),
                    'descuento'   => (float) ($numero($atributo($atributos, 'Descuento')) ?? 0),
                    'iva'         => round($iva, 2),
                ];
            }
        }

        return $cache[$url] = $d;
    }

    /** Total de un PDF (respaldo cuando no hay XML). Requiere smalot/pdfparser. */
    protected function montoDesdePdf(?string $url): ?float
    {
        if (empty($url) || ! class_exists(\Smalot\PdfParser\Parser::class)) {
            return null;
        }

        $contenido = $this->descargarDocumento($url);
        if (! $contenido || ! Str::contains(substr($contenido, 0, 1024), '%PDF')) {
            return null;
        }

        try {
            $config = new \Smalot\PdfParser\Config();
            $config->setRetainImageContent(false);
            $texto = (new \Smalot\PdfParser\Parser([], $config))->parseContent($contenido)->getText();
        } catch (\Throwable $e) {
            Log::warning("Complementarios: no se pudo leer el PDF {$url}: " . $e->getMessage());
            return null;
        }

        $texto = preg_replace('/\s+/', ' ', $texto);

        if (preg_match_all('/(?<!SUB)(?<!SUB )(?:TOTAL A PAGAR|IMPORTE TOTAL|TOTAL)\s*:?\s*\$?\s*([\d,]+\.\d{2})/i', $texto, $m)) {
            return (float) str_replace(',', '', end($m[1]));
        }

        return null;
    }

    /** Descarga un archivo con respaldo en DigitalOcean. */
    protected function descargarDocumento(string $url): ?string
    {
        static $cache = [];

        if (array_key_exists($url, $cache)) {
            return $cache[$url];
        }

        $candidatas = [$url, self::URL_RESPALDO_UPLOADS . basename((string) parse_url($url, PHP_URL_PATH))];

        foreach ($candidatas as $candidata) {
            try {
                $response = Http::withoutVerifying()->timeout(20)->get($candidata);
                if ($response->successful() && trim($response->body()) !== '') {
                    return $cache[$url] = $response->body();
                }
            } catch (\Throwable $e) {
                // siguiente candidata
            }
        }

        return $cache[$url] = null;
    }

    protected function cantidadContenedoresOperacion(): int
    {
        preg_match_all('/[A-Za-z]{4}[\s\-]*\d{7}/', (string) $this->getAttribute('contenedor'), $m);

        $unicos = array_unique(array_map(fn ($c) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)), $m[0]));

        return count($unicos);
    }

    /** Contenedores distintos con dígito verificador válido (ISO 6346). */
    protected function contenedoresEnTexto(string $texto): array
    {
        $encontrados = [];

        if (preg_match_all('/(?<![A-Z0-9])([A-Z]{3}[UJZ])[\s\-]?(\d{6})[\s\-]?(\d)(?![0-9])/', strtoupper($texto), $m, PREG_SET_ORDER)) {
            foreach ($m as $c) {
                $codigo = $c[1] . $c[2] . $c[3];
                if ($this->esContenedorValido($codigo)) {
                    $encontrados[$codigo] = true;
                }
            }
        }

        return array_keys($encontrados);
    }

    protected function esContenedorValido(string $codigo): bool
    {
        if (! preg_match('/^[A-Z]{4}\d{7}$/', $codigo)) {
            return false;
        }

        $valores = [];
        $v = 10;
        foreach (range('A', 'Z') as $letra) {
            if ($v % 11 === 0) {
                $v++;
            }
            $valores[$letra] = $v++;
        }

        $suma = 0;
        for ($i = 0; $i < 10; $i++) {
            $car = $codigo[$i];
            $suma += (ctype_alpha($car) ? $valores[$car] : (int) $car) * (2 ** $i);
        }

        return (($suma % 11) % 10) === (int) $codigo[10];
    }

    /**
     * Diagnóstico: total de complementarios en la prefactura vs. suma del desglose.
     */
    public function diagnosticoServiciosComplementarios(): array
    {
        $splits  = $this->prefacturas(true);
        $nombres = ['Importadora', 'Comercializadora'];

        $prefactura = [];
        foreach ($splits as $i => $split) {
            $partidas = $this->serviciosComplementarios($split);
            if (! empty($partidas)) {
                $prefactura[$nombres[$i] ?? "Split {$i}"] = [
                    'partidas' => $partidas,
                    'total'    => round(array_sum(array_column($partidas, 'monto')), 2),
                ];
            }
        }

        $desglose      = $this->desgloseServiciosComplementarios(true);
        $totalDesglose = round(array_sum(array_column($desglose['conceptos'], 'monto')), 2);
        $totalPrefact  = round(array_sum(array_column($prefactura, 'total')), 2);

        // Conceptos fijos de terminal contra las partidas de la prefactura con el mismo nombre
        $partidasPrefactura = [];
        foreach ($splits as $split) {
            foreach ($split['secciones'] ?? [] as $seccion) {
                foreach ($seccion['items'] ?? [] as $item) {
                    $partidasPrefactura[] = [$this->textoNormalizado($item['descripcion'] ?? ''), (float) ($item['pesos'] ?? 0)];
                }
            }
        }

        $terminal = [];
        foreach ($desglose['conceptos_terminal'] as $c) {
            $buscar = $this->textoNormalizado($c['descripcion']);
            $enPrefactura = null;
            foreach ($partidasPrefactura as [$descripcion, $pesos]) {
                if ($descripcion === $buscar) {
                    $enPrefactura = round(($enPrefactura ?? 0) + $pesos, 2);
                }
            }

            $terminal[] = $c + [
                'prefactura' => $enPrefactura,
                'diferencia' => $enPrefactura === null ? null : round($enPrefactura - $c['monto'], 2),
            ];
        }

        return [
            'prefactura'         => $prefactura,
            'conceptos_terminal' => $terminal,
            'desglose'           => $desglose['conceptos'],
            'total_prefactura' => $totalPrefact,
            'total_desglose'   => $totalDesglose,
            'diferencia'       => round($totalPrefact - $totalDesglose, 2),
            'facturas'         => $desglose['facturas'],
        ];
    }

    /* ==========================================================
     |  RESPUESTAS PARA LAS RUTAS
     * ========================================================== */

    /** Texto del correo en el navegador (texto plano). */
    public function respuestaTextoCorreo()
    {
        return response($this->textoCorreo(refrescar: true), 200)
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    /** Diagnóstico del desglose de servicios complementarios en JSON. */
    public function respuestaDiagnosticoComplementarios()
    {
        return response()->json(
            $this->diagnosticoServiciosComplementarios(),
            200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /** Diagnóstico de la hoja de naviera en JSON. */
    public function respuestaDiagnosticoNaviera()
    {
        return response()->json(
            $this->diagnosticoHojaNaviera(),
            200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Convierte datos_operacion en ['pedimento' => ..., 'contenedor' => ..., 'bl' => ...]
     */
    protected function datosOperacion(?array $split): array
    {
        $datos = [];

        foreach (data_get($split, 'datos_operacion', []) as $d) {
            $etiqueta = Str::of($d['etiqueta'] ?? '')->lower()->ascii()->trim()->toString();
            $valor    = $d['valor'] ?? null;

            if ($valor === null || $valor === '') {
                continue;
            }

            if (Str::contains($etiqueta, 'pedimento')) {
                $datos['pedimento'] = $valor;
            } elseif (Str::contains($etiqueta, 'contenedor')) {
                $datos['contenedor'] = $valor;
            } elseif (preg_match('/\b(bl|b\/l)\b|conocimiento|guia/', $etiqueta)) {
                $datos['bl'] = $valor;
            } else {
                $datos[$etiqueta] = $valor;
            }
        }

        return $datos;
    }

    /**
     * Partidas de las secciones cuyo key o título contiene "complementario".
     */
    protected function serviciosComplementarios(array $split): array
    {
        $servicios = [];

        foreach ($split['secciones'] ?? [] as $seccion) {
            $nombre = Str::of(($seccion['key'] ?? '') . ' ' . ($seccion['titulo'] ?? ''))->lower()->ascii();

            if (! $nombre->contains('complementario')) {
                continue;
            }

            foreach ($seccion['items'] ?? [] as $item) {
                $servicios[] = $this->partidaNota($item, $seccion, self::COMPLEMENTARIOS_CON_IVA);
            }
        }

        return $servicios;
    }

    /**
     * Partidas de servicios extraordinarios en cualquier sección:
     * por código (CODIGOS_EXTRAORDINARIOS, ej. ZLO310) o por descripción "extraordinario".
     */
    protected function serviciosExtraordinarios(array $split): array
    {
        $servicios = [];

        foreach ($split['secciones'] ?? [] as $seccion) {
            foreach ($seccion['items'] ?? [] as $item) {
                $codigo      = Str::upper(trim($item['codigo'] ?? ''));
                $descripcion = Str::of($item['descripcion'] ?? '')->lower()->ascii();

                if (in_array($codigo, self::CODIGOS_EXTRAORDINARIOS, true) || $descripcion->contains('extraordinario')) {
                    $servicios[] = $this->partidaNota($item, $seccion, self::EXTRAORDINARIOS_CON_IVA);
                }
            }
        }

        return $servicios;
    }

    /**
     * Descripción y monto de una partida para la nota.
     * Con $conIva se le suma el IVA de su sección; sin él, se toma "pesos" tal cual.
     */
    protected function partidaNota(array $item, array $seccion, bool $conIva): array
    {
        $factor = 1;
        if ($conIva && ! empty($seccion['iva']) && ! empty($seccion['subtotal'])) {
            $factor = 1 + ($seccion['iva'] / $seccion['subtotal']);
        }

        return [
            'descripcion' => Str::ucfirst(mb_strtolower(trim($item['descripcion'] ?? ''))),
            'monto'       => round((float) ($item['pesos'] ?? 0) * $factor, 2),
        ];
    }
}