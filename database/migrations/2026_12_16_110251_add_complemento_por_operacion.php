<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Complementos de pago por operación (desglose de anticipos grandes de Manzanillo):
 *   fecha               Fecha en que se desglosó la operación
 *   enviar_complemento  Marcada para ir en el próximo REP
 *   complemento_pago_id REP con el que ya se envió (la fila queda bloqueada)
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('ingreso_operacion', function (Blueprint $table) {
            if (!Schema::hasColumn('ingreso_operacion', 'fecha')) {
                $table->date('fecha')->nullable()->after('referencia');
            }
            if (!Schema::hasColumn('ingreso_operacion', 'enviar_complemento')) {
                $table->boolean('enviar_complemento')->default(false);
            }
            if (!Schema::hasColumn('ingreso_operacion', 'complemento_pago_id')) {
                $table->unsignedBigInteger('complemento_pago_id')->nullable()->index();
            }
        });
    }

    public function down()
    {
        Schema::table('ingreso_operacion', function (Blueprint $table) {
            foreach (['complemento_pago_id', 'enviar_complemento', 'fecha'] as $columna) {
                if (Schema::hasColumn('ingreso_operacion', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};