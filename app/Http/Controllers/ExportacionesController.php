<?php

namespace App\Http\Controllers;

use App\Models\Exportacion;
use Illuminate\Http\Request;

class ExportacionesController extends Controller
{
    /**
     * Auditoría del expediente de una exportación (JSON).
     * GET /exportaciones/{exportacion}/auditoria-expediente?traza=1
     */
    public function auditoriaExpediente(Exportacion $exportacion)
    {
        return $exportacion->respuestaAuditoriaExpediente();
    }

    /**
     * Auditoría de exportaciones por pedimento(s) o rango de fechas (JSON o CSV).
     * GET /exportaciones/auditoria-expediente?pedimentos=6005292,6005517
     * GET /exportaciones/auditoria-expediente?desde=2026-12-01&hasta=2026-12-28&formato=csv
     */
    public function auditoriaPorPedimento(Request $request)
    {
        $request->merge(['tipo' => 'exportacion']);

        return Exportacion::respuestaAuditoriaPorPedimento();
    }
}