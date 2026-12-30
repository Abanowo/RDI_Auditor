<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * PDF / XML del proveedor subido a mano para un folio.
 * Se liga por proveedor + folio, así sirve para cualquier orden que incluya ese folio.
 */
class FacturaProveedor extends Model
{
    protected $table = 'facturas_proveedor';

    protected $fillable = [
        'proveedor', 'folio', 'folio_clave', 'nombre_archivo', 'ruta', 'extension',
        'tamano', 'folio_xml', 'subido_por', 'nombre_usuario',
    ];

    protected $casts = ['tamano' => 'integer'];

    public static function disco(): string
    {
        return (string) config('pagos_proveedores.disco_facturas', 'local');
    }

    /** Facturas de un proveedor y folio */
    public function scopeDelFolio($query, string $proveedor, string $folioClave)
    {
        return $query->where('proveedor', $proveedor)->where('folio_clave', $folioClave);
    }
}