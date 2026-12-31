<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control de Proveedores: todas las tablas del módulo en una sola migración.
 *
 *   ordenes_pago             órdenes de pago por proveedor (2 aprobaciones)
 *   orden_pago_aprobaciones  quién aprobó o rechazó cada orden y cuándo
 *   cuentas_por_pagar_proveedores  líneas de nota de cargo del ingreso (maniobras, flete, muestras, LLC)
 *   facturas_proveedor       PDF/XML del proveedor subidos a mano por folio
 *
 * Se crean en este orden por las llaves foráneas y se eliminan al revés.
 */
class CreateControlProveedoresTables extends Migration
{
    public function up()
    {
        // 1. Órdenes de pago
        Schema::create('ordenes_pago', function (Blueprint $table) {
            $table->engine = 'InnoDB'; // InnoDB: sin esto MariaDB puede ignorar las llaves foráneas
            $table->id();
            $table->string('folio', 30)->unique();
            $table->string('proveedor');
            $table->string('moneda', 3)->default('MXN');
            $table->string('sucursal', 60)->nullable();

            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('iva', 15, 2)->default(0);
            $table->decimal('retencion', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->unsignedInteger('num_facturas')->default(0);

            $table->string('estatus', 20)->default('EN_APROBACION')->index();
            // Aprobaciones de usuarios distintos para autorizar (quién y cuándo: orden_pago_aprobaciones)
            $table->unsignedTinyInteger('aprobaciones_requeridas')->default(2);

            $table->date('fecha_programada')->nullable();
            $table->date('fecha_pago')->nullable();
            $table->string('comprobante_pago')->nullable();
            $table->text('comentario')->nullable();
            $table->text('motivo_rechazo')->nullable();

            $table->unsignedBigInteger('creado_por')->nullable();
            $table->unsignedBigInteger('pagado_por')->nullable();
            $table->timestamp('autorizada_at')->nullable();
            $table->timestamps();

            $table->index(['proveedor', 'moneda', 'estatus']);
        });

        // 2. Aprobaciones de cada orden
        Schema::create('orden_pago_aprobaciones', function (Blueprint $table) {
            $table->engine = 'InnoDB'; // InnoDB: sin esto MariaDB puede ignorar las llaves foráneas
            $table->id();
            $table->unsignedBigInteger('orden_pago_id');
            $table->unsignedBigInteger('user_id');
            $table->string('nombre_usuario')->nullable();
            $table->string('decision', 15); // APROBADA | RECHAZADA
            $table->unsignedTinyInteger('numero')->nullable(); // aprobación 1, 2... (botón que se presionó)
            // created_at = fecha y hora en que se aprobó o rechazó
            $table->text('comentario')->nullable();
            $table->timestamps();

            $table->unique(['orden_pago_id', 'user_id']);
            $table->foreign('orden_pago_id')->references('id')->on('ordenes_pago')->onDelete('cascade');
        });

        // 3. Cuentas por pagar (una por línea del desglose del ingreso)
        Schema::create('cuentas_por_pagar_proveedores', function (Blueprint $table) {
            $table->engine = 'InnoDB'; // InnoDB: sin esto MariaDB puede ignorar las llaves foráneas
            $table->id();
            // sha1(ingreso_id|referencia|concepto|linea|subconcepto): identifica la línea del desglose
            $table->char('clave', 40)->unique();

            $table->unsignedBigInteger('ingreso_id')->index();   // ingresos_conciliados.id
            $table->string('referencia');                         // ingreso_operacion.referencia
            $table->unsignedBigInteger('operacion_id')->nullable();
            $table->string('operacion_type')->nullable();
            $table->string('tipo_operacion', 4)->nullable();      // IMPO | EXPO
            $table->string('sucursal', 60)->nullable();           // NOGALES, LAREDO...
            $table->string('pedimento', 50)->nullable();
            $table->string('folio_sc', 50)->nullable();           // factura de honorarios de la agencia

            $table->string('concepto', 20);                       // MANIOBRAS | FLETE | MUESTRAS | LLC
            $table->string('subconcepto', 100)->nullable();       // línea de detalle_maniobras
            $table->unsignedSmallInteger('linea')->default(0);    // índice dentro de detalle_maniobras

            $table->string('proveedor')->nullable()->index();
            $table->string('factura_proveedor')->nullable();
            $table->decimal('monto', 15, 2)->default(0);
            $table->string('moneda', 3)->default('MXN');

            $table->string('estatus', 20)->default('PENDIENTE')->index();
            $table->unsignedBigInteger('orden_pago_id')->nullable()->index();
            // El desglose cambió después de meter la cuenta en una orden: hay que revisarla
            $table->boolean('cambio_en_desglose')->default(false);

            // Capturables desde Control de Proveedores
            $table->string('factura_interna')->nullable();
            $table->date('fecha_programada')->nullable();
            $table->boolean('pagada_cliente')->default(false);
            $table->text('comentario')->nullable();

            $table->timestamps();

            $table->foreign('orden_pago_id')->references('id')->on('ordenes_pago')->onDelete('set null');
        });

        // 4. Facturas del proveedor (se ligan por proveedor + folio, no por orden)
        Schema::create('facturas_proveedor', function (Blueprint $table) {
            $table->engine = 'InnoDB'; // InnoDB: sin esto MariaDB puede ignorar las llaves foráneas
            $table->id();
            $table->string('proveedor');
            $table->string('folio');                 // como viene en la cuenta ("GS 070332")
            $table->string('folio_clave', 191);      // mayúsculas y sin espacios a los lados
            $table->string('nombre_archivo');
            $table->string('ruta');                  // ruta dentro del disco configurado
            $table->string('extension', 10);
            $table->unsignedBigInteger('tamano')->default(0);
            $table->string('folio_xml', 100)->nullable();   // Serie+Folio leído del XML, para validar
            $table->unsignedBigInteger('subido_por')->nullable();
            $table->string('nombre_usuario')->nullable();   // quién subió el archivo
            $table->timestamps();                            // created_at = cuándo se subió

            $table->index(['proveedor', 'folio_clave']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('facturas_proveedor');
        Schema::dropIfExists('cuentas_por_pagar_proveedores');
        Schema::dropIfExists('orden_pago_aprobaciones');
        Schema::dropIfExists('ordenes_pago');
    }
}
