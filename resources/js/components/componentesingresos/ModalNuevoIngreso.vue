<template>
  <div class="fixed inset-0 z-50 flex items-center justify-center bg-black bg-opacity-50 p-4 md:p-6">
    <div class="bg-white rounded-xl shadow-2xl w-full flex flex-col overflow-hidden" style="max-width: 1600px; max-height: 94vh;">

      <div class="px-6 py-3 flex justify-between items-center shrink-0 z-10" style="background-color: #2A3A4D;">
        <h3 class="text-white text-xl font-bold uppercase tracking-wider flex items-center gap-3">
          <svg class="w-6 h-6 shrink-0 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
            </path>
          </svg>
          {{ form.id ? 'EDITAR INGRESO CONCILIADO' : 'NUEVO INGRESO CONCILIADO' }}
        </h3>
        <button @click="$emit('close')" class="text-gray-300 hover:text-white hover:bg-white/10 p-1.5 rounded-lg transition-colors">
          <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
          </svg>
        </button>
      </div>

      <div class="px-6 py-5 overflow-y-auto flex-1" style="min-height: 0;">

        <!-- ============================================== -->
        <!-- DATOS DEL INGRESO (mismos campos de siempre)   -->
        <!-- ============================================== -->
        <div class="grid grid-cols-4 gap-5">
          <div class="col-span-1">
            <label class="block text-sm font-bold text-gray-500 uppercase mb-2">SUCURSAL ORIGEN *</label>
            <multiselect v-model="sucursalBase" :options="basesDisponibles" placeholder="Seleccione..."
              :show-labels="false" class="text-lg" @input="componerSucursalOrigen">
            </multiselect>

            <!-- Tipo de operación: uno o los dos (las marítimas solo son importación) -->
            <div v-if="sucursalBase && !esBaseMaritima" class="mt-2 flex flex-wrap items-center gap-2">
              <label v-for="tipoOp in tiposOperacionDisponibles" :key="'tipo-' + tipoOp.value"
                class="chip-tipo" :class="{ 'chip-tipo--activo': tiposOperacion.includes(tipoOp.value) }">
                <input type="checkbox" :value="tipoOp.value" :checked="tiposOperacion.includes(tipoOp.value)"
                  class="sr-only" @change="alternarTipoOperacion(tipoOp.value)">
                {{ tipoOp.label }}
              </label>
            </div>
            <p v-else-if="sucursalBase && esBaseMaritima" class="mt-2 text-sm font-bold text-gray-500">Marítima: solo importación</p>

            <div v-if="sucursalSeleccionada && (esSucursalOtraBase || esSucursalManzanilloBase)" class="mt-2 flex items-center gap-4">
              <label v-if="esSucursalOtraBase"
                class="inline-flex items-center cursor-pointer bg-blue-100 px-3 py-2 rounded-lg border border-blue-200 hover:bg-blue-200 transition-colors">
                <input v-model="checkTransportactics" type="checkbox" class="form-checkbox h-5 w-5 text-blue-600 rounded cursor-pointer">
                <span class="ml-2 text-sm text-blue-800 font-extrabold uppercase">Es Transportactics</span>
              </label>
              <label v-if="esSucursalManzanilloBase"
                class="inline-flex items-center cursor-pointer bg-purple-100 px-3 py-2 rounded-lg border border-purple-200 hover:bg-purple-200 transition-colors">
                <input v-model="checkIntshipperts" type="checkbox" class="form-checkbox h-5 w-5 text-purple-600 rounded cursor-pointer">
                <span class="ml-2 text-sm text-purple-800 font-extrabold uppercase">Es Intshipperts</span>
              </label>
            </div>
          </div>

          <div class="col-span-1">
            <label class="block text-sm font-bold text-gray-500 uppercase mb-2">BANCO RECEPTOR</label>
            <multiselect v-model="form.banco_receptor" :options="opcionesBancoFiltradas" placeholder="Seleccione..."
              :show-labels="false" class="text-lg">
            </multiselect>
          </div>

          <div class="col-span-2">
            <label class="block text-sm font-bold text-gray-500 uppercase mb-2">FECHA DE DEPÓSITO *</label>
            <VueCtkDateTimePicker id="dtp-fecha-nuevo-ingreso" v-model="form.fecha" format="YYYY-MM-DD" formatted="YYYY-MM-DD" color="#1d4ed8"
              button-color="#1d4ed8" :only-date="true" label="Seleccione la fecha" class="text-lg">
            </VueCtkDateTimePicker>
          </div>

          <div class="col-span-2">
            <label class="block text-sm font-bold text-gray-500 uppercase mb-2">RAZÓN SOCIAL CLIENTE (Filtra los folios) *</label>
            <multiselect v-model="form.cliente" :options="clientesLocales" track-by="id" label="nombre"
              placeholder="Seleccione o escriba un nuevo cliente y presione Enter..." :show-labels="false"
              :taggable="true" @tag="agregarClienteManual" class="text-lg">
              <template slot="noResult">Presione Enter para agregar como nuevo cliente</template>
            </multiselect>
          </div>

          <div class="col-span-2">
            <label class="block text-sm font-bold text-gray-500 uppercase mb-2">FOLIOS / PEDIMENTOS DISPONIBLES *</label>
            <div class="flex w-full min-w-0">
              <multiselect v-model="form.referenciasObj" :options="opcionesReferenciasCombinadas" :multiple="true"
                track-by="label" label="label" :taggable="true" @tag="agregarReferenciaManual"
                placeholder="Escribe o selecciona una opción..." select-label="Presiona Enter para seleccionar"
                tag-placeholder="Presiona Enter para agregar este texto libre"
                class="custom-multiselect text-lg flex-1 min-w-0">
              </multiselect>
              <button @click="buscarYRecalcularPedimento" type="button" title="Buscar y desglosar desde XML/Sheet"
                :disabled="cargandoSheet"
                class="bg-blue-500 hover:bg-blue-600 text-white px-5 rounded-r transition-colors flex items-center justify-center gap-2 -ml-1 z-10 shrink-0 disabled:opacity-50 font-bold">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                </svg>
                Desglosar
              </button>
            </div>
            <span v-if="!form.sucursal_origen" class="text-sm text-red-500 font-bold mt-2 inline-block">
              ⚠️ Selecciona una sucursal para cargar la lista.
            </span>
          </div>

          <div class="col-span-4 flex items-center gap-8 px-5 py-3 bg-gray-100 border border-gray-200 rounded-xl">
            <label class="text-base font-extrabold text-gray-500 uppercase tracking-wide">TIPO DE COMPROBANTE:</label>
            <div class="flex gap-8">
              <label class="inline-flex items-center cursor-pointer">
                <input v-model="tiposComprobanteArray" type="checkbox" value="CFDI"
                  class="form-checkbox h-5 w-5 focus:ring-teal-500 cursor-pointer rounded" style="color: #00C09F;">
                <span class="ml-3 text-lg text-gray-700 font-bold">CFDI (Factura)</span>
              </label>
              <label class="inline-flex items-center cursor-pointer">
                <input v-model="tiposComprobanteArray" type="checkbox" value="Nota Cargo"
                  class="form-checkbox h-5 w-5 focus:ring-teal-500 cursor-pointer rounded" style="color: #00C09F;">
                <span class="ml-3 text-lg text-gray-700 font-bold">Nota Cargo</span>
              </label>
            </div>
          </div>
        </div>

        <!-- ============================================== -->
        <!-- DESGLOSE POR OPERACIÓN                         -->
        <!-- ============================================== -->
        <div class="mt-6">
          <div class="grid grid-cols-3 gap-4 items-end mb-4">
            <div class="col-span-2 flex items-center gap-4">
              <h4 class="text-lg font-extrabold uppercase tracking-wide" style="color: #2A3A4D;">Desglose por operación</h4>
              <span v-if="filas.length" class="text-sm font-semibold text-gray-400">{{ filas.length }} operación(es)</span>
            </div>
            <div class="col-span-1">
              <label class="block text-sm font-bold text-gray-500 uppercase mb-2">MONTO DEPÓSITO ($) *</label>
              <input v-calculadora v-model="form.monto_deposito" @input="alCambiarDeposito" type="number" step="0.01" placeholder="0.00"
                class="w-full border border-gray-300 rounded-lg px-4 text-2xl font-black text-purple-700 focus:outline-none focus:border-gray-400 h-12 bg-white">
            </div>
          </div>

          <div class="grid grid-cols-3 gap-4 mb-5">
            <div class="px-5 py-3 bg-blue-50 border border-blue-200 rounded-lg">
              <p class="text-sm font-bold text-blue-600">Depósito</p>
              <p class="text-2xl font-black text-blue-800">{{ formatearDinero(form.monto_deposito) }}</p>
            </div>
            <div class="px-5 py-3 bg-white border border-gray-200 rounded-lg">
              <p class="text-sm font-bold text-gray-500">Total del desglose</p>
              <p class="text-2xl font-black text-gray-800">{{ formatearDinero(sumaTotal + saldoFavor) }}</p>
            </div>
            <div class="px-5 py-3 border rounded-lg" :class="estiloDiferencia.caja">
              <p class="text-sm font-bold" :class="estiloDiferencia.etiqueta">Diferencia</p>
              <p class="text-2xl font-black" :class="estiloDiferencia.monto">{{ formatearDinero(diferencia) }}</p>
            </div>
          </div>

          <div v-if="filas.length === 0"
            class="px-6 py-10 border-2 border-dashed border-gray-200 rounded-xl text-center text-gray-400">
            <p class="text-lg font-bold">Agrega los folios / pedimentos y presiona <span class="text-blue-500">Desglosar</span>.</p>
            <p class="text-sm mt-1">Para un depósito sin operación (anticipo, garantías, etc.) escribe la referencia; se agrega aquí y capturas el monto.</p>
          </div>

          <!-- Espacio extra abajo mientras el select de referencia está abierto (el scroll horizontal recorta la lista) -->
          <div v-else class="border border-gray-200 rounded-xl overflow-x-auto transition-all" :class="{ 'espacio-select-abierto': selectReferenciaAbierto }">
            <table class="w-full text-base">
              <thead class="bg-gray-50 text-gray-500 text-sm font-bold border-b border-gray-200">
                <tr>
                  <th class="px-4 py-3 text-left min-w-[280px]">Referencia</th>
                  <th v-for="concepto in conceptos" :key="'th-' + concepto.key" class="px-3 py-3 text-right min-w-[140px]">
                    {{ concepto.label }}
                  </th>
                  <th v-if="mostrarGpc" class="px-4 py-3 text-right min-w-[130px]">Total GPC</th>
                  <th class="px-3 py-3 w-[60px]"><span class="sr-only">Acciones</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(fila, index) in filas" :key="'fila-' + fila._uid" class="border-b border-gray-100 align-top">
                  <td class="px-4 py-3">
                    <!-- Referencias del Google Sheet (o texto libre con Enter) -->
                    <multiselect
                      :value="fila.referencia ? { label: fila.referencia } : null"
                      :options="opcionesReferenciaFila"
                      track-by="label" label="label"
                      :taggable="true" :allow-empty="false" :show-labels="false" :options-limit="200"
                      :loading="cargandoSheet"
                      placeholder="Pedimento, contenedor o concepto"
                      tag-placeholder="Enter para usar este texto"
                      open-direction="bottom"
                      class="multiselect-referencia"
                      @open="selectReferenciaAbierto = true"
                      @close="selectReferenciaAbierto = false"
                      @select="opcion => seleccionarReferenciaFila(fila, opcion)"
                      @tag="texto => referenciaManualFila(fila, texto)">
                      <template slot="option" slot-scope="props">
                        <div class="leading-tight">
                          <div class="font-bold">{{ props.option.label }}</div>
                          <div v-if="props.option.cliente && !props.option.isTag" class="text-xs opacity-70">{{ props.option.cliente }}</div>
                          <div v-if="props.option.isTag" class="text-xs opacity-70">Usar "{{ props.option.label }}" como texto libre</div>
                        </div>
                      </template>
                      <template slot="noResult">No está en el Sheet. Enter para usarlo como texto libre.</template>
                    </multiselect>
                    <p class="text-sm font-semibold text-gray-400 mt-1.5">{{ etiquetaOperacion(fila) }}</p>
                    <div v-if="fila.folio_factura || fila.pedimento" class="flex flex-wrap gap-1.5 mt-1">
                      <span v-if="fila.folio_factura" class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 text-xs font-black">Folio {{ fila.folio_factura }}</span>
                      <span v-if="fila.pedimento" class="px-2 py-0.5 rounded bg-gray-100 text-gray-600 text-xs font-bold">Ped. {{ fila.pedimento }}</span>
                    </div>
                  </td>

                  <td v-for="concepto in conceptos" :key="'td-' + fila._uid + '-' + concepto.key" class="px-3 py-3">
                    <input v-calculadora type="number" step="0.01" v-model.number="vistaDe(fila)[concepto.key]"
                      :title="tituloCelda(fila, concepto.key)"
                      @input="editarCelda(fila, concepto.key)"
                      class="w-full px-3 py-2 border rounded-md text-right font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500"
                      :class="claseCelda(fila, concepto.key)">
                  </td>

                  <td v-if="mostrarGpc" class="px-4 py-3 text-right">
                    <span class="inline-block py-2 font-black text-gray-800">{{ formatearDinero(gpcFila(fila)) }}</span>
                  </td>

                  <td class="px-3 py-3 text-right">
                    <button type="button" @click="eliminarFila(index)" title="Quitar operación"
                      class="p-2 rounded-lg text-red-500 bg-red-50 hover:bg-red-100 transition-colors">
                      <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                      </svg>
                    </button>
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr class="bg-gray-100 border-t-2 border-gray-300">
                  <td class="px-4 py-3 font-black text-gray-800">Suma del desglose</td>
                  <td v-for="concepto in conceptos" :key="'suma-' + concepto.key" class="px-3 py-3 text-right font-black text-gray-800">
                    {{ formatearDinero(sumas[concepto.key]) }}
                  </td>
                  <td v-if="mostrarGpc" class="px-4 py-3 text-right font-black text-gray-800">{{ formatearDinero(totalGPC) }}</td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
          </div>

          <div class="mt-4 flex flex-wrap items-center gap-3">
            <button type="button" @click="agregarFilaManual"
              class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-emerald-50 text-emerald-700 font-bold hover:bg-emerald-100 transition-colors">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
              </svg>
              Agregar operación
            </button>
            <button v-if="esManzanillo" type="button" @click="abrirDivision"
              class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-amber-50 text-amber-700 font-bold hover:bg-amber-100 transition-colors">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
              </svg>
              Dividir anticipo entre contenedores
            </button>
          </div>

          <!-- DIVIDIR ANTICIPO ENTRE CONTENEDORES (solo Manzanillo) -->
          <div v-if="division.abierta" class="mt-4 p-5 border border-amber-200 bg-amber-50 rounded-xl">
            <div class="flex items-start justify-between gap-4 mb-3">
              <div>
                <h5 class="text-base font-black uppercase tracking-wide text-amber-800">Dividir anticipo entre contenedores</h5>
                <p class="text-sm text-amber-700">
                  Pega desde Excel las columnas <b>CÓDIGO</b> y <b>CONTENEDOR</b> (un contenedor por renglón). También puedes pegar los renglones completos:
                  se toma el código y el contenedor. Si los renglones traen monto se usa ese; si no, se divide el depósito en partes iguales.
                </p>
              </div>
              <button type="button" @click="division.abierta = false" class="text-amber-600 hover:text-amber-800 text-2xl leading-none">&times;</button>
            </div>

            <div class="grid grid-cols-3 gap-4">
              <div class="col-span-2">
                <textarea v-model="division.texto" rows="6" placeholder="POV1495	MNBU3884819&#10;POV1496	MNBU9180714&#10;..."
                  class="w-full border border-amber-300 rounded-lg px-3 py-2 font-mono text-sm focus:outline-none focus:ring-2 focus:ring-amber-400 bg-white"></textarea>
              </div>
              <div class="flex flex-col gap-3">
                <div>
                  <label class="block text-sm font-bold text-amber-800 mb-1">Sin lista: número de contenedores</label>
                  <input v-calculadora type="number" min="1" step="1" v-model.number="division.cantidad" :disabled="contenedoresPegados.length > 0"
                    class="w-full border border-amber-300 rounded-lg px-3 py-2 text-lg font-bold bg-white disabled:bg-gray-100">
                </div>
                <div class="p-3 rounded-lg bg-white border border-amber-200 text-sm">
                  <p class="font-bold text-gray-700">{{ resumenDivision }}</p>
                  <p v-if="contenedoresPegados.length && contenedoresPegados[0].referencia" class="text-gray-500 mt-1 truncate">
                    Ej.: {{ contenedoresPegados[0].referencia }}
                  </p>
                </div>
                <button type="button" @click="aplicarDivision" :disabled="totalContenedores === 0"
                  class="px-4 py-2.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-bold disabled:opacity-50">
                  Dividir anticipo entre {{ totalContenedores }} contenedor(es)
                </button>
              </div>
            </div>
          </div>
          <!-- DOCUMENTOS CON PAGOS PARCIALES: NOTAS DE CARGO Y FACTURAS DE HONORARIOS -->
          <div v-if="tieneNotasCargo || tieneFacturasHonorarios"
            class="mt-6 p-5 bg-white border border-gray-200 rounded-xl shadow-sm flex flex-col gap-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h5 class="text-base font-black uppercase tracking-wide text-gray-700">Pagos a cuenta de las facturas</h5>
                <p class="text-sm text-gray-500">El abono es la parte de cada documento que cubre este depósito. Primero se cubre la nota de cargo y después los honorarios.</p>
              </div>
              <button type="button" @click="repartirDepositoEnFacturas"
                class="px-4 py-2 rounded-lg bg-blue-100 text-blue-700 font-bold text-sm hover:bg-blue-200 transition-colors">
                Calcular abono con el depósito
              </button>
            </div>

            <div v-for="seccion in seccionesDocumentos" :key="'sec-' + seccion.llave" class="overflow-x-auto">
              <p class="text-sm font-black uppercase text-gray-600 mb-2">{{ seccion.titulo }}</p>
              <table class="w-full text-base">
                <thead class="text-gray-500 text-sm font-bold uppercase border-b border-gray-200">
                  <tr>
                    <th class="text-left py-2 pr-3">Folio</th>
                    <th class="text-right py-2 px-3">Facturado</th>
                    <th class="text-right py-2 px-3">Pagado antes</th>
                    <th class="text-right py-2 px-3">Pendiente</th>
                    <th class="text-right py-2 px-3">Abono</th>
                    <th class="text-right py-2 pl-3">Queda</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="d in seccion.documentos" :key="seccion.llave + '-' + d.folio" class="border-b border-gray-100">
                    <td class="py-2 pr-3 font-black text-gray-800">{{ d.folio }}</td>
                    <td class="py-2 px-3 text-right">{{ formatearDinero(d.total_facturado) }}</td>
                    <td class="py-2 px-3 text-right text-gray-500">{{ formatearDinero(d.pagado_previo) }}</td>
                    <td class="py-2 px-3 text-right font-bold" :class="d.pendiente > 0 ? 'text-orange-600' : 'text-green-600'">
                      {{ d.pendiente > 0 ? formatearDinero(d.pendiente) : 'Liquidada' }}
                    </td>
                    <td class="py-2 px-3 text-right">
                      <input v-calculadora type="number" step="0.01" min="0" :max="d.pendiente" v-model.number="d.abono"
                        :disabled="d.pendiente <= 0"
                        @input="seccion.alCambiar(false)" @change="seccion.alCambiar(true)"
                        class="w-40 border border-gray-300 rounded-lg px-3 py-2 text-right font-bold focus:outline-none focus:border-gray-800 disabled:bg-gray-100">
                    </td>
                    <td class="py-2 pl-3 text-right font-black" :class="restanteFactura(d) > 0 ? 'text-red-600' : 'text-green-600'">
                      {{ restanteFactura(d) > 0 ? formatearDinero(restanteFactura(d)) : 'Se liquida' }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
          <div class="mt-6 p-5 bg-white border border-gray-200 rounded-xl flex flex-wrap items-center gap-6 shadow-sm">
            <div v-if="mostrarGpc" class="flex items-center gap-3 px-2">
              <span class="text-base text-gray-500 font-bold uppercase">Total GPC:</span>
              <strong class="text-2xl font-black" style="color:#2a5bd7;">{{ formatearDinero(totalGPC) }}</strong>
            </div>
            <div class="flex items-center gap-3 px-2">
              <span class="text-base text-gray-500 font-bold uppercase">Total Honorarios:</span>
              <strong class="text-2xl font-black" style="color:#00b786;">{{ formatearDinero(totalHonorarios) }}</strong>
            </div>
            <div class="flex items-center gap-3 px-2">
              <label class="text-base text-yellow-700 font-bold uppercase">Saldo a favor:</label>
              <input v-calculadora v-model.number="form.saldo_favor" @input="alCambiarSaldoFavor" type="number" step="0.01" min="0"
                placeholder="0.00" title="Lo que el cliente depositó de más"
                class="w-40 border border-yellow-300 bg-yellow-50 rounded-lg px-3 py-2 text-xl font-bold text-yellow-800 text-right focus:outline-none focus:border-yellow-500 disabled:bg-gray-100 disabled:cursor-not-allowed">
            </div>
            <div class="flex items-center gap-4 bg-yellow-100 border border-yellow-200 px-6 py-3 rounded-lg ml-auto">
              <span class="text-base text-yellow-700 font-bold uppercase">Suma Total:</span>
              <span class="text-3xl font-black text-yellow-600">{{ formatearDinero(sumaTotal + saldoFavor) }}</span>
            </div>
          </div>
        </div>
      </div>

      <div class="px-6 py-4 border-t border-gray-200 flex justify-end gap-4 bg-gray-100 shrink-0 z-10">
        <button @click="$emit('close')"
          class="px-7 py-3 rounded-lg bg-gray-200 text-gray-700 text-lg font-bold hover:bg-gray-300 transition-colors shadow-sm">
          Cancelar
        </button>
        <button @click="guardarIngreso" :disabled="isSubmitting"
          :class="['px-7 py-3 rounded-lg text-white text-lg font-bold transition-colors shadow-sm', isSubmitting ? 'bg-gray-400 cursor-not-allowed' : 'bg-green-600 hover:bg-green-700']">
          {{ isSubmitting ? 'Guardando...' : (form.id ? 'Guardar cambios' : 'Guardar Nuevo Ingreso') }}
        </button>
      </div>

    </div>
  </div>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';
import Multiselect from 'vue-multiselect';
import 'vue-multiselect/dist/vue-multiselect.min.css';
import VueCtkDateTimePicker from 'vue-ctk-date-time-picker';
import 'vue-ctk-date-time-picker/dist/vue-ctk-date-time-picker.css';
import { filtrarBancos } from '../../utils/bancosPorSucursal';
import { TIPOS_OPERACION, basesSucursal, componerSucursal, sinTipoOperacion } from '../../utils/sucursalOperacion';

// Columnas del desglose por tipo de ingreso (mismas que ModalDesgloseIngreso.vue)
const CONCEPTOS_POR_TIPO = {
  manzanillo: [
    { key: 'anticipo', label: 'Anticipo' },
    { key: 'garantias', label: 'Garantías' },
    { key: 'desglose_naviera', label: 'Desg. naviera' },
    { key: 'impuestos', label: 'Impuestos' },
    { key: 'flete', label: 'Alm / Flete' },
    { key: 'monto_cfdi', label: 'Honorarios' }
  ],
  intshipperts: [
    { key: 'flete', label: 'Factura Intshipperts' },
    { key: 'anticipo', label: 'ALMAN' }
  ],
  transportactics: [
    { key: 'flete', label: 'Flete (XML)' },
    { key: 'pago_proveedor', label: 'Pago proveedor' },
    { key: 'ganancia', label: 'Ganancia' }
  ],
  general: [
    { key: 'monto_cfdi', label: 'Honorarios' },
    { key: 'impuestos', label: 'Impuestos' },
    { key: 'eci', label: 'ECI' },
    { key: 'maniobras', label: 'Maniobras' },
    { key: 'flete', label: 'Flete' },
    { key: 'muestras', label: 'Muestras' },
    { key: 'llc', label: 'LLC' }
  ]
};

// Conceptos que suman al Total GPC de cada operación
const CONCEPTOS_GPC = {
  manzanillo: ['anticipo', 'garantias', 'desglose_naviera', 'impuestos', 'flete'],
  intshipperts: [],
  transportactics: [],
  general: ['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc']
};

const CAMPOS_NUMERICOS = [
  'monto_cfdi', 'anticipo', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras',
  'llc', 'llc_usd', 'garantias', 'desglose_naviera', 'pago_proveedor', 'ganancia'
];

// Lo que devuelve buscar-sheet para cada concepto del renglón
const CAMPO_BUSQUEDA = {
  monto_cfdi: 'honorarios',
  anticipo: 'anticipo',
  impuestos: 'impuestos',
  eci: 'eci',
  maniobras: 'maniobras',
  flete: 'flete',
  muestras: 'muestras',
  llc: 'llc',
  llc_usd: 'llc_usd',
  garantias: 'garantias',
  desglose_naviera: 'desglose_naviera',
  pago_proveedor: 'pago_proveedor',
  ganancia: 'ganancia'
};

// Conceptos que la tabla muestra sin el pago directo / honorarios
const CLAVES_VISTA = ['monto_cfdi', 'anticipo', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc',
  'garantias', 'desglose_naviera', 'pago_proveedor', 'ganancia'];

const CAMPOS_PROVEEDOR = [
  'proveedor_maniobras', 'factura_maniobras', 'proveedor_flete', 'factura_flete',
  'proveedor_muestras', 'factura_muestras', 'proveedor_llc', 'factura_llc',
  // Estatus del Sheet (PAGO DIRECTO / HONORARIOS) para que el desglose y el Excel lo muestren en su renglón
  'estatus_pago_maniobras', 'estatus_pago_flete', 'estatus_pago_muestras', 'estatus_pago_llc'
];

let contadorUid = 0;

// =====================================================================
// v-calculadora: en los campos de monto se puede escribir 50+50, 50-25, 5*10, 50/5, (100+20)*2…
// La operación se resuelve al salir del campo o con Enter. Sin eval(): solo números, + - * / y paréntesis.
// =====================================================================
function evaluarExpresion(texto) {
  const limpio = String(texto == null ? '' : texto).replace(/[$,\s]/g, '').replace(/x/gi, '*');
  // Solo se calcula si hay una operación (un "-" inicial es solo un negativo)
  if (!limpio || !/[0-9.)]\s*[+\-*/]/.test(limpio) || /[^0-9.+\-*/()]/.test(limpio)) {
    return null;
  }
  let i = 0;
  const ver = () => limpio[i];
  const numero = () => {
    const inicio = i;
    while (i < limpio.length && /[0-9.]/.test(limpio[i])) i++;
    const valor = parseFloat(limpio.slice(inicio, i));
    if (isNaN(valor)) throw new Error('número inválido');
    return valor;
  };
  const factor = () => {
    if (ver() === '-') { i++; return -factor(); }
    if (ver() === '+') { i++; return factor(); }
    if (ver() === '(') {
      i++;
      const valor = suma();
      if (ver() !== ')') throw new Error('falta )');
      i++;
      return valor;
    }
    return numero();
  };
  const producto = () => {
    let valor = factor();
    while (ver() === '*' || ver() === '/') {
      const op = limpio[i++];
      const derecho = factor();
      if (op === '/' && derecho === 0) throw new Error('división entre cero');
      valor = op === '*' ? valor * derecho : valor / derecho;
    }
    return valor;
  };
  const suma = () => {
    let valor = producto();
    while (ver() === '+' || ver() === '-') {
      const op = limpio[i++];
      const derecho = producto();
      valor = op === '+' ? valor + derecho : valor - derecho;
    }
    return valor;
  };
  try {
    const resultado = suma();
    if (i !== limpio.length || !isFinite(resultado)) return null;
    return Math.round(resultado * 100) / 100;
  } catch (e) {
    return null;
  }
}

const calculadora = {
  bind(el) {
    if (el.tagName !== 'INPUT') return;
    // type="number" no deja escribir "+" ni "*": se cambia a texto con teclado numérico
    if (el.type === 'number') {
      el.type = 'text';
      el.setAttribute('inputmode', 'decimal');
      el.setAttribute('autocomplete', 'off');
    }
    let avisando = false;
    const resolver = () => {
      const resultado = evaluarExpresion(el.value);
      if (resultado === null) return;
      el.value = String(resultado);
      // Avisa a v-model y a los @input / @change del campo
      avisando = true;
      el.dispatchEvent(new Event('input', { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
      avisando = false;
    };
    const alTeclear = (e) => {
      if (e.key === 'Enter') resolver();
    };
    // Mientras se escribe una operación (500+50…) no se avisa a v-model ni a los @input:
    // así el campo no se recalcula a medias (p. ej. el monto depósito) ni Vue reemplaza el texto que se está escribiendo.
    const retenerMientrasOpera = (e) => {
      if (!avisando && /[0-9.)]\s*[+\-*/xX]|\(/.test(String(el.value || '').replace(/[$,\s]/g, ''))) {
        e.stopImmediatePropagation();
      }
    };
    el.addEventListener('input', retenerMientrasOpera, true);
    el.addEventListener('change', retenerMientrasOpera, true);
    el.addEventListener('blur', resolver);
    el.addEventListener('keydown', alTeclear);
    el.__calculadora = { resolver, alTeclear, retenerMientrasOpera };
  },
  unbind(el) {
    if (!el.__calculadora) return;
    el.removeEventListener('input', el.__calculadora.retenerMientrasOpera, true);
    el.removeEventListener('change', el.__calculadora.retenerMientrasOpera, true);
    el.removeEventListener('blur', el.__calculadora.resolver);
    el.removeEventListener('keydown', el.__calculadora.alTeclear);
    delete el.__calculadora;
  }
};

export default {
  name: 'ModalNuevoIngreso',
  directives: { calculadora },
  components: { Multiselect, VueCtkDateTimePicker },
  props: {
    opcionesSucursal: Array,
    opcionesBanco: Array,
    opcionesCliente: Array
  },
  data() {
    return {
      clientesLocales: [],
      isSubmitting: false,
      cargandoSheet: false,
      pedimentosSheet: [],
      selectReferenciaAbierto: false,
      // Sucursal (ciudad) y tipo de operación por separado; se guardan juntos en sucursal_origen
      sucursalBase: null,
      tiposOperacion: ['IMPO'],
      tiposOperacionDisponibles: TIPOS_OPERACION,
      tiposComprobanteArray: ['CFDI'],
      checkTransportactics: false,
      checkIntshipperts: false,
      // Renglones del desglose por operación
      filas: [],
      // Dividir un anticipo entre contenedores (Manzanillo)
      division: { abierta: false, texto: '', cantidad: null },
      anticipoDividido: false,
      form: {
        sucursal_origen: null,
        banco_receptor: null,
        fecha: null,
        cliente: null,
        referenciasObj: [],
        operaciones: [],
        pedimento_detectado: null,
        folio_sc: null,
        operacion_id: null,
        operation_type: null,
        monto_deposito: null,
        // Pagos parciales
        facturas_honorarios: [],
        notas_cargo: [],
        metodo_pago: null,
        saldo_favor: 0
      },
      opcionesReferenciasPredefinidas: [
        'Depósito de garantías',
        'Devolución de garantías',
        'Compensación SPEI',
        'Anticipo por error',
        'Abono préstamo colaborador',
        'Transferencia interna',
        'Préstamos intersucursales',
        'Anticipo cliente',
        'Pendiente desglose',
        'Saldos a favor',
        'Pago devuelto / Pago rechazado'
      ]
    };
  },
  computed: {
    catalogoSucursales() {
      return basesSucursal(this.opcionesSucursal);
    },
    basesDisponibles() {
      return this.catalogoSucursales.bases;
    },
    esBaseMaritima() {
      return !!this.sucursalBase && this.catalogoSucursales.maritimas.has(this.sucursalBase);
    },
    sucursalSeleccionada() {
      const s = this.form.sucursal_origen;
      return typeof s === 'object' && s !== null ? (s.nombre || s.id) : (s || '');
    },
    esSucursalManzanilloBase() {
      return String(this.sucursalSeleccionada).toUpperCase().includes('MANZANILLO');
    },
    esSucursalOtraBase() {
      return this.sucursalSeleccionada && !this.esSucursalManzanilloBase;
    },
    esIntshipperts() {
      const sucursalUpper = String(this.sucursalSeleccionada).toUpperCase();
      return sucursalUpper.includes('INTSHIPPERT') || this.checkIntshipperts;
    },
    esManzanillo() {
      const sucursal = String(this.sucursalSeleccionada).toUpperCase();
      return sucursal.includes('MANZANILLO') && !this.esIntshipperts;
    },
    esTransportactics() {
      const sucursalUpper = String(this.sucursalSeleccionada).toUpperCase();
      return sucursalUpper.includes('TRANSPORTACTIC') || this.checkTransportactics;
    },
    opcionesBancoFiltradas() {
      return filtrarBancos(this.opcionesBanco, this.sucursalSeleccionada, this.esTransportactics, this.esIntshipperts);
    },

    // ==========================================
    // DESGLOSE POR OPERACIÓN
    // ==========================================
    tipo() {
      if (this.esTransportactics) {
        return 'transportactics';
      }
      if (this.esIntshipperts) {
        return 'intshipperts';
      }
      if (this.esManzanillo) {
        return 'manzanillo';
      }
      return 'general';
    },
    conceptos() {
      return CONCEPTOS_POR_TIPO[this.tipo];
    },
    conceptosGpc() {
      return CONCEPTOS_GPC[this.tipo];
    },
    mostrarGpc() {
      return this.tipo === 'manzanillo' || this.tipo === 'general';
    },
    // Concepto del renglón donde va la factura (honorarios; flete en Transportactics / Intshipperts)
    campoFacturaFila() {
      return (this.esTransportactics || this.esIntshipperts) ? 'flete' : 'monto_cfdi';
    },
    sumas() {
      const totales = {};
      CAMPOS_NUMERICOS.forEach(campo => {
        // Sin el pago directo / honorarios (se queda en su concepto, pero no suma)
        totales[campo] = this.redondear2(this.filas.reduce((acc, f) => acc + this.aNumero(f[campo]) - this.pagoDirectoDe(f, campo), 0));
      });
      return totales;
    },
    totalGPC() {
      return this.redondear2(this.conceptosGpc.reduce((acc, k) => acc + this.sumas[k], 0));
    },
    totalHonorarios() {
      if (this.esTransportactics) {
        return this.sumas.flete;
      }
      if (this.esIntshipperts) {
        return this.redondear2(this.sumas.flete + this.sumas.anticipo);
      }
      return this.sumas.monto_cfdi;
    },
    sumaTotal() {
      return this.redondear2(this.totalGPC + this.totalHonorarios);
    },
    // Renglones pegados en "Dividir anticipo": [{ referencia, monto|null }]
    contenedoresPegados() {
      return String(this.division.texto || '')
        .split(/\r?\n/)
        .map(linea => this.leerLineaContenedor(linea))
        .filter(Boolean);
    },
    totalContenedores() {
      return this.contenedoresPegados.length || Math.max(0, parseInt(this.division.cantidad, 10) || 0);
    },
    resumenDivision() {
      const n = this.totalContenedores;
      if (!n) {
        return 'Pega los contenedores o indica cuántos son.';
      }
      const conMonto = this.contenedoresPegados.length > 0 && this.contenedoresPegados.every(c => c.monto > 0);
      if (conMonto) {
        const suma = this.contenedoresPegados.reduce((acc, c) => acc + c.monto, 0);
        return `${n} contenedor(es) con su monto, suma ${this.formatearDinero(suma)}`;
      }
      const deposito = this.aNumero(this.form.monto_deposito);
      if (deposito <= 0) {
        return `${n} contenedor(es). Captura el monto del depósito para dividirlo.`;
      }
      return `${n} contenedor(es) × ${this.formatearDinero(Math.floor((deposito / n) * 100) / 100)}`;
    },
    saldoFavor() {
      return this.aNumero(this.form.saldo_favor);
    },
    diferencia() {
      return this.redondear2(this.aNumero(this.form.monto_deposito) - (this.sumaTotal + this.saldoFavor));
    },
    estiloDiferencia() {
      if (Math.abs(this.diferencia) < 0.01) {
        return { caja: 'bg-green-50 border-green-200', etiqueta: 'text-green-600', monto: 'text-green-700' };
      }
      if (this.diferencia > 0) {
        return { caja: 'bg-yellow-50 border-yellow-200', etiqueta: 'text-yellow-700', monto: 'text-yellow-800' };
      }
      return { caja: 'bg-red-50 border-red-200', etiqueta: 'text-red-600', monto: 'text-red-700' };
    },

    // ==========================================
    // PAGOS PARCIALES
    // ==========================================
    tieneFacturasHonorarios() {
      return Array.isArray(this.form.facturas_honorarios) && this.form.facturas_honorarios.length > 0;
    },
    tituloSeccionFacturas() {
      if (this.esTransportactics) {
        return 'Factura de flete Transportactics (CFDI)';
      }
      if (this.esIntshipperts) {
        return 'Factura Intshipperts (CFDI)';
      }
      return 'Factura de honorarios (CFDI)';
    },
    tieneNotasCargo() {
      return !this.esTransportactics && !this.esIntshipperts
        && Array.isArray(this.form.notas_cargo) && this.form.notas_cargo.length > 0;
    },
    // Conceptos que forman la nota de cargo (mismos que suma monto_gpc de cada operación en el backend)
    conceptosNotaCargo() {
      if (this.esTransportactics || this.esIntshipperts) {
        return [];
      }
      if (this.esManzanillo) {
        return ['anticipo', 'garantias', 'desglose_naviera', 'impuestos'];
      }
      return ['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc'];
    },
    // Tablas de documentos: primero la nota de cargo, después los honorarios
    seccionesDocumentos() {
      const alCambiar = (lista) => (limitar) => {
        if (limitar) {
          this.limitarAbonos(lista);
        }
        this.aplicarPagosParciales();
        this.sincronizarDepositoConAbonos();
      };
      const secciones = [];
      if (this.tieneNotasCargo) {
        secciones.push({
          llave: 'nc',
          titulo: 'Nota de cargo (GPC)',
          documentos: this.form.notas_cargo,
          alCambiar: alCambiar(this.form.notas_cargo)
        });
      }
      if (this.tieneFacturasHonorarios) {
        secciones.push({
          llave: 'fh',
          titulo: this.tituloSeccionFacturas,
          documentos: this.form.facturas_honorarios,
          alCambiar: alCambiar(this.form.facturas_honorarios)
        });
      }
      return secciones;
    },

    opcionesPedimentos() {
      let sheetArray = Array.isArray(this.pedimentosSheet) ? this.pedimentosSheet : [];
      
      if (!this.form.cliente) {
        return sheetArray;
      }

      const nombreC = typeof this.form.cliente === 'object' && this.form.cliente !== null 
        ? this.form.cliente.nombre 
        : this.form.cliente;
      const clienteSeleccionado = String(nombreC || '').toUpperCase().trim();

      return sheetArray.filter(p => {
        if (!p || !p.cliente) return true; 

        const clienteP = String(p.cliente).toUpperCase().trim();
        return clienteP.includes(clienteSeleccionado) || clienteSeleccionado.includes(clienteP);
      });
    },

    // Opciones del select de referencia de cada renglón: las del Sheet (del cliente) que no están en otro renglón
    opcionesReferenciaFila() {
      const usadas = new Set(this.filas.map(f => String(f.referencia || '').trim().toUpperCase()).filter(Boolean));
      return (this.opcionesPedimentos || [])
        .filter(o => o && (o.label || o.folio || o.pedimento))
        .map(o => ({ ...o, label: String(o.label || o.folio || o.pedimento) }))
        .filter(o => !usadas.has(this.textoReferencia(o).toUpperCase()) && !usadas.has(String(o.label).trim().toUpperCase()));
    },

    sucursalReal() {
      let s = String(this.sucursalSeleccionada).toUpperCase();

      if (this.checkTransportactics && !s.includes('TRANSPORTACTIC')) {
        s = sinTipoOperacion(s) + ' TRANSPORTACTICS';
      } else if (this.checkIntshipperts && !s.includes('INTSHIPPERT')) {
        s = sinTipoOperacion(s) + ' INTSHIPPERTS';
      }

      return s;
    },

    opcionesReferenciasCombinadas() {
      let mapa = new Map();

      // 1. Agregar opciones predefinidas como objetos estructurados
      this.opcionesReferenciasPredefinidas.forEach(ref => {
        let texto = typeof ref === 'object' ? (ref.label || ref.folio) : String(ref);
        if (texto && !mapa.has(texto)) {
          mapa.set(texto, { label: texto, folio: texto });
        }
      });

      // 2. Extraer fragmentos si vienen de folio_sc o pedimento_detectado
      const extraerYAgregar = (texto) => {
        if (texto && typeof texto === 'string') {
          let fragmentos = texto.split(',').map(item => item.trim()).filter(Boolean);
          fragmentos.forEach(fragmento => {
            if (!mapa.has(fragmento)) {
              mapa.set(fragmento, { label: fragmento, folio: fragmento });
            }
          });
        }
      };

      extraerYAgregar(this.form.folio_sc);
      extraerYAgregar(this.form.pedimento_detectado);
      
      // 3. Agregar pedimentos obtenidos del Sheet
      if (this.opcionesPedimentos && Array.isArray(this.opcionesPedimentos)) {
        this.opcionesPedimentos.forEach(objeto => {
          let texto = typeof objeto === 'object' ? (objeto.label || objeto.folio || objeto.pedimento) : String(objeto);
          if (texto && !mapa.has(texto)) {
            mapa.set(texto, { label: texto, folio: texto, cliente: objeto.cliente || '' });
          }
        });
      }

      // 4. Garantizar referencias seleccionadas
      if (Array.isArray(this.form.referenciasObj)) {
        this.form.referenciasObj.forEach(ref => {
          let textoRef = typeof ref === 'object' ? (ref.label || ref.folio || ref.referencia) : String(ref);
          if (textoRef && !mapa.has(textoRef)) {
            mapa.set(textoRef, { label: textoRef, folio: textoRef });
          }
        });
      }

      return Array.from(mapa.values());
    }
  },
  watch: {
    // Si cambia el total del desglose (editar un monto, resolver 400+50…), el depósito lo sigue:
    // depósito = desglose + saldo a favor. Al escribir el depósito, el saldo a favor absorbe la diferencia.
    sumaTotal() {
      if (this.filas.length === 0) {
        return;
      }
      this.sincronizarDepositoConAbonos();
    },
    opcionesCliente: {
      immediate: true,
      handler(newVal) {
        if (newVal) {
          this.clientesLocales = [...newVal];
        }
      }
    },
    'form.sucursal_origen': function (newVal, oldVal) {
      this.checkTransportactics = false;
      this.checkIntshipperts = false;

      // Los documentos y el desglose pertenecen a la sucursal anterior
      this.limpiarDocumentos();
      this.reiniciarFilas();

      if (newVal && newVal !== oldVal) {
        this.cargarListaPedimentos();
      }
    },
    checkTransportactics(newVal, oldVal) {
      if (newVal !== oldVal) {
        this.limpiarDocumentos();
        this.reiniciarFilas();
        this.cargarListaPedimentos();
      }
    },
    checkIntshipperts(newVal, oldVal) {
      if (newVal !== oldVal) {
        this.limpiarDocumentos();
        this.reiniciarFilas();
        this.cargarListaPedimentos();
      }
    },
    opcionesBancoFiltradas(nuevas) {
      if (this.form.banco_receptor && !nuevas.includes(this.form.banco_receptor)) {
        this.form.banco_receptor = null;
      }
    },
    'form.referenciasObj': function (newVal) {
      // Cada referencia es un renglón del desglose
      this.sincronizarFilasConReferencias(newVal || []);

      if (!this.form.cliente && newVal && newVal.length > 0) {
        // Tomamos la última referencia seleccionada
        const refSeleccionada = newVal[newVal.length - 1];
        if (!refSeleccionada) {
          return;
        }

        const refTexto = typeof refSeleccionada === 'object'
          ? (refSeleccionada.label || refSeleccionada.folio || refSeleccionada.cliente || '')
          : String(refSeleccionada);

        const refUpper = refTexto.toUpperCase().trim();
        const sheetArray = Array.isArray(this.pedimentosSheet) ? this.pedimentosSheet : [];

        // 1. Buscar en el listado de pedimentos del Sheet (por coincidencia parcial)
        const dataPedimento = sheetArray.find(p => {
          const pLabel = String(p.label || p.folio || p.pedimento || '').toUpperCase().trim();
          return pLabel !== '' && (pLabel === refUpper || refUpper.includes(pLabel) || pLabel.includes(refUpper));
        });

        if (dataPedimento && dataPedimento.cliente) {
          const nombreClientePedimento = String(dataPedimento.cliente).toUpperCase().trim();
          const clienteEncontrado = this.opcionesCliente.find(c => {
            const nombreOpcion = String(c.nombre).toUpperCase().trim();
            return nombreOpcion.includes(nombreClientePedimento) || nombreClientePedimento.includes(nombreOpcion);
          });

          if (clienteEncontrado) {
            this.form.cliente = clienteEncontrado;
            return;
          }
        }

        // 2. Si no matchó con el Sheet, busca si el nombre de algún cliente está dentro del texto del tag
        const clienteDirecto = this.opcionesCliente.find(c => {
          const nombreOpcion = String(c.nombre).toUpperCase().trim();
          return nombreOpcion.length > 3 && refUpper.includes(nombreOpcion);
        });

        if (clienteDirecto) {
          this.form.cliente = clienteDirecto;
        }
      }
    }
  },
  methods: {
    // ==========================================
    // RENGLONES DEL DESGLOSE
    // ==========================================
    aNumero(valor) {
      const n = parseFloat(String(valor === null || valor === undefined ? '' : valor).replace(/[$,]/g, ''));
      return isNaN(n) ? 0 : n;
    },

    textoReferencia(ref) {
      if (typeof ref === 'object' && ref !== null) {
        return String(ref.folio || ref.label || ref.referencia || ref.pedimento || '').trim();
      }
      return String(ref || '').trim();
    },

    nuevaFila(referencia, deReferencia) {
      const fila = {
        _uid: ++contadorUid,
        _deReferencia: !!deReferencia, // nació de "Folios / pedimentos"
        _baseAgregada: false,          // montos tomados de los totales de la búsqueda (una sola operación)
        _manual: {},                   // celdas que el usuario escribió (no las recalculan los abonos)
        _base: {},                     // montos completos de la búsqueda, antes de los abonos
        referencia: referencia || '',
        operacion_id: null,
        operacion_type: 'GENERICO',
        pedimento: '',
        folio_factura: '',
        honorarios_facturado: 0,
        gpc_facturado: 0,
        detalle_maniobras: [],
        pagos_directos: []             // PAGO DIRECTO / HONORARIOS del Sheet: no suman, van a Pagos a proveedores
      };
      CAMPOS_NUMERICOS.forEach(campo => {
        fila[campo] = 0;
      });
      CAMPOS_PROVEEDOR.forEach(campo => {
        fila[campo] = null;
      });
      return fila;
    },

    reiniciarFilas() {
      this.anticipoDividido = false;
      this.filas = (this.form.referenciasObj || []).map(ref => this.nuevaFila(this.textoReferencia(ref), true));
    },

    // Agrega un renglón por cada referencia nueva y quita los de referencias eliminadas
    sincronizarFilasConReferencias(referencias) {
      const textos = referencias.map(r => this.textoReferencia(r)).filter(Boolean);
      const claves = new Set(textos.map(t => t.toUpperCase()));

      this.filas = this.filas.filter(f => !f._deReferencia || claves.has(String(f.referencia).trim().toUpperCase()) || f._renombrada);

      const existentes = new Set(this.filas.map(f => String(f.referencia).trim().toUpperCase()));
      textos.forEach(texto => {
        if (!existentes.has(texto.toUpperCase())) {
          this.filas.push(this.nuevaFila(texto, true));
          existentes.add(texto.toUpperCase());
        }
      });
    },

    // ==========================================
    // DIVIDIR ANTICIPO ENTRE CONTENEDORES
    // ==========================================
    abrirDivision() {
      this.division.abierta = true;
    },

    // Una línea pegada de Excel → { referencia, monto }
    leerLineaContenedor(linea) {
      const celdas = String(linea || '').split(/\t|\s{2,}|;/).map(c => c.trim()).filter(Boolean);
      if (celdas.length === 0) {
        return null;
      }
      const texto = celdas.join(' ').toUpperCase();
      // Encabezados
      if (/\bCONTENEDOR\b|\bCODIGO\b|\bCÓDIGO\b/.test(texto)) {
        return null;
      }

      const esFecha = c => /^\d{1,2}[/-]\d{1,2}[/-]\d{2,4}$/.test(c);
      const esMonto = c => /^\$?\s*[\d,]+(\.\d{1,2})?$/.test(c);
      const esContenedor = c => /^[A-Z]{4}\s?\d{6,7}$/i.test(c);

      let monto = null;
      const montos = celdas.filter(esMonto);
      if (montos.length) {
        monto = this.aNumero(montos[montos.length - 1]);
      }

      const utiles = celdas.filter(c => !esFecha(c) && !esMonto(c));
      if (utiles.length === 0) {
        return null; // renglón de total
      }

      const contenedor = utiles.find(esContenedor);
      let referencia;
      if (contenedor) {
        // Código (POV1495, PRC190...): primera celda corta con letras y números que no es el contenedor
        const codigo = utiles.find(c => c !== contenedor && c.length <= 12 && /\d/.test(c) && /[A-Z]/i.test(c));
        referencia = (codigo ? `${codigo} - ` : '') + contenedor.toUpperCase().replace(/\s/g, '');
      } else {
        referencia = utiles.join(' - ');
      }

      return { referencia: referencia.toUpperCase(), monto: monto > 0 ? monto : null };
    },

    async aplicarDivision() {
      const n = this.totalContenedores;
      if (!n) {
        return;
      }

      const pegados = this.contenedoresPegados;
      const conMonto = pegados.length > 0 && pegados.every(c => c.monto > 0);
      const deposito = this.redondear2(this.aNumero(this.form.monto_deposito));

      if (!conMonto && deposito <= 0) {
        return Swal.fire('Atención', 'Captura el monto del depósito para dividirlo entre los contenedores.', 'warning');
      }

      // Si ya hay montos capturados, confirmar antes de reemplazar
      if (this.sumaTotal > 0) {
        const r = await Swal.fire({
          title: '¿Reemplazar el desglose?',
          text: `Se quitarán los ${this.filas.length} renglón(es) actuales y se crearán ${n} con el anticipo dividido.`,
          icon: 'question',
          showCancelButton: true,
          confirmButtonText: 'Sí, reemplazar',
          cancelButtonText: 'Cancelar',
          reverseButtons: true
        });
        if (!r.isConfirmed) {
          return;
        }
      }

      // Partes iguales en centavos; los centavos que sobren van en el último renglón
      const centavos = Math.round(deposito * 100);
      const base = Math.floor(centavos / n);
      const sobrante = centavos - base * n;

      const filas = [];
      for (let i = 0; i < n; i++) {
        const pegado = pegados[i] || null;
        // Ligado a "Folios / pedimentos": si se quita la etiqueta se quita el renglón y viceversa
        const fila = this.nuevaFila(pegado ? pegado.referencia : `CONTENEDOR ${i + 1}`, true);
        fila.anticipo = conMonto
          ? this.redondear2(pegado.monto)
          : (base + (i === n - 1 ? sobrante : 0)) / 100;
        this.$set(fila._manual, 'anticipo', true);
        filas.push(fila);
      }

      // "Folios / pedimentos" se llena con los contenedores (uno por renglón)
      this.limpiarDocumentos();
      this.filas = filas;
      this.form.referenciasObj = filas.map(f => ({ label: f.referencia, folio: f.referencia }));
      this.anticipoDividido = true;

      if (conMonto) {
        this.recalcularSaldoFavorDesdeDeposito();
      } else {
        this.$set(this.form, 'saldo_favor', 0);
      }

      this.division = { abierta: false, texto: '', cantidad: null };
      Swal.fire({ title: 'Anticipo dividido', text: `Se generaron ${n} renglón(es).`, icon: 'success', timer: 2000, showConfirmButton: false });
    },

    agregarFilaManual() {
      this.filas.push(this.nuevaFila('', false));
    },

    // ==========================================
    // SUCURSAL Y TIPO DE OPERACIÓN
    // ==========================================
    componerSucursalOrigen() {
      const valor = componerSucursal(this.sucursalBase, this.tiposOperacion, this.esBaseMaritima) || null;
      if (this.form.sucursal_origen !== valor) {
        this.form.sucursal_origen = valor;
      }
    },

    // Importación, exportación o las dos; siempre queda al menos una
    alternarTipoOperacion(tipo) {
      const actuales = this.tiposOperacion.includes(tipo)
        ? this.tiposOperacion.filter(t => t !== tipo)
        : this.tiposOperacion.concat(tipo);
      if (actuales.length === 0) {
        return;
      }
      this.tiposOperacion = ['IMPO', 'EXPO'].filter(t => actuales.includes(t));
      this.componerSucursalOrigen();
    },

    // Cambia la referencia de un renglón manteniendo "Folios / pedimentos" igual que la tabla
    reemplazarReferenciaFila(fila, nuevaRef) {
      const textoNuevo = this.textoReferencia(nuevaRef);
      const claveVieja = String(fila.referencia || '').trim().toUpperCase();
      const lista = Array.isArray(this.form.referenciasObj) ? [...this.form.referenciasObj] : [];
      const indice = claveVieja ? lista.findIndex(r => this.textoReferencia(r).toUpperCase() === claveVieja) : -1;

      fila.referencia = textoNuevo;
      if (fila._deReferencia && indice >= 0) {
        lista.splice(indice, 1, nuevaRef);
      } else {
        // Renglón capturado a mano: ahora queda ligado a la referencia
        fila._deReferencia = true;
        lista.push(nuevaRef);
      }
      this.form.referenciasObj = lista;
    },

    // ¿Ya se desglosó? (algún renglón con operación o montos)
    yaDesglosado() {
      return this.filas.some(f => f.operacion_id || CAMPOS_NUMERICOS.some(c => this.aNumero(f[c]) !== 0));
    },

    // Referencia del Sheet elegida en el renglón: se vuelve a desglosar con la misma búsqueda de "Desglosar"
    async seleccionarReferenciaFila(fila, opcion) {
      if (!opcion || opcion.isTag) {
        return;
      }
      const texto = this.textoReferencia(opcion);
      const repetida = this.filas.some(f => f !== fila && String(f.referencia || '').trim().toUpperCase() === texto.toUpperCase());
      if (repetida) {
        Swal.fire('Referencia repetida', `"${texto}" ya está en el desglose.`, 'warning');
        return;
      }
      const desglosado = this.yaDesglosado();
      this.reemplazarReferenciaFila(fila, opcion);
      if (desglosado) {
        await this.$nextTick();
        this.buscarYRecalcularPedimento();
      }
    },

    // Texto libre (Enter): concepto sin operación (anticipo, garantías…) o folio escrito a mano
    referenciaManualFila(fila, texto) {
      const limpio = String(texto || '').trim();
      if (!limpio) {
        return;
      }
      const repetida = this.filas.some(f => f !== fila && String(f.referencia || '').trim().toUpperCase() === limpio.toUpperCase());
      if (repetida) {
        Swal.fire('Referencia repetida', `"${limpio}" ya está en el desglose.`, 'warning');
        return;
      }
      if (fila._deReferencia) {
        this.reemplazarReferenciaFila(fila, { label: limpio, folio: limpio, pedimento: limpio });
      } else {
        fila.referencia = limpio;
      }
    },

    eliminarFila(index) {
      const fila = this.filas[index];
      this.filas.splice(index, 1);
      if (fila && fila._deReferencia) {
        const clave = String(fila.referencia).trim().toUpperCase();
        this.form.referenciasObj = (this.form.referenciasObj || [])
          .filter(r => this.textoReferencia(r).toUpperCase() !== clave);
      }
      this.recalcularSaldoFavorDesdeDeposito();
    },

    etiquetaOperacion(fila) {
      const tipo = String(fila.operacion_type || '').toUpperCase();
      if (fila.operacion_id && tipo.includes('IMPORT')) {
        return `Importación #${fila.operacion_id}`;
      }
      if (fila.operacion_id && tipo.includes('EXPORT')) {
        return `Exportación #${fila.operacion_id}`;
      }
      if (fila.operacion_id) {
        return `Operación #${fila.operacion_id}`;
      }
      return 'Sin operación vinculada';
    },

    gpcFila(fila) {
      return this.redondear2(this.conceptosGpc.reduce((acc, k) => acc + this.aNumero(fila[k]) - this.pagoDirectoDe(fila, k), 0));
    },

    // Vista de los montos para la tabla "Montos por operación": cada concepto SIN el pago directo / honorarios.
    // El monto completo se queda en la fila (lo usan Pagos a proveedores, el Excel y el correo); al escribir en la
    // tabla se guarda lo escrito + el pago directo de ese concepto.
    vistaDe(fila) {
      if (!fila.__vista) {
        const vm = this;
        const vista = {};
        CLAVES_VISTA.forEach(clave => {
          Object.defineProperty(vista, clave, {
            enumerable: true,
            configurable: true,
            get() {
              const pd = vm.pagoDirectoDe(fila, clave);
              return pd ? vm.redondear2(vm.aNumero(fila[clave]) - pd) : fila[clave];
            },
            set(valor) {
              const pd = vm.pagoDirectoDe(fila, clave);
              fila[clave] = pd ? vm.redondear2(vm.aNumero(valor) + pd) : valor;
            }
          });
        });
        Object.defineProperty(fila, '__vista', { value: vista, enumerable: false });
      }
      return fila.__vista;
    },

    // Monto de un concepto con estatus PAGO DIRECTO / HONORARIOS en el Sheet: se ve en su renglón, pero no suma
    pagoDirectoDe(fila, campo) {
      const clave = (pd) => {
        const c = String(pd.clave || pd.concepto || '').toUpperCase();
        if (c.includes('IMPUEST')) return 'impuestos';
        if (c === 'ECI' || c.includes('ECI')) return 'eci';
        if (c.includes('MANIOBRA') || c.includes('FERROVIARIA') || c.includes('FUMIGACI')) return 'maniobras';
        if (c.includes('FLETE')) return 'flete';
        if (c.includes('MUESTRA')) return 'muestras';
        if (c.includes('LLC')) return 'llc';
        return null;
      };
      return this.redondear2((fila.pagos_directos || [])
        .filter(pd => clave(pd) === campo)
        .reduce((acc, pd) => acc + this.aNumero(pd.monto), 0));
    },

    // Celdas que se calculan solas: ganancia y lo que sale de los abonos a factura / nota
    esCeldaCalculada(fila, campo) {
      if (campo === 'ganancia') {
        return true;
      }
      if (campo === this.campoFacturaFila && this.documentoDeFolio(this.form.facturas_honorarios, fila.folio_factura)) {
        return true;
      }
      return this.tieneNotasCargo && this.conceptosNotaCargo.includes(campo)
        && !!this.documentoDeFolio(this.form.notas_cargo, fila.folio_factura);
    },

    tituloCelda(fila, campo) {
      if (campo === 'ganancia') {
        return 'Flete menos pago a proveedor';
      }
      if (this.esCeldaCalculada(fila, campo)) {
        const origen = campo === this.campoFacturaFila ? 'el abono a la factura de este folio' : 'el abono a la nota de cargo';
        return fila._manual[campo]
          ? `Modificado a mano (ya no se recalcula con ${origen})`
          : `Se calcula con ${origen}; puedes corregirlo`;
      }
      return '';
    },

    claseCelda(fila, campo) {
      // Calculada (abonos / ganancia): se puede corregir; si se modificó a mano se marca en ámbar
      if (this.esCeldaCalculada(fila, campo)) {
        return fila._manual[campo]
          ? 'bg-amber-50 border-amber-300 text-gray-800'
          : 'bg-blue-50 border-blue-200 text-gray-800';
      }
      return this.aNumero(this.vistaDe(fila)[campo]) > 0
        ? 'bg-emerald-50 border-emerald-300 text-gray-800'
        : 'border-gray-300 text-gray-800';
    },

    editarCelda(fila, campo) {
      this.$set(fila._manual, campo, true);
      if (this.esTransportactics && campo !== 'ganancia' && !fila._manual.ganancia) {
        fila.ganancia = this.redondear2(this.aNumero(fila.flete) - this.aNumero(fila.pago_proveedor));
      }
      // El depósito sigue al desglose (desglose + saldo a favor), igual que al desglosar
      this.$nextTick(() => this.sincronizarDepositoConAbonos());
    },

    // ==========================================
    // CONSTRUCCIÓN DEL DESGLOSE DESDE LA BÚSQUEDA
    // ==========================================
    obtenerFolioLimpio(val) {
      if (!val) {
        return '';
      }
      let str = String(val).trim().toUpperCase();

      const matchPedimento = str.match(/(?:\d{4}\s*-\s*)?(\d{7})/);
      if (matchPedimento) {
        return matchPedimento[1];
      }

      str = str.replace('F-', '');
      const partes = str.split(' - ');
      if (partes.length >= 3) {
        str = partes[1].trim();
      } else if (partes.length === 2) {
        str = partes[0].trim();
      }
      if (str.includes('/')) {
        str = str.split('/')[0].trim();
      }
      return str;
    },

    // Operación de la búsqueda que corresponde al texto de la referencia
    buscarOperacion(textoOriginal, lista) {
      const folioLimpio = this.obtenerFolioLimpio(textoOriginal);
      const textoUpper = String(textoOriginal).toUpperCase().trim();

      return (lista || []).find(o => {
        if (!o) {
          return false;
        }
        const oFolioLimpio = this.obtenerFolioLimpio(o.folio || o.referencia || o.pedimento || o.id);
        const oFolioRaw = String(o.folio || o.referencia || o.label || '').toUpperCase().trim();
        const oPedimento = (String(o.pedimento || '').match(/\d{7}/) || [])[0] || '';

        return (folioLimpio && oFolioLimpio && (folioLimpio === oFolioLimpio || oFolioLimpio.includes(folioLimpio) || folioLimpio.includes(oFolioLimpio))) ||
          (oFolioRaw && (oFolioRaw === textoUpper || textoUpper.includes(oFolioRaw) || oFolioRaw.includes(textoUpper))) ||
          (oPedimento !== '' && textoUpper.includes(oPedimento));
      }) || null;
    },

    // Monto de un concepto en lo que devolvió la búsqueda (operación o totales)
    montoDe(fuente, campo) {
      if (!fuente) {
        return 0;
      }
      if (campo === 'monto_cfdi') {
        const valor = fuente.monto_cfdi !== undefined && fuente.monto_cfdi !== null ? fuente.monto_cfdi : fuente.honorarios;
        return this.aNumero(valor);
      }
      return this.aNumero(fuente[CAMPO_BUSQUEDA[campo]]);
    },

    construirFilas(datos) {
      const operaciones = Array.isArray(datos.operaciones) ? datos.operaciones : [];
      const sheet = Array.isArray(this.pedimentosSheet) ? this.pedimentosSheet : [];

      // Las capturadas a mano con "Agregar operación" se quedan
      const manuales = this.filas.filter(f => !f._deReferencia);

      const nuevas = (this.form.referenciasObj || []).map(ref => {
        const texto = this.textoReferencia(ref);
        const fila = this.nuevaFila(texto, true);
        const op = this.buscarOperacion(texto, operaciones) || this.buscarOperacion(texto, sheet);

        if (op) {
          const opId = op.operacion_id || op.id || op.pedimento_id || null;
          fila.operacion_id = opId && !isNaN(opId) ? Number(opId) : null;
          fila.operacion_type = op.operation_type || op.operacion_type || op.type || 'GENERICO';
          fila.pedimento = op.pedimento || '';
          fila.folio_factura = this.claveFolio(op.folio_factura || op.folio);
          fila.honorarios_facturado = this.aNumero(op.honorarios_facturado);
          fila.gpc_facturado = this.aNumero(op.gpc_facturado);
          fila.detalle_maniobras = op.detalle_maniobras || [];
          fila.pagos_directos = Array.isArray(op.pagos_directos) ? op.pagos_directos : [];
          CAMPOS_PROVEEDOR.forEach(campo => {
            fila[campo] = op[campo] || null;
          });
          CAMPOS_NUMERICOS.forEach(campo => {
            fila._base[campo] = this.montoDe(op, campo);
          });
          if (this.esTransportactics && !fila._base.flete) {
            fila._base.flete = this.aNumero(op.monto_cfdi);
          }
        }
        // Sin folio en la operación: el primero de folio_sc
        if (!fila.folio_factura && datos.folio_sc) {
          const primerFolio = this.claveFolio(String(datos.folio_sc).split(',')[0]);
          fila.folio_factura = primerFolio.length === 7 ? '' : primerFolio;
        }
        return fila;
      });

      if (nuevas.length === 1) {
        // Una sola operación: se usan los totales de la búsqueda (honorarios ya sin lo abonado antes)
        const fila = nuevas[0];
        fila._baseAgregada = true;
        CAMPOS_NUMERICOS.filter(campo => campo !== 'monto_cfdi').forEach(campo => {
          fila._base[campo] = this.montoDe(datos, campo);
        });
        fila._base.monto_cfdi = this.aNumero(datos.honorarios);
        if (this.esTransportactics) {
          fila._base.flete = this.aNumero(datos.flete || datos.honorarios);
          fila._base.monto_cfdi = 0;
        }
        fila.detalle_maniobras = datos.detalle_maniobras || fila.detalle_maniobras;
        if (Array.isArray(datos.pagos_directos) && datos.pagos_directos.length) {
          fila.pagos_directos = datos.pagos_directos;
        }
        CAMPOS_PROVEEDOR.forEach(campo => {
          fila[campo] = datos[campo] || fila[campo];
        });
      } else if (nuevas.length > 1) {
        // Concepto que solo viene en el total (p. ej. Alm/Flete en Manzanillo): va en el primer renglón
        CAMPOS_NUMERICOS.forEach(campo => {
          const sumaFilas = nuevas.reduce((acc, f) => acc + this.aNumero(f._base[campo]), 0);
          const total = campo === 'monto_cfdi' ? this.aNumero(datos.honorarios) : this.aNumero(datos[CAMPO_BUSQUEDA[campo]]);
          if (sumaFilas === 0 && total > 0) {
            nuevas[0]._base[campo] = total;
          }
        });
      }

      nuevas.forEach(fila => {
        CAMPOS_NUMERICOS.forEach(campo => {
          fila[campo] = this.redondear2(fila._base[campo] || 0);
        });
        if (this.esTransportactics) {
          fila.ganancia = this.redondear2(fila.flete - fila.pago_proveedor);
        }
      });

      this.filas = nuevas.concat(manuales);
      this.aplicarPagosParciales();
    },

    // Abonos a facturas y notas de cargo → montos de cada renglón
    aplicarPagosParciales() {
      const facturas = this.tieneFacturasHonorarios ? this.form.facturas_honorarios : [];
      const notas = this.tieneNotasCargo ? this.form.notas_cargo : [];

      // Factor de todas las notas (para el renglón armado con los totales de la búsqueda)
      const totalFacturadoNotas = notas.reduce((acc, n) => acc + this.aNumero(n.total_facturado), 0);
      const totalAbonoNotas = notas.reduce((acc, n) => acc + this.aNumero(n.abono), 0);
      const factorTotalNotas = totalFacturadoNotas > 0 ? totalAbonoNotas / totalFacturadoNotas : 0;

      const foliosConAbono = new Set();

      this.filas.forEach(fila => {
        // Factura: el renglón lleva lo abonado, una sola vez por folio
        const factura = this.documentoDeFolio(facturas, fila.folio_factura);
        if (factura) {
          const clave = this.claveFolio(fila.folio_factura);
          if (!fila._manual[this.campoFacturaFila]) {
            fila[this.campoFacturaFila] = foliosConAbono.has(clave) ? 0 : this.redondear2(this.aNumero(factura.abono));
          }
          foliosConAbono.add(clave);
          if (factura.total_facturado) {
            fila.honorarios_facturado = this.aNumero(factura.total_facturado);
          }
        }

        // Nota de cargo: los conceptos se prorratean con lo abonado
        const nota = this.documentoDeFolio(notas, fila.folio_factura);
        if (nota) {
          const multiplicador = fila._baseAgregada ? factorTotalNotas : this.multiplicadorNota(nota);
          this.conceptosNotaCargo.forEach(k => {
            if (!fila._manual[k]) {
              fila[k] = this.redondear2(this.aNumero(fila._base[k]) * multiplicador);
            }
          });
          if (nota.total_facturado) {
            fila.gpc_facturado = this.aNumero(nota.total_facturado);
          }
        }

        if (this.esTransportactics && !fila._manual.ganancia) {
          fila.ganancia = this.redondear2(this.aNumero(fila.flete) - this.aNumero(fila.pago_proveedor));
        }
      });
    },

    // ==========================================
    // DEPÓSITO Y SALDO A FAVOR
    // ==========================================
    // Depósito = desglose (GPC + honorarios) + saldo a favor
    sincronizarDepositoConAbonos() {
      const nuevoDeposito = this.redondear2(this.sumaTotal + this.saldoFavor);
      if (Number(this.form.monto_deposito) !== nuevoDeposito) {
        this.$set(this.form, 'monto_deposito', nuevoDeposito);
      }
    },

    // El usuario escribe en Monto depósito: se reparte en los documentos y el sobrante es saldo a favor
    alCambiarDeposito() {
      if (this.tieneNotasCargo || this.tieneFacturasHonorarios) {
        this.repartirDepositoEnFacturas();
      }
      this.recalcularSaldoFavorDesdeDeposito();
    },

    recalcularSaldoFavorDesdeDeposito() {
      if (this.sumaTotal <= 0) {
        return;
      }
      const sobrante = this.redondear2(this.aNumero(this.form.monto_deposito) - this.sumaTotal);
      this.$set(this.form, 'saldo_favor', sobrante > 0 ? sobrante : 0);
    },

    // El usuario escribe en Saldo a favor: se suma al depósito
    alCambiarSaldoFavor() {
      if (this.saldoFavor < 0) {
        this.$set(this.form, 'saldo_favor', 0);
      }
      this.sincronizarDepositoConAbonos();
    },

    // Reparte el depósito: primero la nota de cargo, después la factura
    repartirDepositoEnFacturas() {
      let disponible = Math.max(0, this.redondear2(this.aNumero(this.form.monto_deposito)));

      if (this.tieneNotasCargo) {
        this.form.notas_cargo.forEach(n => {
          const abono = Math.min(disponible, this.aNumero(n.pendiente));
          n.abono = this.redondear2(abono);
          disponible = this.redondear2(disponible - abono);
        });
        this.aplicarPagosParciales();

        // GPC que no forma parte de la nota (p. ej. Alm / Flete en Manzanillo o renglones sin nota)
        const gpcNotas = this.filas.reduce((acc, f) => {
          if (!this.documentoDeFolio(this.form.notas_cargo, f.folio_factura)) {
            return acc;
          }
          return acc + this.conceptosNotaCargo.reduce((s, k) => s + this.aNumero(f[k]), 0);
        }, 0);
        disponible = Math.max(0, this.redondear2(disponible - (this.totalGPC - gpcNotas)));
      } else {
        // Todo lo que no es la factura (GPC; en Intshipperts también el ALMAN)
        const otros = this.sumaTotal - this.sumas[this.campoFacturaFila];
        disponible = Math.max(0, this.redondear2(disponible - otros));
      }

      if (this.tieneFacturasHonorarios) {
        this.form.facturas_honorarios.forEach(f => {
          const abono = Math.min(disponible, this.aNumero(f.pendiente));
          f.abono = this.redondear2(abono);
          disponible = this.redondear2(disponible - abono);
        });
        this.aplicarPagosParciales();
      }
    },

    obtenerPedimentoLimpio(ref) {
      if (!ref) {
        return '';
      }

      // 1. SI ES UN OBJETO (Multiselect), priorizar propiedad explícita de pedimento si existe
      if (typeof ref === 'object' && ref !== null) {
        if (ref.pedimento) {
          return String(ref.pedimento).trim();
        }
        if (ref.num_pedimiento) {
          return String(ref.num_pedimiento).trim();
        }
        ref = ref.folio || ref.label || ref.value || ref.text || '';
      }

      let str = String(ref).trim().toUpperCase();
      if (!str || str === 'UNDEFINED' || str === 'NULL') {
        return '';
      }

      // 2. PURGA EXPLICITA: Eliminamos folios de LLC, Facturas, Notas de Cargo, F- y SC-
      str = str.replace(/LLC\s*[-_]?\s*\d+/gi, '');          // Quita 'LLC 12345', 'LLC-12345'
      str = str.replace(/FAC(?:TURA)?\s*[-_]?\s*\d+/gi, ''); // Quita 'FACTURA 600123'
      str = str.replace(/F-\d+/gi, '');                      // Quita 'F-12345'
      str = str.replace(/SC\s*[-_]?\s*\d+/gi, '');           // Quita 'SC-12345'

      // 3. BUSQUEDA POR PATENTE + PEDIMENTO (ej: 3739-6000464 o 3711 / 6000464)
      const matchPatente = str.match(/(?:\d{4})\s*[-_/\s]\s*(\d{7})/);
      if (matchPatente) {
        return matchPatente[1]; // Retorna los 7 dígitos del pedimento
      }

      // 4. BÚSQUEDA DE 7 DÍGITOS EXACTOS (Pedimento aislado)
      const match7Digitos = str.match(/\b\d{7}\b/);
      if (match7Digitos) {
        return match7Digitos[0];
      }

      // 5. FALLBACK: Limpieza de guiones tradicional si no es pedimento de 7 dígitos
      let partes = str.split(' - ').map(p => p.trim()).filter(Boolean);
      if (partes.length >= 3) {
        str = partes[1];
      } else if (partes.length === 2) {
        str = partes[0];
      } else {
        str = partes[0] || str;
      }

      if (str.includes('/')) str = str.split('/')[0].trim();

      return str;
    },
    agregarClienteManual(nuevoNombre) {
      const nuevoCliente = {
        id: 'nuevo_' + Date.now(),
        nombre: nuevoNombre.toUpperCase().trim()
      };
      this.clientesLocales.push(nuevoCliente);
      this.form.cliente = nuevoCliente;
    },
    agregarReferenciaManual(nuevaReferencia) {
      // 1. Separar por comas (también acepta punto y coma, saltos de línea y tabuladores)
      const fragmentos = String(nuevaReferencia || '')
        .split(/[,;\n\r\t]+/)
        .map(t => t.trim())
        .filter(Boolean);

      if (fragmentos.length === 0) {
        return;
      }

      // 2. Copia de lo ya seleccionado + set para evitar duplicados
      const actuales = Array.isArray(this.form.referenciasObj) ? [...this.form.referenciasObj] : [];
      const yaSeleccionados = new Set(
        actuales.map(r => String(typeof r === 'object' && r !== null ? (r.label || r.folio) : r).toUpperCase().trim())
      );

      // 3. Agregar cada fragmento como etiqueta independiente
      fragmentos.forEach(texto => {
        const clave = texto.toUpperCase();
        if (yaSeleccionados.has(clave)) {
          return;
        }

        // Si ya existe como opción (p. ej. viene del Sheet con su cliente), reutilizamos ese objeto
        const existente = this.opcionesReferenciasCombinadas.find(
          o => String(o.label).toUpperCase().trim() === clave
        );

        actuales.push(existente || { label: texto, folio: texto });
        yaSeleccionados.add(clave);
      });

      // 4. Asignación única para que el watcher de referenciasObj se dispare una sola vez
      this.form.referenciasObj = actuales;
    },
    formatearDinero(monto) {
      return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', minimumFractionDigits: 2 }).format(parseFloat(monto) || 0);
    },

    // ==========================================
    // PAGOS PARCIALES: FACTURAS DE HONORARIOS Y NOTAS DE CARGO
    // ==========================================
    redondear2(valor) {
      return Math.round((Number(valor) || 0) * 100) / 100;
    },

    // Lo que quedará pendiente del documento después de este abono
    restanteFactura(d) {
      return Math.max(0, this.redondear2((Number(d.total_facturado) || 0) - (Number(d.pagado_previo) || 0) - (Number(d.abono) || 0)));
    },

    // Ajusta cada abono entre 0 y lo pendiente
    limitarAbonos(lista) {
      lista.forEach(d => {
        const maximo = Number(d.pendiente) || 0;
        d.abono = this.redondear2(Math.min(Math.max(Number(d.abono) || 0, 0), maximo));
      });
    },

    // Los documentos encontrados ya no aplican si cambia el tipo de operación
    limpiarDocumentos() {
      this.form.facturas_honorarios = [];
      this.form.notas_cargo = [];
    },

    claveFolio(folio) {
      return String(folio || '').replace(/\D/g, '').replace(/^0+/, '');
    },

    // Documento (factura o nota) que corresponde al folio de una operación
    documentoDeFolio(lista, folio) {
      const clave = this.claveFolio(folio);
      if (!clave || !Array.isArray(lista)) {
        return null;
      }
      return lista.find(d => String(d.folio) === clave) || null;
    },

    // Cuánto se multiplican los conceptos de una operación según el abono a su nota de cargo
    multiplicadorNota(nota) {
      const total = Number(nota.total_facturado) || 0;
      const factor = total > 0 ? (Number(nota.abono) || 0) / total : 0;
      const factorInicial = Number(nota.factor_inicial) || 0;
      return factorInicial > 0 ? factor / factorInicial : factor;
    },

    // Aviso cuando la factura o la nota ya tienen pagos en otros ingresos
    avisoPagosAnteriores(datos) {
      const lineas = [];
      const agregar = (lista, etiqueta) => {
        (lista || []).filter(d => Number(d.pagado_previo) > 0).forEach(d => {
          if (Number(d.pendiente) <= 0) {
            lineas.push(`<b>Factura ${d.folio}:</b> ya está liquidada (${this.formatearDinero(d.total_facturado)}).`);
          } else {
            lineas.push(`<b>${etiqueta} ${d.folio}:</b> anticipo ${this.formatearDinero(d.total_facturado)}, ` +
              `pagado ${this.formatearDinero(d.pagado_previo)}. <b>pendiente ${this.formatearDinero(d.pendiente)}</b>.`);
          }
        });
      };
      agregar(datos.notas_cargo, 'Nota de cargo');
      agregar(datos.facturas_honorarios, (this.esTransportactics || this.esIntshipperts) ? 'Factura' : 'Factura de honorarios');
      return lineas;
    },

    async cargarListaPedimentos() {
      this.cargandoSheet = true;
      try {
        const response = await axios.get('/ingresos-conciliados/listar-pedimentos', {
          params: {
            sucursal: this.sucursalSeleccionada,
            es_transportactics: this.checkTransportactics,
            es_intshipperts: this.esIntshipperts
          }
        });
        this.pedimentosSheet = Array.isArray(response.data) ? response.data : [];
      } catch (error) {
        console.error("No se pudo cargar la lista del Sheet", error);
      } finally {
        this.cargandoSheet = false;
      }
    },

    async buscarYRecalcularPedimento() {
      if (!this.form.sucursal_origen || this.form.referenciasObj.length === 0) {
        return Swal.fire('Atención', 'Selecciona la sucursal y agrega al menos un dato de búsqueda.', 'warning');
      }

      const pedimentosLimpios = this.form.referenciasObj
        .map(ref => this.obtenerPedimentoLimpio(ref))
        .filter(p => p !== '');

      Swal.fire({
        title: 'Desglosando...',
        text: 'Buscando información en el sistema...',
        allowOutsideClick: false,
        didOpen: () => { Swal.showLoading(); }
      });

      try {
        const response = await axios.post('/ingresos-conciliados/buscar-sheet', {
          pedimentos: pedimentosLimpios,
          sucursal: this.sucursalReal,
          tipo_comprobante: this.tiposComprobanteArray,
          ingreso_id: this.form.id || null,
          cliente: this.form.cliente ? (this.form.cliente.nombre || null) : null
        });

        const datos = response.data;
        const metodoXml = String(datos.metodo_pago || '').toUpperCase().trim();
        this.$set(this.form, 'metodo_pago', ['PPD', 'PUE'].includes(metodoXml) ? metodoXml : null);

        this.form.folio_sc = datos.folio_sc || null;
        this.form.operacion_id = datos.operacion_id || null;
        this.form.operation_type = datos.operation_type || null;
        this.form.pedimento_detectado = datos.pedimento_detectado || null;
        this.form.operaciones = datos.operaciones || [];

        // Pagos parciales: notas de cargo y facturas (honorarios; flete en Transportactics / Intshipperts)
        this.$set(this.form, 'facturas_honorarios', (datos.facturas_honorarios || []).map(f => ({ ...f })));
        this.$set(this.form, 'notas_cargo', (datos.notas_cargo || []).map(n => ({ ...n })));

        // Un renglón por operación, como en el desglose
        this.anticipoDividido = false;
        this.construirFilas(datos);

        this.$set(this.form, 'saldo_favor', 0);
        if (this.sumaTotal > 0) {
          this.form.monto_deposito = this.redondear2(this.sumaTotal);
        }

        if (datos.cliente_detectado) {
          const nombreExcel = datos.cliente_detectado.trim().toUpperCase();
          const clienteEncontrado = this.opcionesCliente.find(c => c.nombre.trim().toUpperCase() === nombreExcel);
          if (clienteEncontrado) {
            this.form.cliente = clienteEncontrado;
          }
        }

        const lineasPagos = this.avisoPagosAnteriores(datos);
        if (lineasPagos.length > 0) {
          Swal.fire({
            title: 'Documentos con pagos anteriores',
            html: `<div style="text-align:left">${lineasPagos.join('<br>')}</div>`,
            icon: 'info'
          });
        } else {
          Swal.fire({ title: '¡Desglose listo!', text: `Se desglosaron ${this.filas.length} operación(es).`, icon: 'success', timer: 2000, showConfirmButton: false });
        }
      } catch (error) {
        console.error('🔍 ERROR CRUDO:', error);
        let mensajeReal = 'No se pudo conectar con el servidor.';
        if (error.response && error.response.data) {
          mensajeReal = error.response.data.message || error.response.data.error || mensajeReal;
        } else if (error.message) {
          mensajeReal = 'Error de Vue/JS: ' + error.message;
        }
        Swal.fire({ title: 'Atención', text: mensajeReal, icon: (error.response && error.response.status === 404) ? 'info' : 'warning' });
      }
    },

    async guardarIngreso() {
      if (!this.form.cliente || !this.form.monto_deposito || !this.form.fecha) {
        return Swal.fire('Atención', 'Completa la fecha, cliente y el monto de depósito.', 'warning');
      }

      // Sin banco no se puede saber a qué cuenta de CONTPAQi se recibió el pago (encBANCOALIAS del REP)
      if (!this.form.banco_receptor) {
        return Swal.fire('Atención', 'Selecciona el banco receptor: se necesita para el complemento de pago.', 'warning');
      }

      if (this.filas.length === 0) {
        return Swal.fire('Atención', 'Agrega al menos una referencia / pedimento al desglose.', 'warning');
      }

      if (this.filas.some(f => String(f.referencia || '').trim() === '')) {
        return Swal.fire('Atención', 'Todas las operaciones del desglose necesitan una referencia.', 'warning');
      }

      const referencias = this.filas.map(f => String(f.referencia).trim().toUpperCase());
      const repetida = referencias.find((r, i) => referencias.indexOf(r) !== i);
      if (repetida) {
        return Swal.fire('Atención', `La referencia "${repetida}" aparece más de una vez en el desglose.`, 'warning');
      }

      const confirmacion = await Swal.fire({
        title: this.form.id ? '¿Guardar cambios?' : '¿Registrar ingreso?',
        text: this.form.id
          ? '¿Estás seguro de que deseas actualizar este ingreso? Esta acción modificará los montos registrados.'
          : `Se registrará el depósito de ${this.formatearDinero(this.form.monto_deposito)} con ${this.filas.length} operación(es).`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#2563eb',
        cancelButtonColor: '#9ca3af',
        confirmButtonText: 'Sí, guardar',
        cancelButtonText: 'Cancelar',
        reverseButtons: true
      });

      if (!confirmacion.isConfirmed) {
        return;
      }

      this.isSubmitting = true;

      // Copia de los renglones para armar lo que se manda
      const filas = this.filas.map(f => ({ ...f }));

      // Depósito sin desglose (anticipo, garantías...): todo va al primer renglón
      if (this.sumaTotal <= 0 && this.aNumero(this.form.monto_deposito) > 0) {
        const campo = this.esTransportactics ? 'flete' : 'anticipo';
        filas[0][campo] = this.redondear2(this.aNumero(this.form.monto_deposito));
      }

      // Totales y GPC sin el pago directo / honorarios (el monto se queda en su concepto del renglón)
      const sumar = (campo) => this.redondear2(filas.reduce((acc, f) => acc + this.aNumero(f[campo]) - this.pagoDirectoDe(f, campo), 0));
      const gpcDe = (fila) => this.redondear2(this.conceptosGpc.reduce((acc, k) => acc + this.aNumero(fila[k]) - this.pagoDirectoDe(fila, k), 0));

      const payload = { ...this.form };

      // 1. Totales del ingreso = suma del desglose
      payload.honorarios = sumar('monto_cfdi');
      payload.anticipo = sumar('anticipo');
      payload.impuestos = sumar('impuestos');
      payload.eci = sumar('eci');
      payload.maniobras = sumar('maniobras');
      payload.flete = sumar('flete');
      payload.muestras = sumar('muestras');
      payload.llc = sumar('llc');
      payload.llc_usd = sumar('llc_usd');
      payload.garantias = sumar('garantias');
      payload.desglose_naviera = sumar('desglose_naviera');
      payload.pago_proveedor = sumar('pago_proveedor');
      payload.ganancia = sumar('ganancia');

      if (this.esTransportactics) {
        payload.honorarios = payload.flete;
      } else if (this.esIntshipperts) {
        payload.honorarios = 0;
      }

      payload.total_gpc = this.redondear2(filas.reduce((acc, f) => acc + gpcDe(f), 0));

      // Proveedores: con una sola operación se guardan también en el ingreso
      if (filas.length === 1) {
        CAMPOS_PROVEEDOR.forEach(campo => {
          payload[campo] = filas[0][campo] || null;
        });
        payload.detalle_maniobras = filas[0].detalle_maniobras || [];
      }

      // 2. Cliente
      if (payload.cliente && String(payload.cliente.id).startsWith('nuevo_')) {
        payload.cliente_id = null;
        payload.nuevo_cliente_nombre = payload.cliente.nombre;
      } else if (payload.cliente) {
        payload.cliente_id = payload.cliente.id;
      } else {
        payload.cliente_id = null;
      }

      payload.sucursal_origen = this.sucursalReal;

      // 3. Columna 'referencia'
      payload.referencia = filas.map(f => String(f.referencia).trim()).filter(Boolean).join(', ');
      if (payload.pedimento_detectado && !this.esManzanillo) {
        payload.referencia = payload.pedimento_detectado;
      }

      // 4. Operaciones (ingreso_operacion): cada renglón tal como se ve en el desglose
      payload.operaciones = filas.map(f => {
        let tipoPivote = f.operacion_type || 'GENERICO';
        if (tipoPivote === 'GENERICO') {
          if (this.esTransportactics) {
            tipoPivote = 'App\\Models\\OperacionTransportactics';
          } else if (this.esIntshipperts) {
            tipoPivote = 'App\\Models\\OperacionIntshipperts';
          }
        }

        let montoCfdi = this.aNumero(f.monto_cfdi);
        let montoGpc = gpcDe(f);
        if (this.esTransportactics) {
          montoCfdi = this.aNumero(f.flete);
          montoGpc = 0;
        } else if (this.esIntshipperts) {
          montoCfdi = this.redondear2(this.aNumero(f.flete) + this.aNumero(f.anticipo));
          montoGpc = 0;
        }

        const operacion = {
          id: f.operacion_id || null,
          type: tipoPivote,
          folio: f.referencia,
          referencia: String(f.referencia).trim(),
          monto_cfdi: this.redondear2(montoCfdi),
          monto_gpc: this.redondear2(montoGpc),
          folio_factura: f.folio_factura || null,
          honorarios_facturado: this.aNumero(f.honorarios_facturado),
          gpc_facturado: this.aNumero(f.gpc_facturado),
          honorarios: this.redondear2(montoCfdi),
          detalle_maniobras: f.detalle_maniobras && f.detalle_maniobras.length ? f.detalle_maniobras : null,
          pagos_directos: f.pagos_directos && f.pagos_directos.length ? f.pagos_directos : null
        };
        CAMPOS_NUMERICOS.filter(c => c !== 'monto_cfdi').forEach(campo => {
          operacion[campo] = this.redondear2(this.aNumero(f[campo]));
        });
        CAMPOS_PROVEEDOR.forEach(campo => {
          operacion[campo] = f[campo] || null;
        });
        return operacion;
      });

      delete payload.cliente;
      delete payload._original;
      delete payload.cp;
      delete payload.pedimento_detectado;
      delete payload.referenciasObj;
      delete payload.facturas_honorarios;
      delete payload.notas_cargo;

      // 5. Tipo de comprobante
      if (this.tiposComprobanteArray.includes('CFDI') && this.tiposComprobanteArray.includes('Nota Cargo')) {
        payload.tipo_comprobante = 'Ambos';
      } else {
        payload.tipo_comprobante = this.tiposComprobanteArray[0] || 'N/A';
      }

      try {
        const response = this.form.id
          ? await axios.put(`/ingresos-conciliados/${this.form.id}`, payload)
          : await axios.post('/ingresos-conciliados', payload);

        if (response.status === 200 || response.status === 201 || response.data) {
          Swal.fire({
            title: '¡Guardado!',
            text: response.data.message || 'Ingreso registrado correctamente.',
            icon: 'success',
            toast: true,
            position: 'top-end',
            timer: 3000,
            showConfirmButton: false
          });
          this.$emit(this.form.id ? 'ingreso-actualizado' : 'ingreso-guardado');
        }
      } catch (error) {
        console.error('🔍 ERROR CRUDO:', error);
        let mensajeReal = 'Problema al guardar los cambios';
        if (error.response && error.response.data && error.response.data.error) {
          mensajeReal = error.response.data.error;
        } else if (error.response && error.response.data && error.response.data.message) {
          mensajeReal = error.response.data.message;
        }
        Swal.fire('Error', mensajeReal, 'error');
      } finally {
        this.isSubmitting = false;
      }
    }
  }
}
</script>
<style scoped>
/* Tipo de operación (Importación / Exportación) */
.chip-tipo {
  display: inline-flex;
  align-items: center;
  padding: 4px 12px;
  border-radius: 9999px;
  border: 1px solid #d1d5db;
  background: #fff;
  color: #4b5563;
  font-size: 0.85rem;
  font-weight: 800;
  cursor: pointer;
  user-select: none;
  transition: background-color 0.15s, border-color 0.15s, color 0.15s;
}
.chip-tipo:hover {
  border-color: #00C09F;
}
.chip-tipo--activo {
  background: #00C09F;
  border-color: #00C09F;
  color: #fff;
}

/* Select de referencia en la tabla del desglose */
.espacio-select-abierto {
  padding-bottom: 20rem;
}
.multiselect-referencia {
  min-width: 260px;
}
.multiselect-referencia ::v-deep .multiselect__tags {
  min-height: 42px;
  border-color: #d1d5db;
  border-radius: 0.375rem;
  font-weight: 700;
}
.multiselect-referencia ::v-deep .multiselect__single,
.multiselect-referencia ::v-deep .multiselect__input {
  font-weight: 700;
  color: #1f2937;
}
.multiselect-referencia ::v-deep .multiselect__content-wrapper {
  min-width: 420px;
  z-index: 60;
}
.multiselect-referencia ::v-deep .multiselect__option--highlight {
  background-color: #00C09F;
}

input[type=number]::-webkit-inner-spin-button,
input[type=number]::-webkit-outer-spin-button {
    -webkit-appearance: none;
    margin: 0;
}

/* Multiselect ocupa solamente el espacio disponible */
:deep(.custom-multiselect) {
    flex: 1 1 0% !important;
    min-width: 0 !important;
    max-width: 100% !important;
}

/* Caja principal */
:deep(.custom-multiselect .multiselect__tags) {
  box-sizing: border-box !important;
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 48px !important;
  min-height: 48px !important;
  max-height: 48px !important; 
  padding: 5px 40px 5px 8px !important;
  border-color: #D1D5DB !important;
  border-radius: 8px 0 0 8px !important;
  overflow-y: auto !important;
  overflow-x: hidden !important;
  display: flex !important;
  flex-wrap: wrap !important;
  align-items: center !important;
}

/* Personalización del scrollbar interno para las etiquetas */
:deep(.custom-multiselect .multiselect__tags)::-webkit-scrollbar {
  width: 4px;
}
:deep(.custom-multiselect .multiselect__tags)::-webkit-scrollbar-thumb {
  background: #cbd5e1;
  border-radius: 4px;
}

/* Etiqueta seleccionada */
:deep(.custom-multiselect .multiselect__tag) {
    display: inline-flex !important;
    align-items: center !important;

    max-width: calc(100% - 10px) !important;

    font-size: 14px !important;

    background-color: #2A3A4D !important;

    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
}

/* Texto dentro de la etiqueta */
:deep(.custom-multiselect .multiselect__tag > span) {
    display: block !important;

    min-width: 0 !important;
    max-width: 100% !important;

    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
}

/* Flecha */
:deep(.custom-multiselect .multiselect__select) {
    width: 35px !important;
    height: 48px !important;
}

/* Input */
:deep(.custom-multiselect .multiselect__input) {
    min-width: 0 !important;
    max-width: 100% !important;

    font-size: 16px !important;
    margin-bottom: 0 !important;
    padding-top: 2px !important;

    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
}

/* Texto seleccionado */
:deep(.custom-multiselect .multiselect__single) {
    min-width: 0 !important;
    max-width: 100% !important;

    font-size: 16px !important;
    margin-bottom: 0 !important;

    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
}

/* IMPORTANTE: permitir que se vea el dropdown */
:deep(.custom-multiselect .multiselect__content-wrapper) {
    position: absolute !important;
    z-index: 9999 !important;

    width: 100% !important;
    max-height: 250px !important;

    overflow-y: auto !important;
    overflow-x: hidden !important;
}

/* Opciones */
:deep(.custom-multiselect .multiselect__option) {
    font-size: 16px !important;
    white-space: normal !important;
    word-break: break-word !important;
    overflow-wrap: break-word !important;
    line-height: 1.5 !important;
    padding: 12px 16px !important;
}

:deep(.custom-multiselect .multiselect__option--highlight) {
    background-color: #00C09F !important;
}

:deep(.field-input) {
    min-height: 48px !important;
    font-size: 16px !important;
    border-radius: 8px !important;
}
</style>