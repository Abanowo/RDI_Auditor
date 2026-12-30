<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrdenPagoAprobacion extends Model
{
    protected $table = 'orden_pago_aprobaciones';

    protected $fillable = ['orden_pago_id', 'user_id', 'nombre_usuario', 'decision', 'numero', 'comentario'];

    protected $casts = ['numero' => 'integer'];

    public const APROBADA  = 'APROBADA';
    public const RECHAZADA = 'RECHAZADA';

    public function orden()
    {
        return $this->belongsTo(OrdenPago::class, 'orden_pago_id');
    }
}
