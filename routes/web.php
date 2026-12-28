<?php

use App\Http\Controllers\AuditoriaImpuestosController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\IngresoConciliadoController;
use App\Http\Controllers\ControlProveedoresController;
use App\Http\Controllers\CotizacionController;
use App\Http\Controllers\PlantillaProductoController;
use App\Http\Controllers\ImportacionesController;
use App\Http\Controllers\ExportacionesController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// Rutas de ImportController
Route::post('/importar-estado-de-cuenta', [AuditoriaImpuestosController::class, 'procesarEstadoDeCuenta'])->name('import.process');
Route::post('/auditoria/ejecutar-comando', [AuditoriaImpuestosController::class, 'ejecutarComandoDeTareaEnCola']);

// Rutas de DocumentoController
Route::get('/documentos/ver', [AuditoriaImpuestosController::class, 'mostrarPdf'])->name('documentos.ver');
Route::get('/documentos/ver/{tipo}/{id}', [AuditoriaImpuestosController::class, 'mostrarDocumentoLocal'])->name('documentos.local.mostrar');
Route::get('/documentos/proxy', [AuditoriaImpuestosController::class, 'proxyDocumentoExterno'])->name('documentos.externo.proxy');
Route::get('/documentos/reporte-auditoria/{tarea}/{tipo}', [AuditoriaImpuestosController::class, 'descargarReporteAuditoria'])->name('reportes.auditoria.descargar');

// Rutas de AuditoriaImpuestosController
Route::get('/auditoria/conteo-sc-diario', [AuditoriaImpuestosController::class, 'getConteoScDiario']);
Route::get('/auditoria/conteo-auditoria-diaria', [AuditoriaImpuestosController::class, 'getConteoAuditoriaDiario']);
Route::get('/auditoria/tareas-completadas', [AuditoriaImpuestosController::class, 'getTareasCompletadas']);
Route::get('/auditoria/sucursales', [AuditoriaImpuestosController::class, 'getSucursales']);
Route::get('/auditoria/clientes', [AuditoriaImpuestosController::class, 'getClientes']);
Route::get('/auditoria/exportar', [AuditoriaImpuestosController::class, 'exportarFacturado'])->name('auditoria.exportar');
Route::get('/auditoria', [AuditoriaImpuestosController::class, 'index'])->name('auditoria.index');
Route::post('/auditoria/llenar-gpc-directo', [AuditoriaImpuestosController::class, 'llenarGpcDirecto']);
Route::post('/auditoria/llenar-gpc-directo/vista-previa', [AuditoriaImpuestosController::class, 'vistaPreviaGpcDirecto']);
Route::post('/auditoria/llenar-gpc-directo/confirmar', [AuditoriaImpuestosController::class, 'confirmarGpcDirecto']);

// ====================================================================
// RUTAS PARA EL MÓDULO DE CONTROL DE PROVEEDORES (Consumidas por Vue)
// ====================================================================
Route::prefix('control-proveedores')->group(function () {
    Route::get('/', [ControlProveedoresController::class, 'index']);

    // Saldo por proveedor
    Route::get('/resumen-proveedores', [ControlProveedoresController::class, 'resumenProveedores']);
    Route::get('/resumen-proveedores/detalle', [ControlProveedoresController::class, 'detalleProveedor']);

    // Órdenes de pago
    Route::post('/ordenes/por-proveedor', [ControlProveedoresController::class, 'generarOrdenPorProveedor']);
    Route::post('/ordenes', [ControlProveedoresController::class, 'generarOrdenes']);

    // Facturas del proveedor (PDF/XML): se suben a mano y se auditan antes del ZIP
    Route::post('/facturas', [ControlProveedoresController::class, 'subirFacturas']);
    Route::get('/facturas/{id}', [ControlProveedoresController::class, 'verFactura'])->where('id', '[0-9]+');
    Route::delete('/facturas/{id}', [ControlProveedoresController::class, 'eliminarFactura'])->where('id', '[0-9]+');
    Route::post('/facturas/{id}/auditar', [ControlProveedoresController::class, 'auditarFactura'])->where('id', '[0-9]+');

    // 🔥 2. RUTAS DINÁMICAS (CON {id}) - SIEMPRE VAN DEBAJO
    Route::get('/ordenes/{id}', [ControlProveedoresController::class, 'verOrden'])->where('id', '[0-9]+');
    Route::put('/ordenes/{id}', [ControlProveedoresController::class, 'actualizarOrden'])->where('id', '[0-9]+');
    Route::post('/ordenes/{id}/aprobar', [ControlProveedoresController::class, 'aprobarOrden'])->where('id', '[0-9]+');
    Route::post('/ordenes/{id}/rechazar', [ControlProveedoresController::class, 'rechazarOrden'])->where('id', '[0-9]+');
    Route::post('/ordenes/{id}/pagar', [ControlProveedoresController::class, 'pagarOrden'])->where('id', '[0-9]+');
    Route::get('/ordenes/{id}/descargar', [ControlProveedoresController::class, 'descargarOrden'])->where('id', '[0-9]+');
    Route::get('/ordenes/{id}/facturas', [ControlProveedoresController::class, 'facturasOrden'])->where('id', '[0-9]+');

    // Cuentas por pagar
    Route::put('/{id}', [ControlProveedoresController::class, 'update'])->where('id', '[0-9]+');
    Route::post('/{id}/enviar-orden', [ControlProveedoresController::class, 'enviarOrden'])->where('id', '[0-9]+');
});

// =====================================================================
// RUTAS PARA EL MÓDULO DE FINANZAS E INGRESOS
// =====================================================================

// 🔥 1. RUTAS ESPECÍFICAS (SIN {id}) - SIEMPRE VAN ARRIBA
Route::get('/ingresos-conciliados/{id}/txt-rep', [IngresoConciliadoController::class, 'generarTxtRep']);

Route::post('/ingresos-conciliados/generar-complemento', [IngresoConciliadoController::class, 'generarComplemento']);
Route::post('/ingresos-conciliados/timbrar-complemento', [IngresoConciliadoController::class, 'timbrarComplemento']);
Route::get('/ingresos-conciliados/{id}/complemento/pdf', [IngresoConciliadoController::class, 'verComplementoPdf']);
Route::get('/ingresos-conciliados/{id}/complemento/xml', [IngresoConciliadoController::class, 'descargarComplementoXml']);
Route::post('/ingresos-conciliados/{id}/complemento/enviar-correo', [IngresoConciliadoController::class, 'enviarCorreoComplemento']);

Route::get('/ingresos-conciliados/{id}/desglose', [IngresoConciliadoController::class, 'verDesglose']);
Route::put('/ingresos-conciliados/{id}/desglose', [IngresoConciliadoController::class, 'actualizarDesglose']);

Route::get('/ingresos-conciliados/tipo-cambio', [IngresoConciliadoController::class, 'obtenerTipoCambio']);
Route::get('/ingresos-conciliados/opciones', [IngresoConciliadoController::class, 'opciones']);
Route::get('/ingresos-conciliados/listar-pedimentos', [IngresoConciliadoController::class, 'listarPedimentosSheet']); // ¡Agregada!
Route::post('/ingresos-conciliados/buscar-sheet', [IngresoConciliadoController::class, 'buscarEnSheet']); // ¡Movida hacia arriba!
Route::get('/ingresos-conciliados/{id}/desglose/excel', [IngresoConciliadoController::class, 'exportarDesgloseExcel']);
Route::get('/ingresos-conciliados/reporte-excel', [IngresoConciliadoController::class, 'descargarReporteExcel']);

Route::get('/ingresos-conciliados', [IngresoConciliadoController::class, 'index']);
Route::post('/ingresos-conciliados', [IngresoConciliadoController::class, 'store']);

// 🔥 2. RUTAS DINÁMICAS (CON {id}) - SIEMPRE VAN DEBAJO
Route::put('/ingresos-conciliados/{id}', [IngresoConciliadoController::class, 'update']);
Route::delete('/ingresos-conciliados/{id}', [IngresoConciliadoController::class, 'destroy']);

// RUTAS DE SALDOS A FAVOR
Route::get('/saldos-favor', [IngresoConciliadoController::class, 'indexSaldos']);
Route::post('/saldos-favor', [IngresoConciliadoController::class, 'storeSaldo']);
Route::put('/saldos-favor/{id}/aplicar', [IngresoConciliadoController::class, 'marcarAplicadoSaldo']);
Route::post('/saldos-favor/{id}/notificar', [IngresoConciliadoController::class, 'notificarCliente']);
Route::put('/saldos-favor/{id}/reactivar', [IngresoConciliadoController::class, 'reactivarSaldo']);
Route::put('/saldos-favor/{id}', [IngresoConciliadoController::class, 'updateSaldo']);
Route::delete('/saldos-favor/{id}', [IngresoConciliadoController::class, 'destroySaldo']);

// =====================================================================
// RUTAS PARA EL MÓDULO DE CLIENTES Y COTIZACIONES (Consumidas por Vue)
// =====================================================================

// Tabla de clientes (tabla "empresas")
Route::prefix('clientes')->group(function () {
    Route::get('/datos', [CotizacionController::class, 'clientes']);
    Route::get('/exportar', [CotizacionController::class, 'exportarClientes']);
});

Route::prefix('cotizaciones')->group(function () {
    // 🔥 1. RUTAS ESPECÍFICAS (SIN {cotizacion}) - SIEMPRE VAN ARRIBA
    Route::get('/nueva', [CotizacionController::class, 'nueva']);
    Route::get('/empresa/{empresa}', [CotizacionController::class, 'paraEmpresa']);
    Route::post('/preview', [CotizacionController::class, 'preview']);
    Route::post('/pdf-borrador', [CotizacionController::class, 'pdfBorrador']);
    Route::post('/pdf-vista', [CotizacionController::class, 'pdfVista']);
    Route::get('/pdf-vista/{token}/{nombre}', [CotizacionController::class, 'verPdfVista']);
    Route::post('/', [CotizacionController::class, 'store']);

    // 🔥 2. RUTAS DINÁMICAS (CON {cotizacion}) - SIEMPRE VAN DEBAJO
    Route::get('/{cotizacion}/pdf', [CotizacionController::class, 'pdf']);
    Route::post('/{cotizacion}/enviar', [CotizacionController::class, 'enviar']);
    Route::post('/{cotizacion}/terminos', [CotizacionController::class, 'terminoStore']);
    Route::post('/{cotizacion}/aprobaciones/{area}', [CotizacionController::class, 'responderAprobacionInterna']);
    Route::get('/{cotizacion}', [CotizacionController::class, 'show']);
    Route::put('/{cotizacion}', [CotizacionController::class, 'update']);
    Route::delete('/{cotizacion}', [CotizacionController::class, 'destroy']);
});

// Aprobación de la cotización por el cliente desde el correo (públicas, sin login)
Route::get('/cotizacion/aprobar/{token}', [CotizacionController::class, 'aprobacion']);
Route::post('/cotizacion/aprobar/{token}', [CotizacionController::class, 'responderAprobacion']);
Route::get('/cotizacion/aprobar/{token}/pdf', [CotizacionController::class, 'pdfAprobacion']);

// Generador de plantillas de conceptos por producto
Route::prefix('plantillas')->group(function () {
    // 🔥 1. RUTAS ESPECÍFICAS - SIEMPRE VAN ARRIBA
    Route::get('/', [PlantillaProductoController::class, 'index']);
    Route::get('/nueva', [PlantillaProductoController::class, 'nueva']);
    Route::get('/para-cotizacion', [PlantillaProductoController::class, 'paraCotizacion']);
    Route::post('/', [PlantillaProductoController::class, 'store']);

    // 🔥 2. RUTAS DINÁMICAS (CON {plantilla}) - SIEMPRE VAN DEBAJO
    Route::post('/{plantilla}/duplicar', [PlantillaProductoController::class, 'duplicar']);
    Route::get('/{plantilla}', [PlantillaProductoController::class, 'show']);
    Route::put('/{plantilla}', [PlantillaProductoController::class, 'update']);
    Route::delete('/{plantilla}', [PlantillaProductoController::class, 'destroy']);
});

// Términos y condiciones de una cotización (botones Guardar / Eliminar)
Route::put('/cotizacion-terminos/{termino}', [CotizacionController::class, 'terminoUpdate']);
Route::delete('/cotizacion-terminos/{termino}', [CotizacionController::class, 'terminoDestroy']);

Route::get('/datos-usuario-actual', function () {
    return response()->json(auth()->user());
});

// =====================================================================
// RUTAS DE IMPORTACIONES Y EXPORTACIONES
// =====================================================================
Route::prefix('importaciones')->name('importaciones.')->group(function () {
    Route::get('/auditoria-expediente', [ImportacionesController::class, 'auditoriaPorPedimento'])->name('auditoria-expediente.pedimentos');
    Route::get('/{importacion}/texto-correo', [ImportacionesController::class, 'textoCorreo'])->name('texto-correo');
    Route::get('/{importacion}/auditoria-expediente', [ImportacionesController::class, 'auditoriaExpediente'])->name('auditoria-expediente');
});

Route::prefix('exportaciones')->name('exportaciones.')->group(function () {
    Route::get('/auditoria-expediente', [ExportacionesController::class, 'auditoriaPorPedimento'])->name('auditoria-expediente.pedimentos');
    Route::get('/{exportacion}/auditoria-expediente', [ExportacionesController::class, 'auditoriaExpediente'])->name('auditoria-expediente');
});

// Atrapa cualquier URL que no coincida con las de arriba y le entrega el control a Vue Router.
Route::get('/{any}', function () {
    return view('welcome');
})->where('any', '.*');
