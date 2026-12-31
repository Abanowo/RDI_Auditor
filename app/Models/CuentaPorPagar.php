<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CuentaPorPagar extends Model
{
    protected $table = 'cuentas_por_pagar_proveedores';

    protected $fillable = [
        'clave', 'ingreso_id', 'referencia', 'operacion_id', 'operacion_type', 'tipo_operacion',
        'sucursal', 'pedimento', 'folio_sc', 'concepto', 'subconcepto', 'linea',
        'proveedor', 'factura_proveedor', 'monto', 'moneda', 'estatus', 'orden_pago_id',
        'cambio_en_desglose', 'factura_interna', 'fecha_programada', 'pagada_cliente', 'comentario',
    ];

    protected $casts = [
        'monto'              => 'float',
        'linea'              => 'integer',
        'cambio_en_desglose' => 'boolean',
        'pagada_cliente'     => 'boolean',
    ];

    public const PENDIENTE    = 'PENDIENTE';
    public const EN_ORDEN     = 'EN_ORDEN';
    public const AUTORIZADA   = 'AUTORIZADA';
    public const PAGADA       = 'PAGADA';
    public const PAGADA_FUERA = 'PAGADA_FUERA';

    /** Estatus en los que la cuenta ya pertenece a una orden y el desglose no la puede cambiar */
    public const BLOQUEADOS = [self::EN_ORDEN, self::AUTORIZADA, self::PAGADA];

    public function ingreso()
    {
        return $this->belongsTo(IngresoConciliado::class, 'ingreso_id');
    }

    public function orden()
    {
        return $this->belongsTo(OrdenPago::class, 'orden_pago_id');
    }

    /** La línea viene de detalle_maniobras (no de la columna maniobras) */
    public function esLineaDeDetalle(): bool
    {
        return $this->concepto === 'MANIOBRAS' && $this->subconcepto !== null;
    }
}
