<?php

return [
    // Aprobaciones de usuarios distintos que necesita una orden para quedar AUTORIZADA.
    // Cada aprobación guarda quién aprobó (user_id, nombre_usuario) y cuándo (created_at).
    'aprobaciones_requeridas' => (int) env('PAGOS_PROV_APROBACIONES', 2),

    // ¿Quién creó la orden puede ser uno de los aprobadores?
    'creador_puede_aprobar' => (bool) env('PAGOS_PROV_CREADOR_APRUEBA', false),

    // Ids de usuario que pueden aprobar. Vacío = cualquier usuario autenticado.
    'aprobadores' => array_filter(array_map('intval', explode(',', (string) env('PAGOS_PROV_APROBADORES', '')))),

    // false: una orden por proveedor (+ moneda), sin importar cliente, operación ni sucursal.
    // true: además separa por sucursal.
    'agrupar_por_sucursal' => (bool) env('PAGOS_PROV_AGRUPAR_SUCURSAL', false),

    // Una cuenta sin factura del proveedor no puede entrar a una orden
    'requiere_factura_proveedor' => (bool) env('PAGOS_PROV_REQUIERE_FACTURA', true),

    // Fuera de producción: usuario que se simula al generar órdenes, rechazar o pagar
    // (al aprobar se toma el siguiente usuario disponible para la orden).
    'usuario_desarrollo' => (int) env('PAGOS_PROV_USUARIO_DESARROLLO', 3),

    // Sucursales de la barra de la pantalla (se leen de la tabla de sucursales).
    // Mismo criterio que el módulo de ingresos: estos ids más las que coincidan por nombre.
    'sucursales_ids'        => [1, 2, 3, 4, 5, 11, 12],
    'sucursales_por_nombre' => ['ALTAMIRA', 'VERACRUZ', 'ENSENADA'],

    // Fecha con la que se filtran las cuentas en pantalla (por defecto, el día de hoy):
    // 'created_at' = día en que se registró el ingreso en el sistema
    // 'fecha'      = fecha capturada en el ingreso
    'fecha_registro' => 'created_at',

    // Tamaño máximo del ZIP para mandarlo por correo (MB). Si pesa más, solo se descarga.
    'correo_max_mb' => env('PAGOS_PROV_CORREO_MAX_MB', 20),

    // Disco donde se guardan las facturas del proveedor subidas (PDF/XML).
    // 'local' = storage/app/facturas_proveedor/<PROVEEDOR>/<FOLIO>/
    'disco_facturas' => env('PAGOS_PROV_DISCO_FACTURAS', 'local'),

    // Disco donde se guarda el comprobante de pago
    'disco_comprobantes' => env('PAGOS_PROV_DISCO', 'storageOldProyect'),
];