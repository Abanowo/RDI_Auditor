<?php

namespace App\Http\Controllers;

use App\Models\Importacion;
use Illuminate\Http\Request;

class ImportacionesController extends Controller
{
    /**
     * Texto del correo de la importación (texto plano).
     * GET /importaciones/{importacion}/texto-correo
     */
    public function textoCorreo(Importacion $importacion)
    {
        return $importacion->respuestaTextoCorreo();
    }

    /**
     * Auditoría del expediente de una importación (JSON).
     * GET /importaciones/{importacion}/auditoria-expediente?traza=1
     */
    public function auditoriaExpediente(Importacion $importacion)
    {
        return $importacion->respuestaAuditoriaExpediente();
    }

    /**
     * Auditoría de importaciones por pedimento(s) o rango de fechas (JSON o CSV).
     * GET /importaciones/auditoria-expediente?pedimentos=6005292,6005517
     * GET /importaciones/auditoria-expediente?desde=2026-12-01&hasta=2026-12-28&formato=csv
     */
    public function auditoriaPorPedimento(Request $request)
    {
        $request->merge(['tipo' => 'importacion']);

        return Importacion::respuestaAuditoriaPorPedimento();
    }
}