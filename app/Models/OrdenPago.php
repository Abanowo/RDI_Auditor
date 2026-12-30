<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrdenPago extends Model
{
    protected $table = 'ordenes_pago';

    protected $fillable = [
        'folio', 'proveedor', 'moneda', 'sucursal', 'subtotal', 'iva', 'retencion', 'total',
        'num_facturas', 'estatus', 'aprobaciones_requeridas', 'fecha_programada', 'fecha_pago',
        'comprobante_pago', 'comentario', 'motivo_rechazo', 'creado_por', 'pagado_por', 'autorizada_at',
    ];

    protected $casts = [
        'subtotal'                => 'float',
        'iva'                     => 'float',
        'retencion'               => 'float',
        'total'                   => 'float',
        'num_facturas'            => 'integer',
        'aprobaciones_requeridas' => 'integer',
        'autorizada_at'           => 'datetime',
    ];

    public const EN_APROBACION = 'EN_APROBACION';
    public const AUTORIZADA    = 'AUTORIZADA';
    public const PAGADA        = 'PAGADA';
    public const RECHAZADA     = 'RECHAZADA';
    public const CANCELADA     = 'CANCELADA';

    public function cuentas()
    {
        return $this->hasMany(CuentaPorPagar::class, 'orden_pago_id');
    }

    public function aprobaciones()
    {
        return $this->hasMany(OrdenPagoAprobacion::class, 'orden_pago_id');
    }

    public function aprobacionesValidas()
    {
        return $this->aprobaciones()->where('decision', OrdenPagoAprobacion::APROBADA);
    }
}
