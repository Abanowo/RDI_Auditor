<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddColumnPagosDirectos extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('ingreso_operacion', 'pagos_directos')) {
            Schema::table('ingreso_operacion', function (Blueprint $table) {
                $table->text('pagos_directos')->nullable()->after('detalle_maniobras');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('ingreso_operacion', 'pagos_directos')) {
            Schema::table('ingreso_operacion', function (Blueprint $table) {
                $table->dropColumn('pagos_directos');
            });
        }
    }
}