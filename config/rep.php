<?php

/*
|--------------------------------------------------------------------------
| Recibo Electrónico de Pago (REP) - SyncCOM
|--------------------------------------------------------------------------
|
| Configuración que usa App\Services\GeneradorTxtRep.
| Guardarla aquí evita perderla cuando se reemplaza el archivo del servicio.
|
*/

return [

    /*
    | Endpoint con los datos fiscales y de CONTPAQi del cliente.
    | %d se reemplaza por el id de la empresa (ingresos_conciliados.cliente_id).
    */
    'url_datos_empresa' => env('REP_URL_DATOS_EMPRESA', 'https://sistema.intactics.com/v3/empresas/%d/rep-compaq-momentaneo'),

    'aviso_sin_timbrar' => [
        // Segundos después de generar el TXT para revisar si ya hay XML y PDF
        // (producción: 15 minutos; local: 30 segundos para pruebas)
        'segundos' => env('APP_ENV') === 'production' ? 900 : 30,

        // Ruta de php.exe para lanzar la revisión en segundo plano
        'php'      => 'C:\\xampp\\php\\php.exe',

        'correos'  => env('APP_ENV') === 'production'
            ? [
                'carlos.perez@intactics.com',
                'jose.sibrian@intactics.com',
                'fernando.romero@intactics.com',
                'sayda.leyva@intactics.com',
                'sonia.gomez@intactics.com',
            ]
            : [
                'carlos.perez@intactics.com',
            ],
    ],


    /*
    | Concepto del REP en CONTPAQi ([encDOCUMENTO]) por sucursal de InTactics:
    | "Pago del Cliente SOL 4.0 <sucursal>". La llave es la abreviatura de la sucursal.
    | Transportactics e Intshipperts usan el de su bloque en 'empresas'.
    */
    'conceptos_pago' => [
        'NOG' => env('REP_CONCEPTO_PAGO_NOG', '100014.02026'), // Nogales
        'TIJ' => env('REP_CONCEPTO_PAGO_TIJ', '100014.12026'), // Tijuana
        'NL'  => env('REP_CONCEPTO_PAGO_NL',  '100014.22026'), // Nuevo Laredo
        'ZLO' => env('REP_CONCEPTO_PAGO_ZLO', '100014.32026'), // Manzanillo
        'MXL' => env('REP_CONCEPTO_PAGO_MXL', '100014.42026'), // Mexicali
        'VER' => env('REP_CONCEPTO_PAGO_VER', '100014.52026'), // Veracruz
        'ALT' => env('REP_CONCEPTO_PAGO_ALT', '100014.62026'), // Altamira
        'ENS' => env('REP_CONCEPTO_PAGO_ENS', '100014.72026'), // Ensenada
    ],

    /*
    | Cómo se reconoce la sucursal del ingreso (sucursal_origen) o la serie de la factura.
    */
    'sucursales_rep' => [
        'NOGALES'    => 'NOG',
        'TIJUANA'    => 'TIJ',
        'LAREDO'     => 'NL',
        'MANZANILLO' => 'ZLO',
        'MEXICALI'   => 'MXL',
        'VERACRUZ'   => 'VER',
        'ALTAMIRA'   => 'ALT',
        'ENSENADA'   => 'ENS',
        // Series de factura que equivalen a una sucursal
        'NLD'        => 'NL',
        'LRD'        => 'NL',
    ],

    /*
    | Respaldo si la sucursal no se reconoce. Vacío = no se genera el REP (marca error).
    */
    'concepto_pago' => env('REP_CONCEPTO_PAGO', ''),
    'serie_pago'    => env('REP_SERIE_PAGO', 'CP'),
    'abreviaturas_sucursal' => [
        'NOGALES'    => 'NOG',
        'LAREDO'     => 'NL',
        'TIJUANA'    => 'TIJ',
        'MEXICALI'   => 'MXL',
        'MANZANILLO' => 'ZLO',
        'VERACRUZ'   => 'VER',
        'ALTAMIRA'   => 'ALT',
        'ENSENADA'   => 'ENS',
    ],

    /*
    | Documentos a saldar: concepto + serie + folio (guía técnica de SyncCOM, nov. 2026).
    | El SDK de CONTPAQi obtiene el UUID por su cuenta; aquí solo se lee del XML para validar.
    */
    'incluir_uuid'    => env('REP_INCLUIR_UUID', false),

    'incluir_folio'   => env('REP_INCLUIR_FOLIO', true),
    'descriptor_uuid' => env('REP_DESCRIPTOR_UUID', 'saldarUUID'),

    /*
    | Cuentas de Intactics donde se reciben los pagos (cuenta BENEFICIARIA del REP):
    | [encBANCOCLAVESAT], [encBANCOCUENTA], [encBANCOALIAS] y [encBANCOCLABE].
    | La llave es el texto exacto del banco receptor del ingreso.
    | Captura el número de cuenta completo (10 dígitos) y, si la tienes, la CLABE (18 dígitos).
    | Mientras la cuenta esté vacía, esas líneas se omiten y el comando muestra una advertencia.
    | (La cuenta del CLIENTE, ordenante, se toma del endpoint y va en los campos cte*.)
    */
    'cuentas_beneficiarias' => [

        // ---------------- InTactics SC (INT081028GF0) - Pesos ----------------
        // 'alias' = nombre de la cuenta tal como está en el catálogo de cuentas de CONTPAQi ([encBANCOALIAS])
        'BBVA REC NOG 2749'      => ['clave_sat' => '012', 'cuenta' => '0167692749', 'clabe' => '012778001676927496', 'alias' => 'BANCOMER RECEPTORA 2749'],           // Nogales
        'BBVA REC LRD 1199'      => ['clave_sat' => '012', 'cuenta' => '0105831199', 'clabe' => '012778001058311992', 'alias' => 'BBVA RECEPTORA NUEVO LAREDO 1199'],  // Nuevo Laredo
        'BBVA REC TIJ 1465'      => ['clave_sat' => '012', 'cuenta' => '0196951465', 'clabe' => '012778001969514655', 'alias' => 'BBVA RECAUDADORA TIJUANA'],          // Tijuana
        'BBVA REC MXL 2461'      => ['clave_sat' => '012', 'cuenta' => '0113642461', 'clabe' => '012778001136424617', 'alias' => 'BBVA RECEPTORA MEXICALI 2461'],      // Mexicali
        // Santander: cuenta de 11 dígitos (65-50653130-6); se usan los primeros 10, igual que en el REP timbrado
        'Santander Rec Nog 1306' => ['clave_sat' => '014', 'cuenta' => '6550653130', 'clabe' => '014778655065313065', 'alias' => 'SANTANDER RECAUDADORA.'],            // Nogales (el alias en CONTPAQi lleva el punto final)
        'Santander Rec Zlo'      => ['clave_sat' => '014', 'cuenta' => '6550996937', 'clabe' => '014778655099693780', 'alias' => 'SANTANDER RECAUD ZLO'],              // Manzanillo 65-50996937-8
        'Santander Rec Ver'      => ['clave_sat' => '014', 'cuenta' => '6551053646', 'clabe' => '', 'alias' => 'SANTANDER RECAUD VERACRUZ'],                          // Veracruz

        // Cuentas de impuestos (en CONTPAQi). La llave debe ser igual al nombre del banco en el select del frontend.
        'Santander Imp Reynosa'  => ['clave_sat' => '014', 'cuenta' => '65510473802', 'clabe' => '', 'alias' => 'SANTANDER IMP REYNOSA'],
        'Santander Imp Ver 9474' => ['clave_sat' => '014', 'cuenta' => '65510539474', 'clabe' => '', 'alias' => 'SANTANDER IMPUESTOS VERACRUZ 9474'],

        // Sin datos en los documentos recibidos (capturar cuando se tengan)
        'BBVA REC ZLO 9378'      => ['clave_sat' => '012', 'cuenta' => '', 'clabe' => '', 'alias' => ''],
        'BBVA REC VER 6464'      => ['clave_sat' => '012', 'cuenta' => '', 'clabe' => '', 'alias' => ''],
        'BBVA REC REY 3802'      => ['clave_sat' => '012', 'cuenta' => '', 'clabe' => '', 'alias' => ''],
        'BBVA REC ALT'           => ['clave_sat' => '012', 'cuenta' => '', 'clabe' => '', 'alias' => ''],
        'BBVA REC ENS'           => ['clave_sat' => '012', 'cuenta' => '', 'clabe' => '', 'alias' => ''],

        // ---------------- InTactics SC - Dólares ----------------
        // Las mismas cuentas para todas las sucursales de InTactics (el REP toma la que diga el banco receptor del ingreso)
        'Santander DLLS 2628'     => ['clave_sat' => '014', 'cuenta' => '8250084262', 'clabe' => '014778825008426286', 'alias' => 'SANTANDER DLLS 2628'],
        'Santander DLLS Nog 2628' => ['clave_sat' => '014', 'cuenta' => '8250084262', 'clabe' => '014778825008426286', 'alias' => 'SANTANDER DLLS 2628'],         // Nogales 82500842628
        'Santander Dlls ZLO 6205' => ['clave_sat' => '014', 'cuenta' => '8250113620', 'clabe' => '014778825011362052', 'alias' => 'SANTANDER DLLS ZLO 6205'],     // Manzanillo 82-50113620-5

        // ---------------- Intshipperts (INT2512223A1) ----------------
        'BBVA Rec Intshipperts 1586' => ['clave_sat' => '012', 'cuenta' => '0126671586', 'clabe' => '012778001266715869', 'alias' => 'BBVA RECAUDADORA'],
        // Otra cuenta de Intshipperts en CONTPAQi (no es banco receptor de ingresos):
        //   0126672108 / CLABE 012778001266721086 → alias "BBVA IMPUESTOS"

        // ---------------- Transportactics (TRA180712V36) ----------------
        // En el catálogo de bancos receptores dice 1903; la terminación correcta de la BBVA es 7903 (CLABE ...007903)
        'BBVA Rec Transpo 1903'       => ['clave_sat' => '012', 'cuenta' => '0113100790', 'clabe' => '012778001131007903', 'alias' => 'BBVA RECAUDADORA TRANSPORTACTICS 7903'],
        'Santander Rec Transpo 1347'  => ['clave_sat' => '014', 'cuenta' => '6550711134', 'clabe' => '', 'alias' => 'SANTANDER RECAUDADORA 1347'],  // 65-50711134-7
        'Santander DLLS Transpo 5154' => ['clave_sat' => '014', 'cuenta' => '8250089515', 'clabe' => '', 'alias' => 'SANTANDER DOLARES 5154'],      // 82-50089515-4
    ],

    /*
    | Datos de CONTPAQi de las otras empresas emisoras. Transportactics e Intshipperts son
    | empresas distintas en CONTPAQi (otro RFC), así que sus conceptos y series no son los de InTactics.
    | Si un valor está vacío, el REP de esa empresa NO se genera (para no mandar datos de InTactics).
    |   concepto_pago    [encDOCUMENTO]    Concepto del REP (mismo formato que en InTactics, p. ej. 100014.02026)
    |   serie_pago       [encSERIE]        Serie del REP
    |   saldar_documento [SaldarDOCUMENTO] Concepto de la factura que se salda
    |   saldar_serie     [SaldarSERIE]     Serie de la factura (si el XML no la trae)
    |   lugar_expedicion [encLUGAREXPED]   CP de expedición de la empresa (opcional; si no, el del endpoint)
    */
    'empresas' => [
        'TRANSPORTACTICS' => [
            // 1041 Pago del cliente SOL 40
            'concepto_pago'    => env('REP_TRANSPO_CONCEPTO_PAGO', '1041'),
            'serie_pago'       => env('REP_TRANSPO_SERIE_PAGO', 'CPT'),
            'abreviaturas_sucursal' => [
                'NOGALES'    => 'NOG',
                'LAREDO'     => 'NLD',
                'TIJUANA'    => 'TIJ',
                'MEXICALI'   => 'MXL',
                'MANZANILLO' => 'ZLO',
                'VERACRUZ'   => 'VER',
                'ALTAMIRA'   => 'ALT',
                'ENSENADA'   => 'ENS',
            ],
            'saldar_documento' => env('REP_TRANSPO_SALDAR_DOCUMENTO', '520174.0'),
            'saldar_serie'     => env('REP_TRANSPO_SALDAR_SERIE', ''),
            'saldar_series'    => [
                'NOGALES'    => 'NOG',
                'LAREDO'     => 'NLD',
                'TIJUANA'    => 'TIJ',
                'MEXICALI'   => 'MXL',
                'MANZANILLO' => 'ZLO',
                'VERACRUZ'   => 'VER',
                'ALTAMIRA'   => 'ALT',
                'ENSENADA'   => 'ENS',
            ],
            'lugar_expedicion' => env('REP_TRANSPO_LUGAR_EXPEDICION', ''),
        ],
        'INTSHIPPERTS' => [
            // 101 Pago del cliente SOL
            'concepto_pago'    => env('REP_INTSHIPPERTS_CONCEPTO_PAGO', '101'),
            'serie_pago'       => env('REP_INTSHIPPERTS_SERIE_PAGO', 'CPI'),
            'saldar_documento' => env('REP_INTSHIPPERTS_SALDAR_DOCUMENTO', '520174.0'),
            'saldar_serie'     => env('REP_INTSHIPPERTS_SALDAR_SERIE', 'ZLO'),
            'lugar_expedicion' => env('REP_INTSHIPPERTS_LUGAR_EXPEDICION', ''),
        ],
    ],

    /*
    | Respaldo del código postal de expedición por sucursal, solo si el endpoint
    | no trae encLUGAREXPED. Normalmente no hace falta llenarlo.
    */
    'lugar_expedicion' => [
        'NOGALES'    => env('REP_CP_NOGALES', ''),
        'LAREDO'     => env('REP_CP_LAREDO', ''),
        'TIJUANA'    => env('REP_CP_TIJUANA', ''),
        'MEXICALI'   => env('REP_CP_MEXICALI', ''),
        'MANZANILLO' => env('REP_CP_MANZANILLO', ''),
        'VERACRUZ'   => env('REP_CP_VERACRUZ', ''),
        'ALTAMIRA'   => env('REP_CP_ALTAMIRA', ''),
        'ENSENADA'   => env('REP_CP_ENSENADA', ''),
    ],

];