<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manzanillo: "Desglose de anticipo".
 * Si está activo, lo que se agrega en cada operación se resta del anticipo grande.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('ingresos_conciliados', function (Blueprint $table) {
            if (!Schema::hasColumn('ingresos_conciliados', 'desglose_anticipo')) {
                $table->boolean('desglose_anticipo')->default(false);
            }
        });
    }

    public function down()
    {
        Schema::table('ingresos_conciliados', function (Blueprint $table) {
            if (Schema::hasColumn('ingresos_conciliados', 'desglose_anticipo')) {
                $table->dropColumn('desglose_anticipo');
            }
        });
    }
};