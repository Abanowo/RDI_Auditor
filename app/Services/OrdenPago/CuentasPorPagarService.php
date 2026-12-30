<?php

namespace App\Services\OrdenPago;

use App\Models\CuentaPorPagar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Convierte el desglose de un ingreso (ingreso_operacion) en cuentas por pagar a proveedores.
 *
 * Solo los conceptos de nota de cargo que se le pagan a un proveedor:
 * MANIOBRAS (una cuenta por línea de detalle_maniobras si existe), FLETE, MUESTRAS y LLC (en USD si trae monto_llc_usd).
 *
 * Reglas:
 *  - Solo ingresos "general" (no Manzanillo, Intshipperts ni Transportactics), igual que la pestaña Pagos a proveedores.
 *  - Una cuenta PENDIENTE se actualiza o se borra según el desglose.
 *  - Una cuenta que ya está en una orden (EN_ORDEN, AUTORIZADA, PAGADA) no se toca; si el desglose cambió, se marca
 *    cambio_en_desglose para revisarla.
 *  - Una línea con estatus PAGADO / PAGADO POR ANT en el desglose queda como PAGADA_FUERA (no se manda a orden).
 */
class CuentasPorPagarService
{
    public const CONCEPTOS = [
        'MANIOBRAS' => ['monto' => 'maniobras', 'proveedor' => 'proveedor_maniobras', 'factura' => 'factura_maniobras', 'estatus' => 'estatus_pago_maniobras', 'usd' => null],
        'FLETE'     => ['monto' => 'flete',     'proveedor' => 'proveedor_flete',     'factura' => 'factura_flete',     'estatus' => 'estatus_pago_flete',     'usd' => null],
        'MUESTRAS'  => ['monto' => 'muestras',  'proveedor' => 'proveedor_muestras',  'factura' => 'factura_muestras',  'estatus' => 'estatus_pago_muestras',  'usd' => null],
        'LLC'       => ['monto' => 'llc',       'proveedor' => 'proveedor_llc',       'factura' => 'factura_llc',       'estatus' => 'estatus_pago_llc',       'usd' => 'monto_llc_usd'],
    ];

    private const ESTATUS_PAGADO_DESGLOSE = ['PAGADO', 'PAGADO POR ANT'];

    /**
     * Sincroniza las cuentas por pagar de un ingreso con su desglose actual.
     * Llamar dentro de la misma transacción en que se guarda el ingreso.
     */
    public function sincronizarIngreso(int $ingresoId): array
    {
        $resumen = ['creadas' => 0, 'actualizadas' => 0, 'eliminadas' => 0, 'por_revisar' => 0];

        $ingreso = DB::table('ingresos_conciliados')->where('id', $ingresoId)->first();
        $existentes = CuentaPorPagar::where('ingreso_id', $ingresoId)->get()->keyBy('clave');

        // Sin ingreso o ingreso que no maneja pagos a proveedores: no debe quedar nada pendiente
        if (!$ingreso || !self::aplicaPagoProveedores($ingreso->sucursal_origen)) {
            $this->retirarCuentas($existentes, [], $resumen);
            return $resumen;
        }

        $moneda = self::monedaPorBanco($ingreso->banco_receptor);
        $sucursal = self::sucursalBase($ingreso->sucursal_origen);

        $filas = DB::table('ingreso_operacion')->where('ingreso_id', $ingresoId)->get();
        $pedimentos = $this->pedimentosDeFilas($filas);

        $lineas = [];
        foreach ($filas as $fila) {
            $contexto = [
                'ingreso_id'     => $ingresoId,
                'referencia'     => trim((string) $fila->referencia),
                'operacion_id'   => $fila->operacion_id,
                'operacion_type' => $fila->operacion_type,
                'tipo_operacion' => self::tipoOperacion($fila->operacion_type, $ingreso->sucursal_origen),
                'sucursal'       => $sucursal,
                'pedimento'      => $pedimentos[$fila->id] ?? null,
                'folio_sc'       => self::folioSc($fila),
            ];

            foreach ($this->lineasDeFila($fila, $moneda) as $linea) {
                $linea = array_merge($contexto, $linea);
                $linea['clave'] = self::clave($ingresoId, $contexto['referencia'], $linea['concepto'], $linea['linea'], $linea['subconcepto']);
                $lineas[$linea['clave']] = $linea;
            }
        }

        foreach ($lineas as $clave => $linea) {
            $actual = $existentes->get($clave);

            if ($actual && in_array($actual->estatus, CuentaPorPagar::BLOQUEADOS, true)) {
                $cambio = abs((float) $actual->monto - $linea['monto']) > 0.009
                    || (string) $actual->proveedor !== (string) $linea['proveedor']
                    || (string) $actual->factura_proveedor !== (string) $linea['factura_proveedor']
                    || $actual->moneda !== $linea['moneda'];

                if ($cambio && !$actual->cambio_en_desglose) {
                    $actual->cambio_en_desglose = true;
                    $actual->save();
                    $resumen['por_revisar']++;
                }
                continue;
            }

            $datos = $linea;
            $datos['estatus'] = $linea['pagado_fuera'] ? CuentaPorPagar::PAGADA_FUERA : CuentaPorPagar::PENDIENTE;
            $datos['cambio_en_desglose'] = false;
            unset($datos['pagado_fuera']);

            if ($actual) {
                $actual->fill($datos)->save();
                $resumen['actualizadas']++;
            } else {
                CuentaPorPagar::create($datos);
                $resumen['creadas']++;
            }
        }

        $this->retirarCuentas($existentes, array_keys($lineas), $resumen);

        if ($resumen['por_revisar'] > 0) {
            Log::warning('[CXP] El desglose cambió en cuentas que ya están en una orden de pago', [
                'ingreso_id' => $ingresoId,
                'cuentas'    => $resumen['por_revisar'],
            ]);
        }

        return $resumen;
    }

    /**
     * Borra las cuentas libres que ya no están en el desglose; las que están en una orden se marcan para revisión.
     */
    private function retirarCuentas($existentes, array $clavesVigentes, array &$resumen): void
    {
        foreach ($existentes as $clave => $cuenta) {
            if (in_array($clave, $clavesVigentes, true)) {
                continue;
            }
            if (in_array($cuenta->estatus, CuentaPorPagar::BLOQUEADOS, true)) {
                if (!$cuenta->cambio_en_desglose) {
                    $cuenta->cambio_en_desglose = true;
                    $cuenta->save();
                    $resumen['por_revisar']++;
                }
                continue;
            }
            $cuenta->delete();
            $resumen['eliminadas']++;
        }
    }

    /**
     * ¿Se puede borrar el ingreso? No, si alguna de sus cuentas ya está en una orden de pago.
     */
    public function cuentasEnOrden(int $ingresoId): int
    {
        return CuentaPorPagar::where('ingreso_id', $ingresoId)
            ->whereIn('estatus', CuentaPorPagar::BLOQUEADOS)
            ->count();
    }

    public function eliminarCuentasLibres(int $ingresoId): void
    {
        CuentaPorPagar::where('ingreso_id', $ingresoId)
            ->whereNotIn('estatus', CuentaPorPagar::BLOQUEADOS)
            ->delete();
    }

    /**
     * Líneas a pagar de una fila del desglose.
     */
    private function lineasDeFila($fila, string $monedaBase): array
    {
        $lineas = [];

        foreach (self::CONCEPTOS as $concepto => $campos) {
            // Maniobras con detalle: una cuenta por línea (ferroviarias, fumigación...)
            if ($concepto === 'MANIOBRAS') {
                $detalle = $this->decodificarDetalle($fila->detalle_maniobras ?? null);
                if (!empty($detalle)) {
                    foreach ($detalle as $indice => $det) {
                        $monto = round(self::aNumero($det['monto'] ?? 0), 2);
                        if ($monto <= 0) {
                            continue;
                        }
                        $lineas[] = [
                            'concepto'          => 'MANIOBRAS',
                            'subconcepto'       => strtoupper(trim((string) ($det['concepto'] ?? 'MANIOBRAS'))) ?: 'MANIOBRAS',
                            'linea'             => (int) $indice,
                            'proveedor'         => self::textoONull($det['proveedor'] ?? null, true),
                            'factura_proveedor' => self::textoONull($det['factura'] ?? null),
                            'monto'             => $monto,
                            'moneda'            => $monedaBase,
                            'pagado_fuera'      => in_array(strtoupper(trim((string) ($det['estatus'] ?? ''))), self::ESTATUS_PAGADO_DESGLOSE, true),
                        ];
                    }
                    continue;
                }
            }

            $monto = round(self::aNumero($fila->{$campos['monto']} ?? 0), 2);
            $moneda = $monedaBase;

            // La LLC se paga en dólares cuando trae el monto en USD
            if ($campos['usd']) {
                $montoUsd = round(self::aNumero($fila->{$campos['usd']} ?? 0), 2);
                if ($montoUsd > 0) {
                    $monto = $montoUsd;
                    $moneda = 'USD';
                }
            }

            if ($monto <= 0) {
                continue;
            }

            $lineas[] = [
                'concepto'          => $concepto,
                'subconcepto'       => null,
                'linea'             => 0,
                'proveedor'         => self::textoONull($fila->{$campos['proveedor']} ?? null, true),
                'factura_proveedor' => self::textoONull($fila->{$campos['factura']} ?? null),
                'monto'             => $monto,
                'moneda'            => $moneda,
                'pagado_fuera'      => in_array(strtoupper(trim((string) ($fila->{$campos['estatus']} ?? ''))), self::ESTATUS_PAGADO_DESGLOSE, true),
            ];
        }

        return $lineas;
    }

    /**
     * Escribe en el desglose (ingreso_operacion) lo que se cambió desde Control de Proveedores,
     * para que el ingreso siga siendo la fuente de la verdad y la siguiente sincronización no lo pise.
     * $cambios: proveedor, factura y/o estatus (PAGADO).
     */
    public function escribirEnDesglose(CuentaPorPagar $cuenta, array $cambios): void
    {
        $fila = DB::table('ingreso_operacion')
            ->where('ingreso_id', $cuenta->ingreso_id)
            ->where('referencia', $cuenta->referencia)
            ->first();

        if (!$fila) {
            Log::warning('[CXP] No se encontró la fila del desglose para escribir el cambio', ['cuenta_id' => $cuenta->id]);
            return;
        }

        $campos = self::CONCEPTOS[$cuenta->concepto] ?? null;
        if (!$campos) {
            return;
        }

        $update = [];

        if ($cuenta->esLineaDeDetalle()) {
            $detalle = $this->decodificarDetalle($fila->detalle_maniobras ?? null);
            if (!isset($detalle[$cuenta->linea])) {
                Log::warning('[CXP] La línea de maniobras ya no existe en el desglose', ['cuenta_id' => $cuenta->id]);
                return;
            }

            if (array_key_exists('proveedor', $cambios)) {
                $detalle[$cuenta->linea]['proveedor'] = $cambios['proveedor'];
            }
            if (array_key_exists('factura', $cambios)) {
                $detalle[$cuenta->linea]['factura'] = $cambios['factura'];
            }
            if (array_key_exists('estatus', $cambios)) {
                $detalle[$cuenta->linea]['estatus'] = $cambios['estatus'];
            }

            // Mismas reglas que actualizarDesglose(): proveedor/factura principal y estatus general
            $conProveedor = array_values(array_filter($detalle, fn($l) => !empty($l['proveedor'])));
            $conFactura = array_values(array_filter($detalle, fn($l) => !empty($l['factura'])));
            $estatusUnicos = array_values(array_unique(array_map(fn($l) => $l['estatus'] ?? '', $detalle)));

            $update['detalle_maniobras'] = json_encode(array_values($detalle), JSON_UNESCAPED_UNICODE);
            $update['proveedor_maniobras'] = $conProveedor[0]['proveedor'] ?? null;
            $update['factura_maniobras'] = $conFactura[0]['factura'] ?? null;
            $update['estatus_pago_maniobras'] = (count($estatusUnicos) === 1 && $estatusUnicos[0] !== '') ? $estatusUnicos[0] : null;
        } else {
            if (array_key_exists('proveedor', $cambios)) {
                $update[$campos['proveedor']] = $cambios['proveedor'];
            }
            if (array_key_exists('factura', $cambios)) {
                $update[$campos['factura']] = $cambios['factura'];
            }
            if (array_key_exists('estatus', $cambios)) {
                $update[$campos['estatus']] = $cambios['estatus'];
            }
        }

        if (empty($update)) {
            return;
        }

        $update['updated_at'] = now();
        DB::table('ingreso_operacion')->where('id', $fila->id)->update($update);
    }

    // ==================================================================
    // Auxiliares (mismas reglas que IngresoConciliadoController)
    // ==================================================================

    /** Igual que detectarTipoDesglose(): solo los ingresos "general" llevan pagos a proveedores */
    public static function aplicaPagoProveedores($sucursalOrigen): bool
    {
        $s = strtoupper((string) $sucursalOrigen);
        return !str_contains($s, 'INTSHIPPERT')
            && !str_contains($s, 'TRANSPORTACTIC')
            && !str_contains($s, 'MANZANILLO')
            && !str_contains($s, 'ZLO');
    }

    /** Igual que detectarMonedaIngreso() */
    public static function monedaPorBanco($banco): string
    {
        $b = strtoupper((string) $banco);
        return (str_contains($b, 'DLLS') || str_contains($b, 'USD') || str_contains($b, 'DOLARES') || str_contains($b, 'DLL'))
            ? 'USD'
            : 'MXN';
    }

    /** "LAREDO EXPO" → "LAREDO" */
    public static function sucursalBase($sucursal): string
    {
        $s = strtoupper(trim((string) $sucursal));
        $s = str_replace(['TRANSPORTACTICS', 'INTSHIPPERTS', ' IMPO', ' EXPO'], '', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    public static function tipoOperacion($operacionType, $sucursalOrigen): ?string
    {
        $tipo = strtoupper((string) $operacionType);
        if (str_contains($tipo, 'IMPORTACION')) {
            return 'IMPO';
        }
        if (str_contains($tipo, 'EXPORTACION')) {
            return 'EXPO';
        }
        $s = strtoupper((string) $sucursalOrigen);
        if (str_contains($s, 'EXPO')) {
            return 'EXPO';
        }
        if (str_contains($s, 'IMPO')) {
            return 'IMPO';
        }
        return null;
    }

    /** Folio de la factura de honorarios: folio_factura o la primera parte de la referencia */
    private static function folioSc($fila): ?string
    {
        $folio = trim((string) ($fila->folio_factura ?? ''));
        if ($folio !== '') {
            return $folio;
        }
        $referencia = trim((string) ($fila->referencia ?? ''));
        if ($referencia === '') {
            return null;
        }
        $primera = trim(explode(' - ', $referencia)[0]);
        return ($primera !== '' && strtoupper($primera) !== 'S/F') ? mb_substr($primera, 0, 50) : null;
    }

    private static function clave(int $ingresoId, string $referencia, string $concepto, int $linea, ?string $subconcepto): string
    {
        return sha1(implode('|', [$ingresoId, $referencia, $concepto, $linea, (string) $subconcepto]));
    }

    /** Pedimento de cada fila (misma consulta que obtenerFilasDesglose) */
    private function pedimentosDeFilas($filas): array
    {
        $idsImpo = [];
        $idsExpo = [];
        foreach ($filas as $fila) {
            if (empty($fila->operacion_id)) {
                continue;
            }
            $tipo = strtoupper((string) $fila->operacion_type);
            if (str_contains($tipo, 'IMPORTACION')) {
                $idsImpo[] = $fila->operacion_id;
            } elseif (str_contains($tipo, 'EXPORTACION')) {
                $idsExpo[] = $fila->operacion_id;
            }
        }

        $impo = empty($idsImpo) ? collect() : DB::table('operaciones_importacion')
            ->join('pedimiento', 'operaciones_importacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
            ->whereIn('operaciones_importacion.id_importacion', array_unique($idsImpo))
            ->pluck('pedimiento.num_pedimiento', 'operaciones_importacion.id_importacion');

        $expo = empty($idsExpo) ? collect() : DB::table('operaciones_exportacion')
            ->join('pedimiento', 'operaciones_exportacion.id_pedimiento', '=', 'pedimiento.id_pedimiento')
            ->whereIn('operaciones_exportacion.id_exportacion', array_unique($idsExpo))
            ->pluck('pedimiento.num_pedimiento', 'operaciones_exportacion.id_exportacion');

        $resultado = [];
        foreach ($filas as $fila) {
            $tipo = strtoupper((string) $fila->operacion_type);
            $pedimento = null;
            if (!empty($fila->operacion_id)) {
                if (str_contains($tipo, 'IMPORTACION')) {
                    $pedimento = $impo->get($fila->operacion_id);
                } elseif (str_contains($tipo, 'EXPORTACION')) {
                    $pedimento = $expo->get($fila->operacion_id);
                }
            }
            // Sin operación ligada: se intenta sacar de la referencia ("FOLIO - 3711-6000769 - CLIENTE")
            if (!$pedimento && preg_match('/\b(\d{4}\s*-\s*)?\d{7}\b/', (string) $fila->referencia, $m)) {
                $pedimento = preg_replace('/\s+/', '', $m[0]);
            }
            $resultado[$fila->id] = $pedimento ? mb_substr((string) $pedimento, 0, 50) : null;
        }

        return $resultado;
    }

    private function decodificarDetalle($detalle): array
    {
        if (is_string($detalle)) {
            $detalle = json_decode($detalle, true);
        }
        return is_array($detalle) ? $detalle : [];
    }

    private static function textoONull($valor, bool $mayusculas = false): ?string
    {
        $texto = trim((string) $valor);
        if ($texto === '') {
            return null;
        }
        return $mayusculas ? mb_strtoupper($texto, 'UTF-8') : $texto;
    }

    private static function aNumero($valor): float
    {
        if ($valor === null || $valor === '') {
            return 0.0;
        }
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $limpio = str_replace(['$', ',', ' ', 'MXN', 'USD'], '', strtoupper((string) $valor));
        return is_numeric($limpio) ? (float) $limpio : 0.0;
    }
}
