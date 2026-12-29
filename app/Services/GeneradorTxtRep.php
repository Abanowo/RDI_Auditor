<?php

namespace App\Services;

use App\Models\IngresoConciliado;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Genera el archivo TXT del Recibo Electrónico de Pago (REP) para SyncCOM 6.1 o superior
 * (Layout Julio 2022).
 *
 * Secciones del archivo, en el orden del layout:
 *   1. CLIENTE (renglones 1 al 31)            → endpoint /v3/empresas/{id}/rep-compaq-momentaneo
 *                                                (la razón social a la que se emitió la factura, según su XML)
 *   2. ENCABEZADO del documento (34 al 59)    → ingreso + endpoint (lugar de expedición, cuenta ordenante)
 *   3. PAGO (60 al 63)                        → ingreso
 *   4. DOCUMENTOS A SALDAR (64 al 67)         → ingreso_operacion + XML de cada factura (UUID, serie)
 *
 * Compatible con PHP 7.3.
 */
class GeneradorTxtRep
{
    // ------------------------------------------------------------------
    // CONFIGURACIÓN
    // Los valores de config/rep.php tienen prioridad sobre estas constantes.
    // ------------------------------------------------------------------

    /** Endpoint con los datos fiscales y de CONTPAQi del cliente (%d = id de la empresa) */
    const URL_DATOS_EMPRESA = 'https://sistema.intactics.com/v3/empresas/%d/rep-compaq-momentaneo';

    /** API de archivos de las operaciones (misma que usa buscarEnSheet) */
    const URL_ARCHIVOS_OPERACION = 'https://sistema.intactics.com/v3/operaciones/%s/%d/get-files-momentaneo';

    /** Ruta alterna de los XML cuando la URL original no responde */
    const URL_CDN_UPLOADS = 'https://intactics.nyc3.cdn.digitaloceanspaces.com/production/uploads/';

    /** [encTIPODOC] 9 = Pago del cliente */
    const TIPO_DOCUMENTO_PAGO = '9';

    /** [encSERIE] Serie del REP (en el XML de ejemplo: Serie="CP") */
    const SERIE_PAGO = 'CP';

    /** [encFORMAPAGO] Catálogo c_FormaPago del SAT: 03 = Transferencia electrónica */
    const FORMA_PAGO_DEFAULT = '03';

    /** [encUSOCFDI] En CFDI 4.0 el REP siempre usa CP01 (Pagos) */
    const USO_CFDI_REP = 'CP01';

    /** El endpoint ya trae el régimen fiscal, así que se valida como obligatorio */
    const VALIDAR_REGIMEN_FISCAL = true;

    /** Omitir las líneas sin valor ("[descriptor]" sin nada después) */
    const OMITIR_LINEAS_VACIAS = true;

    /**
     * Escribir [SaldarFOLIO]. Según la guía técnica de SyncCOM (nov. 2026), CONTPAQi localiza la factura
     * con concepto + serie + folio y recupera el UUID por su cuenta.
     * Se controla con config/rep.php → incluir_folio (REP_INCLUIR_FOLIO en el .env).
     */
    const INCLUIR_FOLIO_EN_SALDAR = true;

    /**
     * Escribir el UUID de cada factura. No se incluye: según la guía técnica de SyncCOM,
     * el SDK de CONTPAQi lo obtiene con concepto + serie + folio.
     * El UUID se sigue leyendo del XML para validar y mostrarlo en el modal.
     * Se controla con config/rep.php → incluir_uuid (REP_INCLUIR_UUID en el .env).
     */
    const INCLUIR_UUID_EN_SALDAR = false;

    /** Descriptor con el que se escribe el UUID (config/rep.php → descriptor_uuid) */
    const DESCRIPTOR_UUID_SALDAR = 'saldarUUID';

    /** Claves de banco del SAT (Anexo 24) por nombre, cuando la cuenta no trae CLABE */
    const CLAVES_BANCO_SAT = [
        'BBVA'       => '012',
        'BANCOMER'   => '012',
        'SANTANDER'  => '014',
        'BANAMEX'    => '002',
        'CITIBANAMEX' => '002',
        'BANORTE'    => '072',
        'HSBC'       => '021',
        'SCOTIABANK' => '044',
        'INBURSA'    => '036',
        'BAJIO'      => '030',
        'BANREGIO'   => '058',
        'AZTECA'     => '127',
        'MONEX'      => '112',
    ];

    /** Fin de línea de Windows, que es el que espera SyncCOM */
    const FIN_DE_LINEA = "\r\n";

    // ------------------------------------------------------------------
    // ESTADO
    // ------------------------------------------------------------------

    /** @var array */
    private $errores = [];

    /** @var array */
    private $advertencias = [];

    private $filasIncluidas = [];

    /** @var bool El último REP salió solo de los renglones marcados */
    private $porOperacion = false;

    /** @var array Caché de XML descargados: url => datos */
    private $cacheXml = [];

    /** @var array Caché de las listas de XML por operación: "tipo-id" => [urls] */
    private $cacheArchivos = [];

    /** @var array Caché de respuestas del endpoint de empresas: id => json */
    private $cacheEmpresas = [];

    /** @var array Datos usados en la última generación (para mostrarlos en el comando) */
    private $resumen = [];

    /** @var array Datos de CONTPAQi de la empresa emisora (config/rep.php → empresas); vacío = InTactics */
    private $empresa = [];

    /**
     * Concepto del REP ([encDOCUMENTO]) de InTactics según la sucursal del ingreso o la serie de la factura
     * (config/rep.php → conceptos_pago y sucursales_rep). "NOGALES IMPO" → 100014.02026.
     * Regresa '' si no se puede determinar.
     */
    public static function conceptoPagoSucursal(?string $sucursal, ?string $serieFactura = null): string
    {
        $conceptos  = (array) config('rep.conceptos_pago', []);
        $sucursales = (array) config('rep.sucursales_rep', []);
        $sucursal   = strtr(mb_strtoupper((string) $sucursal, 'UTF-8'), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);

        // 1. Por la sucursal del ingreso ("NOGALES IMPO", "LAREDO EXPO"…)
        foreach ($sucursales as $texto => $clave) {
            if (strlen($texto) > 3 && str_contains($sucursal, $texto) && !empty($conceptos[$clave])) {
                return (string) $conceptos[$clave];
            }
        }

        // 2. Por la serie de la factura (NOG, TIJ, NLD…)
        $serie = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $serieFactura));
        $clave = $sucursales[$serie] ?? $serie;
        if ($serie !== '' && !empty($conceptos[$clave])) {
            return (string) $conceptos[$clave];
        }

        // 3. Respaldo general (vacío por defecto)
        return (string) config('rep.concepto_pago', '');
    }

    // =====================================================================
    // ARCHIVO COMPLETO
    // =====================================================================

    /**
     * Genera todas las líneas del REP a partir de un ingreso conciliado.
     *
     * Opciones (todas opcionales):
     *   tipo_cambio      float  Obligatorio si el pago es en dólares
     *   moneda           int    1 = Pesos, 2 = Dólares (por defecto, según el banco receptor)
     *   forma_pago       string Catálogo c_FormaPago (por defecto 03)
     *   folio_pago       int    Folio del REP; 0 = consecutivo del concepto en CONTPAQi
     *   timbrar          bool   [encCFDI]SI / NO
     *   parcialidad      int    Por defecto 1
     *   parcialidades    int    Por defecto 1
     *   documentos       array  [['folio' => '7475', 'importe' => 19970.00, 'serie' => 'ZLO'], ...]
     *   lugar_expedicion string Fuerza el CP de expedición
     *   empresa_id       int    Toma los datos del cliente de otra empresa (solo para pruebas)
     *
     * @return array Líneas del archivo (vacío si hay errores; revisar errores())
     */
    public function generarDesdeIngreso(IngresoConciliado $ingreso, array $opciones = []): array
    {
        $this->errores = [];
        $this->advertencias = [];
        $this->resumen = [];
        $this->filasIncluidas = [];
        $this->porOperacion = false;

        $empresaId = !empty($opciones['empresa_id']) ? (int) $opciones['empresa_id'] : (int) $ingreso->cliente_id;

        if ($empresaId <= 0) {
            $this->errores['cteCODIGO'] = 'El ingreso no tiene un cliente del catálogo de empresas (cliente_id vacío).';
            return [];
        }

        $sucursal = (string) $ingreso->sucursal_origen;
        $moneda   = isset($opciones['moneda']) ? (int) $opciones['moneda'] : $this->monedaPorBanco($ingreso->banco_receptor);

        // Empresa emisora: Transportactics e Intshipperts usan sus propios conceptos y series de CONTPAQi
        $emisora = $this->empresaEmisora($sucursal);
        $this->empresa = $emisora === 'INTACTICS' ? [] : (array) config('rep.empresas.' . $emisora, []);
        $this->resumen['emisora'] = $emisora;

        // [SaldarSERIE] por sucursal (Transportactics: NOG, NLD, TIJ, ZLO…)
        if (!empty($this->empresa['saldar_series']) && is_array($this->empresa['saldar_series'])) {
            $seriePorSucursal = $this->serieEmpresaPorSucursal($sucursal, $this->empresa['saldar_series']);
            if ($seriePorSucursal !== '') {
                $this->empresa['saldar_serie'] = $seriePorSucursal;
            } else {
                $this->errores['empresa_saldar_serie'] = "No hay SaldarSERIE de {$emisora} para la sucursal '{$sucursal}' (config/rep.php → empresas.{$emisora}.saldar_series).";
                return [];
            }
        }

        if ($emisora !== 'INTACTICS') {
            $obligatorios = [
                'concepto_pago'    => 'concepto del REP (encDOCUMENTO)',
                'serie_pago'       => 'serie del REP (encSERIE)',
                'saldar_documento' => 'concepto de la factura a saldar (SaldarDOCUMENTO)',
            ];
            foreach ($obligatorios as $clave => $descripcion) {
                if ($this->valorEmpresa($clave) === '') {
                    $this->errores['empresa_' . $clave] = "Falta configurar el {$descripcion} de {$emisora} en config/rep.php (empresas.{$emisora}.{$clave}).";
                }
            }
            if ($this->tieneErrores()) {
                return [];
            }
        }

        // 1. Datos del cliente desde el endpoint
        $json = $this->obtenerDatosEmpresa($empresaId);
        if ($json === null) {
            return [];
        }

        $perfil = $this->resolverPerfil($json, $sucursal);
        if ($perfil === null) {
            return [];
        }

        // 2. Documentos a saldar
        $documentos = isset($opciones['documentos']) && is_array($opciones['documentos']) && !empty($opciones['documentos'])
            ? $opciones['documentos']
            : $this->documentosDesdeIngreso($ingreso, $perfil);

        if (!empty($documentos)) {
            // También descarta las facturas PUE (no llevan complemento de pago) y deja el aviso
            $documentos = $this->completarUuids($documentos, $ingreso, $perfil);

            if (empty($documentos) && !empty($this->resumen['descartadas_pue'])) {
                $this->errores['saldarPUE'] = 'Todas las facturas del ingreso son PUE ('
                    . implode(', ', $this->resumen['descartadas_pue'])
                    . '); el complemento de pago solo aplica a facturas PPD.';
                return [];
            }
        }

        // 2b. Razón social del REP según el Receptor del XML de la factura
        //     - Intshipperts: siempre la del XML (sus facturas van a otro nombre)
        //     - Demás: si se facturó a otra razón social, se busca en el endpoint del cliente
        if (!empty($documentos)) {
            $perfil = $this->empresaEmisora($sucursal) === 'INTSHIPPERTS'
                ? $this->perfilDesdeReceptorXml($perfil, $documentos)
                : $this->perfilSegunReceptor($perfil, $json, $documentos, $sucursal);
            if ($perfil === null) {
                return [];
            }
        }

        // 3. Armar las secciones
        $lineas = $this->bloqueCliente($perfil, $moneda);

        $foliosTexto = implode(', ', array_map(function ($d) {
            return trim(($d['serie'] ?? '') . ' ' . ($d['folio'] ?? ''));
        }, $documentos));

        $lineas = array_merge($lineas, $this->bloqueEncabezado([
            'perfil'           => $perfil,
            'sucursal'         => $sucursal,
            // Serie de la primera factura (ya corregida con la del XML); respaldo para elegir el concepto
            'serie_factura'    => (string) ($documentos[0]['serie'] ?? ''),
            'moneda'           => $moneda,
            'tipo_cambio'      => $opciones['tipo_cambio'] ?? ($moneda === 1 ? 1 : null),
            'folio_venta'      => (string) $ingreso->id,
            'observacion'      => $foliosTexto !== '' ? 'PAGO FACTURA(S) ' . $foliosTexto : '',
            'forma_pago'       => $opciones['forma_pago'] ?? self::FORMA_PAGO_DEFAULT,
            'parcialidad'      => $opciones['parcialidad'] ?? 1,
            'parcialidades'    => $opciones['parcialidades'] ?? 1,
            'banco_receptor'   => (string) $ingreso->banco_receptor,
            'lugar_expedicion' => $opciones['lugar_expedicion'] ?? '',
            'timbrar'          => array_key_exists('timbrar', $opciones) ? (bool) $opciones['timbrar'] : true,
        ]));

        $lineas = array_merge($lineas, $this->bloquePago([
            'fecha'          => $ingreso->fecha,
            'importe'        => (float) $ingreso->monto_deposito,
            'folio_pago'     => $opciones['folio_pago'] ?? 0,
            'con_documentos' => !empty($documentos),
        ]));

        $lineas = array_merge($lineas, $this->bloquesSaldar($documentos, $perfil));

        $this->resumen['documentos'] = $documentos;

        if ($this->tieneErrores()) {
            return [];
        }

        return self::OMITIR_LINEAS_VACIAS ? $this->quitarLineasVacias($lineas) : $lineas;
    }

    private function serieEmpresaPorSucursal(string $sucursal, array $series): string
    {
        $texto = strtr(mb_strtoupper($sucursal, 'UTF-8'), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);

        foreach ($series as $ciudad => $serie) {
            if (str_contains($texto, strtoupper((string) $ciudad))) {
                return strtoupper(trim((string) $serie));
            }
        }

        return '';
    }

    /**
     * Intshipperts: los datos fiscales del cliente en el REP salen del Receptor del XML de la factura
     * (RFC, razón social y, si vienen, código postal y régimen fiscal). El cteCodigo y el domicilio
     * se quedan como los trae el endpoint del cliente.
     */
    private function perfilDesdeReceptorXml(array $perfil, array $documentos): ?array
    {
        $receptores = [];
        foreach ($documentos as $documento) {
            $receptor = $documento['receptor'] ?? null;
            if (!is_array($receptor) || (trim((string) $receptor['rfc']) === '' && trim((string) $receptor['nombre']) === '')) {
                continue;
            }
            $receptores[$this->llaveReceptor($receptor)] = $receptor;
        }

        if (empty($receptores)) {
            $this->advertencias['receptor_xml'] = 'No se encontró el XML de la factura de Intshipperts; el REP se generó con los datos del cliente del endpoint. Revisa la razón social y el RFC.';
            return $perfil;
        }

        if (count($receptores) > 1) {
            $nombres = array_map(function ($r) {
                return trim($r['nombre'] . ' (' . $r['rfc'] . ')');
            }, array_values($receptores));
            $this->errores['cteRFC'] = 'Las facturas del REP se emitieron a razones sociales distintas: ' . implode(', ', $nombres)
                . '. Genera un REP por cada razón social.';
            return null;
        }

        $receptor = reset($receptores);
        $rfc = $this->soloRfc((string) $receptor['rfc']);
        $nombre = trim((string) $receptor['nombre']);

        if ($rfc === '' || $nombre === '') {
            $this->errores['cteRFC'] = 'El XML de la factura de Intshipperts no trae el RFC o el nombre del Receptor.';
            return null;
        }

        $campos = (array) ($perfil['campos'] ?? []);
        $campos['cteRFC'] = $rfc;
        $campos['cteRAZONSOCIAL'] = $nombre;
        $campos['cteNOMBRELARGO'] = $nombre;
        if (trim((string) ($receptor['cp'] ?? '')) !== '') {
            $campos['cteCODIGOPOSTAL'] = $receptor['cp'];
        }
        if (trim((string) ($receptor['regimen'] ?? '')) !== '') {
            $campos['cteREGIMENFISCAL'] = $receptor['regimen'];
        }
        $perfil['campos'] = $campos;

        $this->resumen['perfil'] = array_merge((array) ($this->resumen['perfil'] ?? []), [
            'razon_social' => $nombre,
            'rfc'          => $rfc,
            'origen'       => 'XML de la factura (Receptor)',
        ]);

        Log::info('[REP] Intshipperts: cliente tomado del Receptor del XML', [
            'empresa_id' => $perfil['empresa_id'] ?? null,
            'rfc'        => $rfc,
            'nombre'     => $nombre,
            'cp'         => $receptor['cp'] ?? '',
            'regimen'    => $receptor['regimen'] ?? '',
        ]);

        return $perfil;
    }

    // =====================================================================
    // DATOS DEL CLIENTE (ENDPOINT)
    // =====================================================================

    /**
     * Descarga el JSON de /v3/empresas/{id}/rep-compaq-momentaneo.
     */
    public function obtenerDatosEmpresa(int $empresaId)
    {
        if (array_key_exists($empresaId, $this->cacheEmpresas)) {
            return $this->cacheEmpresas[$empresaId];
        }

        $url = sprintf((string) config('rep.url_datos_empresa', self::URL_DATOS_EMPRESA), $empresaId);

        try {
            $respuesta = Http::withoutVerifying()->timeout(20)->acceptJson()->get($url);
        } catch (\Exception $e) {
            $this->errores['cteCODIGO'] = "No se pudo conectar con el endpoint de datos del cliente: {$e->getMessage()}";
            return $this->cacheEmpresas[$empresaId] = null;
        }

        $json = $respuesta->successful() ? $respuesta->json() : null;

        if (!is_array($json) || !isset($json['campos']) || !is_array($json['campos'])) {
            $this->errores['cteCODIGO'] = "El endpoint de datos del cliente #{$empresaId} no respondió correctamente (HTTP {$respuesta->status()}).";
            Log::warning('[REP] Respuesta inválida del endpoint de empresa', [
                'empresa_id' => $empresaId,
                'status'     => $respuesta->status(),
                'body'       => substr($respuesta->body(), 0, 1000),
            ]);
            return $this->cacheEmpresas[$empresaId] = null;
        }

        return $this->cacheEmpresas[$empresaId] = $json;
    }

    /**
     * Busca en la lista del endpoint la sucursal del ingreso, por nombre o por clave (ZLO, NOG, TIJ, ...).
     */
    private function buscarSucursalEndpoint(array $lista, string $sucursalUpper)
    {
        // Claves y abreviaturas con las que puede venir cada ciudad
        $alias = [
            'MANZANILLO' => ['MANZANILLO', 'ZLO', 'MZO', 'MANZ'],
            'NOGALES'    => ['NOGALES', 'NOG'],
            'TIJUANA'    => ['TIJUANA', 'TIJ'],
            'MEXICALI'   => ['MEXICALI', 'MXL'],
            'LAREDO'     => ['LAREDO', 'NLD', 'LRD', 'NL'],
            'VERACRUZ'   => ['VERACRUZ', 'VER'],
            'ALTAMIRA'   => ['ALTAMIRA', 'ALT'],
            'ENSENADA'   => ['ENSENADA', 'ENS'],
        ];

        $ciudadIngreso = null;
        foreach ($alias as $ciudad => $claves) {
            if (str_contains($sucursalUpper, $ciudad)) {
                $ciudadIngreso = $ciudad;
                break;
            }
        }

        foreach ($lista as $candidata) {
            $nombre = $this->normalizar((string) ($candidata['sucursal'] ?? ''));
            if ($nombre === '') {
                continue;
            }
            $palabras = preg_split('/[^A-Z0-9]+/', $nombre, -1, PREG_SPLIT_NO_EMPTY);

            // 1) Por nombre: alguna palabra del endpoint aparece en la sucursal del ingreso
            foreach ($palabras as $palabra) {
                if (strlen($palabra) > 2 && str_contains($sucursalUpper, $palabra)) {
                    return $candidata;
                }
            }

            // 2) Por clave o abreviatura de la ciudad del ingreso
            if ($ciudadIngreso !== null) {
                foreach ($palabras as $palabra) {
                    if (in_array($palabra, $alias[$ciudadIngreso], true)) {
                        return $candidata;
                    }
                }
            }
        }

        return null;
    }

    /**
     * A partir del JSON del endpoint, elige los datos que aplican al ingreso:
     * tipo de operación (IMPO/EXPO), razón social (principal u otra) y sucursal.
     *
     * @return array|null
     */
    public function resolverPerfil(array $json, string $sucursalIngreso)
    {
        $sucursalUpper = $this->normalizar($sucursalIngreso);
        $tipo = str_contains($sucursalUpper, 'EXPO') ? 'exportacion' : 'importacion';

        $datosTipo = $json['tipos_operacion'][$tipo] ?? null;
        if (!is_array($datosTipo)) {
            // Si no existe el tipo, se intenta con el otro
            $otroTipo = $tipo === 'importacion' ? 'exportacion' : 'importacion';
            $datosTipo = $json['tipos_operacion'][$otroTipo] ?? [];
            if (!empty($datosTipo)) {
                $this->advertencias['tipo_operacion'] = "El cliente no tiene configuración de {$tipo}; se usó la de {$otroTipo}.";
                $tipo = $otroTipo;
            }
        }

        $campos = (array) ($json['campos'] ?? []);
        $sucursales = (array) ($datosTipo['sucursales'] ?? []);
        $razonSocialAlterna = null;

        // Facturación a otra razón social
        if (!empty($datosTipo['factura_a_otra_razon_social'])) {
            foreach ((array) ($json['otras_razones_sociales'] ?? []) as $otra) {
                $camposOtra = (array) ($otra['campos'] ?? []);
                if (trim((string) ($camposOtra['cteRFC'] ?? '')) !== '') {
                    $razonSocialAlterna = $otra['id'] ?? null;
                    $campos = $camposOtra;
                    if (!empty($otra['sucursales'])) {
                        $sucursales = (array) $otra['sucursales'];
                    }
                    break;
                }
            }
            if ($razonSocialAlterna === null) {
                $this->advertencias['razon_social'] = 'El cliente está marcado para facturar a otra razón social, pero ninguna tiene RFC; se usó la principal.';
            }
        }

        // Sucursal del endpoint que corresponde al ingreso ("Laredo y Reynosa", "Manzanillo y Veracruz", ...)
        // Se busca primero en las sucursales elegidas (tipo u otra razón social), luego en las de la
        // razón social principal y al final en las del otro tipo de operación.
        $otroTipo = $tipo === 'importacion' ? 'exportacion' : 'importacion';
        $listasSucursales = [
            'elegida'           => $sucursales,
            'principal'         => (array) ($datosTipo['sucursales'] ?? []),
            'otro_tipo'         => (array) ($json['tipos_operacion'][$otroTipo]['sucursales'] ?? []),
        ];

        $sucursalJson = null;
        $origenSucursal = null;
        foreach ($listasSucursales as $origen => $lista) {
            $sucursalJson = $this->buscarSucursalEndpoint($lista, $sucursalUpper);
            if ($sucursalJson !== null) {
                $origenSucursal = $origen;
                break;
            }
        }

        if ($origenSucursal === 'principal') {
            $this->advertencias['sucursal'] = 'La otra razón social no tiene la sucursal; se usó el código de la razón social principal.';
        } elseif ($origenSucursal === 'otro_tipo') {
            $this->advertencias['sucursal'] = "La sucursal no está en {$tipo}; se usó la configurada en {$otroTipo}.";
        }

        if ($sucursalJson === null) {
            $disponibles = [];
            foreach ($listasSucursales as $origen => $lista) {
                foreach ($lista as $c) {
                    $disponibles[] = trim((string) ($c['sucursal'] ?? '')) . " ({$origen})";
                }
            }
            $disponibles = array_values(array_unique(array_filter($disponibles)));

            $this->errores['cteCODIGO'] = "El endpoint del cliente no tiene configurada la sucursal '{$sucursalIngreso}' para {$tipo}."
                . (empty($disponibles) ? ' El endpoint no trae sucursales.' : ' Sucursales en el endpoint: ' . implode(', ', $disponibles) . '.');

            Log::warning('[REP] Sucursal no encontrada en el endpoint', [
                'empresa_id'  => $json['empresa_id'] ?? null,
                'sucursal'    => $sucursalIngreso,
                'tipo'        => $tipo,
                'otra_razon'  => $razonSocialAlterna,
                'disponibles' => $disponibles,
            ]);
            return null;
        }

        // Cuenta bancaria del cliente: la del tipo de operación o, si no es válida, la del otro tipo
        $banco = $this->bancoOrdenante((array) ($datosTipo['bancos'] ?? []));
        if ($banco === null) {
            $otroTipo = $tipo === 'importacion' ? 'exportacion' : 'importacion';
            $banco = $this->bancoOrdenante((array) ($json['tipos_operacion'][$otroTipo]['bancos'] ?? []));
            if ($banco !== null) {
                $this->advertencias['bancos'] = "La cuenta bancaria de {$tipo} no está identificada; se usó la de {$otroTipo} ({$banco['banco']} {$banco['cuenta']}).";
            } else {
                $this->advertencias['bancos'] = 'El cliente no tiene una cuenta bancaria identificada en el endpoint; se omiten las líneas de banco.';
            }
        }

        $perfil = [
            'empresa_id'          => $json['empresa_id'] ?? null,
            'tipo'                => $tipo,
            'campos'              => $campos,
            'datos_tipo'          => $datosTipo,
            'sucursal'            => $sucursalJson,
            'sucursales'          => $sucursales,
            'banco_ordenante'     => $banco,
            'razon_social_alterna' => $razonSocialAlterna,
        ];

        $this->resumen['perfil'] = [
            'empresa_id'    => $perfil['empresa_id'],
            'razon_social'  => $campos['cteRAZONSOCIAL'] ?? '',
            'rfc'           => $campos['cteRFC'] ?? '',
            'tipo'          => $tipo,
            'sucursal'      => $sucursalJson['sucursal'] ?? '',
            'cte_codigo'    => $sucursalJson['cteCodigo'] ?? '',
            'otra_razon'    => $razonSocialAlterna,
        ];

        return $perfil;
    }

    /**
     * Primera cuenta del cliente con número de cuenta o CLABE válidos (se ignora "NO IDENTIFICADO").
     */
    private function bancoOrdenante(array $bancos)
    {
        foreach ($bancos as $banco) {
            $cuenta = $this->soloDigitos((string) ($banco['numero_cuenta'] ?? ''));
            $clabe  = $this->soloDigitos((string) ($banco['clabe'] ?? ''));

            if ($cuenta === '' && strlen($clabe) !== 18) {
                continue;
            }

            // La clave SAT del banco son los 3 primeros dígitos de la CLABE (012 = BBVA)
            $clave = strlen($clabe) === 18 ? substr($clabe, 0, 3) : $this->claveBancoPorNombre((string) ($banco['banco'] ?? ''));

            return [
                'banco'     => trim((string) ($banco['banco'] ?? '')),
                'cuenta'    => $cuenta,
                'clabe'     => strlen($clabe) === 18 ? $clabe : '',
                'clave_sat' => $clave,
            ];
        }

        return null;
    }
     /**
     * Cuenta y alias de Contpaqi del banco receptor del ingreso.
     * Regresa ['cuenta' => ..., 'alias' => ...] o null si el banco no está en el catálogo.
     */
    public function bancoContpaqi(?string $bancoReceptor): ?array
    {
        $catalogo = [
            'BBVA REC NOG 2749'       => ['cuenta' => '0167692749',  'alias' => 'BANCOMER RECEPTORA 2749'],
            'BBVA REC LRD 1199'       => ['cuenta' => '0105831199',  'alias' => 'BBVA RECEPTORA NUEVO LAREDO 1199'],
            'BBVA REC TIJ 1465'       => ['cuenta' => '0196951465',  'alias' => 'BBVA RECAUDADORA TIJUANA'],
            'BBVA REC MXL 2461'       => ['cuenta' => '0113642461',  'alias' => 'BBVA RECEPTORA MEXICALI 2461'],
            'SANTANDER REC ZLO'       => ['cuenta' => '6550996937',  'alias' => 'SANTANDER RECAUD ZLO'],
            'SANTANDER REC VER'       => ['cuenta' => '6551053646',  'alias' => 'SANTANDER RECAUD VERACRUZ'],
            'SANTANDER DLLS 2628'     => ['cuenta' => '8250084262',  'alias' => 'SANTANDER DLLS 2628'],
            'SANTANDER DLLS NOG 2628' => ['cuenta' => '8250084262',  'alias' => 'SANTANDER DLLS 2628'],
            'SANTANDER DLLS ZLO 6205' => ['cuenta' => '82501136205', 'alias' => 'SANTANDER DLLS ZLO 6205'],

            // Transportactics (catálogo de cuentas de su empresa en CONTPAQi)
            'BBVA REC TRANSPO 1903'       => ['cuenta' => '0113100790', 'alias' => 'BBVA RECAUDADORA TRANSPORTACTICS 7903'],
            'SANTANDER REC TRANSPO 1347'  => ['cuenta' => '6550711134', 'alias' => 'SANTANDER RECAUDADORA 1347'],
            'SANTANDER DLLS TRANSPO 5154' => ['cuenta' => '8250089515', 'alias' => 'SANTANDER DOLARES 5154'],

            // Intshipperts (catálogo de cuentas de su empresa en CONTPAQi)
            'BBVA REC INTSHIPPERTS 1586'  => ['cuenta' => '0126671586', 'alias' => 'BBVA RECAUDADORA'],
        ];

        // Mismo formato que el catálogo: mayúsculas y espacios sencillos ("Santander Rec Zlo " → "SANTANDER REC ZLO")
        $clave = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $bancoReceptor)));

        return $catalogo[$clave] ?? null;
    }

    // =====================================================================
    // PASO 1: CLIENTE (renglones 1 al 31)
    // =====================================================================

    public function bloqueCliente(array $perfil, int $moneda = 1): array
    {
        $c = $perfil['campos'];
        $t = $perfil['datos_tipo'];
        $s = $perfil['sucursal'];
        $banco = $perfil['banco_ordenante'];

        $codigo   = trim((string) ($s['cteCodigo'] ?? ''));
        $ciudad   = $this->campo($c, 'cteCIUDAD');
        $municipio = $this->campo($c, 'cteMUNICIPIO');
        $codMoneda = $this->soloDigitos((string) ($t['cteCODMONEDA'] ?? $c['cteCODMONEDA'] ?? ''));
        if ($codMoneda === '') {
            $codMoneda = (string) $moneda;
        }

        $sucursalNombre = $s['sucursal'] ?? '';
        $this->requerido('cteCODIGO', $codigo, "El cliente no tiene cteCodigo para la sucursal {$sucursalNombre} ({$perfil['tipo']}).");
        $this->requerido('cteRAZONSOCIAL', $this->campo($c, 'cteRAZONSOCIAL'), 'Falta la razón social del cliente.');
        $this->requerido('cteRFC', $this->campo($c, 'cteRFC'), 'Falta el RFC del cliente.');
        $this->requerido('cteENTREGAFAC', $this->campo($c, 'cteENTREGAFAC'), 'Falta el tipo de entrega del documento.');
        $this->requerido('cteENTREGAFMTO', $this->campo($c, 'cteENTREGAFMTO'), 'Falta el formato de entrega del documento.');
        $this->requerido('cteCALLE', $this->campo($c, 'cteCALLE'), 'Falta la calle del domicilio fiscal.');
        $this->requerido('cteNUMEXTERIOR', $this->campo($c, 'cteNUMEXTERIOR'), 'Falta el número exterior del domicilio fiscal.');
        $this->requerido('cteCOLONIA', $this->campo($c, 'cteCOLONIA'), 'Falta la colonia del domicilio fiscal.');
        $this->requerido('cteCODIGOPOSTAL', $this->campo($c, 'cteCODIGOPOSTAL'), 'Falta el código postal del domicilio fiscal.');
        $this->requerido('cteCIUDAD', $ciudad !== '' ? $ciudad : $municipio, 'Falta la ciudad del domicilio fiscal.');
        $this->requerido('cteMUNICIPIO', $municipio, 'Falta el municipio del domicilio fiscal.');
        $this->requerido('cteESTADO', $this->campo($c, 'cteESTADO'), 'Falta el estado del domicilio fiscal.');
        $this->requerido('ctePAIS', $this->campo($c, 'ctePAIS'), 'Falta el país del domicilio fiscal.');

        if (self::VALIDAR_REGIMEN_FISCAL) {
            $this->requerido('cteREGIMENFISCAL', $this->campo($c, 'cteREGIMENFISCAL'), 'Falta el régimen fiscal del cliente.');
        }

        $lineas = [];
        $lineas[] = $this->linea('cteCodigo', $this->soloCodigo($codigo), 15);
        $lineas[] = $this->linea('cteRAZONSOCIAL', $this->mayus($this->campo($c, 'cteRAZONSOCIAL')), 60);
        $lineas[] = $this->linea('cteNOMBRELARGO', $this->campo($c, 'cteNOMBRELARGO'), 254);
        $lineas[] = $this->linea('cteRFC', $this->soloRfc($this->campo($c, 'cteRFC')), 13);
        $lineas[] = $this->linea('cteCURP', strtoupper($this->campo($c, 'cteCURP')), 20);
        $lineas[] = $this->linea('cteENTREGAFAC', $this->soloDigitos($this->campo($c, 'cteENTREGAFAC')), 1);
        $lineas[] = $this->linea('cteENTREGAFMTO', $this->soloDigitos($this->campo($c, 'cteENTREGAFMTO')), 1);
        $lineas[] = $this->linea('cteEMAIL', $this->primerCorreo($this->campo($c, 'cteEMAIL')), 50);
        $lineas[] = $this->linea('cteDIASCREDITO', $this->soloDigitos((string) ($t['cteDIASCREDITO'] ?? '')), 6);
        $lineas[] = $this->linea('cteDESGLOSAIEPS', $this->soloDigitos($this->campo($c, 'cteDESGLOSAIEPS')), 1);
        $lineas[] = $this->linea('cteCODMONEDA', $codMoneda, 1);
        $lineas[] = $this->linea('cteCTAMENSAJERIA', '', 10);
        $lineas[] = $this->linea('cteNOMBREMESAJERIA', '', 60);
        $lineas[] = $this->linea('cteCALLE', $this->mayus($this->campo($c, 'cteCALLE')), 60);
        $lineas[] = $this->linea('cteNUMEXTERIOR', $this->campo($c, 'cteNUMEXTERIOR'), 30);
        $lineas[] = $this->linea('cteNUMINTERIOR', $this->campo($c, 'cteNUMINTERIOR'), 30);
        $lineas[] = $this->linea('cteCOLONIA', $this->mayus($this->campo($c, 'cteCOLONIA')), 60);
        $lineas[] = $this->linea('cteCODIGOPOSTAL', $this->soloDigitos($this->campo($c, 'cteCODIGOPOSTAL')), 6);
        $lineas[] = $this->linea('cteCIUDAD', $this->mayus($ciudad !== '' ? $ciudad : $municipio), 60);
        $lineas[] = $this->linea('cteMUNICIPIO', $this->mayus($municipio), 60);
        $lineas[] = $this->linea('cteESTADO', $this->mayus($this->campo($c, 'cteESTADO')), 60);
        $lineas[] = $this->linea('ctePAIS', strtoupper($this->campo($c, 'ctePAIS')), 60);
        $lineas[] = $this->linea('cteTELEFONO', preg_replace('/[^0-9()]/', '', $this->campo($c, 'cteTELEFONO')), 15);
        $lineas[] = $this->linea('cteTEXTOEXTRA1', '', 50);
        $lineas[] = $this->linea('cteTEXTOEXTRA2', '', 50);
        $lineas[] = $this->linea('cteTEXTOEXTRA3', '', 50);
        $lineas[] = $this->linea('cteREGIMENFISCAL', $this->soloDigitos($this->campo($c, 'cteREGIMENFISCAL')), 3);

        return $lineas;
    }

    // =====================================================================
    // PASO 2: ENCABEZADO (renglones 34 al 59)
    // =====================================================================

    public function bloqueEncabezado(array $datos): array
    {
        $perfil     = $datos['perfil'];
        $moneda     = (int) ($datos['moneda'] ?? 1);
        $tipoCambio = $datos['tipo_cambio'] ?? null;
        $formaPago  = str_pad($this->soloDigitos((string) ($datos['forma_pago'] ?? '')), 2, '0', STR_PAD_LEFT);
        $banco      = $perfil['banco_ordenante'];

        // CP de expedición: opción > empresa emisora > endpoint (por sucursal) > config
        $lugarExped = $this->soloDigitos((string) ($datos['lugar_expedicion'] ?? ''));
        if ($lugarExped === '') {
            $lugarExped = $this->soloDigitos($this->valorEmpresa('lugar_expedicion'));
        }
        if ($lugarExped === '') {
            $lugarExped = $this->soloDigitos((string) ($perfil['sucursal']['encLUGAREXPED'] ?? ''));
        }
        if ($lugarExped === '') {
            $lugarExped = $this->soloDigitos((string) config('rep.lugar_expedicion.' . strtoupper($this->normalizar((string) ($perfil['sucursal']['sucursal'] ?? ''))), ''));
        }

        // Transportactics / Intshipperts: el de su empresa; InTactics: el de la sucursal del ingreso
        $conceptoPago = $this->valorEmpresa(
            'concepto_pago',
            self::conceptoPagoSucursal((string) ($datos['sucursal'] ?? ''), (string) ($datos['serie_factura'] ?? ''))
        );
        $beneficiaria = $this->cuentaBeneficiaria((string) ($datos['banco_receptor'] ?? ''));
        $beneficiaria['origen'] = 'config/rep.php';

        if ($beneficiaria['cuenta'] === '') {
            $this->advertencias['encBANCOCUENTA'] = "El banco receptor '" . ($datos['banco_receptor'] ?? '') . "' no tiene cuenta capturada en config/rep.php → cuentas_beneficiarias.";
        }
            $seriePago    = $this->seriePagoSucursal((string) ($datos['sucursal'] ?? ''));

        if ($moneda === 2 && (!is_numeric($tipoCambio) || (float) $tipoCambio <= 1)) {
            $this->errores['encTIPOCAMBIO'] = 'El pago es en dólares y no se indicó un tipo de cambio válido.';
        }
        $this->requerido('encDOCUMENTO', $conceptoPago, "No hay concepto de REP para la sucursal '" . ($datos['sucursal'] ?? '') . "' (config/rep.php → conceptos_pago).");
        $this->requerido('encLUGAREXPED', $lugarExped, 'El endpoint del cliente no trae encLUGAREXPED para la sucursal.');
        if ($formaPago === '00') {
            $this->errores['encFORMAPAGO'] = 'Falta la forma de pago (catálogo c_FormaPago del SAT).';
        }

        $lineas = [];
        $lineas[] = $this->linea('encTIPODOC', self::TIPO_DOCUMENTO_PAGO, 3);
        $lineas[] = $this->linea('encDOCUMENTO', $conceptoPago, 30);
        $lineas[] = $this->linea('encSERIE', $this->soloCodigo($seriePago), 7);
        $lineas[] = $this->linea('encTIPOCAMBIO', $this->formatearTipoCambio($moneda === 1 ? 1 : $tipoCambio), 8);
        $lineas[] = $this->linea('encOBSERVACION', (string) ($datos['observacion'] ?? ''), 250);
        $lineas[] = $this->linea('encTEXTOEXTRA1', (string) ($datos['banco_receptor'] ?? ''), 50);
        $lineas[] = $this->linea('encTEXTOEXTRA2', '', 50);
        $lineas[] = $this->linea('encTEXTOEXTRA3', '', 50);
        $lineas[] = $this->linea('encFORMAPAGO', $formaPago, 2);
        // El layout (2022) indica longitud 3, pero el uso CP01 de CFDI 4.0 tiene 4 caracteres
        $lineas[] = $this->linea('encUSOCFDI', self::USO_CFDI_REP, 4);
        $lineas[] = $this->linea('encCONDICIONES', '', 100);
        $lineas[] = $this->linea('encPARCIALIDAD', (string) max(1, (int) ($datos['parcialidad'] ?? 1)), 3);
        $lineas[] = $this->linea('encPARCIALIDADES', (string) max(1, (int) ($datos['parcialidades'] ?? 1)), 3);
        // La cuenta del cliente (ordenante) va en los campos cte*.
        // Aquí va la cuenta de la EMPRESA donde se recibió el pago (beneficiaria), como en el ejemplo oficial.
        $lineas[] = $this->linea('encLUGAREXPED', $lugarExped, 5);
        $lineas[] = $this->linea('encBANCOCLAVESAT', $beneficiaria['clave_sat'], 3);
        $lineas[] = $this->linea('encBANCOCUENTA', $beneficiaria['cuenta'], 30);
        $lineas[] = $this->linea('encBANCOALIAS', $beneficiaria['alias'], 60);
        $lineas[] = $this->linea('encBANCOCLABE', $beneficiaria['clabe'], 20);
        // [encTIPORELACION], [encCFDIRELACION], [encTIPORELACION40], [encCFDIRELACION40] y
        // [encCLAVECONFIRMA] no pueden ir vacíos: se omiten porque el REP no relaciona CFDI previos.
        $lineas[] = $this->linea('encCFDI', !empty($datos['timbrar']) ? 'SI' : 'NO', 2);

        if ($beneficiaria['cuenta'] === '') {
            $this->advertencias['encBANCOCUENTA'] = 'El cliente no tiene una cuenta bancaria en el endpoint ni hay una cuenta configurada en config/rep.php; las líneas de banco del encabezado se omiten.';
        }

        $this->resumen['encabezado'] = [
            'concepto_pago'    => $conceptoPago,
            'serie_pago'       => $seriePago,
            'lugar_expedicion' => $lugarExped,
            // Cuenta del cliente (ordenante)
            'banco'            => $banco ? $banco['banco'] : '',
            'cuenta'           => $banco['cuenta'] ?? '',
            'clabe'            => $banco['clabe'] ?? '',
            'clave_sat'        => $banco['clave_sat'] ?? '',
            // Cuenta de la empresa (beneficiaria)
            'beneficiaria_alias'  => $beneficiaria['alias'],
            'beneficiaria_cuenta' => $beneficiaria['cuenta'],
            'beneficiaria_clabe'  => $beneficiaria['clabe'],
            'beneficiaria_clave'  => $beneficiaria['clave_sat'],
            'beneficiaria_origen' => $beneficiaria['origen'],
        ];

        return $lineas;
    }

     /**
     * [encSERIE] del REP.
     * - Transportactics e Intshipperts: serie fija de su empresa (CPT / CPI).
     * - InTactics: prefijo (CP) + abreviatura de la sucursal → CPNOG, CPZLO, CPTIJ...
     */
    private function seriePagoSucursal(string $sucursal): string
    {
        // Otra empresa emisora: su serie tal cual, sin sucursal
        if (!empty($this->empresa)) {
            $serieEmpresa = strtoupper($this->valorEmpresa('serie_pago'));
            if ($serieEmpresa === '') {
                $this->errores['encSERIE'] = 'Falta la serie del REP de ' . ($this->resumen['emisora'] ?? 'la empresa') . ' en config/rep.php (empresas → serie_pago).';
            }
            return $serieEmpresa;
        }

        $prefijo = strtoupper((string) config('rep.serie_pago', self::SERIE_PAGO));
        $texto = $this->normalizar($sucursal);

        foreach ((array) config('rep.abreviaturas_sucursal', []) as $ciudad => $abreviatura) {
            if (str_contains($texto, strtoupper((string) $ciudad))) {
                $abreviatura = strtoupper(trim((string) $abreviatura));
                // Si ya viene completa en el config (p. ej. serie_pago = CPNOG), no se duplica
                return str_ends_with($prefijo, $abreviatura) ? $prefijo : $prefijo . $abreviatura;
            }
        }

        $this->errores['encSERIE'] = "No hay abreviatura para la sucursal '{$sucursal}' (config/rep.php → abreviaturas_sucursal); no se puede armar la serie del REP.";
        return $prefijo;
    }

        /**
     * Cuenta de la empresa donde se recibió el pago, según el banco receptor del ingreso.
     * Cuenta, CLABE y clave SAT: config/rep.php → cuentas_beneficiarias.
     * Alias ([encBANCOALIAS]): el de CONTPAQi. Primero config/rep.php; si está vacío, el catálogo
     * de bancoContpaqi(). Nunca el texto del select del frontend.
     */
    private function cuentaBeneficiaria(string $bancoReceptor): array
    {
        $clave = $this->normalizar(trim(preg_replace('/\s+/', ' ', $bancoReceptor)));
        $datos = [];

        foreach ((array) config('rep.cuentas_beneficiarias', []) as $nombre => $config) {
            if ($this->normalizar(trim(preg_replace('/\s+/', ' ', (string) $nombre))) === $clave) {
                $datos = (array) $config;
                break;
            }
        }

        $catalogo = $this->bancoContpaqi($bancoReceptor) ?? [];

        $cuenta = $this->soloDigitos((string) ($datos['cuenta'] ?? ''));
        if ($cuenta === '') {
            $cuenta = $this->soloDigitos((string) ($catalogo['cuenta'] ?? ''));
        }

        $clabe    = $this->soloDigitos((string) ($datos['clabe'] ?? ''));
        $claveSat = $this->soloDigitos((string) ($datos['clave_sat'] ?? ''));
        if ($claveSat === '') {
            $claveSat = strlen($clabe) === 18 ? substr($clabe, 0, 3) : $this->claveBancoPorNombre($bancoReceptor);
        }

        if (trim((string) $bancoReceptor) === '') {
            $this->errores['encBANCOALIAS'] = 'El ingreso no tiene banco receptor. Edítalo, selecciona el banco y vuelve a generar el REP.';
            return [];
        }

        $alias = trim((string) ($datos['alias'] ?? ''));
        if ($alias === '') {
            $alias = trim((string) ($catalogo['alias'] ?? ''));
        }
        if ($alias === '') {
            $this->errores['encBANCOALIAS'] = "No hay alias de CONTPAQi para el banco '{$bancoReceptor}' (config/rep.php → cuentas_beneficiarias → alias).";
        }

        return [
            'alias'     => $alias,
            'cuenta'    => $cuenta,
            'clabe'     => strlen($clabe) === 18 ? $clabe : '',
            'clave_sat' => $claveSat,
        ];
    }

    // =====================================================================
    // PASO 3: PAGO (renglones 60 al 63)
    // =====================================================================

    public function bloquePago(array $datos): array
    {
        $fecha = null;
        try {
            $fecha = !empty($datos['fecha']) ? Carbon::parse($datos['fecha']) : null;
        } catch (\Exception $e) {
            $fecha = null;
        }

        if (!$fecha) {
            $this->errores['pagoFECHA'] = 'El ingreso no tiene una fecha de pago válida.';
        }

        $conDocumentos = !empty($datos['con_documentos']);

        $lineas = [];
        $lineas[] = $this->linea('pagoFECHA', $fecha ? $fecha->format('d-m-Y') : '', 10);
        $lineas[] = $this->linea('pagoHORA', '', 10);
        // Solo se expresa cuando no hay documentos a saldar; si los hay, SyncCOM lo calcula
        $lineas[] = $this->linea('pagoIMPORTE', $conDocumentos ? '' : $this->formatearImporte($datos['importe'] ?? 0), 40);
        $lineas[] = $this->linea('pagoFolio', (string) max(0, (int) ($datos['folio_pago'] ?? 0)), 20);

        return $lineas;
    }

    // =====================================================================
    // PASO 4: DOCUMENTOS A SALDAR (renglones 64 al 67)
    // =====================================================================

    public function bloquesSaldar(array $documentos, array $perfil): array
    {
        if (empty($documentos)) {
            $this->errores['saldarDOCUMENTO'] = 'No hay facturas a saldar: el ingreso no tiene operaciones con folio e importe (monto_cfdi).';
            return [];
        }

        $lineas = [];
        $incluirFolio = (bool) config('rep.incluir_folio', self::INCLUIR_FOLIO_EN_SALDAR);
        $incluirUuid  = (bool) config('rep.incluir_uuid', self::INCLUIR_UUID_EN_SALDAR);

        foreach (array_values($documentos) as $i => $documento) {
            $numero  = $i + 1;
            $folio   = $this->soloAlfanumerico((string) ($documento['folio'] ?? ''));
            $serie   = strtoupper(trim((string) ($documento['serie'] ?? '')));
            if ($serie === '') {
                $serie = strtoupper(trim((string) ($perfil['sucursal']['SaldarSERIE'] ?? '')));
            }
            $importe = (float) ($documento['importe'] ?? 0);
            $uuid    = strtoupper(trim((string) ($documento['uuid'] ?? '')));
            $concepto = $this->conceptoFacturaPorSerie($serie, $perfil);

            if ($concepto === '') {
                $this->errores["saldarDOCUMENTO#{$numero}"] = "No hay SaldarDOCUMENTO para la serie '{$serie}' en el endpoint del cliente.";
            }
            if ($importe <= 0) {
                $this->errores["saldarIMPORTE#{$numero}"] = "La factura {$serie} {$folio} no tiene importe.";
            }
            if ($incluirFolio && $folio === '') {
                $this->errores["saldarFOLIO#{$numero}"] = "La factura {$numero} no tiene folio.";
            }
            if (!$incluirFolio && $uuid === '') {
                $this->errores["saldarUUID#{$numero}"] = "No se encontró el UUID de la factura {$serie} {$folio}; sin folio ni UUID, SyncCOM no podría identificarla.";
            }

            $lineas[] = $this->linea('SaldarDOCUMENTO', $concepto, 30);
            $lineas[] = $this->linea('SaldarSERIE', $this->soloCodigo($serie), 7);
            if ($incluirFolio) {
                $lineas[] = $this->linea('SaldarFOLIO', $folio, 20);
            }
            $lineas[] = $this->linea('SaldarImporte', $this->formatearImporte($importe), 40);
            // Sin folio, el UUID siempre se escribe: es lo único que identifica la factura
            if ($uuid !== '' && ($incluirUuid || !$incluirFolio)) {
                $lineas[] = $this->linea((string) config('rep.descriptor_uuid', self::DESCRIPTOR_UUID_SALDAR), $uuid, 36);
            }
        }

        return $lineas;
    }

    /**
     * SaldarDOCUMENTO de la sucursal cuyo SaldarSERIE coincide con la serie de la factura.
     * Si no hay coincidencia, usa el de la sucursal del ingreso.
     */
    private function conceptoFacturaPorSerie(string $serie, array $perfil): string
    {
        // Transportactics / Intshipperts: el concepto de su propia empresa en CONTPAQi
        $conceptoEmpresa = $this->valorEmpresa('saldar_documento');
        if ($conceptoEmpresa !== '') {
            return $conceptoEmpresa;
        }

        foreach ((array) $perfil['sucursales'] as $sucursal) {
            if (strtoupper(trim((string) ($sucursal['SaldarSERIE'] ?? ''))) === $serie && $serie !== '') {
                return trim((string) ($sucursal['SaldarDOCUMENTO'] ?? ''));
            }
        }
        return trim((string) ($perfil['sucursal']['SaldarDOCUMENTO'] ?? ''));
    }

    /**
     * Facturas a saldar desde ingreso_operacion:
     * folio = número de la referencia ("68245 - 6001815 - CLIENTE" → 68245), importe = monto_cfdi.
     * La serie inicial es la de la sucursal; se corrige con la del XML al encontrar el UUID.
     */
    public function documentosDesdeIngreso(IngresoConciliado $ingreso, array $perfil): array
    {
        $serie = $this->valorEmpresa('saldar_serie', strtoupper(trim((string) ($perfil['sucursal']['SaldarSERIE'] ?? ''))));
        $porFolio = [];
        $operacionesPorFolio = [];
        $filasPorFolio = [];
        $soloFactura = $this->empresaEmisora((string) $ingreso->sucursal_origen) === 'INTSHIPPERTS';

        $filas = DB::table('ingreso_operacion')->where('ingreso_id', $ingreso->id)->get();

        // Complemento por operación (anticipos grandes de Manzanillo):
        //  - los renglones que ya tienen complemento nunca se vuelven a saldar
        //  - si hay renglones marcados "Enviar a complemento", el REP lleva solo esos
        $this->filasIncluidas = [];
        $this->porOperacion = false;

        $yaEnviadas = $filas->filter(function ($f) {
            return !empty($f->complemento_pago_id);
        });
        $marcadas = $filas->filter(function ($f) {
            return empty($f->complemento_pago_id) && !empty($f->enviar_complemento);
        });

        if ($marcadas->isNotEmpty()) {
            $this->porOperacion = true;
            $filas = $marcadas->values();
        } elseif ($yaEnviadas->isNotEmpty()) {
            $this->errores['enviar_complemento'] = 'Este ingreso ya tiene complementos por operación. Marca en el desglose las operaciones a enviar ("Enviar a complemento") y guarda antes de generar el REP.';
            return [];
        }

        foreach ($filas as $fila) {
            // Primero el folio de la factura guardado en la operación (en Transportactics / Intshipperts
            // la referencia es el pedimento). Un número de 7 dígitos es un pedimento, no un folio.
            $folio = ltrim($this->soloDigitos((string) ($fila->folio_factura ?? '')), '0');
            if ($folio === '' || strlen($folio) === 7) {
                $folio = $this->extraerFolioFactura((string) $fila->referencia);
            }
            $importe = round((float) ($fila->monto_cfdi ?? 0), 2);

            if ($folio === '' || $importe <= 0) {
                continue;
            }
            $porFolio[$folio] = round(($porFolio[$folio] ?? 0) + $importe, 2);
            $this->filasIncluidas[] = (int) $fila->id;
            $filasPorFolio[$folio][] = (int) $fila->id;

            if (!empty($fila->operacion_id)) {
                $operacionesPorFolio[$folio][] = [
                    'id'   => (int) $fila->operacion_id,
                    'type' => (string) $fila->operacion_type,
                ];
            }
        }

        if (empty($porFolio) && $this->porOperacion) {
            $this->errores['enviar_complemento'] = 'Las operaciones marcadas para complemento no tienen folio de factura u honorarios.';
            return [];
        }

        if (empty($porFolio)) {
            $folios = array_values(array_filter(array_map(function ($texto) {
                return $this->extraerFolioFactura($texto);
            }, explode(',', (string) $ingreso->folio_sc))));

            $importeRespaldo = $soloFactura ? (float) $ingreso->flete : (float) $ingreso->honorarios;
            if (count($folios) === 1 && $importeRespaldo > 0) {
                $porFolio[$folios[0]] = round($importeRespaldo, 2);
                $this->advertencias['saldarIMPORTE'] = 'Sin operaciones con importe: se usó ' . ($soloFactura ? 'el total de la factura' : 'los honorarios del ingreso') . ' para el folio ' . $folios[0] . '.';
            }
        }

        $documentos = [];
        foreach ($porFolio as $folio => $importe) {
            $documentos[] = [
                'folio'       => (string) $folio,
                'importe'     => $importe,
                'serie'       => $serie,
                'operaciones' => $operacionesPorFolio[$folio] ?? [],
                // Renglones de ingreso_operacion de este folio (si la factura es PUE se quitan del REP)
                'filas'       => $filasPorFolio[$folio] ?? [],
            ];
        }

        return $documentos;
    }

    // =====================================================================
    // UUID Y SERIE DE LAS FACTURAS (XML DE LA OPERACIÓN)
    // =====================================================================

    /**
     * Agrega 'uuid' y corrige 'serie' de cada documento con los datos de su XML timbrado.
     */
    public function completarUuids(array $documentos, IngresoConciliado $ingreso, array $perfil): array
    {
        $soloFactura = $this->empresaEmisora((string) $ingreso->sucursal_origen) === 'INTSHIPPERTS';
        $operacionesIngreso = DB::table('ingreso_operacion')
            ->where('ingreso_id', $ingreso->id)
            ->whereNotNull('operacion_id')
            ->get(['operacion_id', 'operacion_type'])
            ->map(function ($fila) {
                return ['id' => (int) $fila->operacion_id, 'type' => (string) $fila->operacion_type];
            })
            ->unique(function ($op) {
                return $op['type'] . '-' . $op['id'];
            })
            ->values()
            ->all();

        $this->resumen['descartadas_pue'] = [];
        $descartar = [];

        foreach ($documentos as $i => $documento) {
            $folio = $this->soloAlfanumerico((string) ($documento['folio'] ?? ''));
            if ($folio === '' || !empty($documento['uuid'])) {
                continue;
            }

            // Primero en las operaciones ligadas a ese folio; si no está, en todas las del ingreso
            $operaciones = !empty($documento['operaciones']) ? $documento['operaciones'] : [];
            foreach ($operacionesIngreso as $op) {
                if (!in_array($op, $operaciones, true)) {
                    $operaciones[] = $op;
                }
            }

            $encontrado = null;
            foreach ($operaciones as $op) {
                $encontrado = $this->buscarXmlFactura($op['type'], $op['id'], $folio, (string) ($documento['serie'] ?? ''));
                if ($encontrado) {
                    break;
                }
            }

            if (!$encontrado) {
                if ($soloFactura) {
                    $this->errores["saldarIMPORTE#{$folio}"] = "No se encontró el XML de la factura Intshipperts {$folio}; sin él no se puede saber su total.";
                } else {
                    $this->advertencias["saldarUUID#{$folio}"] = "No se encontró el XML timbrado del folio {$folio} entre los archivos de la operación.";
                }
                continue;
            }

            // Factura PUE: ya está pagada en una exhibición, no lleva complemento de pago
            $metodoPago = strtoupper(trim((string) ($encontrado['metodo_pago'] ?? '')));
            if ($metodoPago === 'PUE') {
                $etiqueta = trim(($encontrado['serie'] ?: ($documento['serie'] ?? '')) . ' ' . ($encontrado['folio_numero'] ?: $folio));
                $this->resumen['descartadas_pue'][] = $etiqueta;
                $this->advertencias["saldarPUE#{$folio}"] = "La factura {$etiqueta} es PUE: no lleva complemento de pago y se quitó del REP"
                    . (!empty($documento['importe']) ? ' (importe ' . number_format((float) $documento['importe'], 2) . ').' : '.');
                $descartar[] = $i;
                // Sus renglones no quedan ligados al complemento
                if (!empty($documento['filas'])) {
                    $this->filasIncluidas = array_values(array_diff($this->filasIncluidas, $documento['filas']));
                }
                continue;
            }

            $documentos[$i]['uuid'] = $encontrado['uuid'];
            $documentos[$i]['metodo_pago'] = $metodoPago;
            $documentos[$i]['receptor'] = [
                'rfc'     => $encontrado['receptor_rfc'] ?? '',
                'nombre'  => $encontrado['receptor_nombre'] ?? '',
                'cp'      => $encontrado['receptor_cp'] ?? '',
                'regimen' => $encontrado['receptor_regimen'] ?? '',
            ];
            if ($encontrado['folio_numero'] !== '') {
                $documentos[$i]['folio'] = $encontrado['folio_numero'];
            }

            // La serie real es la del XML (un REP de Nogales puede saldar facturas ZLO)
            if ($encontrado['serie'] !== '') {
                $documentos[$i]['serie'] = $encontrado['serie'];
                if ($soloFactura && $encontrado['total'] > 0) {
                    $documentos[$i]['importe'] = round((float) $encontrado['total'], 2);
                    continue;
                }
            }

            // En pagos parciales el importe es menor al total; solo se avisa si lo excede
            $importe = (float) ($documento['importe'] ?? 0);
            if ($encontrado['total'] > 0 && $importe - $encontrado['total'] > 0.01) {
                $this->advertencias["saldarIMPORTE#{$folio}"] = sprintf(
                    'El importe a saldar de %s %s (%s) es mayor al total de la factura (%s).',
                    $encontrado['serie'],
                    $folio,
                    number_format($importe, 2),
                    number_format($encontrado['total'], 2)
                );
            }
        }

        foreach ($descartar as $i) {
            unset($documentos[$i]);
        }

        return array_values($documentos);
    }

    /**
     * Busca entre los XML de una operación (y de su padre) el de la factura con ese folio.
     * Se descartan los REP (TipoDeComprobante P) y se prefiere el que coincide en serie.
     */
    private function buscarXmlFactura(string $operacionType, int $operacionId, string $folio, string $serie)
    {
        $tipoApi = $this->tipoApiOperacion($operacionType);
        if ($tipoApi === null || $operacionId <= 0) {
            return null;
        }

        $ids = [$operacionId];
        $tabla = $tipoApi === 'importaciones' ? 'operaciones_importacion' : 'operaciones_exportacion';
        $llave = $tipoApi === 'importaciones' ? 'id_importacion' : 'id_exportacion';
        $padre = DB::table($tabla)->where($llave, $operacionId)->value('parent');
        if (!empty($padre)) {
            $ids[] = (int) $padre;
        }

        $folioBuscado = ltrim($this->soloDigitos($folio), '0');
        $serieBuscada = strtoupper(trim($serie));
        $sinCoincidirSerie = null;

        foreach ($ids as $id) {
            foreach ($this->archivosXmlDeOperacion($tipoApi, $id) as $urlXml) {
                $datos = $this->leerXmlFactura($urlXml);
                if (!$datos || $datos['uuid'] === '' || $datos['tipo'] === 'P') {
                    continue;
                }
                if ($folioBuscado === '' || $datos['folio_numero'] !== $folioBuscado) {
                    continue;
                }
                if ($serieBuscada === '' || $datos['serie'] === $serieBuscada) {
                    return $datos;
                }
                $sinCoincidirSerie = $sinCoincidirSerie ?: $datos;
            }
        }

        return $sinCoincidirSerie;
    }

    private function archivosXmlDeOperacion(string $tipoApi, int $operacionId): array
    {
        $llave = $tipoApi . '-' . $operacionId;
        if (array_key_exists($llave, $this->cacheArchivos)) {
            return $this->cacheArchivos[$llave];
        }

        return $this->cacheArchivos[$llave] = $this->descargarListaXml($tipoApi, $operacionId);
    }

    private function descargarListaXml(string $tipoApi, int $operacionId): array
    {
        try {
            $url = sprintf(self::URL_ARCHIVOS_OPERACION, $tipoApi, $operacionId);
            $respuesta = Http::withoutVerifying()->timeout(10)->get($url);

            if (!$respuesta->successful() || !is_array($respuesta->json())) {
                return [];
            }

            $urls = [];
            foreach ($respuesta->json() as $archivo) {
                if (!is_array($archivo)) {
                    continue;
                }
                $nombre = (string) ($archivo['name'] ?? '');
                if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'xml') {
                    continue;
                }
                $urlArchivo = $archivo['url']['normal'] ?? (is_string($archivo['url'] ?? null) ? $archivo['url'] : null);
                if ($urlArchivo) {
                    $urls[] = $urlArchivo;
                }
            }
            return $urls;
        } catch (\Exception $e) {
            Log::warning('[REP] No se pudieron leer los archivos de la operación', [
                'tipo' => $tipoApi,
                'id' => $operacionId,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Descarga un XML (con respaldo en el CDN) y extrae UUID, tipo, folio, serie, total, lugar de expedición y receptor.
     */
    private function leerXmlFactura(string $url)
    {
        if (array_key_exists($url, $this->cacheXml)) {
            return $this->cacheXml[$url];
        }

        $xml = null;
        try {
            $headers = ['User-Agent' => 'Mozilla/5.0'];
            $respuesta = Http::withoutVerifying()->withHeaders($headers)->timeout(15)->get($url);
            $xml = $respuesta->successful() ? $respuesta->body() : null;

            if (!$xml) {
                $respuestaAlt = Http::withoutVerifying()->withHeaders($headers)->timeout(15)
                    ->get(self::URL_CDN_UPLOADS . basename($url));
                $xml = $respuestaAlt->successful() ? $respuestaAlt->body() : null;
            }
        } catch (\Exception $e) {
            $xml = null;
        }

        if (!$xml) {
            return $this->cacheXml[$url] = null;
        }

        $uuid = '';
        if (preg_match('/TimbreFiscalDigital[^>]*\sUUID\s*=\s*["\']([0-9A-Fa-f\-]{36})["\']/s', $xml, $m)) {
            $uuid = strtoupper($m[1]);
        }

        $atributo = function ($nombre, $atributos) {
            return preg_match('/\s' . $nombre . '\s*=\s*["\']([^"\']*)["\']/', $atributos, $m) ? trim($m[1]) : '';
        };

        $datos = [
            'uuid' => $uuid, 'tipo' => '', 'folio' => '', 'folio_numero' => '', 'serie' => '', 'total' => 0.0, 'lugar_expedicion' => '',
            'metodo_pago' => '',
            'receptor_rfc' => '', 'receptor_nombre' => '', 'receptor_cp' => '', 'receptor_regimen' => '',
        ];

        if (preg_match('/<(?:\w+:)?Comprobante\b([^>]*)>/s', $xml, $mComp)) {
            $attrs = $mComp[1];
            $datos['tipo']  = strtoupper($atributo('TipoDeComprobante', $attrs));
            $folioCrudo = $atributo('Folio', $attrs);
            if (str_contains($folioCrudo, '_')) {
                $partesFolio = explode('_', $folioCrudo);
                $folioCrudo = end($partesFolio);
            }
            $datos['folio'] = $this->soloAlfanumerico($folioCrudo);
            $datos['folio_numero'] = ltrim($this->soloDigitos($folioCrudo), '0');
            $datos['serie'] = strtoupper($atributo('Serie', $attrs));
            $datos['total'] = (float) str_replace(',', '', $atributo('Total', $attrs));
            $datos['lugar_expedicion'] = $this->soloDigitos($atributo('LugarExpedicion', $attrs));
            $datos['metodo_pago'] = strtoupper($atributo('MetodoPago', $attrs));
        }

        // Receptor: a quién se emitió la factura (puede ser otra razón social del cliente)
        if (preg_match('/<(?:\w+:)?Receptor\b([^>]*)\/?>/s', $xml, $mRec)) {
            $attrsRec = $mRec[1];
            $datos['receptor_rfc']     = $this->soloRfc($atributo('Rfc', $attrsRec));
            $datos['receptor_nombre']  = html_entity_decode($atributo('Nombre', $attrsRec), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $datos['receptor_cp']      = $this->soloDigitos($atributo('DomicilioFiscalReceptor', $attrsRec));
            $datos['receptor_regimen'] = $this->soloDigitos($atributo('RegimenFiscalReceptor', $attrsRec));
        }

        return $this->cacheXml[$url] = $datos;
    }

    private function tipoApiOperacion(string $operacionType)
    {
        $tipo = strtoupper($operacionType);
        if (str_contains($tipo, 'IMPORTACION')) {
            return 'importaciones';
        }
        if (str_contains($tipo, 'EXPORTACION')) {
            return 'exportaciones';
        }
        return null;
    }

    /**
     * Folio de factura dentro de una referencia: "68245 - 6001815 - CLIENTE" → "68245",
     * "F - 68370" → "68370", "ZLO6478" → "6478". Descarta números de 7 dígitos (pedimentos).
     */
    public function extraerFolioFactura(string $texto): string
    {
        $texto = strtoupper(trim($texto));
        $texto = preg_replace('/^(F|SC|TR)\s*[-:]\s*/', '', $texto);
        $primerSegmento = trim(preg_split('/\s+-\s+|\//', $texto)[0] ?? '');

        if (preg_match_all('/\d+/', $primerSegmento, $m)) {
            foreach ($m[0] as $numero) {
                if (strlen($numero) !== 7) {
                    return ltrim($numero, '0') !== '' ? ltrim($numero, '0') : $numero;
                }
            }
        }
        return '';
    }

    // =====================================================================
    // FACTURA A OTRA RAZÓN SOCIAL: EL REP VA A NOMBRE DEL RECEPTOR DEL XML
    // =====================================================================

    /**
     * Si la factura se emitió a una razón social distinta a la del perfil, cambia el perfil
     * (datos fiscales y cteCodigo) por el de esa razón social, buscándola en el endpoint:
     * primero la razón social principal y luego "otras_razones_sociales".
     * Regresa null (con error) si no se puede identificar.
     */
    private function perfilSegunReceptor(array $perfil, array $json, array $documentos, string $sucursalIngreso): ?array
    {
        // Receptor de cada factura (lo llena completarUuids desde el XML)
        $receptores = [];
        foreach ($documentos as $documento) {
            $receptor = $documento['receptor'] ?? null;
            if (!is_array($receptor) || ($receptor['rfc'] === '' && $receptor['nombre'] === '')) {
                continue;
            }
            $receptores[$this->llaveReceptor($receptor)] = $receptor;
        }

        // Sin XML no hay con qué comparar: se queda el perfil del endpoint
        if (empty($receptores)) {
            return $perfil;
        }

        if (count($receptores) > 1) {
            $nombres = array_map(function ($r) {
                return trim($r['nombre'] . ' (' . $r['rfc'] . ')');
            }, array_values($receptores));
            $this->errores['cteRFC'] = 'Las facturas del REP se emitieron a razones sociales distintas: ' . implode(', ', $nombres)
                . '. Genera un REP por cada razón social.';
            return null;
        }

        $receptor = reset($receptores);

        // La factura está a nombre de la razón social que ya trae el perfil
        if ($this->esMismoReceptor($receptor, (array) ($perfil['campos'] ?? []))) {
            return $perfil;
        }

        // Razón social principal y otras razones sociales del endpoint
        $candidatos = [[
            'id'         => null,
            'campos'     => (array) ($json['campos'] ?? []),
            'sucursales' => (array) ($perfil['datos_tipo']['sucursales'] ?? []),
        ]];
        foreach ((array) ($json['otras_razones_sociales'] ?? []) as $otra) {
            $candidatos[] = [
                'id'         => $otra['id'] ?? null,
                'campos'     => (array) ($otra['campos'] ?? []),
                'sucursales' => (array) ($otra['sucursales'] ?? []),
            ];
        }

        foreach ($candidatos as $candidato) {
            if (!$this->esMismoReceptor($receptor, $candidato['campos'])) {
                continue;
            }

            // cteCodigo de CONTPAQi de esa razón social para la sucursal del ingreso
            $sucursalJson = !empty($candidato['sucursales'])
                ? $this->buscarSucursalEndpoint($candidato['sucursales'], $this->normalizar($sucursalIngreso))
                : null;

            if ($sucursalJson === null || trim((string) ($sucursalJson['cteCodigo'] ?? '')) === '') {
                $this->errores['cteCODIGO'] = "La factura se emitió a {$receptor['nombre']} ({$receptor['rfc']}), "
                    . "pero esa razón social no tiene código de CONTPAQi (cteCodigo) para la sucursal '{$sucursalIngreso}' en el endpoint del cliente.";
                return null;
            }

            $perfil['campos'] = $candidato['campos'];
            $perfil['sucursal'] = $sucursalJson;
            $perfil['sucursales'] = $candidato['sucursales'];
            $perfil['razon_social_alterna'] = $candidato['id'];

            $this->advertencias['razon_social'] = "La factura está a nombre de {$receptor['nombre']} ({$receptor['rfc']}); el REP se generó a esa razón social.";

            $this->resumen['perfil'] = array_merge((array) ($this->resumen['perfil'] ?? []), [
                'razon_social' => $candidato['campos']['cteRAZONSOCIAL'] ?? $receptor['nombre'],
                'rfc'          => $candidato['campos']['cteRFC'] ?? $receptor['rfc'],
                'sucursal'     => $sucursalJson['sucursal'] ?? '',
                'cte_codigo'   => $sucursalJson['cteCodigo'] ?? '',
                'otra_razon'   => $candidato['id'],
            ]);

            Log::info('[REP] Perfil cambiado al receptor de la factura', [
                'empresa_id' => $perfil['empresa_id'] ?? null,
                'receptor'   => $receptor,
                'cte_codigo' => $sucursalJson['cteCodigo'] ?? null,
            ]);

            return $perfil;
        }

        $this->errores['cteRFC'] = "La factura se emitió a {$receptor['nombre']} ({$receptor['rfc']}), que no está registrada como razón social del cliente "
            . "en el endpoint. Agrégala en \"otras razones sociales\" con sus datos fiscales y su código de CONTPAQi.";

        Log::warning('[REP] Receptor de la factura no encontrado en el endpoint', [
            'empresa_id' => $perfil['empresa_id'] ?? null,
            'receptor'   => $receptor,
            'rfc_perfil' => $perfil['campos']['cteRFC'] ?? null,
        ]);

        return null;
    }

    /** RFC genérico (extranjero o público en general): se compara por nombre */
    private function esRfcGenerico(string $rfc): bool
    {
        return in_array($rfc, ['XEXX010101000', 'XAXX010101000'], true);
    }

    private function llaveReceptor(array $receptor): string
    {
        $rfc = $this->soloRfc((string) ($receptor['rfc'] ?? ''));
        return ($rfc === '' || $this->esRfcGenerico($rfc))
            ? 'N:' . $this->nombreFiscalNormalizado((string) ($receptor['nombre'] ?? ''))
            : 'R:' . $rfc;
    }

    /** ¿Los datos fiscales del endpoint corresponden al receptor del XML? */
    private function esMismoReceptor(array $receptor, array $campos): bool
    {
        $rfcXml = $this->soloRfc((string) ($receptor['rfc'] ?? ''));
        $rfcCampos = $this->soloRfc((string) ($campos['cteRFC'] ?? ''));

        if ($rfcXml !== '' && !$this->esRfcGenerico($rfcXml)) {
            return $rfcXml === $rfcCampos;
        }

        // RFC genérico: mismo RFC y mismo nombre
        if ($rfcCampos !== '' && $rfcCampos !== $rfcXml) {
            return false;
        }
        $nombreXml = $this->nombreFiscalNormalizado((string) ($receptor['nombre'] ?? ''));
        $nombreCampos = $this->nombreFiscalNormalizado((string) ($campos['cteRAZONSOCIAL'] ?? ''));
        return $nombreXml !== '' && $nombreXml === $nombreCampos;
    }

    /** Nombre sin acentos, signos ni régimen societario ("Fine Mexican Food Products, Inc." → "FINE MEXICAN FOOD PRODUCTS") */
    private function nombreFiscalNormalizado(string $nombre): string
    {
        $nombre = $this->normalizar($nombre);
        $nombre = preg_replace('/[^A-Z0-9 ]/', ' ', $nombre);
        $nombre = preg_replace('/\s+/', ' ', $nombre);
        $nombre = preg_replace('/\b(S ?A ?P ?I|S ?A|S ?C|S ?DE ?R ?L|DE ?C ?V|DE|R ?L|C ?V|LLC|INC|CORP|CO|LTD|LIMITED|LP)\b/', ' ', $nombre);
        return trim(preg_replace('/\s+/', ' ', $nombre));
    }

    // =====================================================================
    // ARMADO DEL ARCHIVO
    // =====================================================================

    public function construirTexto(array $lineas, bool $ansi = false): string
    {
        if (self::OMITIR_LINEAS_VACIAS) {
            $lineas = $this->quitarLineasVacias($lineas);
        }

        $texto = rtrim(implode(self::FIN_DE_LINEA, $lineas));

        if ($ansi) {
            $convertido = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $texto);
            if ($convertido !== false) {
                $texto = $convertido;
            }
        }

        return $texto;
    }

    public function quitarLineasVacias(array $lineas): array
    {
        return array_values(array_filter($lineas, function ($linea) {
            return !preg_match('/^\[[A-Za-z0-9]+\]\s*$/', $linea);
        }));
    }

    public function errores(): array
    {
        return $this->errores;
    }

    public function tieneErrores(): bool
    {
        return !empty($this->errores);
    }

    public function advertencias(): array
    {
        return $this->advertencias;
    }

    /** Datos usados en la última generación: perfil del cliente, encabezado y documentos */
    public function resumen(): array
    {
        return $this->resumen;
    }

    public function filasIncluidas(): array
    {
        return array_values(array_unique($this->filasIncluidas));
    }

    /** true si el último REP se armó solo con las operaciones marcadas "Enviar a complemento" */
    public function esPorOperacion(): bool
    {
        return $this->porOperacion;
    }

    /** 1 = Pesos, 2 = Dólares según la cuenta receptora */
    public function monedaPorBanco($banco): int
    {
        $bancoUpper = strtoupper((string) $banco);
        $esDolares = str_contains($bancoUpper, 'DLLS') || str_contains($bancoUpper, 'USD')
            || str_contains($bancoUpper, 'DOLARES') || str_contains($bancoUpper, 'DLL');

        return $esDolares ? 2 : 1;
    }

    // =====================================================================
    // AUXILIARES
    // =====================================================================

    /** INTACTICS, TRANSPORTACTICS o INTSHIPPERTS según la sucursal del ingreso */
    public function empresaEmisora(string $sucursal): string
    {
        $s = strtoupper($sucursal);
        if (str_contains($s, 'TRANSPORTACTIC')) {
            return 'TRANSPORTACTICS';
        }
        if (str_contains($s, 'INTSHIPPERT')) {
            return 'INTSHIPPERTS';
        }
        return 'INTACTICS';
    }

    /** Valor de config/rep.php → empresas.{emisora}; si está vacío (o es InTactics) regresa $default */
    private function valorEmpresa(string $clave, string $default = ''): string
    {
        $valor = trim((string) ($this->empresa[$clave] ?? ''));
        return $valor !== '' ? $valor : $default;
    }

    private function linea(string $descriptor, $valor, int $longitudMaxima): string
    {
        $valor = $this->limpiar((string) $valor);

        if (mb_strlen($valor, 'UTF-8') > $longitudMaxima) {
            $valor = rtrim(mb_substr($valor, 0, $longitudMaxima, 'UTF-8'));
        }

        return '[' . $descriptor . ']' . $valor;
    }

    private function limpiar(string $valor): string
    {
        $valor = str_replace(["\r", "\n", "\t", '[', ']'], ' ', $valor);
        $valor = preg_replace('/\s{2,}/', ' ', $valor);
        return trim($valor);
    }

    private function campo(array $campos, string $clave): string
    {
        $valor = $campos[$clave] ?? '';
        return is_scalar($valor) ? trim((string) $valor) : '';
    }

    private function requerido(string $descriptor, string $valor, string $mensaje)
    {
        if (trim($valor) === '') {
            $this->errores[$descriptor] = $mensaje;
        }
    }

    private function mayus(string $valor): string
    {
        return mb_strtoupper($valor, 'UTF-8');
    }

    /** Mayúsculas sin acentos, para comparar nombres de sucursales */
    private function normalizar(string $valor): string
    {
        $valor = mb_strtoupper($valor, 'UTF-8');
        return strtr($valor, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
    }

    private function claveBancoPorNombre(string $banco): string
    {
        $bancoUpper = $this->normalizar($banco);
        foreach (self::CLAVES_BANCO_SAT as $nombre => $clave) {
            if (str_contains($bancoUpper, $nombre)) {
                return $clave;
            }
        }
        return '';
    }

    private function formatearImporte($importe): string
    {
        return number_format((float) $importe, 2, '.', '');
    }

    private function formatearTipoCambio($tipoCambio): string
    {
        $tc = (float) $tipoCambio;
        if ($tc <= 1) {
            return '1';
        }
        return rtrim(rtrim(number_format($tc, 4, '.', ''), '0'), '.');
    }

    private function soloDigitos(string $valor): string
    {
        return preg_replace('/[^0-9]/', '', $valor);
    }

    private function soloAlfanumerico(string $valor): string
    {
        return preg_replace('/[^0-9a-zA-Z]/', '', $valor);
    }

    private function soloCodigo(string $valor): string
    {
        return preg_replace('/[^0-9a-zA-Z\-]/', '', $valor);
    }

    private function soloRfc(string $valor): string
    {
        return preg_replace('/[^0-9A-Z&Ñ]/u', '', mb_strtoupper($valor, 'UTF-8'));
    }

    private function primerCorreo(string $valor): string
    {
        foreach (preg_split('/[,;\s]+/', $valor) as $correo) {
            if (filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                return $correo;
            }
        }
        return '';
    }
}