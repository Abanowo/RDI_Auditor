<?php

namespace App\Console\Commands;

use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\AuditoriaImpuestosController;
use App\Models\AuditoriaTareas;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class ProcesarAuditoriaCompleta extends Command
{
    protected $signature = 'reporte:auditar';
    protected $description = 'Orquesta la ejecución de todos los comandos de auditoría para una tarea pendiente.';

    public function __construct()
    {
        parent::__construct();
    }

    public function handle()
    {
        // 1. Busca la primera tarea que esté pendiente
        $tarea = AuditoriaTareas::where('status', 'pendiente')->orderBy('created_at')->first();

        if (!$tarea) {
            $this->info('No hay tareas de auditoría pendientes.');
            return 0;
        }

        $this->info("Iniciando orquestación para la Tarea #{$tarea->id}...");
        $tarea->update(['status' => 'procesando']);

        try {
            $status = null;
            $controller = new AuditoriaImpuestosController(); // Instanciamos una sola vez

            // ====================================================================
            // BLOQUE 1: AUDITORÍAS LOCALES (BASE DE DATOS)
            // Estas se ejecutan siempre, sin importar la sucursal.
            // ====================================================================

            // 1. IMPUESTOS (Fase 1)
            gc_collect_cycles();
            $this->info("--- [INICIO] Procesando Impuestos (Fase 1) para Tarea #{$tarea->id} ---");
            $status = $controller->importarImpuestosEnAuditorias($tarea->id);
            if ($status['code'] > 0) {
                throw $status['message'];
            }

            // 2. MAPEO
            gc_collect_cycles();
            $this->info("--- [INICIO] Creando mapeo para Tarea #{$tarea->id} ---");
            $status = $controller->mapearFacturasYFacturasSCEnAuditorias($tarea->id);
            if ($status['code'] > 0) {
                throw $status['message'];
            }

            // 3. SCs
            gc_collect_cycles();
            $this->info("--- [INICIO] Procesando SCs para Tarea #{$tarea->id} ---");
            $status = $controller->importarFacturasSCEnAuditoriasTotalesSC($tarea->id);
            if ($status['code'] > 0) {
                throw $status['message'];
            }

            // ====================================================================
            // BLOQUE 2: INSERCIÓN EN GOOGLE SHEETS (GPC)
            // ====================================================================

            // GPC MARÍTIMO: Manzanillo, Veracruz, Ensenada y Altamira (cada una en su hoja)
            if ($this->esGpcMaritimo($tarea)) {
                $this->info("--- INICIANDO INSERCIONES EN GPC MARÍTIMO ({$tarea->sucursal}) ---");
                Log::info("Sucursal {$tarea->sucursal} del GPC Marítimo. Ejecutando métodos de inserción a GPC...");

                // 9. IMPUESTOS A GPC (Con validación interna de Santander)
                gc_collect_cycles();
                $this->info("Enviando Impuestos a GPC...");
                $status = $controller->enviarAGPCImpuestos($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // Extraemos los Pagos de Derecho a la BD local PRIMERO, porque el
                // método de envío los necesita leer de ahí.
                gc_collect_cycles();
                $this->info("Extrayendo Pagos de Derecho de los PDFs a la BD...");
                $status = $controller->auditarFacturasDePagosDeDerecho($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 10. AHORA SÍ, PAGOS DE DERECHO A GPC
                gc_collect_cycles();
                $this->info("Enviando Pagos de Derecho a GPC...");
                $status = $controller->enviarAGPCPagosDeDerecho($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 11. MANIOBRAS A GPC
                gc_collect_cycles();
                $this->info("Enviando Maniobras a GPC...");
                $status = $controller->enviarAGPCTerminales($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 12. VACÍOS A GPC
                gc_collect_cycles();
                $this->info("Enviando Vacíos a GPC...");
                $status = $controller->enviarAGPCVacios($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 13. ALMACENAJE (XML TERMINALES) A GPC
                gc_collect_cycles();
                $this->info("Enviando Almacenaje de Terminales a GPC...");
                $status = $controller->enviarAGPCTotalAlmacenaje($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 13.1 LOGIPUERTO A GPC
                gc_collect_cycles();
                $this->info("Enviando LOGIPUERTO a GPC...");
                $status = $controller->enviarAGPCLogipuerto($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 13.2 NUEVO: CONCEPTOS ESPECIALES A GPC
                // (Limpieza, Conexiones, Almacen ACCESSA, Reconocimiento y Reacomodo)
                gc_collect_cycles();
                $this->info("Enviando Conceptos Especiales (Limpieza, Conexiones, Accessa, Reconocimiento, Reacomodo) a GPC...");
                $status = $controller->enviarAGPCConceptosExtraZLO($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 13.3 MUESTRAS (apartado FACTURA MUESTRA del expediente) A GPC
                gc_collect_cycles();
                $this->info("Enviando Muestras a GPC...");
                $status = $controller->enviarAGPCMuestras($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 14. ALMACÉN (EXTERNO ALMAN) A GPC
                gc_collect_cycles();
                $this->info("Enviando Almacén (ALMAN) a GPC...");
                $status = $controller->enviarAGPCFacturasDeAlmacen($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 14.1 TRASLADO LOCAL (EXTRAS) A GPC
                gc_collect_cycles();
                $this->info("Enviando Traslado Local (ALMAN) a GPC...");
                $status = $controller->enviarAGPCTrasladoLocal($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                gc_collect_cycles();
                $this->info("Enviando Toma de Temperatura (ALMAN - TOMAS) a GPC...");
                $status = $controller->enviarAGPCTomaTemperatura($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                $this->info("--- FIN DE INSERCIONES EN GPC ---");
            } else {
                // 4. IMPUESTOS (Fase 2)
                gc_collect_cycles();
                $this->info("--- [INICIO] Procesando Impuestos (Fase 2) para Tarea #{$tarea->id} ---");
                $status = $controller->importarImpuestosEnAuditorias($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 5. FLETES
                gc_collect_cycles();
                $this->info("--- [INICIO] Procesando Fletes para Tarea #{$tarea->id} ---");
                $status = $controller->auditarFacturasDeFletes($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 6. LLCs
                gc_collect_cycles();
                $this->info("--- [INICIO] Procesando LLCs para Tarea #{$tarea->id} ---");
                $status = $controller->auditarFacturasDeLLC($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 7. PAGOS DE DERECHO (Solo BD)
                gc_collect_cycles();
                $this->info("--- [INICIO] Procesando Pagos de derecho para Tarea #{$tarea->id} ---");
                $status = $controller->auditarFacturasDePagosDeDerecho($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 8. MUESTRAS
                gc_collect_cycles();
                $this->info("--- [INICIO] Procesando Muestras para Tarea #{$tarea->id} ---");
                $status = $controller->auditarFacturasDeMuestras($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }

                // 9. MANIOBRAS
                gc_collect_cycles();
                $this->info("--- [INICIO] Procesando Maniobras para Tarea #{$tarea->id} ---");
                $status = $controller->auditarFacturasDeManiobras($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }
            }

            // ====================================================================
            // BLOQUE 3: EXPORTACIÓN Y REPORTES FINALES
            // ====================================================================

            // 15. EXPORTACIÓN FACTURADOS
            gc_collect_cycles();
            $this->info("--- [INICIO] Exportando auditorias facturadas a Excel ---");
            $status = $controller->exportarAuditoriasFacturadasAExcel($tarea->id);
            if ($status['code'] > 0) {
                throw $status['message'];
            }

            // 16. EXPORTACIÓN PENDIENTES
            gc_collect_cycles();
            $this->info("--- [INICIO] Exportando auditorias pendientes a Excel ---");
            $status = $controller->exportarAuditoriasPendientesAExcel($tarea->id);
            if ($status['code'] > 0) {
                throw $status['message'];
            }

            // 17. ENVÍO DE CORREO
            gc_collect_cycles();
            $this->info("--- [INICIO] Enviando correo de reportes ---");
            $status = $controller->enviarReportesPorCorreo($tarea->id);
            if ($status['code'] > 0) {
                throw $status['message'];
            }

            // ====================================================================
            // BLOQUE 4: INSERCIÓN EN GPC MULTI-SUCURSAL (DESPUÉS DEL CORREO)
            // ====================================================================
            if (!$this->esGpcMaritimo($tarea)) {
                gc_collect_cycles();
                $this->info("--- INICIANDO INSERCIONES EN GPC MULTI-SUCURSAL ---");
                Log::info("Enviando datos al nuevo Google Sheet de sucursales (POST-CORREO)...");

                $status = $controller->enviarAGPCMultiSucursal($tarea->id);
                if ($status['code'] > 0) {
                    throw $status['message'];
                }
            }

            // FIN. Marcar tarea completada
            $tarea->update(['status' => 'completado', 'resultado' => 'Proceso de auditoría finalizado con éxito.']);
            $this->info("¡Orquestación de la Tarea #{$tarea->id} completada con éxito!");
            $tarea->refresh();

            if (!empty($tarea->mapeo_completo_facturas)) {
                Storage::delete($tarea->mapeo_completo_facturas);
            }
        } catch (\Throwable $e) {
            // \Throwable (y no \Exception): los métodos del controlador también pueden devolver
            // errores de PHP (\Error, \TypeError...). Con \Exception esos no se atrapaban y la
            // tarea se quedaba en "procesando" para siempre, sin correo de error.
            $this->error("Falló la orquestación de la Tarea #{$tarea->id}: " . $e->getMessage());
            Log::error("Fallo en orquestación Tarea #{$tarea->id}: " . $e->getMessage() . " | Línea: " . $e->getLine() . " | Archivo: " . $e->getFile());
            gc_collect_cycles();

            (new AuditoriaImpuestosController())->enviarErrorDeReportePorCorreo($tarea, $e);

            $tarea->refresh();
            $tarea->update([
                'status' => 'fallido',
                'resultado' => 'La orquestación se detuvo debido a un fallo en un subproceso. ' . $e->getMessage()
            ]);

            if (!empty($tarea->mapeo_completo_facturas)) {
                Storage::delete($tarea->mapeo_completo_facturas);
            }
        }

        return 0;
    }

    /**
     * Sucursales que llenan el GPC Marítimo (mismos conceptos que Manzanillo, cada una en su hoja).
     * Deben coincidir con AuditoriaImpuestosController::SUCURSALES_GPC_MARITIMO.
     */
    private function esGpcMaritimo($tarea): bool
    {
        return in_array(strtoupper(trim((string) $tarea->sucursal)), ['ZLO', 'MANZANILLO', 'VRZ', 'ENS', 'ALT'], true);
    }
}