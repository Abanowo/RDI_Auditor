<template>
  <div class="fixed inset-0 z-50 flex items-center justify-center p-2 sm:p-4"
    style="background-color: rgba(42, 58, 77, 0.55);" @mousedown.self="intentarCerrar">

    <div class="bg-white rounded-xl shadow-2xl w-xl flex flex-col overflow-hidden"
      style="max-height: 96vh; max-width: 1760px;" role="dialog" aria-modal="true" aria-labelledby="titulo-desglose">

      <!-- ============================================== -->
      <!-- ENCABEZADO                                     -->
      <!-- ============================================== -->
      <div class="px-6 py-3 flex items-center justify-between gap-4 shrink-0" style="background-color: #2A3A4D;">
        <div class="min-w-0 flex-1">
          <h2 id="titulo-desglose" class="text-xl font-black text-white leading-tight">Desglose por operación</h2>
          <div v-if="ingreso" class="flex items-center gap-4 mt-1 text-base min-w-0">
            <span class="font-bold text-gray-100 truncate max-w-[360px]" :title="nombreClienteEncabezado">
              {{ nombreClienteEncabezado || 'Cliente sin nombre' }}
            </span>
            <span class="px-2.5 py-0.5 rounded font-black text-gray-900 text-sm shrink-0" style="background-color: #D69E2E;">
              {{ ingreso.sucursal_origen || 'N/A' }}
            </span>
            <span class="text-gray-300 font-semibold shrink-0">{{ encabezado.fecha || ingreso.fecha }}</span>
            <span class="text-gray-300 font-semibold truncate">Banco: <span class="text-white">{{ encabezado.banco_receptor || 'N/E' }}</span></span>
            <span class="text-gray-300 font-semibold truncate">Ref: <span class="text-white">{{ ingreso.folio_sc || ingreso.referencia || 'N/A' }}</span></span>
          </div>
        </div>
        <button type="button" @click="intentarCerrar"
          class="text-gray-300 hover:text-white hover:bg-white/10 p-1.5 rounded-lg transition-colors focus:outline-none focus:ring-2 focus:ring-white shrink-0"
          title="Cerrar">
          <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
          </svg>
        </button>
      </div>

      <!-- ============================================== -->
      <!-- ESTADO DE CARGA / ERROR                        -->
      <!-- ============================================== -->
      <div v-if="cargando" class="flex-1 flex flex-col items-center justify-center py-24">
        <svg class="animate-spin h-10 w-10 text-indigo-600 mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
          <path class="opacity-75" fill="currentColor"
            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <span class="text-lg font-bold text-gray-500">Cargando desglose...</span>
      </div>

      <div v-else-if="errorCarga" class="flex-1 flex flex-col items-center justify-center py-20 px-8 text-center">
        <p class="text-xl font-bold text-red-600 mb-2">No se pudo cargar el desglose.</p>
        <p class="text-lg text-gray-500 mb-6">{{ errorCarga }}</p>
        <button type="button" @click="cargar"
          class="bg-blue-500 hover:bg-blue-600 text-white px-6 py-3 rounded-lg font-bold transition-colors">
          Volver a intentar
        </button>
      </div>

      <template v-else>
        <!-- ============================================== -->
        <!-- RESUMEN                                        -->
        <!-- ============================================== -->
        <div class="px-8 pt-6 pb-4 shrink-0">
          <div v-if="bloqueado"
            class="mb-5 px-5 py-3 rounded-lg border border-orange-200 bg-orange-50 text-orange-800 font-semibold text-lg">
            Este ingreso ya fue enviado o timbrado. Puedes consultar el desglose, pero no modificarlo.
          </div>

          <!-- DATOS DEL INGRESO (antes en ModalEditarIngreso) -->
          <div class="mb-5 p-4 border border-gray-200 rounded-xl bg-gray-50">
            <div class="fila-datos-ingreso">
              <div class="fila-datos-ingreso__sucursal">
                <label class="campo-etiqueta">Sucursal origen</label>
                <multiselect v-model="encabezado.sucursal_base" :options="basesDisponibles"
                  :show-labels="false" :allow-empty="false" :disabled="bloqueado || honorariosBloqueados"
                  :loading="cargandoSucursales" placeholder="Seleccione..." class="multiselect-compacto"
                  :title="honorariosBloqueados ? 'Complemento timbrado: no se puede cambiar la sucursal' : ''">
                </multiselect>
                <!-- Tipo de operación: uno o los dos (marítimas y servicios no llevan tipo) -->
                <div v-if="encabezado.sucursal_base && !esBaseMaritima && !encabezado.servicio" class="mt-2 flex flex-wrap gap-2">
                  <button v-for="tipoOp in tiposOperacionDisponibles" :key="'tipo-' + tipoOp.value" type="button"
                    class="chip-tipo" :class="{ 'chip-tipo--activo': encabezado.tipos_operacion.includes(tipoOp.value) }"
                    :disabled="bloqueado || honorariosBloqueados" @click="alternarTipoOperacion(tipoOp.value)">
                    {{ tipoOp.label }}
                  </button>
                </div>
                <p v-else-if="encabezado.sucursal_base && esBaseMaritima && !encabezado.servicio"
                  class="mt-1.5 text-sm font-bold text-gray-500">Marítima: solo importación</p>
              </div>
              <div class="fila-datos-ingreso__fecha">
                <label class="campo-etiqueta">Fecha de depósito</label>
                <input type="date" v-model="encabezado.fecha" :disabled="bloqueado" class="campo-control">
              </div>
              <div class="fila-datos-ingreso__banco">
                <label class="campo-etiqueta">Banco receptor</label>
                <select v-model="encabezado.banco_receptor" :disabled="bloqueado" class="campo-control">
                  <option :value="null">Seleccione...</option>
                  <option v-for="banco in opcionesBancoFiltradas" :key="'banco-' + banco" :value="banco">{{ banco }}</option>
                </select>
              </div>
              <div class="fila-datos-ingreso__cliente">
                <label class="campo-etiqueta">Razón social cliente</label>
                <multiselect v-model="encabezado.cliente" :options="clientesLocales" track-by="id" label="nombre"
                  :taggable="true" :show-labels="false" :disabled="bloqueado" :allow-empty="false"
                  placeholder="Seleccione o escriba un cliente..."
                  tag-placeholder="Enter para agregarlo como nuevo cliente"
                  class="multiselect-compacto" @tag="agregarClienteManual">
                  <template slot="noResult">Presione Enter para agregar como nuevo cliente</template>
                </multiselect>
              </div>

              <!-- AGREGAR VARIAS REFERENCIAS A LA VEZ (cada una se vuelve un renglón) -->
              <div class="fila-datos-ingreso__referencias">
                <label class="campo-etiqueta">Agregar referencias al desglose</label>
                <div class="fila-referencias">
                  <multiselect v-model="referenciasNuevas" :options="opcionesReferencia" :multiple="true"
                    track-by="label" label="label" :taggable="true" :show-labels="false" :close-on-select="false"
                    :options-limit="200" :loading="cargandoSheet" :disabled="bloqueado"
                    placeholder="Busca o pega varias referencias (separadas por coma)..."
                    tag-placeholder="Enter para agregar como texto libre"
                    class="multiselect-compacto fila-referencias__select" @tag="agregarReferenciaLibre">
                    <template slot="option" slot-scope="props">
                      <div class="leading-tight">
                        <div class="font-bold">{{ props.option.label }}</div>
                        <div v-if="props.option.cliente && !props.option.isTag" class="text-xs opacity-70">{{ props.option.cliente }}</div>
                      </div>
                    </template>
                    <template slot="noResult">No está en el Sheet. Enter para usarlo como texto libre.</template>
                  </multiselect>
                  <button type="button" @click="agregarReferenciasSeleccionadas"
                    :disabled="bloqueado || referenciasNuevas.length === 0 || agregandoReferencias"
                    class="boton-agregar" :title="'Agregar las referencias elegidas como renglones del desglose'">
                    <svg v-if="agregandoReferencias" class="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24">
                      <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                      <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                    <svg v-else class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path>
                    </svg>
                    <span>{{ agregandoReferencias ? `Buscando ${progresoReferencias.total}…` : 'Agregar' }}</span>
                    <span v-if="referenciasNuevas.length && !agregandoReferencias" class="boton-agregar__contador">{{ referenciasNuevas.length }}</span>
                  </button>
                </div>
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-6 mt-3">
              <span class="campo-etiqueta mb-0">Tipo de comprobante:</span>
              <label class="inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" value="CFDI" v-model="encabezado.tipos_comprobante" :disabled="bloqueado"
                  class="w-5 h-5 rounded border-gray-300 cursor-pointer" style="color: #00C09F;">
                <span class="text-base font-bold text-gray-700">CFDI (Factura)</span>
              </label>
              <label class="inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" value="Nota Cargo" v-model="encabezado.tipos_comprobante" :disabled="bloqueado"
                  class="w-5 h-5 rounded border-gray-300 cursor-pointer" style="color: #00C09F;">
                <span class="text-base font-bold text-gray-700">Nota Cargo</span>
              </label>
              <span class="inline-flex items-center gap-2" title="Se lee del XML de la factura de honorarios. El REP solo aplica a PPD.">
                <span class="campo-etiqueta mb-0">Método de pago:</span>
                <span v-if="leyendoMetodoPago" class="etiqueta-metodo etiqueta-metodo--vacio">Leyendo del XML…</span>
                <span v-else-if="encabezado.metodo_pago" class="etiqueta-metodo">{{ encabezado.metodo_pago }}</span>
                <span v-else class="etiqueta-metodo etiqueta-metodo--vacio">Sin identificar en el XML</span>
                <button v-if="!bloqueado && !leyendoMetodoPago && !encabezado.metodo_pago && filas.length"
                  type="button" @click="leerMetodoPagoXml" class="text-sm font-bold text-blue-600 hover:text-blue-800">
                  Volver a leer
                </button>
              </span>
              <span v-if="encabezado.servicio" class="etiqueta-servicio">Servicio: {{ encabezado.servicio }}</span>
              <span v-if="cambiaTipoDesglose" class="text-sm font-semibold text-amber-700">
                Al guardar, el desglose de este ingreso cambiará de columnas por la nueva sucursal.
              </span>
            </div>
          </div>

          <div v-if="honorariosBloqueados"
            class="mb-5 px-5 py-3 rounded-lg border border-orange-200 bg-orange-50 text-orange-800 font-semibold text-base flex items-center gap-3">
            <svg class="w-6 h-6 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path>
            </svg>
            El complemento de este ingreso ya está timbrado: los {{ etiquetaFactura.toLowerCase() }} no se pueden modificar
            ni quitar sus operaciones. El resto del ingreso sí se puede editar.
          </div>

          <div class="mb-4 flex flex-wrap items-end justify-between gap-4">
          <div class="flex flex-col items-start gap-3">
          <div v-if="!bloqueado" class="flex flex-wrap items-center gap-4 text-base">
            <label class="inline-flex items-center gap-2 cursor-pointer select-none font-semibold text-gray-600">
              <input type="checkbox" v-model="soloReferenciasCliente" class="w-5 h-5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
              Solo referencias de {{ ingreso.cliente_nombre || 'este cliente' }}
            </label>
            <span class="text-sm text-gray-400">
              <template v-if="cargandoSheet">Cargando referencias del Sheet…</template>
              <template v-else-if="errorSheet">{{ errorSheet }}</template>
              <template v-else>{{ opcionesReferencia.length }} referencia(s) disponibles</template>
            </span>
            <button v-if="!cargandoSheet" type="button" @click="cargarReferenciasSheet"
              class="text-sm font-bold text-blue-600 hover:text-blue-800">Actualizar</button>
          </div>

          <!-- Solo Manzanillo: el anticipo grande se va restando con cada operación -->
          <label v-if="esManzanillo" class="inline-flex items-center gap-3 px-4 py-2.5 rounded-lg border cursor-pointer select-none"
            :class="desgloseAnticipo ? 'border-amber-300 bg-amber-50' : 'border-gray-200 bg-white'">
            <input type="checkbox" v-model="desgloseAnticipo" :disabled="bloqueado"
              class="w-5 h-5 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
            <span class="text-base font-black text-gray-800">Desglose de anticipo</span>
            <span class="text-sm font-semibold text-gray-500">Resta del anticipo grande lo que se agregue en cada operación</span>
          </label>
          </div>

          <!-- MONTO DEPÓSITO -->
          <div class="w-full sm:w-80">
            <label class="campo-etiqueta">Monto depósito ($)</label>
            <input v-calculadora type="number" step="0.01" v-model.number="encabezado.monto_deposito" :disabled="bloqueado"
              class="campo-control campo-monto">
          </div>
          </div>

          <div v-if="filaBolsa" class="mb-5 px-5 py-3 rounded-lg border border-amber-200 bg-amber-50 text-amber-800 text-base">
            <b>Anticipo por desglosar:</b> {{ formatearDinero(restanteBolsa) }}.
            Cada operación que agregues se descuenta del renglón <b>{{ filaBolsa.referencia }}</b>.
            Marca <b>Complemento</b> en las operaciones que quieras enviar y guarda antes de generar el REP.
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div class="px-5 py-4 bg-blue-50 border border-blue-200 rounded-lg">
              <p class="text-base font-bold text-blue-700 mb-1">Depósito</p>
              <p class="text-2xl font-black text-blue-800">{{ formatearDinero(deposito) }}</p>
            </div>
            <div class="px-5 py-4 bg-gray-50 border border-gray-200 rounded-lg">
              <p class="text-base font-bold text-gray-500 mb-1">Total del desglose</p>
              <p class="text-2xl font-black text-gray-800">{{ formatearDinero(totalDesglose) }}</p>
            </div>
            <div class="px-5 py-4 border rounded-lg" :class="claseDiferencia.caja">
              <p class="text-base font-bold mb-1" :class="claseDiferencia.etiqueta">
                Diferencia {{ diferencia > 0 ? '(saldo a favor)' : (diferencia < 0 ? '(saldo en contra)' : '') }}
              </p>
              <p class="text-2xl font-black" :class="claseDiferencia.monto">{{ formatearDinero(diferencia) }}</p>
            </div>
          </div>

          <!-- PESTAÑAS (solo aplica a ingresos con proveedores) -->
          <div v-if="tieneProveedores" class="flex gap-2 mt-6 border-b border-gray-200" role="tablist">
            <button type="button" role="tab" :aria-selected="vistaActiva === 'montos'" @click="vista = 'montos'"
              class="px-5 py-2.5 font-bold text-lg border-b-2 -mb-px transition-colors focus:outline-none"
              :class="vistaActiva === 'montos' ? 'border-blue-500 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-700'">
              Montos por operación
            </button>
            <button type="button" role="tab" :aria-selected="vistaActiva === 'proveedores'" @click="vista = 'proveedores'"
              class="px-5 py-2.5 font-bold text-lg border-b-2 -mb-px transition-colors focus:outline-none flex items-center gap-2"
              :class="vistaActiva === 'proveedores' ? 'border-blue-500 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-700'">
              Pagos a proveedores
              <span class="px-2 py-0.5 rounded-full text-sm font-black"
                :class="hayPendientes ? 'bg-orange-100 text-orange-700' : 'bg-gray-200 text-gray-600'">
                {{ lineasProveedor.length }}
              </span>
            </button>
          </div>
        </div>

        <!-- ============================================== -->
        <!-- TABLA DE OPERACIONES                           -->
        <!-- ============================================== -->
        <div class="flex-1 overflow-auto px-8 pb-4">
          <div v-show="vistaActiva === 'montos'">
          <div v-if="filas.length === 0"
            class="text-center py-14 px-6 bg-gray-50 border border-dashed border-gray-300 rounded-xl">
            <p class="text-xl font-bold text-gray-600 mb-1">Este ingreso no tiene operaciones registradas.</p>
            <p class="text-lg text-gray-500 mb-5" v-if="!bloqueado">Agrega una fila para capturar el desglose manualmente.</p>
            <button v-if="!bloqueado" type="button" @click="agregarFila"
              class="bg-green-600 hover:bg-green-700 text-white px-6 py-3 rounded-lg font-bold transition-colors">
              Agregar operación
            </button>
          </div>

          <!-- Espacio extra abajo mientras el select está abierto: el contenedor con scroll horizontal recorta la lista -->
          <div v-else class="border border-gray-200 rounded-xl overflow-x-auto transition-all" :class="{ 'pb-80': selectReferenciaAbierto }">
            <table class="w-full text-left">
              <thead class="bg-gray-50 text-gray-700 text-base font-black border-b border-gray-200">
                <tr>
                  <th v-if="esManzanillo" class="px-4 py-3 min-w-[170px]">Fecha</th>
                  <th class="px-4 py-3 min-w-[220px]">Referencia</th>
                  <th v-for="concepto in conceptos" :key="'th-' + concepto.key" class="px-3 py-3 text-right min-w-[140px]">
                    {{ concepto.label }}
                  </th>
                  <th v-if="mostrarGpc" class="px-4 py-3 text-right min-w-[140px]">Total GPC</th>
                  <th v-if="esManzanillo" class="px-4 py-3 text-center min-w-[140px]">Complemento</th>
                  <th class="px-4 py-3 text-right w-[110px]"><span class="sr-only">Acciones</span></th>
                </tr>
              </thead>

              <tbody class="text-gray-700 text-lg">
                <template v-for="(fila, index) in filas">
                  <tr :key="'fila-' + fila._uid" class="border-b border-gray-100 align-top"
                    :class="filaBloqueada(fila) ? 'bg-gray-50' : (esFilaBolsa(fila) ? 'bg-amber-50/50' : '')">
                    <td v-if="esManzanillo" class="px-4 py-3">
                      <input type="date" v-model="fila.fecha" :disabled="bloqueado || filaBloqueada(fila)"
                        class="w-full px-3 py-2 border border-gray-300 rounded-md font-semibold text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:text-gray-600">
                    </td>
                    <td class="px-4 py-3">
                      <!-- Renglón bloqueado / anticipo grande: solo lectura -->
                      <input v-if="bloqueado || filaBloqueada(fila) || esFilaBolsa(fila) || filaConFacturaTimbrada(fila)" type="text" :value="fila.referencia" disabled
                        :title="filaConFacturaTimbrada(fila) ? 'Operación incluida en el complemento timbrado' : ''"
                        class="w-full px-3 py-2 border border-gray-300 rounded-md font-bold bg-gray-100 text-gray-600">

                      <!-- Referencias del Google Sheet (o texto libre con Enter) -->
                      <multiselect v-else
                        :value="valorReferencia(fila)"
                        :options="opcionesReferencia"
                        track-by="label" label="label"
                        :taggable="true"
                        :allow-empty="false"
                        :show-labels="false"
                        :options-limit="200"
                        :loading="cargandoSheet || fila._buscando"
                        :disabled="fila._buscando"
                        placeholder="Busca la referencia del Sheet..."
                        tag-placeholder="Enter para usar este texto"
                        open-direction="bottom"
                        class="multiselect-referencia"
                        @open="selectReferenciaAbierto = true"
                        @close="selectReferenciaAbierto = false"
                        @select="opcion => seleccionarReferencia(fila, opcion)"
                        @tag="texto => referenciaManual(fila, texto)">
                        <template slot="option" slot-scope="props">
                          <div class="leading-tight">
                            <div class="font-bold">{{ props.option.label }}</div>
                            <div v-if="props.option.cliente && !props.option.isTag" class="text-xs opacity-70">{{ props.option.cliente }}</div>
                            <div v-if="props.option.isTag" class="text-xs opacity-70">Usar "{{ props.option.label }}" como texto libre</div>
                          </div>
                        </template>
                        <template slot="noResult">No está en el Sheet. Enter para usarlo como texto libre.</template>
                      </multiselect>

                      <p class="text-sm font-semibold text-gray-400 mt-1.5">{{ esFilaBolsa(fila) ? 'Anticipo por desglosar' : etiquetaOperacion(fila) }}</p>
                      <div v-if="fila.folio_factura || fila.pedimento" class="flex flex-wrap gap-1.5 mt-1">
                        <span v-if="fila.folio_factura" class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 text-xs font-black">Folio {{ fila.folio_factura }}</span>
                        <span v-if="estadoFolioFila(fila)" class="px-2 py-0.5 rounded text-xs font-black"
                          :class="estadoFolioFila(fila).clase">{{ estadoFolioFila(fila).texto }}</span>
                        <span v-if="fila.pedimento" class="px-2 py-0.5 rounded bg-gray-100 text-gray-600 text-xs font-bold">Ped. {{ fila.pedimento }}</span>
                      </div>
                      <p v-if="fila._infoSheet" class="text-xs font-semibold mt-1"
                        :class="fila._infoSheetError ? 'text-red-600' : 'text-emerald-700'">{{ fila._infoSheet }}</p>
                    </td>

                    <td v-for="concepto in conceptos" :key="'td-' + fila._uid + '-' + concepto.key" class="px-3 py-3">
                        <input v-calculadora type="number" step="0.01" v-model.number="vistaDe(fila)[concepto.key]"
                          :disabled="bloqueado || filaBloqueada(fila) || esFacturaBloqueada(concepto.key) || (esFilaBolsa(fila) && concepto.key === 'anticipo')"
                          :title="esFacturaBloqueada(concepto.key) ? 'Complemento timbrado: no se puede modificar' : (esFilaBolsa(fila) && concepto.key === 'anticipo' ? 'Se calcula: depósito menos lo desglosado en las demás operaciones' : (concepto.key === 'maniobras' && tieneDetalle(fila) ? 'Suma de sus conceptos; si la cambias se ajusta el último concepto de Pagos a proveedores' : ''))"
                          @input="concepto.key === 'maniobras' && ajustarDetalleManiobras(fila)"
                          class="w-full px-3 py-2 border rounded-md text-right font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:text-gray-600"
                          :class="aNumero(vistaDe(fila)[concepto.key]) !== 0 ? 'border-green-300 bg-green-50 text-green-800' : 'border-gray-300'">
                        <p v-if="concepto.key === 'maniobras' && lineasManiobrasCobradas(fila) > 0"
                          class="text-sm font-semibold text-amber-700 text-right mt-1">
                          {{ lineasManiobrasCobradas(fila) }} conceptos
                        </p>
                      </td>

                    <td v-if="mostrarGpc" class="px-4 py-3 text-right">
                      <span class="inline-block py-2 font-black text-gray-800">{{ formatearDinero(totalGpcFila(fila)) }}</span>
                    </td>

                    <!-- MANDAR A COMPLEMENTO (solo Manzanillo) -->
                    <td v-if="esManzanillo" class="px-4 py-3 text-center">
                      <span v-if="filaBloqueada(fila)"
                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-gray-200 text-gray-700 text-sm font-black"
                        title="Ya se generó el complemento de esta operación">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path>
                        </svg>
                        REP generado
                      </span>
                      <span v-else-if="esFilaBolsa(fila)" class="text-sm text-gray-400 font-semibold">—</span>
                      <label v-else class="inline-flex items-center gap-2 cursor-pointer select-none py-2"
                        :title="aNumero(fila.monto_cfdi) > 0 ? 'Incluir esta operación en el próximo complemento' : 'La operación necesita honorarios (factura) para ir al complemento'">
                        <input type="checkbox" v-model="fila.enviar_complemento" :disabled="bloqueado || aNumero(fila.monto_cfdi) <= 0"
                          class="w-5 h-5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-40">
                        <span class="text-sm font-bold text-gray-600">Enviar</span>
                      </label>
                    </td>

                    <td class="px-4 py-3 text-right whitespace-nowrap">
                      <button v-if="tieneProveedores" type="button" @click="alternarDetalle(fila._uid)"
                        class="p-2 rounded-lg transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500"
                        :class="detalleAbierto(fila._uid) ? 'bg-indigo-500 text-white' : 'text-indigo-600 bg-indigo-100 hover:bg-indigo-200'"
                        :title="detalleAbierto(fila._uid) ? 'Ocultar proveedores y facturas' : 'Ver proveedores y facturas'">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                        </svg>
                      </button>
                      <button v-if="!bloqueado && !filaBloqueada(fila) && !esFilaBolsa(fila) && !filaConFacturaTimbrada(fila)" type="button" @click="eliminarFila(index)"
                        class="p-2 rounded-lg text-red-500 bg-red-100 hover:bg-red-500 hover:text-white transition-colors ml-1 focus:outline-none focus:ring-2 focus:ring-red-400"
                        title="Quitar operación">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                        </svg>
                      </button>
                    </td>
                  </tr>

                  <!-- DETALLE DE PROVEEDORES Y FACTURAS -->
                  <tr v-if="tieneProveedores && detalleAbierto(fila._uid)" :key="'detalle-' + fila._uid"
                    class="bg-indigo-50/40 border-b border-gray-200">
                    <td :colspan="totalColumnas" class="px-4 py-4">
                      <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
                        <div v-for="prov in proveedores" :key="'prov-' + fila._uid + '-' + prov.concepto"
                          class="bg-white border border-gray-200 rounded-lg p-3">
                          <p class="text-base font-black text-gray-700 mb-2">{{ prov.concepto }}</p>

                          <label class="block text-sm font-bold text-gray-500 mb-1">Proveedor</label>
                          <input type="text" v-model="fila[prov.proveedor]" :disabled="bloqueado"
                            class="w-full px-3 py-1.5 mb-2 border border-gray-300 rounded-md text-base focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100">
                          <label class="block text-sm font-bold text-gray-500 mb-1">Factura</label>
                          <input type="text" v-model="fila[prov.factura]" :disabled="bloqueado"
                            class="w-full px-3 py-1.5 mb-2 border border-gray-300 rounded-md text-base focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100">
                           <template v-if="prov.monto === 'maniobras' && tieneDetalle(fila)">
                              <div v-for="det in fila.detalle_maniobras" :key="'res-' + det._uid"
                                class="flex justify-between text-sm border-b border-gray-100 py-1">
                                <span class="font-bold text-gray-700">{{ det.concepto }} <span
                                    class="font-normal text-gray-500">· {{ det.proveedor || 'Sin proveedor'
                                    }}</span></span>
                                <span class="font-bold">{{ formatearDinero(det.monto) }}</span>
                              </div>
                              <button type="button" @click="vista = 'proveedores'"
                                class="mt-2 text-sm font-bold text-blue-600 hover:underline">
                                Editar en Pagos a proveedores
                              </button>
                            </template>

                          <label class="block text-sm font-bold text-gray-500 mb-1">Estatus de pago</label>
                          <select v-model="fila[prov.estatus]" :disabled="bloqueado"
                            class="w-full px-3 py-1.5 border rounded-md text-base font-bold focus:outline-none focus:ring-2 focus:ring-blue-500"
                            :class="claseEstatus(fila[prov.estatus])">
                            <option v-for="opcion in estatusPago" :key="'det-' + opcion.value" :value="opcion.value">{{ opcion.label }}</option>
                          </select>
                        </div>
                      </div>
                    </td>
                  </tr>
                </template>
              </tbody>

              <tfoot class="text-lg">
                <tr class="bg-gray-100 border-t-2 border-gray-300">
                  <td v-if="esManzanillo"></td>
                  <td class="px-4 py-3 font-black text-gray-800">Suma del desglose</td>
                  <td v-for="concepto in conceptos" :key="'suma-' + concepto.key" class="px-3 py-3 text-right font-black text-gray-800">
                    {{ formatearDinero(sumas[concepto.key]) }}
                  </td>
                  <td v-if="mostrarGpc" class="px-4 py-3 text-right font-black text-gray-800">{{ formatearDinero(sumaGpc) }}</td>
                  <td v-if="esManzanillo" class="px-4 py-3 text-center text-sm font-bold text-indigo-700">
                    <template v-if="filasParaComplemento > 0">{{ filasParaComplemento }} por enviar</template>
                  </td>
                  <td></td>
                </tr>
                <tr class="bg-white">
                  <td v-if="esManzanillo"></td>
                  <td class="px-4 py-3 font-bold text-gray-500">Registrado en el ingreso</td>
                  <td v-for="concepto in conceptos" :key="'reg-' + concepto.key" class="px-3 py-3 text-right font-bold"
                    :class="coincideConIngreso(concepto) ? 'text-gray-500' : 'text-red-600'"
                    :title="coincideConIngreso(concepto) ? '' : 'No coincide con la suma del desglose'">
                    {{ formatearDinero(registradoEnIngreso(concepto)) }}
                  </td>
                  <td v-if="mostrarGpc" class="px-4 py-3 text-right font-bold"
                    :class="Math.abs(aNumero(ingreso.total_gpc) - sumaGpc) < 0.01 ? 'text-gray-500' : 'text-red-600'">
                    {{ formatearDinero(ingreso.total_gpc) }}
                  </td>
                  <td v-if="esManzanillo"></td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
          </div>

          <button v-if="!bloqueado && filas.length > 0" type="button" @click="agregarFila"
            class="mt-4 text-green-700 bg-green-100 hover:bg-green-200 px-5 py-2.5 rounded-lg font-bold flex items-center gap-2 transition-colors">
            <span class="text-xl leading-none">+</span> Agregar operación
          </button>

          <!-- PAGOS A CUENTA DE LAS FACTURAS (igual que en el registro de ingresos) -->
          <div v-if="seccionesDocumentos.length" class="mt-6 p-5 bg-white border border-gray-200 rounded-xl shadow-sm flex flex-col gap-6">
            <div>
              <h5 class="text-base font-black uppercase tracking-wide text-gray-700">Pagos a cuenta de las facturas</h5>
              <p class="text-sm text-gray-500">El abono es lo que cubre este ingreso de cada folio (la suma de sus renglones en el desglose).</p>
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
                    <th class="text-right py-2 px-3">Abono (este ingreso)</th>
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
                    <td class="py-2 px-3 text-right font-bold text-gray-800">{{ formatearDinero(d.abono) }}</td>
                    <td class="py-2 pl-3 text-right font-black" :class="d.queda === 0 ? 'text-green-600' : 'text-red-600'">
                      <template v-if="d.queda > 0">{{ formatearDinero(d.queda) }}</template>
                      <template v-else-if="d.queda < 0">Excede por {{ formatearDinero(-d.queda) }}</template>
                      <template v-else>Se liquida</template>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
          </div>

        <datalist id="conceptos-maniobras">
            <option value="MANIOBRAS"></option>
            <option value="FERROVIARIAS"></option>
            <option value="FUMIGACION"></option>
          </datalist>

          <!-- ============================================== -->
          <!-- PAGOS A PROVEEDORES                            -->
          <!-- ============================================== -->
          <div v-show="vistaActiva === 'proveedores'">
            <div v-if="filas.length === 0"
              class="text-center py-14 px-6 bg-gray-50 border border-dashed border-gray-300 rounded-xl">
              <p class="text-xl font-bold text-gray-600 mb-1">Este ingreso no tiene operaciones registradas.</p>
              <p class="text-lg text-gray-500">Agrega una operación desde "Montos por operación".</p>
            </div>

            <template v-else>
              <div class="flex justify-end mb-4">
                <button type="button" @click="descargarExcel" :disabled="exportando"
                  class="px-5 py-2.5 rounded-lg font-bold text-white bg-green-700 hover:bg-green-800 transition-colors flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed">
                  <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                      d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path>
                  </svg>
                  {{ exportando ? 'Generando...' : 'Descargar Excel' }}
                </button>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-5">
                <div class="px-5 py-4 bg-gray-50 border border-gray-200 rounded-lg">
                  <p class="text-base font-bold text-gray-500 mb-1">Total a proveedores</p>
                  <p v-for="t in totalesPorMoneda" :key="'tt-' + t.moneda" class="text-2xl font-black text-gray-800">
                    {{ formatearDinero(t.total) }} <span class="text-lg text-gray-500">{{ t.moneda }}</span>
                  </p>
                  <p v-if="totalesPorMoneda.length === 0" class="text-2xl font-black text-gray-400">{{ formatearDinero(0) }}</p>
                  <p v-if="totalPagosDirectos > 0" class="text-sm font-bold text-sky-700 mt-1">
                    + {{ formatearDinero(totalPagosDirectos) }} en pago directo / honorarios (no suma)
                  </p>
                </div>
                <div class="px-5 py-4 bg-orange-50 border border-orange-200 rounded-lg">
                  <p class="text-base font-bold text-orange-700 mb-1">Pendiente de pago</p>
                  <p v-for="t in totalesPorMoneda" :key="'tp-' + t.moneda" class="text-2xl font-black text-orange-800">
                    {{ formatearDinero(t.pendiente) }} <span class="text-lg text-orange-600">{{ t.moneda }}</span>
                  </p>
                  <p v-if="totalesPorMoneda.length === 0" class="text-2xl font-black text-orange-300">{{ formatearDinero(0) }}</p>
                </div>
                <div class="px-5 py-4 bg-green-50 border border-green-200 rounded-lg">
                  <p class="text-base font-bold text-green-700 mb-1">Pagado</p>
                  <p v-for="t in totalesPorMoneda" :key="'tg-' + t.moneda" class="text-2xl font-black text-green-800">
                    {{ formatearDinero(t.pagado) }} <span class="text-lg text-green-600">{{ t.moneda }}</span>
                  </p>
                  <p v-if="totalesPorMoneda.length === 0" class="text-2xl font-black text-green-300">{{ formatearDinero(0) }}</p>
                </div>
              </div>

              <div class="border border-gray-200 rounded-xl overflow-x-auto">
                <table class="w-full text-left text-lg">
                  <thead class="text-white text-base font-bold" style="background-color: #2A3A4D;">
                    <tr>
                      <th class="px-3 py-3 text-center">Sucursal</th>
                      <th class="px-3 py-3 text-center min-w-[180px]">Cliente</th>
                      <th class="px-3 py-3 text-center">Pedimento</th>
                      <th class="px-3 py-3 text-center">PXCC</th>
                      <th class="px-3 py-3 text-center min-w-[160px]">Proveedor</th>
                      <th class="px-3 py-3 text-center min-w-[150px]">Factura P.</th>
                      <th class="px-3 py-3 text-center min-w-[160px]">Monto</th>
                      <th class="px-3 py-3 text-center">Moneda</th>
                      <th class="px-3 py-3 text-center">Factura SC</th>
                      <th class="px-3 py-3 text-center min-w-[170px]">Estatus</th>
                    </tr>
                  </thead>
                  <template v-for="(bloque, indiceFila) in bloquesProveedor">
                    <tbody :key="'grupo-' + bloque.fila._uid" class="text-gray-800"
                      :class="indiceFila > 0 ? 'border-t-4 border-gray-200' : ''">
                      <tr v-for="(linea, indiceConcepto) in bloque.lineas" :key="linea.key"
                        class="border-b border-gray-100"
                        :class="esLineaPagoDirecto(linea) ? 'fila-pago-directo' : (lineaVacia(linea) ? 'bg-gray-50/60' : (linea.esDetalle ? 'bg-amber-50/40' : 'bg-white'))">

                        <td v-if="indiceConcepto === 0" :rowspan="bloque.lineas.length"
                          class="px-3 py-2 text-center font-semibold align-middle border-r border-gray-100">{{
                          sucursalCorta }}</td>
                        <td v-if="indiceConcepto === 0" :rowspan="bloque.lineas.length"
                          class="px-3 py-2 text-center font-bold align-middle border-r border-gray-100">{{
                          ingreso.cliente_nombre }}</td>
                        <td v-if="indiceConcepto === 0" :rowspan="bloque.lineas.length"
                          class="px-3 py-2 text-center font-semibold align-middle border-r border-gray-100">{{
                            bloque.fila.pedimento || '—' }}</td>

                        <!-- PXCC: editable en las líneas de maniobras desglosadas -->
                        <td class="px-3 py-2 text-center font-bold uppercase"
                          :class="lineaVacia(linea) ? 'text-gray-400' : 'text-gray-800'">
                          {{ linea.concepto }}
                        </td>

                        <td class="px-3 py-1.5">
                          <input type="text" v-model="linea.obj[linea.campoProveedor]" :disabled="bloqueado"
                            class="w-full min-w-[190px] px-2 py-1.5 border border-gray-300 rounded-md text-center uppercase focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:border-transparent">
                        </td>
                        <td class="px-3 py-1.5">
                          <input type="text" v-model="linea.obj[linea.campoFactura]" :disabled="bloqueado"
                            class="w-full min-w-[150px] px-2 py-1.5 border border-gray-300 rounded-md text-center focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:border-transparent">
                        </td>
                        <td class="px-3 py-1.5">
                          <template v-if="linea.campoUsd">
                            <input v-calculadora type="number" step="0.01" v-model.number="linea.obj[linea.campoUsd]"
                              :disabled="bloqueado"
                              class="w-full min-w-[150px] px-2 py-1.5 border border-blue-300 bg-blue-50 rounded-md text-right font-bold text-blue-900 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:border-transparent">
                            <p v-if="aNumero(linea.obj[linea.campoMonto]) !== 0"
                              class="text-sm font-semibold text-gray-500 text-right mt-1">
                              Equivale a {{ formatearDinero(linea.obj[linea.campoMonto]) }} {{ moneda }}
                            </p>
                          </template>
                          <input v-calculadora v-else type="number" step="0.01" v-model.number="linea.obj[linea.campoMonto]"
                            :disabled="bloqueado" @input="linea.esDetalle && sincronizarManiobras(bloque.fila)"
                            class="w-full min-w-[150px] px-2 py-1.5 border border-gray-300 rounded-md text-right font-bold focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:border-transparent">
                        </td>
                        <td class="px-3 py-2 text-center">
                          <span v-if="linea.monedaFija"
                            class="px-2 py-0.5 rounded bg-blue-100 text-blue-800 font-bold">{{ monedaLinea(linea)
                            }}</span>
                          <span v-else class="font-semibold">{{ monedaLinea(linea) }}</span>
                        </td>

                        <td v-if="indiceConcepto === 0" :rowspan="bloque.lineas.length"
                          class="px-3 py-2 text-center align-middle border-l border-gray-100">
                          <span class="inline-block px-3 py-1 rounded bg-green-100 text-green-800 font-bold">{{
                            folioScDeFila(bloque.fila) }}</span>
                        </td>

                        <td class="px-3 py-1.5">
                          <select v-model="linea.obj[linea.campoEstatus]" :disabled="bloqueado"
                            class="w-full min-w-[190px] px-2 py-1.5 border rounded-md font-bold text-center focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:cursor-not-allowed"
                            :class="claseEstatus(linea.obj[linea.campoEstatus])">
                            <option v-for="opcion in estatusPago" :key="'est-' + opcion.value" :value="opcion.value">{{
                              opcion.label }}</option>
                          </select>
                        </td>
                      </tr>

                      <tr v-if="!bloqueado" :key="'add-' + bloque.fila._uid">
                        <td colspan="10" class="px-3 py-1.5 text-right">
                          <button type="button" @click="agregarLineaManiobra(bloque.fila)"
                            class="text-sm font-bold text-amber-700 bg-amber-100 hover:bg-amber-200 px-3 py-1.5 rounded-lg transition-colors">
                            + Agregar concepto de maniobras (ferroviarias, fumigación…)
                          </button>
                        </td>
                      </tr>
                    </tbody>
                  </template>
                  <tfoot>
                    <tr v-for="sub in subtotalesProveedor" :key="'sub-' + sub.llave" class="bg-blue-50 border-b border-blue-100">
                      <td colspan="6" class="px-3 py-2 text-right font-bold text-gray-700">{{ sub.proveedor }}</td>
                      <td class="px-3 py-2 text-right font-black text-gray-800">{{ formatearDinero(sub.total) }}</td>
                      <td class="px-3 py-2 text-center font-semibold text-gray-600">{{ sub.moneda }}</td>
                      <td colspan="2" class="px-3 py-2 text-base font-semibold text-orange-700">
                        <span v-if="sub.pendiente > 0">Pendiente: {{ formatearDinero(sub.pendiente) }}</span>
                        <span v-else class="text-green-700">Liquidado</span>
                      </td>
                    </tr>
                    <tr v-for="(t, i) in totalesPorMoneda" :key="'total-' + t.moneda" class="bg-gray-100"
                      :class="i === 0 ? 'border-t-2 border-gray-300' : ''">
                      <td colspan="6" class="px-3 py-3 text-right font-black text-gray-800">Total a pagar al proveedor ({{ t.moneda }})</td>
                      <td class="px-3 py-3 text-right font-black text-gray-900">{{ formatearDinero(t.total) }}</td>
                      <td class="px-3 py-3 text-center font-bold text-gray-700">{{ t.moneda }}</td>
                      <td colspan="2"></td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </template>
          </div>
        </div>

        <!-- ============================================== -->
        <!-- PIE                                            -->
        <!-- ============================================== -->
        <div class="px-8 py-5 border-t border-gray-200 bg-gray-50 flex flex-col lg:flex-row lg:items-center justify-between gap-4 shrink-0">
          <label v-if="!bloqueado" class="flex items-start gap-3 cursor-pointer select-none max-w-2xl">
            <input type="checkbox" v-model="recalcularTotales" class="mt-1 w-5 h-5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
            <span>
              <span class="block text-lg font-bold text-gray-700">Actualizar los totales del ingreso con la suma del desglose</span>
              <span class="block text-base text-gray-500">También se recalcula el saldo a favor o en contra del cliente.</span>
            </span>
          </label>
          <span v-else></span>

          <div class="flex items-center gap-3 justify-end">
            <button type="button" @click="intentarCerrar"
              class="px-6 py-3 rounded-lg font-bold text-gray-700 bg-white border border-gray-300 hover:bg-gray-100 transition-colors">
              {{ bloqueado ? 'Cerrar' : 'Cancelar' }}
            </button>
            <button v-if="!bloqueado" type="button" @click="guardar" :disabled="guardando || !hayCambios"
              class="px-6 py-3 rounded-lg font-bold text-white transition-colors flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
              style="background-color: #2A3A4D;">
              <svg v-if="guardando" class="animate-spin h-5 w-5" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
              </svg>
              {{ guardando ? 'Guardando...' : 'Guardar cambios' }}
            </button>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';
import Multiselect from 'vue-multiselect';
import 'vue-multiselect/dist/vue-multiselect.min.css';
import { filtrarBancos } from '../../utils/bancosPorSucursal';
import { TIPOS_OPERACION, basesSucursal, componerSucursal, partirSucursal, sinTipoOperacion } from '../../utils/sucursalOperacion';

// Columnas visibles por tipo de ingreso. "campoIngreso" indica la columna equivalente en ingresos_conciliados.
const CONCEPTOS_POR_TIPO = {
  manzanillo: [
    { key: 'anticipo', label: 'Anticipo' },
    { key: 'garantias', label: 'Garantías' },
    { key: 'desglose_naviera', label: 'Desg. naviera' },
    { key: 'impuestos', label: 'Impuestos' },
    { key: 'flete', label: 'Alm / Flete' },
    { key: 'monto_cfdi', label: 'Honorarios', campoIngreso: 'honorarios' }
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
    { key: 'monto_cfdi', label: 'Honorarios', campoIngreso: 'honorarios' },
    { key: 'impuestos', label: 'Impuestos' },
    { key: 'eci', label: 'ECI' },
    { key: 'maniobras', label: 'Maniobras' },
    { key: 'flete', label: 'Flete' },
    { key: 'muestras', label: 'Muestras' },
    { key: 'llc', label: 'LLC' }
  ]
};

// Conceptos que forman el Total GPC (misma regla que store() en el controlador)
const CONCEPTOS_GPC = {
  manzanillo: ['anticipo', 'garantias', 'desglose_naviera', 'impuestos', 'flete'],
  intshipperts: ['anticipo', 'garantias', 'desglose_naviera', 'impuestos', 'flete'],
  transportactics: [],
  general: ['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc']
};

const CAMPOS_NUMERICOS = [
  'monto_cfdi', 'anticipo', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras',
  'llc', 'garantias', 'desglose_naviera', 'pago_proveedor', 'ganancia',
  'monto_llc_usd'
];

// Conceptos de la pestaña "Pagos a proveedores", en el mismo orden que el Google Sheet
const PROVEEDORES = [
  { concepto: 'Impuestos', monto: 'impuestos', proveedor: 'proveedor_impuestos', factura: 'factura_impuestos', estatus: 'estatus_pago_impuestos' },
  { concepto: 'ECI', monto: 'eci', proveedor: 'proveedor_eci', factura: 'factura_eci', estatus: 'estatus_pago_eci' },
  { concepto: 'Maniobras', monto: 'maniobras', proveedor: 'proveedor_maniobras', factura: 'factura_maniobras', estatus: 'estatus_pago_maniobras' },
  { concepto: 'Flete', monto: 'flete', proveedor: 'proveedor_flete', factura: 'factura_flete', estatus: 'estatus_pago_flete' },
  { concepto: 'Muestras', monto: 'muestras', proveedor: 'proveedor_muestras', factura: 'factura_muestras', estatus: 'estatus_pago_muestras' },
  { concepto: 'LLC', monto: 'llc', proveedor: 'proveedor_llc', factura: 'factura_llc', estatus: 'estatus_pago_llc', montoUsd: 'monto_llc_usd', monedaFija: 'USD' }
];

// '' = pendiente (se guarda como NULL en la base de datos)
const ESTATUS_PAGO = [
  { value: '', label: 'Pendiente' },
  { value: 'PAGADO', label: 'Pagado' },
  { value: 'PAGADO POR ANT', label: 'Pagado por ANT' },
  { value: 'PAGO DIRECTO', label: 'Pago directo' },
  { value: 'HONORARIOS', label: 'Honorarios' }
];

// Conceptos que la tabla muestra sin el pago directo / honorarios
const CLAVES_VISTA = ['monto_cfdi', 'anticipo', 'impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc',
  'garantias', 'desglose_naviera', 'pago_proveedor', 'ganancia'];

// Estatus del Sheet que se muestran en Pagos a proveedores pero no suman al ingreso
const ESTATUS_NO_SUMAN = ['PAGO DIRECTO', 'HONORARIOS'];

// Marítimas (solo importación) por si el catálogo aún no carga
const SUCURSALES_MARITIMAS = ['MANZANILLO', 'ALTAMIRA', 'VERACRUZ', 'ENSENADA'];

// Búsquedas en buscar-sheet que corren al mismo tiempo al agregar varias referencias
const BUSQUEDAS_SIMULTANEAS = 4;

const CAMPOS_TEXTO = PROVEEDORES.reduce((acc, p) => acc.concat([p.proveedor, p.factura, p.estatus]), []);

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
  name: 'ModalDesgloseIngreso',
  directives: { calculadora },
  components: { Multiselect },
  props: {
    ingresoId: {
      type: [Number, String],
      required: true
    },
    // Catálogos para editar los datos del ingreso (los mismos que recibía ModalEditarIngreso)
    opcionesBanco: {
      type: Array,
      default: () => []
    },
    opcionesCliente: {
      type: Array,
      default: () => []
    },
    // Las mismas sucursales del registro ("NOGALES IMPO", "MANZANILLO", ...)
    opcionesSucursal: {
      type: Array,
      default: () => []
    }
  },
  data() {
    return {
      cargando: true,
      guardando: false,
      errorCarga: '',
      ingreso: null,
      tipo: 'general',
      bloqueado: false,
      filas: [],
      snapshot: '',
      recalcularTotales: true,
      detallesAbiertos: [],
      proveedores: PROVEEDORES,
      estatusPago: ESTATUS_PAGO,
      vista: 'montos',
      moneda: 'MXN',
      overflowOriginal: '',
      guardando: false,
      exportando: false,
      // Referencias del Google Sheet
      referenciasSheet: [],
      cargandoSheet: false,
      errorSheet: '',
      soloReferenciasCliente: true,
      desgloseAnticipo: false,
      selectReferenciaAbierto: false,
      // Complemento timbrado: honorarios (o factura de flete) sin cambios
      honorariosBloqueados: false,
      // Datos del ingreso editables
      sucursalesCargadas: [],
      cargandoSucursales: false,
      encabezado: {
        sucursal_base: null,       // ciudad: "NOGALES", "MANZANILLO"...
        tipos_operacion: ['IMPO'], // IMPO, EXPO o los dos (se guarda "NOGALES IMPO/EXPO")
        servicio: '',          // TRANSPORTACTICS / INTSHIPPERTS (se conserva al cambiar de sucursal)
        fecha: null,
        banco_receptor: null,
        monto_deposito: 0,
        tipos_comprobante: [],
        metodo_pago: null,
        cliente: null
      },
      clientesLocales: [],
      // Facturas y notas de cargo por folio: { folio, total_facturado, pagado_previo } (pagado en otros ingresos)
      documentosFactura: {},
      documentosNota: {},
      // Varias referencias a la vez
      referenciasNuevas: [],
      agregandoReferencias: false,
      progresoReferencias: { hechas: 0, total: 0 },
      tiposOperacionDisponibles: TIPOS_OPERACION,
      leyendoMetodoPago: false
    };
  },
  computed: {
    conceptos() {
      return CONCEPTOS_POR_TIPO[this.tipo] || CONCEPTOS_POR_TIPO.general;
    },
    conceptosGpc() {
      return CONCEPTOS_GPC[this.tipo] || CONCEPTOS_GPC.general;
    },
    mostrarGpc() {
      return this.tipo !== 'transportactics' && this.tipo !== 'intshipperts';
    },
    tieneProveedores() {
      return this.tipo === 'general';
    },
    // Las columnas de fecha y de complemento solo aplican a Manzanillo
    esManzanillo() {
      return this.tipo === 'manzanillo';
    },
    // Columnas de la tabla de montos ([fecha] + referencia + conceptos + GPC + complemento + acciones)
    totalColumnas() {
      // Manzanillo agrega Fecha y Complemento
      return 1 + this.conceptos.length + (this.mostrarGpc ? 1 : 0) + 1 + (this.esManzanillo ? 2 : 0);
    },
    // Manzanillo: renglón guardado del anticipo grande ("ANTICIPO CLIENTE", sin operación) que se va desglosando
    filaBolsa() {
      if (!this.esManzanillo || !this.desgloseAnticipo) {
        return null;
      }
      return this.filas.find(f => this.esFilaBolsa(f)) || null;
    },
    // Lo que queda del anticipo: depósito menos lo desglosado en las demás operaciones
    restanteBolsa() {
      if (!this.filaBolsa) {
        return 0;
      }
      const desglosado = this.filas
        .filter(f => f !== this.filaBolsa)
        .reduce((acc, f) => acc + this.totalFila(f), 0);
      const resto = this.deposito - desglosado - this.totalFilaSinAnticipo(this.filaBolsa);
      return this.redondear(Math.max(0, resto));
    },
    // Opciones del select de referencia: las del cliente del ingreso (si hay) y sin las ya usadas
    opcionesReferencia() {
      const usadas = new Set(this.filas.map(f => String(f.referencia || '').trim().toUpperCase()).filter(Boolean));
      let lista = this.referenciasSheet.filter(o => !usadas.has(String(o.label).trim().toUpperCase()));

      if (this.soloReferenciasCliente) {
        const delCliente = lista.filter(o => this.coincideCliente(o.cliente));
        if (delCliente.length > 0) {
          lista = delCliente;
        }
      }
      return lista;
    },
    filasParaComplemento() {
      if (!this.esManzanillo) {
        return 0;
      }
      return this.filas.filter(f => f.enviar_complemento && !this.filaBloqueada(f)).length;
    },
    vistaActiva() {
      return this.tieneProveedores ? this.vista : 'montos';
    },
    sucursalCorta() {
      const sucursal = String((this.ingreso && this.ingreso.sucursal_origen) || '').toUpperCase();
      const abreviaturas = {
        NOGALES: 'NOG', LAREDO: 'NLD', TIJUANA: 'TIJ', MEXICALI: 'MXL', 
        MANZANILLO: 'ZLO', VERACRUZ: 'VER', ALTAMIRA: 'ALT', ENSENADA: 'ENS'
      };
      const ciudad = Object.keys(abreviaturas).find(c => sucursal.includes(c));
      return ciudad ? abreviaturas[ciudad] : (sucursal || 'N/A');
    },
    // Una línea por cada concepto de cada operación (todas, como en el Sheet)
    bloquesProveedor() {
      if (!this.tieneProveedores) {
        return [];
      }
      return this.filas.map(fila => ({ fila, lineas: this.lineasDeFila(fila) }));
    },
    lineasProveedor() {
      return this.bloquesProveedor.reduce((acc, bloque) => acc.concat(bloque.lineas), []);
    },
    // Totales separados por moneda (la LLC siempre se paga en dólares)
    totalesPorMoneda() {
      const grupos = {};
      this.lineasProveedor.forEach(linea => {
        if (this.esLineaPagoDirecto(linea)) {
          return;
        }
        const monto = this.montoLinea(linea);
        if (monto === 0) {
          return;
        }
        const moneda = this.monedaLinea(linea);
        if (!grupos[moneda]) {
          grupos[moneda] = { moneda, total: 0, pendiente: 0, pagado: 0 };
        }
        grupos[moneda].total = this.redondear(grupos[moneda].total + monto);
        if (linea.obj[linea.campoEstatus]) {
          grupos[moneda].pagado = this.redondear(grupos[moneda].pagado + monto);
        } else {
          grupos[moneda].pendiente = this.redondear(grupos[moneda].pendiente + monto);
        }
      });
      // MXN primero, después USD
      return Object.values(grupos).sort((a, b) => (a.moneda === 'MXN' ? -1 : 1) - (b.moneda === 'MXN' ? -1 : 1));
    },
    hayPendientes() {
      return this.totalesPorMoneda.some(t => t.pendiente > 0);
    },
    // Pago directo / honorarios: se muestran pero no suman
    totalPagosDirectos() {
      return this.redondear(this.lineasProveedor
        .filter(l => this.esLineaPagoDirecto(l))
        .reduce((acc, l) => acc + this.aNumero(l.obj[l.campoMonto]), 0));
    },
    subtotalesProveedor() {
      const grupos = {};
      this.lineasProveedor.forEach(linea => {
        if (this.esLineaPagoDirecto(linea)) {
          return;
        }
        const monto = this.montoLinea(linea);
        if (monto === 0) {
          return;
        }
        const nombre = String(linea.obj[linea.campoProveedor] || '').trim().toUpperCase() || 'Sin proveedor';
        const moneda = this.monedaLinea(linea);
        const llave = nombre + '|' + moneda;
        if (!grupos[llave]) {
          grupos[llave] = { llave, proveedor: nombre, moneda, total: 0, pendiente: 0 };
        }
        grupos[llave].total = this.redondear(grupos[llave].total + monto);
        if (!linea.obj[linea.campoEstatus]) {
          grupos[llave].pendiente = this.redondear(grupos[llave].pendiente + monto);
        }
      });
      return Object.values(grupos);
    },
    sumas() {
      const resultado = {};
      CAMPOS_NUMERICOS.forEach(campo => {
        // Sin el pago directo / honorarios (se ve en su concepto, pero no suma)
        resultado[campo] = this.redondear(this.filas.reduce((acc, f) => acc + this.aNumero(f[campo]) - this.pagoDirectoDe(f, campo), 0));
      });
      return resultado;
    },
    sumaGpc() {
      return this.redondear(this.conceptosGpc.reduce((acc, campo) => acc + this.sumas[campo], 0));
    },
    deposito() {
      return this.aNumero(this.encabezado.monto_deposito);
    },
    nombreClienteEncabezado() {
      if (this.encabezado.cliente && this.encabezado.cliente.nombre) {
        return this.encabezado.cliente.nombre;
      }
      return this.ingreso ? this.ingreso.cliente_nombre : '';
    },
    listaSucursales() {
      const origen = (this.opcionesSucursal && this.opcionesSucursal.length) ? this.opcionesSucursal : this.sucursalesCargadas;
      return (origen || []).map(s => String(s).toUpperCase().trim()).filter(Boolean);
    },
    catalogoSucursales() {
      return basesSucursal(this.listaSucursales);
    },
    // Ciudades (sin IMPO / EXPO); siempre incluye la del ingreso
    basesDisponibles() {
      const lista = this.catalogoSucursales.bases.slice();
      if (this.encabezado.sucursal_base && !lista.includes(this.encabezado.sucursal_base)) {
        lista.push(this.encabezado.sucursal_base);
      }
      return lista;
    },
    esBaseMaritima() {
      const base = this.encabezado.sucursal_base;
      return !!base && (this.catalogoSucursales.maritimas.has(base) || SUCURSALES_MARITIMAS.includes(base));
    },
    // Sucursal como se guarda: "NOGALES IMPO", "NOGALES IMPO/EXPO", "MANZANILLO", "NOGALES TRANSPORTACTICS"…
    sucursalEncabezado() {
      if (!this.encabezado.sucursal_base) {
        return this.ingreso ? String(this.ingreso.sucursal_origen || '') : '';
      }
      return componerSucursal(this.encabezado.sucursal_base, this.encabezado.tipos_operacion, this.esBaseMaritima, this.encabezado.servicio);
    },
    // ¿La nueva sucursal usa otras columnas? (p. ej. de Nogales a Manzanillo)
    cambiaTipoDesglose() {
      const nueva = this.tipoDesgloseDe(this.sucursalEncabezado);
      return !!this.ingreso && nueva !== this.tipo;
    },
    opcionesBancoFiltradas() {
      const sucursal = this.sucursalEncabezado;
      const lista = filtrarBancos(this.opcionesBanco || [], sucursal, this.tipo === 'transportactics', this.tipo === 'intshipperts');
      // El banco guardado siempre aparece aunque el filtro no lo incluya
      const actual = this.ingreso ? this.ingreso.banco_receptor : null;
      return actual && !lista.includes(actual) ? [actual].concat(lista) : lista;
    },
    // Columna de la factura que salda el REP
    campoFactura() {
      return (this.tipo === 'transportactics' || this.tipo === 'intshipperts') ? 'flete' : 'monto_cfdi';
    },
    etiquetaFactura() {
      if (this.tipo === 'transportactics') {
        return 'Flete';
      }
      if (this.tipo === 'intshipperts') {
        return 'Factura Intshipperts';
      }
      return 'Honorarios';
    },
    totalDesglose() {
      if (this.tipo === 'transportactics') {
        return this.sumas.flete;
      }
      if (this.tipo === 'intshipperts') {
        return this.redondear(this.sumas.flete + this.sumas.anticipo);
      }
      return this.redondear(this.sumaGpc + this.sumas.monto_cfdi);
    },
    diferencia() {
      return this.redondear(this.deposito - this.totalDesglose);
    },
    claseDiferencia() {
      if (this.diferencia < 0) {
        return { caja: 'bg-red-50 border-red-200', etiqueta: 'text-red-600', monto: 'text-red-700' };
      }
      if (this.diferencia > 0) {
        return { caja: 'bg-yellow-50 border-yellow-200', etiqueta: 'text-yellow-700', monto: 'text-yellow-800' };
      }
      return { caja: 'bg-green-50 border-green-200', etiqueta: 'text-green-600', monto: 'text-green-700' };
    },
    hayCambios() {
      return this.estadoComparable() !== this.snapshot;
    },
    // Abonos de este ingreso por folio (suma de los renglones del desglose)
    abonosPorFolio() {
      const factura = {};
      const nota = {};
      this.filas.forEach(fila => {
        const clave = this.claveFolio(fila.folio_factura);
        if (!clave) {
          return;
        }
        factura[clave] = this.redondear((factura[clave] || 0) + this.montoFacturaFila(fila));
        nota[clave] = this.redondear((nota[clave] || 0) + this.totalGpcFila(fila));
      });
      return { factura, nota };
    },
    seccionesDocumentos() {
      const armar = (mapa, abonos) => Object.keys(mapa)
        .filter(clave => abonos[clave] !== undefined)
        .map(clave => {
          const d = mapa[clave];
          const total = this.aNumero(d.total_facturado);
          const pagado = this.aNumero(d.pagado_previo);
          const pendiente = this.redondear(Math.max(0, total - pagado));
          const abono = this.redondear(abonos[clave] || 0);
          let queda = this.redondear(pendiente - abono);
          if (Math.abs(queda) < 0.01) {
            queda = 0;
          }
          return { folio: d.folio || clave, total_facturado: total, pagado_previo: pagado, pendiente, abono, queda };
        })
        .filter(d => d.total_facturado > 0);

      const secciones = [];
      if (this.mostrarGpc) {
        const notas = armar(this.documentosNota, this.abonosPorFolio.nota);
        if (notas.length) {
          secciones.push({ llave: 'notas', titulo: 'Notas de cargo (GPC)', documentos: notas });
        }
      }
      const facturas = armar(this.documentosFactura, this.abonosPorFolio.factura);
      if (facturas.length) {
        secciones.push({ llave: 'facturas', titulo: `Facturas de ${this.etiquetaFactura.toLowerCase()}`, documentos: facturas });
      }
      return secciones;
    }
  },
  watch: {

    opcionesCliente: {
      immediate: true,
      handler(lista) {
        this.clientesLocales = Array.isArray(lista) ? [...lista] : [];
      }
    },
    // Al activar "Desglose de anticipo" sin renglón de anticipo, se crea uno
    desgloseAnticipo(activo) {
      if (this.cargando || !this.esManzanillo) {
        return;
      }
      if (!activo) {
        // Se quita el renglón de anticipo que se creó automáticamente y aún no se guarda
        this.filas = this.filas.filter(f => !(f._esBolsa && !f.referencia_original));
        return;
      }
      if (this.filaBolsa) {
        return;
      }
      const bolsa = this.normalizarFila(null);
      bolsa.referencia = 'ANTICIPO CLIENTE';
      bolsa._esBolsa = true;
      this.filas.unshift(bolsa);
    },
    // Si cambia el total del desglose (al editar un monto o resolver una operación como 400+50),
    // el depósito se mueve lo mismo y se conserva el saldo a favor.
    // No aplica al cargar, con "Desglose de anticipo" (el anticipo grande absorbe la diferencia)
    // ni cuando el depósito ya se igualó al total (al traer montos del Sheet).
    totalDesglose(nuevo, anterior) {
      if (!this._seguirDeposito || this.cargando || this.bloqueado || !this.ingreso || (this.esManzanillo && this.desgloseAnticipo)) {
        return;
      }
      const deposito = this.aNumero(this.encabezado.monto_deposito);
      if (Math.abs(deposito - nuevo) < 0.005) {
        return;
      }
      this.encabezado.monto_deposito = this.redondear(deposito + (this.aNumero(nuevo) - this.aNumero(anterior)));
    },
    // Manzanillo: el anticipo del renglón grande siempre es lo que falta por desglosar
    restanteBolsa(nuevo) {
      if (this.filaBolsa && this.aNumero(this.filaBolsa.anticipo) !== nuevo) {
        this.filaBolsa.anticipo = nuevo;
      }
    }
  },
  mounted() {
    this.overflowOriginal = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    document.addEventListener('keydown', this.onKeydown);
    this.cargarSucursales();
    this.cargar();
  },
  beforeDestroy() {
    document.body.style.overflow = this.overflowOriginal;
    document.removeEventListener('keydown', this.onKeydown);
  },
  methods: {
    // Mismo catálogo que usa el registro de ingresos (/ingresos-conciliados/opciones)
    async cargarSucursales() {
      if (this.opcionesSucursal && this.opcionesSucursal.length) {
        return;
      }
      this.cargandoSucursales = true;
      try {
        const response = await axios.get('/ingresos-conciliados/opciones');
        this.sucursalesCargadas = (response.data && response.data.sucursales) || [];
      } catch (e) {
        console.error('No se pudieron cargar las sucursales', e);
      } finally {
        this.cargandoSucursales = false;
      }
    },
    async cargar() {
      this.cargando = true;
      this._seguirDeposito = false;
      this.errorCarga = '';
      try {
        const response = await axios.get(`/ingresos-conciliados/${this.ingresoId}/desglose`);
        this.ingreso = response.data.ingreso;
        this.tipo = response.data.tipo || 'general';
        this.bloqueado = !!response.data.bloqueado;
        this.moneda = response.data.moneda || 'MXN';
        this.filas = (response.data.filas || []).map(raw => this.normalizarFila(raw));
        this.desgloseAnticipo = this.tipo === 'manzanillo' && !!Number(this.ingreso.desglose_anticipo || 0);
        this.honorariosBloqueados = !!response.data.honorarios_bloqueados;
        this.cargarEncabezado();
        this.detallesAbiertos = [];
        this.snapshot = this.estadoComparable();
        // El depósito empieza a seguir al desglose ya cargado (no al pasar de 0 al total guardado)
        this.$nextTick(() => { this._seguirDeposito = true; });
        // Renglones que se acomodaron (pago directo a su concepto): se habilita Guardar para dejarlo en la base de datos
        if (this.filas.some(f => f._pdReparado)) {
          this.snapshot = '';
        }
        this.cargarDocumentosIngreso();
        if (!this.bloqueado) {
          this.cargarReferenciasSheet();
          // Ingresos sin método de pago: se lee del XML de honorarios de sus operaciones
          if (!this.encabezado.metodo_pago && this.filas.length) {
            this.leerMetodoPagoXml();
          }
        }
      } catch (error) {
        console.error('Error cargando desglose', error);
        this.errorCarga = (error.response && error.response.data && error.response.data.error)
          ? error.response.data.error
          : 'Revisa tu conexión e inténtalo de nuevo.';
      } finally {
        this.cargando = false;
      }
    },

    normalizarFila(raw) {
      const fila = {
        _uid: ++contadorUid,
        referencia_original: raw ? raw.referencia : null,
        referencia: raw ? (raw.referencia || '') : '',
        operacion_id: raw ? raw.operacion_id : null,
        operacion_type: raw ? (raw.operacion_type || 'GENERICO') : 'GENERICO',
        pedimento: raw ? (raw.pedimento || '') : '',
        fecha: raw && raw.fecha ? String(raw.fecha).substring(0, 10) : this.hoy(),
        enviar_complemento: raw ? !!Number(raw.enviar_complemento || 0) : false,
        complemento_pago_id: raw ? (raw.complemento_pago_id || null) : null,
        folio_factura: raw && raw.folio_factura ? String(raw.folio_factura) : '',
        honorarios_facturado: raw ? this.aNumero(raw.honorarios_facturado) : 0,
        gpc_facturado: raw ? this.aNumero(raw.gpc_facturado) : 0,
        _esBolsa: false,
        _buscando: false,
        _infoSheet: '',
        _infoSheetError: false
      };
      CAMPOS_NUMERICOS.forEach(campo => {
        fila[campo] = raw ? this.aNumero(raw[campo]) : 0;
      });
      CAMPOS_TEXTO.forEach(campo => {
        fila[campo] = raw && raw[campo] ? String(raw[campo]) : '';
      });
      fila.detalle_maniobras = this.normalizarDetalle(raw ? raw.detalle_maniobras : null);
      fila.pagos_directos = this.normalizarPagosDirectos(raw ? raw.pagos_directos : null);
      fila._pdReparado = this.integrarPagosDirectos(fila);
      fila.pagos_directos.forEach(pd => {
        const prov = PROVEEDORES.find(p => p.monto === pd.clave);
        if (prov && !fila[prov.estatus] && Math.abs(this.aNumero(fila[pd.clave]) - this.pagoDirectoDe(fila, pd.clave)) < 0.01) {
          fila[prov.estatus] = pd.estatus;
          if (!fila[prov.proveedor] && pd.proveedor) fila[prov.proveedor] = pd.proveedor;
          if (!fila[prov.factura] && pd.factura) fila[prov.factura] = pd.factura;
        }
      });
      return fila;
    },

    serializar() {
      return this.filas.map(f => {
        const salida = {
          referencia_original: f.referencia_original || null,
          referencia: String(f.referencia || '').trim(),
          fecha: this.esManzanillo ? (f.fecha || null) : null,
          enviar_complemento: this.esManzanillo && !!f.enviar_complemento && !this.filaBloqueada(f),
          operacion_id: f.operacion_id || null,
          operacion_type: f.operacion_type || 'GENERICO',
          folio_factura: f.folio_factura ? String(f.folio_factura).trim() : null,
          honorarios_facturado: this.redondear(this.aNumero(f.honorarios_facturado)),
          gpc_facturado: this.redondear(this.aNumero(f.gpc_facturado))
        };
        CAMPOS_NUMERICOS.forEach(campo => {
          salida[campo] = this.redondear(this.aNumero(f[campo]));
        });
        // Intshipperts: lo cobrado en la operación es la factura más el ALMAN
        if (this.tipo === 'intshipperts') {
          salida.monto_cfdi = this.redondear(salida.flete + salida.anticipo);
        }
        CAMPOS_TEXTO.forEach(campo => {
          salida[campo] = f[campo] ? String(f[campo]).trim() : '';
        });
        salida.detalle_maniobras = (f.detalle_maniobras || []).map(l => ({
          concepto: String(l.concepto || '').trim().toUpperCase() || 'MANIOBRAS',
          proveedor: String(l.proveedor || '').trim(),
          factura: String(l.factura || '').trim(),
          monto: this.redondear(this.aNumero(l.monto)),
          estatus: l.estatus || ''
        }));
        salida.pagos_directos = (f.pagos_directos || []).map(p => ({
          clave: p.clave,
          concepto: String(p.concepto || '').trim().toUpperCase(),
          proveedor: String(p.proveedor || '').trim(),
          factura: String(p.factura || '').trim(),
          monto: this.redondear(this.aNumero(p.monto)),
          estatus: p.estatus || 'PAGO DIRECTO'
        }));
        return salida;
      });
    },

    agregarFila() {
      const nueva = this.normalizarFila(null);
      this.filas.push(nueva);
    },

    async eliminarFila(index) {
      const fila = this.filas[index];
      if (this.filaBloqueada(fila) || this.esFilaBolsa(fila)) {
        return;
      }
      const tieneMontos = CAMPOS_NUMERICOS.some(campo => this.aNumero(fila[campo]) !== 0);

      if (tieneMontos || fila.referencia_original) {
        const result = await Swal.fire({
          title: '¿Quitar esta operación?',
          text: `Se quitará "${fila.referencia || 'sin referencia'}" del desglose al guardar los cambios.`,
          icon: 'warning',
          showCancelButton: true,
          confirmButtonColor: '#DC2626',
          cancelButtonColor: '#9CA3AF',
          confirmButtonText: 'Sí, quitar',
          cancelButtonText: 'Cancelar'
        });
        if (!result.isConfirmed) {
          return;
        }
      }

      this.detallesAbiertos = this.detallesAbiertos.filter(uid => uid !== fila._uid);
      this.filas.splice(index, 1);
    },

    alternarDetalle(uid) {
      if (this.detallesAbiertos.includes(uid)) {
        this.detallesAbiertos = this.detallesAbiertos.filter(u => u !== uid);
      } else {
        this.detallesAbiertos.push(uid);
      }
    },

    detalleAbierto(uid) {
      return this.detallesAbiertos.includes(uid);
    },

    etiquetaOperacion(fila) {
      const tipo = String(fila.operacion_type || '').toUpperCase();
      if (tipo.includes('IMPORTACION')) {
        return `Importación #${fila.operacion_id}`;
      }
      if (tipo.includes('EXPORTACION')) {
        return `Exportación #${fila.operacion_id}`;
      }
      return fila.referencia_original ? 'Sin operación vinculada' : 'Captura manual (nueva)';
    },

    lineasDeFila(fila) {
      const lineas = [];
      PROVEEDORES.forEach(prov => {
        if (prov.monto === 'maniobras' && this.tieneDetalle(fila)) {
          fila.detalle_maniobras.forEach(det => {
            lineas.push({
              key: fila._uid + '-man-' + det._uid,
              concepto: det.concepto,
              obj: det,
              esDetalle: true,
              campoMonto: 'monto',
              campoProveedor: 'proveedor',
              campoFactura: 'factura',
              campoEstatus: 'estatus',
              campoUsd: null,
              monedaFija: null
            });
          });
          return;
        }
        lineas.push({
          key: fila._uid + '-' + prov.monto,
          concepto: prov.concepto,
          obj: fila,
          esDetalle: false,
          campoMonto: prov.monto,
          campoProveedor: prov.proveedor,
          campoFactura: prov.factura,
          campoEstatus: prov.estatus,
          campoUsd: prov.montoUsd || null,
          monedaFija: prov.monedaFija || null
        });
      });
      return lineas;
    },

    normalizarPagosDirectos(valor) {
      let lista = valor;
      if (typeof lista === 'string') {
        try { lista = JSON.parse(lista); } catch (e) { lista = []; }
      }
      return Array.isArray(lista) ? lista.map(l => ({
        clave: this.clavePagoDirecto(l),
        concepto: String(l.concepto || '').toUpperCase(),
        proveedor: l.proveedor ? String(l.proveedor) : '',
        factura: l.factura ? String(l.factura) : '',
        monto: this.aNumero(l.monto),
        estatus: String(l.estatus || 'PAGO DIRECTO').toUpperCase() === 'HONORARIOS' ? 'HONORARIOS' : 'PAGO DIRECTO'
      })) : [];
    },

    // Renglones guardados antes de este cambio: el pago directo estaba fuera de su concepto.
    // Se pasa a su renglón (monto, proveedor, factura y estatus) para que se vea en Pagos a proveedores,
    // en el Excel y en el correo. Sigue sin sumar porque está en pagos_directos.
    integrarPagosDirectos(fila) {
      let cambio = false;
      (fila.pagos_directos || []).forEach(pd => {
        const prov = PROVEEDORES.find(p => p.monto === pd.clave);
        if (!prov) {
          return;
        }
        const monto = this.aNumero(pd.monto);

        if (pd.clave === 'maniobras' && Array.isArray(fila.detalle_maniobras) && fila.detalle_maniobras.length) {
          const yaEsta = fila.detalle_maniobras.some(l => Math.abs(this.aNumero(l.monto) - monto) < 0.01
            && String(l.proveedor || '').toUpperCase() === String(pd.proveedor || '').toUpperCase());
          if (!yaEsta) {
            fila.detalle_maniobras.push(this.nuevaLineaManiobra({
              concepto: pd.concepto || 'MANIOBRAS', proveedor: pd.proveedor, factura: pd.factura, monto, estatus: pd.estatus
            }));
            this.sincronizarManiobras(fila);
            cambio = true;
          }
          return;
        }

        // El concepto no trae el monto del pago directo: se agrega
        const otros = this.aNumero(fila[pd.clave]);
        const pdDelConcepto = this.pagoDirectoDe(fila, pd.clave);
        if (otros + 0.01 < pdDelConcepto) {
          fila[pd.clave] = this.redondear(otros + monto);
          if (!fila[prov.proveedor] && pd.proveedor) fila[prov.proveedor] = pd.proveedor;
          if (!fila[prov.factura] && pd.factura) fila[prov.factura] = pd.factura;
          if (!fila[prov.estatus] && otros < 0.01) fila[prov.estatus] = pd.estatus;
          cambio = true;
        }
      });
      return cambio;
    },

    // Columna a la que pertenece un pago directo (impuestos, eci, maniobras, flete, muestras, llc)
    clavePagoDirecto(pd) {
      const validas = ['impuestos', 'eci', 'maniobras', 'flete', 'muestras', 'llc'];
      const clave = String((pd && pd.clave) || '').toLowerCase();
      if (validas.includes(clave)) {
        return clave;
      }
      const c = String((pd && pd.concepto) || '').toUpperCase();
      if (c.includes('IMPUEST')) return 'impuestos';
      if (c.includes('ECI')) return 'eci';
      if (c.includes('MANIOBRA') || c.includes('FERROVIARIA') || c.includes('FUMIGACI')) return 'maniobras';
      if (c.includes('FLETE')) return 'flete';
      if (c.includes('MUESTRA')) return 'muestras';
      if (c.includes('LLC')) return 'llc';
      return null;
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
              return pd ? vm.redondear(vm.aNumero(fila[clave]) - pd) : fila[clave];
            },
            set(valor) {
              const pd = vm.pagoDirectoDe(fila, clave);
              fila[clave] = pd ? vm.redondear(vm.aNumero(valor) + pd) : valor;
            }
          });
        });
        Object.defineProperty(fila, '__vista', { value: vista, enumerable: false });
      }
      return fila.__vista;
    },

    // Monto de pago directo / honorarios de un concepto del renglón (se ve, pero no suma)
    pagoDirectoDe(fila, campo) {
      return this.redondear((fila.pagos_directos || [])
        .filter(p => p.clave === campo)
        .reduce((acc, p) => acc + this.aNumero(p.monto), 0));
    },

    // Línea de Pagos a proveedores con estatus de pago directo / honorarios
    esLineaPagoDirecto(linea) {
      return ESTATUS_NO_SUMAN.includes(String(linea.obj[linea.campoEstatus] || '').toUpperCase());
    },

    async descargarExcel() {
      if (this.exportando) {
        return;
      }

      // El Excel se arma con lo guardado en la base de datos
      if (!this.bloqueado && this.hayCambios) {
        const result = await Swal.fire({
          title: 'Hay cambios sin guardar',
          text: 'El Excel se genera con lo que está guardado. Guarda primero si quieres incluir los cambios.',
          icon: 'question',
          showCancelButton: true,
          confirmButtonColor: '#15803D',
          cancelButtonColor: '#9CA3AF',
          confirmButtonText: 'Descargar de todos modos',
          cancelButtonText: 'Cancelar'
        });
        if (!result.isConfirmed) {
          return;
        }
      }

      this.exportando = true;
      try {
        const response = await axios.get(`/ingresos-conciliados/${this.ingresoId}/desglose/excel`, {
          responseType: 'blob'
        });

        const disposicion = response.headers['content-disposition'] || '';
        const coincide = disposicion.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i);
        const nombre = coincide ? decodeURIComponent(coincide[1]) : `Pagos_proveedores_${this.ingresoId}.xlsx`;

        const url = URL.createObjectURL(response.data);
        const enlace = document.createElement('a');
        enlace.href = url;
        enlace.download = nombre;
        document.body.appendChild(enlace);
        enlace.click();
        enlace.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      } catch (error) {
        console.error('Error descargando el Excel', error);
        let mensaje = 'No se pudo generar el Excel.';

        // Con responseType 'blob' el error del servidor también llega como Blob
        if (error.response && error.response.data instanceof Blob) {
          try {
            const json = JSON.parse(await error.response.data.text());
            mensaje = json.error || mensaje;
          } catch (e) {
            // respuesta no JSON
          }
        }
        Swal.fire('No se pudo descargar', mensaje, 'error');
      } finally {
        this.exportando = false;
      }
    },

    // =====================================================================
    // REFERENCIAS DEL GOOGLE SHEET
    // =====================================================================
    async cargarReferenciasSheet() {
      if (!this.ingreso) {
        return;
      }
      this.cargandoSheet = true;
      this.errorSheet = '';
      try {
        const response = await axios.get('/ingresos-conciliados/listar-pedimentos', {
          params: {
            sucursal: this.ingreso.sucursal_origen,
            es_transportactics: this.tipo === 'transportactics',
            es_intshipperts: this.tipo === 'intshipperts'
          }
        });
        this.referenciasSheet = Array.isArray(response.data) ? response.data : [];
      } catch (error) {
        console.error('No se pudo cargar la lista del Sheet', error);
        this.referenciasSheet = [];
        this.errorSheet = (error.response && error.response.data && error.response.data.error)
          ? error.response.data.error
          : 'No se pudieron cargar las referencias del Sheet.';
      } finally {
        this.cargandoSheet = false;
      }
    },

    textoComparable(texto) {
      return String(texto || '')
        .toUpperCase()
        .normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/[^A-Z0-9 ]/g, ' ')
        .replace(/\b(SA|DE|CV|S|A|C|V|RL|SAPI|SC|THE|INC|LLC)\b/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
    },

    // El cliente del Sheet coincide con el del ingreso (contiene o primeras dos palabras iguales)
    coincideCliente(clienteSheet) {
      const a = this.textoComparable(clienteSheet);
      const b = this.textoComparable(this.ingreso ? this.ingreso.cliente_nombre : '');
      if (!a || !b) {
        return false;
      }
      if (a.includes(b) || b.includes(a)) {
        return true;
      }
      const pa = a.split(' ').slice(0, 2).join(' ');
      const pb = b.split(' ').slice(0, 2).join(' ');
      return pa.length >= 4 && pa === pb;
    },

    valorReferencia(fila) {
      const texto = String(fila.referencia || '').trim();
      return texto ? { label: texto } : null;
    },

    // Texto libre (Enter): se guarda tal cual, sin buscar montos
    referenciaManual(fila, texto) {
      const limpio = String(texto || '').trim();
      if (!limpio) {
        return;
      }
      fila.referencia = limpio;
      fila._infoSheet = '';
      fila._infoSheetError = false;
    },

    // Pedimento a buscar en buscar-sheet (misma idea que ModalNuevoIngreso)
    terminoBusqueda(opcion) {
      if (opcion.pedimento && /\d{6,8}/.test(String(opcion.pedimento))) {
        return String(opcion.pedimento).trim();
      }
      const texto = String(opcion.label || '');
      const conPatente = texto.match(/\d{4}\s*[-_/\s]\s*(\d{7})/);
      if (conPatente) {
        return conPatente[1];
      }
      const siete = texto.match(/\b\d{7}\b/);
      if (siete) {
        return siete[0];
      }
      return String(opcion.folio_sc || opcion.pedimento || texto).trim();
    },

    sucursalBusqueda() {
      let s = String(this.ingreso.sucursal_origen || '').toUpperCase();
      if (this.tipo === 'transportactics' && !s.includes('TRANSPORTACTIC')) {
        s = sinTipoOperacion(s) + ' TRANSPORTACTICS';
      } else if (this.tipo === 'intshipperts' && !s.includes('INTSHIPPERT')) {
        s = sinTipoOperacion(s) + ' INTSHIPPERTS';
      }
      return s;
    },

    async seleccionarReferencia(fila, opcion) {
      if (!opcion || opcion.isTag) {
        return;
      }
      const etiqueta = String(opcion.label || '').trim();
      const repetida = this.filas.some(f => f !== fila && String(f.referencia || '').trim().toUpperCase() === etiqueta.toUpperCase());
      if (repetida) {
        Swal.fire('Referencia repetida', `"${etiqueta}" ya está en el desglose.`, 'warning');
        return;
      }

      fila.referencia = etiqueta;
      fila._buscando = true;
      fila._infoSheet = this.soloVincularReferencia() ? 'Buscando operación y folio…' : 'Buscando montos y folio…';
      fila._infoSheetError = false;

      try {
        const response = await axios.post('/ingresos-conciliados/buscar-sheet', {
          pedimentos: [this.terminoBusqueda(opcion)],
          sucursal: this.sucursalBusqueda(),
          tipo_comprobante: ['CFDI', 'NOTA CARGO'],
          ingreso_id: this.ingreso.id,
          cliente: this.ingreso.cliente_nombre || opcion.cliente || null
        });
        this.aplicarResultadoSheet(fila, response.data || {}, opcion);
      } catch (error) {
        console.error('Error buscando la referencia en el Sheet', error);
        fila._infoSheetError = true;
        fila._infoSheet = (error.response && error.response.data && error.response.data.error)
          ? error.response.data.error + (this.soloVincularReferencia() ? '' : ' Captura los montos a mano.')
          : (this.soloVincularReferencia() ? 'No se pudo vincular la operación.' : 'No se pudieron obtener los montos. Captura los montos a mano.');
      } finally {
        fila._buscando = false;
      }
    },

    // Folio de la factura / nota de cargo: el de la operación, luego folio_sc, luego el de la opción
    folioDeResultado(op, datos, opcion) {
      const limpiar = v => String(v || '').replace(/[^0-9]/g, '').replace(/^0+/, '');
      const candidatos = [
        op && op.folio_factura,
        op && op.folio,
        String(datos.folio_sc || '').split(',')[0],
        opcion.folio_sc
      ];
      for (const c of candidatos) {
        const folio = limpiar(c);
        // 7 dígitos es un pedimento, no un folio
        if (folio && folio.length !== 7) {
          return folio;
        }
      }
      return '';
    },

    // Llena los montos de un renglón con lo que devolvió buscar-sheet (sucursales distintas a Manzanillo)
    llenarMontos(fila, fuente, conHonorariosNetos) {
      const claves = this.conceptos.map(c => c.key).filter(k => k !== 'monto_cfdi');
      claves.forEach(clave => {
        if (fuente[clave] !== undefined && fuente[clave] !== null) {
          fila[clave] = this.redondear(this.aNumero(fuente[clave]));
        }
      });

      if (this.tipo === 'transportactics') {
        fila.flete = this.redondear(this.aNumero(fuente.flete || fuente.honorarios || fuente.monto_cfdi));
        fila.monto_cfdi = fila.flete;
      } else if (this.tipo !== 'intshipperts') {
        const honorarios = conHonorariosNetos
          ? fuente.honorarios
          : (fuente.monto_cfdi !== undefined ? fuente.monto_cfdi : fuente.honorarios);
        fila.monto_cfdi = this.redondear(this.aNumero(honorarios));
      }

      // LLC en dólares: buscar-sheet lo regresa como "llc_usd"; en el desglose la columna es "monto_llc_usd"
      const llcUsd = [fuente.monto_llc_usd, fuente.llc_usd, fuente.llcUsd]
        .find(v => v !== undefined && v !== null && v !== '');
      if (llcUsd !== undefined) {
        fila.monto_llc_usd = this.redondear(this.aNumero(llcUsd));
      }

      CAMPOS_TEXTO.forEach(campo => {
        if (fuente[campo]) {
          fila[campo] = String(fuente[campo]);
        }
      });
      if (Array.isArray(fuente.detalle_maniobras) && fuente.detalle_maniobras.length > 0) {
        fila.detalle_maniobras = this.normalizarDetalle(fuente.detalle_maniobras);
        this.sincronizarManiobras(fila);
      }
      // Conceptos con PAGO DIRECTO / HONORARIOS en el Sheet: solo para Pagos a proveedores
      if (Array.isArray(fuente.pagos_directos)) {
        fila.pagos_directos = this.normalizarPagosDirectos(fuente.pagos_directos);
      }
    },

    // Con "Desglose de anticipo" (Manzanillo) solo se vincula operación y folio: los montos se desglosan
    // a mano del anticipo grande. En cualquier otro caso además se llenan los montos de la operación.
    soloVincularReferencia() {
      return this.esManzanillo && this.desgloseAnticipo;
    },

    aplicarResultadoSheet(fila, datos, opcion) {
      const operaciones = Array.isArray(datos.operaciones) ? datos.operaciones : [];
      const pedimentoBuscado = String(this.terminoBusqueda(opcion) || '').replace(/\D/g, '');

      const vincular = (renglon, op) => {
        renglon.operacion_id = op && op.id ? op.id : null;
        renglon.operacion_type = op && op.id && op.type ? op.type : 'GENERICO';
        renglon.pedimento = (op && op.pedimento) || opcion.pedimento || '';
        renglon.folio_factura = this.folioDeResultado(op, datos, opcion);
      };

      const partes = [];

      if (this.soloVincularReferencia()) {
        // La operación que corresponde al pedimento de la referencia
        const op = operaciones.find(o => pedimentoBuscado && String(o.pedimento || '').replace(/\D/g, '').endsWith(pedimentoBuscado))
          || operaciones[0]
          || null;
        vincular(fila, op);
      } else {
        const primera = operaciones[0] || null;
        vincular(fila, primera);

        if (operaciones.length <= 1) {
          // Una operación: totales de la búsqueda (honorarios ya sin lo abonado en otros ingresos)
          this.llenarMontos(fila, datos, true);
        } else {
          // Varias operaciones en la misma referencia: un renglón por operación
          this.llenarMontos(fila, primera, false);
          const indice = this.filas.indexOf(fila);
          operaciones.slice(1).forEach((op, i) => {
            const extra = this.normalizarFila(null);
            extra.referencia = `${opcion.label} (${op.pedimento || op.folio || i + 2})`;
            vincular(extra, op);
            this.llenarMontos(extra, op, false);
            this.filas.splice(indice + 1 + i, 0, extra);
          });
          partes.push(`se agregaron ${operaciones.length - 1} renglón(es) más, uno por operación`);
        }

        const folio = fila.folio_factura;
        const factura = (datos.facturas_honorarios || []).find(f => String(f.folio) === String(folio));
        const nota = (datos.notas_cargo || []).find(n => String(n.folio) === String(folio));
        if (factura) {
          partes.push(`factura ${folio}: pendiente ${this.formatearDinero(factura.pendiente)}`);
        }
        if (nota) {
          partes.push(`nota de cargo ${folio}: pendiente ${this.formatearDinero(nota.pendiente)}`);
        }
      }

      this.registrarDocumentos(datos.facturas_honorarios, datos.notas_cargo);

      // Método de pago leído del XML (si alguna factura es PPD, el ingreso es PPD)
      const metodoXml = String(datos.metodo_pago || '').toUpperCase().trim();
      if (metodoXml === 'PPD' || (metodoXml === 'PUE' && this.encabezado.metodo_pago !== 'PPD')) {
        this.encabezado.metodo_pago = metodoXml;
      }
      this.asignarFacturado(fila);
      this.filas.filter(f => f !== fila && f.folio_factura).forEach(f => this.asignarFacturado(f));

      partes.unshift(fila.operacion_id ? 'Operación vinculada' : 'No se encontró la operación en el sistema');
      if (!fila.folio_factura) {
        partes.push('sin folio de factura');
      }
      fila._infoSheetError = !fila.operacion_id || !fila.folio_factura;
      fila._infoSheet = partes.join(' · ') + '.';

      // Con montos cargados, el depósito se mueve a la suma del desglose (como en el registro de ingresos)
      if (!this.soloVincularReferencia()) {
        this.sincronizarDepositoConDesglose();
      }
    },

    // =====================================================================
    // PAGOS A CUENTA DE LAS FACTURAS
    // =====================================================================
    claveFolio(folio) {
      return String(folio || '').replace(/[^0-9]/g, '').replace(/^0+/, '');
    },

    // Lo que el renglón abona a la factura (honorarios; en Transportactics el flete; en Intshipperts factura + ALMAN)
    montoFacturaFila(fila) {
      if (this.tipo === 'transportactics') {
        return this.aNumero(fila.flete);
      }
      if (this.tipo === 'intshipperts') {
        return this.redondear(this.aNumero(fila.flete) + this.aNumero(fila.anticipo));
      }
      return this.aNumero(fila.monto_cfdi);
    },

    // Folios ya guardados en este ingreso (lo pagado antes excluye este ingreso)
    async cargarDocumentosIngreso() {
      try {
        const response = await axios.get(`/ingresos-conciliados/${this.ingresoId}/facturas-honorarios`);
        this.registrarDocumentos(response.data.facturas, response.data.notas);
      } catch (error) {
        console.error('No se pudieron cargar las facturas del ingreso', error);
      }
    },

    registrarDocumentos(facturas, notas) {
      const guardar = (destino, lista) => {
        (Array.isArray(lista) ? lista : []).forEach(d => {
          const clave = this.claveFolio(d.folio);
          if (!clave || this.aNumero(d.total_facturado) <= 0) {
            return;
          }
          this.$set(destino, clave, {
            folio: String(d.folio),
            total_facturado: this.aNumero(d.total_facturado),
            pagado_previo: this.aNumero(d.pagado_previo)
          });
        });
      };
      guardar(this.documentosFactura, facturas);
      guardar(this.documentosNota, notas);
    },

    // Total facturado del folio en el renglón (se guarda para volver a calcular lo pendiente al reabrir)
    asignarFacturado(fila) {
      const clave = this.claveFolio(fila.folio_factura);
      if (!clave) {
        return;
      }
      if (this.documentosFactura[clave]) {
        fila.honorarios_facturado = this.documentosFactura[clave].total_facturado;
      }
      if (this.documentosNota[clave]) {
        fila.gpc_facturado = this.documentosNota[clave].total_facturado;
      }
    },

    // Chip del renglón: si con este ingreso el folio se liquida o queda saldo
    estadoFolioFila(fila) {
      const clave = this.claveFolio(fila.folio_factura);
      if (!clave) {
        return null;
      }
      let encontrado = false;
      let queda = 0;
      let excede = 0;
      this.seccionesDocumentos.forEach(seccion => {
        const doc = seccion.documentos.find(d => this.claveFolio(d.folio) === clave);
        if (doc) {
          encontrado = true;
          if (doc.queda > 0) {
            queda += doc.queda;
          } else if (doc.queda < 0) {
            excede += -doc.queda;
          }
        }
      });
      if (!encontrado) {
        return null;
      }
      if (excede >= 0.01) {
        return { texto: `Excede ${this.formatearDinero(excede)}`, clase: 'bg-red-100 text-red-700' };
      }
      if (queda >= 0.01) {
        return { texto: `Queda ${this.formatearDinero(queda)}`, clase: 'bg-orange-100 text-orange-700' };
      }
      return { texto: 'Se liquida', clase: 'bg-green-100 text-green-700' };
    },

    // Lee PPD / PUE del XML de honorarios con una sola búsqueda de todas las referencias del ingreso
    async leerMetodoPagoXml() {
      const terminos = [...new Set(this.filas
        .filter(f => !this.esFilaBolsa(f))
        .map(f => this.terminoBusqueda({ label: f.referencia, pedimento: f.pedimento, folio_sc: f.folio_factura }))
        .map(t => String(t || '').trim())
        .filter(t => this.textoBuscable(t)))];
      if (!terminos.length) {
        return;
      }
      this.leyendoMetodoPago = true;
      try {
        const response = await axios.post('/ingresos-conciliados/buscar-sheet', {
          pedimentos: terminos,
          sucursal: this.sucursalBusqueda(),
          tipo_comprobante: ['CFDI'],
          ingreso_id: this.ingreso.id,
          cliente: this.ingreso.cliente_nombre || null
        });
        const metodo = String((response.data && response.data.metodo_pago) || '').toUpperCase().trim();
        if (metodo === 'PPD' || metodo === 'PUE') {
          this.encabezado.metodo_pago = metodo;
        }
      } catch (error) {
        console.error('No se pudo leer el método de pago del XML', error);
      } finally {
        this.leyendoMetodoPago = false;
      }
    },

    sincronizarDepositoConDesglose() {
      const total = this.redondear(this.totalDesglose);
      if (this.aNumero(this.encabezado.monto_deposito) !== total) {
        this.encabezado.monto_deposito = total;
      }
    },

    // Estado para saber si hay cambios sin guardar (renglones, datos del ingreso y check de desglose de anticipo)
    estadoComparable() {
      return JSON.stringify({
        filas: this.serializar(),
        desglose_anticipo: this.desgloseAnticipo,
        encabezado: this.serializarEncabezado()
      });
    },

    // =====================================================================
    // DATOS DEL INGRESO
    // =====================================================================
    cargarEncabezado() {
      const i = this.ingreso || {};
      const tipo = String(i.tipo_comprobante || '');
      let tipos = [];
      if (tipo === 'Ambos') {
        tipos = ['CFDI', 'Nota Cargo'];
      } else if (tipo === 'CFDI' || tipo === 'Nota Cargo') {
        tipos = [tipo];
      }

      let cliente = null;
      if (i.cliente_id) {
        cliente = this.clientesLocales.find(c => String(c.id) === String(i.cliente_id))
          || { id: i.cliente_id, nombre: i.cliente_nombre || '' };
      } else if (i.cliente_nombre) {
        cliente = { id: 'nuevo_actual', nombre: i.cliente_nombre };
      }
      if (cliente && !this.clientesLocales.some(c => String(c.id) === String(cliente.id))) {
        this.clientesLocales.push(cliente);
      }

      // "NOGALES IMPO/EXPO" → ciudad NOGALES + tipos IMPO y EXPO
      const partes = partirSucursal(i.sucursal_origen);

      this.encabezado = {
        sucursal_base: partes.base || null,
        tipos_operacion: partes.tipos.length ? partes.tipos : ['IMPO'],
        servicio: partes.servicio,
        fecha: i.fecha ? String(i.fecha).substring(0, 10) : null,
        banco_receptor: i.banco_receptor || null,
        monto_deposito: this.aNumero(i.monto_deposito),
        tipos_comprobante: tipos,
        metodo_pago: ['PPD', 'PUE'].includes(String(i.metodo_pago || '').toUpperCase()) ? String(i.metodo_pago).toUpperCase() : null,
        cliente
      };
      this._tipoComprobanteOriginal = tipo;
    },

    serializarEncabezado() {
      const e = this.encabezado;
      const tipos = e.tipos_comprobante || [];
      let tipoComprobante = this._tipoComprobanteOriginal || null;
      if (tipos.includes('CFDI') && tipos.includes('Nota Cargo')) {
        tipoComprobante = 'Ambos';
      } else if (tipos.length === 1) {
        tipoComprobante = tipos[0];
      }

      const salida = {
        sucursal_origen: this.sucursalEncabezado || null,
        fecha: e.fecha || null,
        banco_receptor: e.banco_receptor || null,
        monto_deposito: this.redondear(this.aNumero(e.monto_deposito)),
        tipo_comprobante: tipoComprobante,
        metodo_pago: e.metodo_pago || null,
        cliente_id: null,
        nuevo_cliente_nombre: null
      };
      if (e.cliente) {
        if (String(e.cliente.id).startsWith('nuevo_')) {
          salida.nuevo_cliente_nombre = e.cliente.nombre;
        } else {
          salida.cliente_id = e.cliente.id;
        }
      }
      return salida;
    },

    // Importación, exportación o las dos; siempre queda al menos una
    alternarTipoOperacion(tipo) {
      const actuales = this.encabezado.tipos_operacion.includes(tipo)
        ? this.encabezado.tipos_operacion.filter(t => t !== tipo)
        : this.encabezado.tipos_operacion.concat(tipo);
      if (actuales.length === 0) {
        return;
      }
      this.encabezado.tipos_operacion = ['IMPO', 'EXPO'].filter(t => actuales.includes(t));
    },

    // Misma regla que detectarTipoDesglose() del controlador
    tipoDesgloseDe(sucursal) {
      const s = String(sucursal || '').toUpperCase();
      if (s.includes('INTSHIPPERT')) {
        return 'intshipperts';
      }
      if (s.includes('TRANSPORTACTIC')) {
        return 'transportactics';
      }
      if (s.includes('MANZANILLO') || s.includes('ZLO')) {
        return 'manzanillo';
      }
      return 'general';
    },

    agregarClienteManual(nombre) {
      const nuevo = { id: 'nuevo_' + Date.now(), nombre: String(nombre || '').toUpperCase().trim() };
      if (!nuevo.nombre) {
        return;
      }
      this.clientesLocales.push(nuevo);
      this.encabezado.cliente = nuevo;
    },

    // Texto libre en "Agregar referencias": acepta varias separadas por coma, punto y coma o salto de línea
    agregarReferenciaLibre(texto) {
      const fragmentos = String(texto || '').split(/[,;\n\r\t]+/).map(t => t.trim()).filter(Boolean);
      const elegidas = new Set(this.referenciasNuevas.map(r => String(r.label).toUpperCase()));
      fragmentos.forEach(fragmento => {
        const clave = fragmento.toUpperCase();
        if (elegidas.has(clave)) {
          return;
        }
        // Si existe en el Sheet (por etiqueta, folio SC o pedimento) se usa esa opción
        const delSheet = this.opcionSheetPorTexto(fragmento);
        if (delSheet && elegidas.has(String(delSheet.label).toUpperCase())) {
          return;
        }
        this.referenciasNuevas.push(delSheet || { label: fragmento, _libre: true });
        if (delSheet) {
          elegidas.add(String(delSheet.label).toUpperCase());
        }
        elegidas.add(clave);
      });
    },

    // Busca en la lista del Sheet la opción que corresponde a un folio / pedimento escrito a mano
    opcionSheetPorTexto(texto) {
      const clave = String(texto || '').trim().toUpperCase();
      if (!clave) {
        return null;
      }
      const exacta = this.referenciasSheet.find(o => String(o.label).trim().toUpperCase() === clave);
      if (exacta) {
        return exacta;
      }
      const soloDigitos = v => String(v || '').replace(/\D/g, '').replace(/^0+/, '');
      const sinEspacios = v => String(v || '').toUpperCase().replace(/\s+/g, '');
      const digitos = soloDigitos(clave);
      return this.referenciasSheet.find(o => {
        if (sinEspacios(o.folio_sc) === sinEspacios(clave) || sinEspacios(o.pedimento) === sinEspacios(clave)) {
          return true;
        }
        if (digitos.length >= 4) {
          return soloDigitos(o.folio_sc) === digitos || soloDigitos(o.pedimento) === digitos || soloDigitos(o.folio_tr) === digitos;
        }
        return false;
      }) || null;
    },

    // ¿El texto libre parece folio o pedimento? (lleva números). "ANTICIPO CLIENTE" no se busca.
    textoBuscable(texto) {
      return /\d{3,}/.test(String(texto || ''));
    },

    // Un renglón por cada referencia elegida. Al agregar se busca la información de cada folio:
    // las del Sheet y también las escritas a mano que traen folio / pedimento.
    async agregarReferenciasSeleccionadas() {
      if (this.referenciasNuevas.length === 0) {
        return;
      }
      const existentes = new Set(this.filas.map(f => String(f.referencia || '').trim().toUpperCase()));
      const repetidas = [];
      const pendientes = [];

      this.referenciasNuevas.forEach(opcion => {
        const etiqueta = String(opcion.label || '').trim();
        if (!etiqueta) {
          return;
        }
        if (existentes.has(etiqueta.toUpperCase())) {
          repetidas.push(etiqueta);
          return;
        }
        existentes.add(etiqueta.toUpperCase());

        // Se reutiliza un renglón vacío (sin referencia ni montos) si lo hay
        let fila = this.filas.find(f => !String(f.referencia || '').trim()
          && !this.filaBloqueada(f) && !this.esFilaBolsa(f)
          && CAMPOS_NUMERICOS.every(c => this.aNumero(f[c]) === 0));
        if (!fila) {
          fila = this.normalizarFila(null);
          this.filas.push(fila);
        }
        fila.referencia = etiqueta;
        if (!opcion._libre) {
          pendientes.push({ fila, opcion });
        } else if (this.textoBuscable(etiqueta)) {
          // Folio escrito a mano: se busca igual en buscar-sheet
          pendientes.push({ fila, opcion: { label: etiqueta, folio_sc: etiqueta, pedimento: /^\d{7}$/.test(etiqueta) ? etiqueta : '' } });
        }
      });

      this.referenciasNuevas = [];

      if (pendientes.length) {
        this.agregandoReferencias = true;
        this.progresoReferencias = { hechas: 0, total: pendientes.length };
        try {
          if (pendientes.length === 1) {
            await this.seleccionarReferencia(pendientes[0].fila, pendientes[0].opcion);
          } else {
            // Igual que en el registro de ingresos: una sola búsqueda con todas las referencias
            const resuelto = await this.buscarReferenciasEnLote(pendientes);
            if (!resuelto) {
              // Si la búsqueda conjunta falla, se busca cada una por separado
              await this.buscarReferenciasPorSeparado(pendientes);
            }
          }
          this.progresoReferencias.hechas = pendientes.length;
        } finally {
          this.agregandoReferencias = false;
        }
      }

      const sinDatos = pendientes.filter(p => p.fila._infoSheetError).map(p => p.fila.referencia);
      if (repetidas.length) {
        Swal.fire('Referencias repetidas', `Ya estaban en el desglose: ${repetidas.join(', ')}`, 'info');
      } else if (sinDatos.length) {
        Swal.fire({
          title: 'Revisa estas referencias',
          text: `No se encontró la operación o el folio de: ${sinDatos.join(', ')}. Puedes capturar los montos a mano.`,
          icon: 'warning',
          toast: true,
          position: 'top-end',
          timer: 5000,
          showConfirmButton: false
        });
      }
    },

    // Una búsqueda en buscar-sheet con todas las referencias; cada operación se reparte a su renglón.
    // Regresa false si la búsqueda falla (para buscarlas por separado).
    async buscarReferenciasEnLote(pendientes) {
      pendientes.forEach(({ fila }) => {
        fila._buscando = true;
        fila._infoSheet = 'Buscando…';
        fila._infoSheetError = false;
      });

      let datos;
      try {
        const response = await axios.post('/ingresos-conciliados/buscar-sheet', {
          pedimentos: [...new Set(pendientes.map(p => this.terminoBusqueda(p.opcion)).filter(Boolean))],
          sucursal: this.sucursalBusqueda(),
          tipo_comprobante: ['CFDI', 'NOTA CARGO'],
          ingreso_id: this.ingreso.id,
          cliente: this.ingreso.cliente_nombre || null
        });
        datos = response.data || {};
      } catch (error) {
        console.error('Falló la búsqueda conjunta; se buscará cada referencia por separado', error);
        pendientes.forEach(({ fila }) => {
          fila._buscando = false;
          fila._infoSheet = '';
        });
        return false;
      }

      const operaciones = Array.isArray(datos.operaciones) ? datos.operaciones : [];
      const usadas = new Set();
      const soloVincular = this.soloVincularReferencia();

      this.registrarDocumentos(datos.facturas_honorarios, datos.notas_cargo);
      const metodoXml = String(datos.metodo_pago || '').toUpperCase().trim();
      if (metodoXml === 'PPD' || (metodoXml === 'PUE' && this.encabezado.metodo_pago !== 'PPD')) {
        this.encabezado.metodo_pago = metodoXml;
      }

      pendientes.forEach(({ fila, opcion }) => {
        const op = this.operacionDeReferencia(opcion, operaciones, usadas);
        if (op) {
          usadas.add(op);
          fila.operacion_id = op.id || null;
          fila.operacion_type = op.id && op.type ? op.type : 'GENERICO';
          fila.pedimento = op.pedimento || opcion.pedimento || '';
          fila.folio_factura = this.folioDeResultado(op, {}, opcion);
          if (!soloVincular) {
            this.llenarMontos(fila, op, false);
          }
        } else {
          fila.pedimento = opcion.pedimento || '';
          fila.folio_factura = this.folioDeResultado(null, {}, opcion);
        }
        this.asignarFacturado(fila);

        const partes = [op && fila.operacion_id ? 'Operación vinculada' : 'No se encontró la operación en el sistema'];
        if (!fila.folio_factura) {
          partes.push('sin folio de factura');
        }
        fila._infoSheetError = !fila.operacion_id || !fila.folio_factura;
        fila._infoSheet = partes.join(' · ') + '.';
        fila._buscando = false;
      });

      if (!soloVincular) {
        this.limitarFacturaAPendiente(pendientes.map(p => p.fila));
        this.sincronizarDepositoConDesglose();
      }
      return true;
    },

    async buscarReferenciasPorSeparado(pendientes) {
      let siguiente = 0;
      const trabajador = async () => {
        while (siguiente < pendientes.length) {
          const { fila, opcion } = pendientes[siguiente++];
          await this.seleccionarReferencia(fila, opcion);
          this.progresoReferencias.hechas++;
        }
      };
      const cuantos = Math.min(BUSQUEDAS_SIMULTANEAS, pendientes.length);
      await Promise.all(Array.from({ length: cuantos }, trabajador));
    },

    // Operación de la búsqueda que corresponde a una referencia (por pedimento o por folio)
    operacionDeReferencia(opcion, operaciones, usadas) {
      const digitos = v => String(v || '').replace(/\D/g, '');
      const termino = digitos(this.terminoBusqueda(opcion));
      const etiqueta = String(opcion.label || '').toUpperCase();
      const folioOpcion = this.claveFolio(opcion.folio_sc);

      const candidatas = operaciones.filter(o => o && !usadas.has(o));
      return candidatas.find(o => termino.length >= 6 && digitos(o.pedimento).endsWith(termino))
        || candidatas.find(o => {
          const ped = (String(o.pedimento || '').match(/\d{7}/) || [])[0];
          return ped && etiqueta.includes(ped);
        })
        || candidatas.find(o => {
          const folioOp = this.claveFolio(o.folio_factura || o.folio);
          return folioOp && folioOp.length !== 7 && (folioOp === termino.replace(/^0+/, '') || folioOp === folioOpcion);
        })
        || null;
    },

    // Una factura se abona una sola vez: lo que se agregue no pasa de lo pendiente del folio
    limitarFacturaAPendiente(filasNuevas) {
      const campo = this.campoFactura;
      const nuevas = new Set(filasNuevas);
      const usado = {};
      this.filas.filter(f => !nuevas.has(f)).forEach(f => {
        const clave = this.claveFolio(f.folio_factura);
        if (clave) {
          usado[clave] = (usado[clave] || 0) + this.aNumero(f[campo]);
        }
      });
      filasNuevas.forEach(fila => {
        const clave = this.claveFolio(fila.folio_factura);
        const doc = clave ? this.documentosFactura[clave] : null;
        if (!doc) {
          return;
        }
        const pendiente = Math.max(0, this.aNumero(doc.total_facturado) - this.aNumero(doc.pagado_previo) - (usado[clave] || 0));
        const monto = this.redondear(Math.min(this.aNumero(fila[campo]), pendiente));
        fila[campo] = monto;
        if (this.tipo === 'transportactics') {
          fila.monto_cfdi = monto;
        }
        usado[clave] = (usado[clave] || 0) + monto;
      });
    },

    // Columna de factura bloqueada por complemento timbrado
    esFacturaBloqueada(campo) {
      return this.honorariosBloqueados && campo === this.campoFactura;
    },

    // Operación guardada que lleva factura en el complemento timbrado: no se quita ni se cambia su referencia
    filaConFacturaTimbrada(fila) {
      return this.honorariosBloqueados && !!fila.referencia_original && this.aNumero(fila[this.campoFactura]) > 0;
    },

    hoy() {
      const d = new Date();
      const mm = String(d.getMonth() + 1).padStart(2, '0');
      const dd = String(d.getDate()).padStart(2, '0');
      return `${d.getFullYear()}-${mm}-${dd}`;
    },

    // Renglón con complemento ya generado: no se edita ni se borra
    filaBloqueada(fila) {
      return !!fila.complemento_pago_id;
    },

    // Renglón del anticipo grande (Manzanillo): referencia "ANTICIPO…" y sin operación vinculada
    esFilaBolsa(fila) {
      if (this.tipo !== 'manzanillo' || !this.desgloseAnticipo || !fila) {
        return false;
      }
      if (fila._esBolsa) {
        return true;
      }
      const sinOperacion = !fila.operacion_id || String(fila.operacion_type || '').toUpperCase().includes('GENERICO');
      // Solo renglones ya guardados: así no se bloquea la referencia mientras se escribe
      return sinOperacion && String(fila.referencia_original || '').toUpperCase().includes('ANTICIPO');
    },

    // Total de un renglón: conceptos del GPC + honorarios (monto_cfdi)
    totalFila(fila) {
      return this.redondear(this.totalGpcFila(fila) + this.aNumero(fila.monto_cfdi));
    },

    totalFilaSinAnticipo(fila) {
      return this.redondear(this.totalFila(fila) - this.aNumero(fila.anticipo));
    },

    monedaLinea(linea) {
      return linea.monedaFija || this.moneda;
    },

    montoLinea(linea) {
      return this.aNumero(linea.obj[linea.campoUsd || linea.campoMonto]);
    },

    lineaVacia(linea) {
      const sinMonto = this.montoLinea(linea) === 0 && this.aNumero(linea.obj[linea.campoMonto]) === 0;
      const sinProveedor = String(linea.obj[linea.campoProveedor] || '').trim() === '';
      return sinMonto && sinProveedor;
    },

    normalizarDetalle(valor) {
      let lista = valor;
      if (typeof lista === 'string') {
        try { lista = JSON.parse(lista); } catch (e) { lista = []; }
      }
      return Array.isArray(lista) ? lista.map(l => this.nuevaLineaManiobra(l)) : [];
    },

    nuevaLineaManiobra(l = {}) {
      return {
        _uid: ++contadorUid,
        concepto: String(l.concepto || 'MANIOBRAS').toUpperCase(),
        proveedor: l.proveedor ? String(l.proveedor) : '',
        factura: l.factura ? String(l.factura) : '',
        monto: this.aNumero(l.monto),
        estatus: l.estatus || ''
      };
    },

    tieneDetalle(fila) {
      return Array.isArray(fila.detalle_maniobras) && fila.detalle_maniobras.length > 0;
    },

    sincronizarManiobras(fila) {
      if (this.tieneDetalle(fila)) {
        fila.maniobras = this.redondear(fila.detalle_maniobras.reduce((acc, l) => acc + this.aNumero(l.monto), 0));
      }
    },

    // Líneas de maniobras que sí se cobran (sin pago directo / honorarios)
    lineasManiobrasCobradas(fila) {
      return (fila.detalle_maniobras || []).filter(l => !ESTATUS_NO_SUMAN.includes(String(l.estatus || '').toUpperCase())).length;
    },

    // Se editó el total de maniobras: el detalle (Pagos a proveedores) se ajusta para seguir sumando lo mismo.
    // Con un concepto, toma el monto completo; con varios, la diferencia va al último.
    ajustarDetalleManiobras(fila) {
      if (!this.tieneDetalle(fila)) {
        return;
      }
      // Las líneas de pago directo / honorarios no se tocan: lo escrito en la tabla es lo que sí se cobra
      const esPd = l => ESTATUS_NO_SUMAN.includes(String(l.estatus || '').toUpperCase());
      const montoPd = fila.detalle_maniobras.filter(esPd).reduce((acc, l) => acc + this.aNumero(l.monto), 0);
      const cobrado = this.redondear(this.aNumero(fila.maniobras) - montoPd);
      const lineas = fila.detalle_maniobras.filter(l => !esPd(l));

      if (lineas.length === 0) {
        if (cobrado !== 0) {
          fila.detalle_maniobras.push(this.nuevaLineaManiobra({ concepto: 'MANIOBRAS', monto: cobrado }));
        }
        return;
      }
      if (lineas.length === 1) {
        lineas[0].monto = cobrado;
        return;
      }
      const otras = lineas.slice(0, -1).reduce((acc, l) => acc + this.aNumero(l.monto), 0);
      lineas[lineas.length - 1].monto = this.redondear(cobrado - otras);
    },

    agregarLineaManiobra(fila) {
      // Si aún no hay detalle, la maniobra actual se vuelve la primera línea
      if (!this.tieneDetalle(fila) && (this.aNumero(fila.maniobras) !== 0 || fila.proveedor_maniobras)) {
        fila.detalle_maniobras.push(this.nuevaLineaManiobra({
          concepto: 'MANIOBRAS',
          proveedor: fila.proveedor_maniobras,
          factura: fila.factura_maniobras,
          monto: fila.maniobras,
          estatus: fila.estatus_pago_maniobras
        }));
      }
      fila.detalle_maniobras.push(this.nuevaLineaManiobra({ concepto: 'FERROVIARIAS' }));
      this.sincronizarManiobras(fila);
    },

    quitarLineaManiobra(fila, linea) {
      fila.detalle_maniobras = fila.detalle_maniobras.filter(l => l._uid !== linea._uid);
      this.sincronizarManiobras(fila);
    },

    // La referencia suele venir como "FOLIO SC - PEDIMENTO - CLIENTE"; se muestra solo el folio
    folioScDeFila(fila) {
      const texto = String(fila.referencia || '').trim();
      if (!texto) {
        return '—';
      }
      return texto.split(' - ')[0].trim();
    },

    claseEstatus(estatus) {
      if (estatus === 'PAGADO POR ANT') {
        return 'bg-yellow-300 border-yellow-400 text-gray-900';
      }
      if (estatus === 'PAGADO') {
        return 'bg-green-100 border-green-300 text-green-800';
      }
      if (ESTATUS_NO_SUMAN.includes(estatus)) {
        return 'bg-sky-100 border-sky-300 text-sky-800';
      }
      return 'bg-white border-gray-300 text-gray-600';
    },

    totalGpcFila(fila) {
      return this.redondear(this.conceptosGpc.reduce((acc, campo) => acc + this.aNumero(fila[campo]) - this.pagoDirectoDe(fila, campo), 0));
    },

    registradoEnIngreso(concepto) {
      if (!this.ingreso) {
        return 0;
      }
      const campo = concepto.campoIngreso || concepto.key;
      return this.aNumero(this.ingreso[campo]);
    },

    coincideConIngreso(concepto) {
      return Math.abs(this.registradoEnIngreso(concepto) - this.sumas[concepto.key]) < 0.01;
    },

    async guardar() {
      if (!this.encabezado.banco_receptor) {
        Swal.fire('Falta información', 'Selecciona el banco receptor del ingreso.', 'warning');
        return;
      }
      const datos = this.serializar();

      if (datos.some(f => f.referencia === '')) {
        Swal.fire('Falta información', 'Todas las operaciones necesitan una referencia (pedimento o contenedor).', 'warning');
        return;
      }

      const referencias = datos.map(f => f.referencia.toUpperCase());
      const repetidas = referencias.filter((ref, i) => referencias.indexOf(ref) !== i);
      if (repetidas.length > 0) {
        Swal.fire('Referencias repetidas', `La referencia "${repetidas[0]}" aparece más de una vez. Cada operación debe tener una referencia distinta.`, 'warning');
        return;
      }

      this.guardando = true;
      try {
        const response = await axios.put(`/ingresos-conciliados/${this.ingresoId}/desglose`, {
          filas: datos,
          encabezado: this.serializarEncabezado(),
          recalcular_totales: this.recalcularTotales,
          desglose_anticipo: this.esManzanillo ? this.desgloseAnticipo : false
        });

        Swal.fire({
          title: 'Desglose guardado',
          text: response.data.message || 'Los cambios se guardaron correctamente.',
          icon: 'success',
          toast: true,
          position: 'top-end',
          timer: 2500,
          showConfirmButton: false
        });

        this.$emit('desglose-actualizado', response.data);
      } catch (error) {
        console.error('Error guardando desglose', error);
        let mensaje = 'No se pudo guardar el desglose.';
        if (error.response && error.response.data) {
          if (error.response.data.error) {
            mensaje = error.response.data.error;
          } else if (error.response.data.errors) {
            const primerError = Object.values(error.response.data.errors)[0];
            mensaje = Array.isArray(primerError) ? primerError[0] : String(primerError);
          }
        }
        Swal.fire('No se guardaron los cambios', mensaje, 'error');
      } finally {
        this.guardando = false;
      }
    },

    async intentarCerrar() {
      if (this.guardando) {
        return;
      }
      if (!this.bloqueado && !this.cargando && this.hayCambios) {
        const result = await Swal.fire({
          title: '¿Descartar los cambios?',
          text: 'Hay cambios en el desglose que no se han guardado.',
          icon: 'question',
          showCancelButton: true,
          confirmButtonColor: '#DC2626',
          cancelButtonColor: '#2A3A4D',
          confirmButtonText: 'Descartar',
          cancelButtonText: 'Seguir editando'
        });
        if (!result.isConfirmed) {
          return;
        }
      }
      this.$emit('close');
    },

    onKeydown(evento) {
      if (evento.key === 'Escape' && !Swal.isVisible()) {
        this.intentarCerrar();
      }
    },

    aNumero(valor) {
      if (valor === null || valor === undefined || valor === '') {
        return 0;
      }
      if (typeof valor === 'number') {
        return isNaN(valor) ? 0 : valor;
      }
      const limpio = String(valor).replace(/[$,\s]/g, '');
      const numero = parseFloat(limpio);
      return isNaN(numero) ? 0 : numero;
    },

    redondear(valor) {
      return Math.round((Number(valor) || 0) * 100) / 100;
    },

    formatearDinero(monto) {
      return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: 2
      }).format(parseFloat(monto) || 0);
    }
  }
};
</script>

<style scoped>
/* Datos del ingreso: todos los controles a la misma altura */
.campo-etiqueta {
  display: block;
  margin-bottom: 0.375rem;
  font-size: 0.8rem;
  font-weight: 800;
  color: #6b7280;
  text-transform: uppercase;
  letter-spacing: 0.02em;
}
.campo-control {
  width: 100%;
  height: 42px;
  padding: 0 0.75rem;
  border: 1px solid #d1d5db;
  border-radius: 0.375rem;
  background-color: #fff;
  font-size: 15px;
  font-weight: 600;
  color: #1f2937;
}
.campo-monto {
  text-align: right;
  font-size: 17px;
  font-weight: 900;
  color: #6d28d9;
}
.campo-control:focus {
  outline: none;
  box-shadow: 0 0 0 2px #3b82f6;
}
.campo-control:disabled {
  background-color: #f3f4f6;
}
.fila-datos-ingreso {
  display: grid;
  grid-template-columns: minmax(170px, 1.1fr) minmax(150px, 0.9fr) minmax(190px, 1.1fr) minmax(220px, 1.5fr) minmax(320px, 2.4fr);
  gap: 1rem;
  align-items: start;
}
@media (max-width: 1279px) {
  .fila-datos-ingreso {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .fila-datos-ingreso__cliente,
  .fila-datos-ingreso__referencias {
    grid-column: span 2;
  }
}
.etiqueta-metodo {
  padding: 2px 10px;
  border-radius: 9999px;
  background: #E0E7FF;
  color: #3730A3;
  font-size: 0.9rem;
  font-weight: 900;
}
.etiqueta-metodo--vacio {
  background: #FEF3C7;
  color: #B45309;
  font-weight: 700;
}
.chip-tipo {
  display: inline-flex;
  align-items: center;
  padding: 3px 12px;
  border-radius: 9999px;
  border: 1px solid #d1d5db;
  background: #fff;
  color: #4b5563;
  font-size: 0.85rem;
  font-weight: 800;
  transition: background-color 0.15s, border-color 0.15s, color 0.15s;
}
.chip-tipo:hover:not(:disabled) {
  border-color: #00C09F;
}
.chip-tipo--activo {
  background: #00C09F;
  border-color: #00C09F;
  color: #fff;
}
.chip-tipo:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
.etiqueta-pago-directo {
  display: inline-block;
  min-width: 150px;
  padding: 6px 10px;
  border-radius: 0.375rem;
  background: #E0F2FE;
  color: #0369A1;
  font-weight: 800;
  text-align: center;
}
.fila-pago-directo {
  background-color: #F0F9FF;
  color: #6b7280;
}
.etiqueta-servicio {
  padding: 2px 10px;
  border-radius: 9999px;
  background: #E6F9F5;
  color: #00866F;
  font-size: 0.85rem;
  font-weight: 800;
}
.multiselect-compacto ::v-deep .multiselect__option--selected.multiselect__option--highlight {
  background: #00C09F;
  color: #fff;
}
.multiselect-compacto {
  min-height: 42px;
}
.multiselect-compacto ::v-deep .multiselect__tags {
  min-height: 42px;
  padding: 8px 40px 0 12px;
  border-color: #d1d5db;
  border-radius: 0.375rem;
  font-size: 15px;
}
.multiselect-compacto ::v-deep .multiselect__single,
.multiselect-compacto ::v-deep .multiselect__input,
.multiselect-compacto ::v-deep .multiselect__placeholder {
  font-size: 15px;
  font-weight: 700;
  color: #1f2937;
  margin-bottom: 8px;
  padding-top: 0;
  min-height: 0;
  line-height: 1.5;
}
.multiselect-compacto ::v-deep .multiselect__placeholder {
  color: #9ca3af;
  font-weight: 500;
}
.multiselect-compacto ::v-deep .multiselect__select {
  height: 40px;
}
.multiselect-compacto ::v-deep .multiselect__tag {
  margin-bottom: 6px;
}
.campo-etiqueta.mb-0 {
  margin-bottom: 0;
}
/* Agregar referencias: select + botón en la misma línea */
.fila-referencias {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
}
.fila-referencias__select {
  flex: 1 1 0%;
  min-width: 0;
}
.fila-referencias__select ::v-deep .multiselect__tag {
  background-color: #2A3A4D;
  font-weight: 700;
}
.fila-referencias__select ::v-deep .multiselect__content-wrapper {
  z-index: 60;
}
.boton-agregar {
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  height: 42px;
  padding: 0 1rem;
  border-radius: 0.375rem;
  background-color: #00C09F;
  color: #fff;
  font-size: 15px;
  font-weight: 800;
  white-space: nowrap;
  transition: background-color 0.15s, opacity 0.15s;
}
.boton-agregar:hover:not(:disabled) {
  background-color: #00a88b;
}
.boton-agregar:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
.boton-agregar__contador {
  min-width: 22px;
  height: 22px;
  padding: 0 6px;
  border-radius: 9999px;
  background-color: #fff;
  color: #007a65;
  font-size: 13px;
  line-height: 22px;
  text-align: center;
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
input[type=number]::-webkit-inner-spin-button,
input[type=number]::-webkit-outer-spin-button {
  -webkit-appearance: none;
  margin: 0;
}

input[type=number] {
  -moz-appearance: textfield;
}
</style>