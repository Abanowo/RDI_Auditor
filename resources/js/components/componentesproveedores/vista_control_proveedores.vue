<template>
  <div class="flex flex-col min-h-screen font-sans text-gray-800 p-8 lg:p-12 custom-datepicker"
    style="background-color: #F4F6F9;">

    <div class="flex flex-wrap items-center gap-6 mb-6">
      <div class="flex bg-white border border-gray-200 rounded-lg p-2 shadow-sm items-center gap-2">
        <button @click="opType = 'TODOS'; buscarDatos()"
          :class="['px-6 py-3 text-lg font-bold uppercase rounded-md transition-colors', opType === 'TODOS' ? 'bg-gray-600 text-white shadow' : 'text-gray-500 hover:bg-gray-100']">
          AMBOS
        </button>
        <button @click="opType = 'IMPO'; buscarDatos()"
          :class="['px-6 py-3 text-lg font-bold uppercase rounded-md transition-colors', opType === 'IMPO' ? 'bg-blue-600 text-white shadow' : 'text-gray-500 hover:bg-gray-100']">
          IMPO
        </button>
        <button @click="opType = 'EXPO'; buscarDatos()"
          :class="['px-6 py-3 text-lg font-bold uppercase rounded-md transition-colors', opType === 'EXPO' ? 'bg-purple-600 text-white shadow' : 'text-gray-500 hover:bg-gray-100']">
          EXPO
        </button>
      </div>
      <div class="flex bg-white border border-gray-200 rounded-lg p-2 shadow-sm items-center px-4 gap-6">
        <button @click="changeSubView('OPERACIONES SIN FACTURAR')"
          :class="['px-6 py-3 text-lg font-bold uppercase transition-colors', subView === 'OPERACIONES SIN FACTURAR' ? 'text-green-600' : 'text-green-400 hover:text-green-600']">
          SIN FACTURAR
        </button>
      </div>
    </div>

    <!-- BOTONES DE CONCEPTOS (Los que filtran la tabla) -->
    <div class="flex gap-4 mb-6 overflow-x-auto pb-2">
      <button v-for="tab in ['GENERAL', 'MANIOBRAS', 'MUESTRAS', 'FLETE', 'LLC']" :key="tab"
        @click="cambiarConcepto(tab)"
        :class="['px-8 py-4 rounded-lg text-lg font-bold flex items-center gap-3 transition-all border whitespace-nowrap',
          activeTab === tab ? 'bg-white text-blue-800 border-gray-200 shadow-sm' : 'bg-transparent text-blue-800 border-transparent hover:bg-white/50']">
        <svg class="w-6 h-6 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
            d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z">
          </path>
        </svg>
        {{ tab }}
      </button>
    </div>

    <div class="p-3 flex gap-3 mb-10 rounded-lg shadow-sm overflow-x-auto" style="background-color: #D69E2E;">
      <button v-for="loc in locations" :key="loc" @click="activeLocation = loc; buscarDatos()"
        :class="['flex-1 py-3 px-4 text-xl font-bold capitalize transition-all rounded-md whitespace-nowrap', activeLocation === loc ? 'shadow-inner' : 'shadow-sm hover:opacity-90']"
        :style="activeLocation === loc ? 'background-color: #2A4460; color: #FFFFFF;' : 'background-color: #FFFFFF; color: #2A4460;'">
        {{ loc === 'TODAS' ? 'Todas' : loc.toLowerCase() }}
      </button>
    </div>

    <div class="flex justify-between items-center mb-8 pb-6 border-b-2 border-teal-200">
      <div>
        <h1 class="text-5xl font-bold text-teal-800">Control de Proveedores</h1>
      </div>
    </div>

    <div class="grid grid-cols-2 xl:grid-cols-4 gap-6 mb-10">
      <div v-for="m in metrics" :key="m.view" @click="changeSubView(m.view)"
        :class="['bg-white border p-6 rounded-xl shadow-sm flex items-center gap-6 cursor-pointer transition-all', subView === m.view ? 'border-blue-400 ring-2 ring-blue-400 shadow-md' : 'border-gray-200 hover:border-blue-300']">
        <div class="w-20 h-20 rounded-xl flex items-center justify-center text-white shadow-sm shrink-0"
          :style="{ backgroundColor: m.color }">
          <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24" v-html="m.icon"></svg>
        </div>
        <div class="flex flex-col">
          <span class="text-4xl font-black text-gray-800 leading-none">
            <span v-if="isLoading" class="text-lg text-gray-400">Cargando...</span>
            <span v-else>{{ m.count }}</span>
          </span>
          <span class="text-sm font-bold text-gray-500 uppercase mt-2">{{ m.label }}</span>
        </div>
      </div>
    </div>

    <div class="bg-white border border-gray-200 rounded-xl shadow-sm mb-10 relative">
      <div v-if="isLoading"
        class="absolute inset-0 bg-white bg-opacity-60 z-10 flex items-center justify-center rounded-xl"></div>

      <div class="p-8 grid grid-cols-1 md:grid-cols-12 gap-x-10 gap-y-6">
        <div class="col-span-1 md:col-span-6 flex flex-col">
          <div class="text-lg font-extrabold text-gray-800 mb-4 border-b border-gray-200 pb-2">Identificadores</div>
          <div class="flex flex-wrap lg:flex-nowrap gap-4">
            <input type="text" v-model="filters.pedimento" @keyup.enter="buscarDatos" placeholder="Pedimento"
              class="w-full lg:w-1/4 h-14 bg-white border border-gray-300 rounded-lg px-4 text-lg text-gray-700 placeholder-gray-400 focus:outline-none focus:border-blue-400 transition-colors" />
            <input type="text" v-model="filters.fInte" @keyup.enter="buscarDatos" placeholder="F. Inte/prov"
              class="w-full lg:w-1/4 h-14 bg-white border border-gray-300 rounded-lg px-4 text-lg text-gray-700 placeholder-gray-400 focus:outline-none focus:border-blue-400 transition-colors" />

            <div class="w-full lg:w-2/4 custom-multiselect-container">
              <Multiselect v-model="filters.proveedor" :options="providers" placeholder="Proveedor (Todos)"
                :searchable="true" :show-labels="false" class="filtro-multiselect">
              </Multiselect>
            </div>
          </div>
        </div>

        <div class="col-span-1 md:col-span-3 flex flex-col">
          <div class="text-lg font-extrabold text-gray-800 mb-4 border-b border-gray-200 pb-2">Filtros de Estado</div>
          <div class="w-full custom-multiselect-container">
            <Multiselect v-model="filters.status" :options="statusOptions" track-by="value" label="label"
              placeholder="Todos los Status" :searchable="false" :show-labels="false" class="filtro-multiselect">
            </Multiselect>
          </div>
        </div>

        <div class="col-span-1 md:col-span-3 flex flex-col">
          <div class="text-lg font-extrabold text-gray-800 mb-4 border-b border-gray-200 pb-2">Fecha de registro</div>
          <VueCtkDateTimePicker v-model="rangoPicker" range only-date format="YYYY-MM-DD" formatted="DD/MM/YYYY"
            locale="es" label="Selecciona el rango" color="#3182CE" button-color="#3182CE" input-size="lg"
            :custom-shortcuts="atajosRango" @is-hidden="cerrarRango" />
          <div class="flex gap-4 mt-2 text-sm">
            <button @click="ponerRango('HOY')" :class="['font-bold', esHoy ? 'text-gray-400 cursor-default' : 'text-blue-600 hover:text-blue-800']">Hoy</button>
            <button @click="ponerRango('TODAS')" :class="['font-bold', esTodas ? 'text-gray-400 cursor-default' : 'text-blue-600 hover:text-blue-800']">Todas las fechas</button>
          </div>
        </div>
      </div>

      <div
        class="border-t border-gray-100 p-6 flex flex-col md:flex-row justify-end items-center bg-gray-50 rounded-b-xl gap-4 md:gap-0">
        <div class="flex items-center gap-4">
          <button @click="generarOrdenesSeleccionadas" :disabled="selectedIds.length === 0"
            :class="['bg-white border rounded-lg px-6 py-3 text-lg font-bold transition-colors mr-4', selectedIds.length === 0 ? 'opacity-50 cursor-not-allowed' : 'hover:bg-blue-50']"
            style="border-color: #2E5A88; color: #2E5A88;"
            :title="selectedIds.length === 0 ? 'Selecciona cuentas en CUENTAS POR PAGAR' : 'Generar orden(es) agrupadas por proveedor'">
            Orden de pago{{ selectedIds.length ? ` (${selectedIds.length})` : '' }}
          </button>

          <button @click="buscarDatos"
            class="bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-10 py-3 text-lg font-bold transition-colors shadow-sm flex items-center gap-3">
            <svg v-if="isLoading" class="animate-spin h-6 w-6 text-white" xmlns="http://www.w3.org/2000/svg" fill="none"
              viewBox="0 0 24 24">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
              <path class="opacity-75" fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
              </path>
            </svg>
            Buscar
          </button>
          <button @click="limpiarFiltros"
            class="bg-gray-500 hover:bg-gray-600 text-white rounded-lg px-8 py-3 text-lg font-bold transition-colors shadow-sm">
            Limpiar Filtros
          </button>
        </div>
      </div>
    </div>

    <!-- BANNER DINÁMICO DE TOTALES -->
    <div class="border-2 rounded-xl py-4 px-6 mb-8 flex justify-center items-center gap-10 text-lg font-bold shadow-sm"
      style="background-color: #EBF5FB; border-color: #BDE0FE; color: #005177;">
      <span>TOTAL COSTO {{ activeTab !== 'GENERAL' ? activeTab : '' }}: ${{ totalCosto.toLocaleString('en-US', {
        minimumFractionDigits: 2 }) }}</span>
      <span class="text-blue-300">|</span>
      <span>VENTA: ${{ totalVenta.toLocaleString('en-US', { minimumFractionDigits: 2 }) }}</span>
      <span class="text-blue-300">|</span>
      <span>GANANCIA: ${{ totalGanancia.toLocaleString('en-US', { minimumFractionDigits: 2 }) }}</span>
    </div>

    <div
      class="flex-1 flex flex-col bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden mb-6 relative">

      <div v-if="isLoading"
        class="absolute inset-0 bg-white bg-opacity-70 z-10 flex flex-col items-center justify-center">
        <svg class="animate-spin h-16 w-16 text-blue-600 mb-4" xmlns="http://www.w3.org/2000/svg" fill="none"
          viewBox="0 0 24 24">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
          <path class="opacity-75" fill="currentColor"
            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
          </path>
        </svg>
        <span class="text-blue-800 font-bold text-xl">Consultando operaciones, por favor espera...</span>
      </div>

      <div v-if="subView === 'OPERACIONES SIN FACTURAR'" class="overflow-x-auto flex-1">
        <div class="p-6 border-b border-gray-100 bg-gray-50/50">
          <div class="border-2 rounded-lg py-4 text-center font-bold text-xl shadow-sm"
            style="background-color: white; border-color: #009ED9; color: #005177;">
            Monto Costo {{ activeTab !== 'GENERAL' ? activeTab : 'TOTAL' }}: ${{ totalCosto.toLocaleString('en-US', {
            minimumFractionDigits: 2 }) }}
          </div>
        </div>
        <table class="w-full text-left text-lg border-collapse">
          <thead class="border-y border-gray-200 font-bold uppercase tracking-wider"
            style="background-color: #E4E9F0; color: #4A5568;">
            <tr>
              <th class="px-6 py-5">CLIENTE</th>
              <th class="px-6 py-5">PEDIMENTO</th>
              <!-- ENCABEZADOS DINÁMICOS -->
              <th class="px-6 py-5">PROVEEDOR {{ activeTab !== 'GENERAL' ? activeTab : '' }}</th>
              <th class="px-6 py-5">F. PROV. {{ activeTab !== 'GENERAL' ? activeTab : '' }}</th>
              <th class="px-6 py-5">MONTO {{ activeTab !== 'GENERAL' ? activeTab : '' }}</th>
              <th class="px-6 py-5 text-center">MONEDA</th>
              <th class="px-6 py-5">F. INTACTICS</th>
              <th class="px-6 py-5 text-center">ANT</th>
              <th class="px-6 py-5 text-center">ACCIONES</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100 text-gray-700 font-semibold bg-white">
            <template v-for="g in gruposOperaciones">
            <!-- ENCABEZADO DEL PROVEEDOR -->
            <tr :key="'g-op-' + g.proveedor" @click="toggleGrupo('op', g.proveedor)" class="cursor-pointer hover:bg-slate-200 transition-colors" style="background-color: #F1F5F9;">
              <td colspan="4" class="px-6 py-4">
                <div class="flex items-center gap-3">
                  <svg :class="['w-5 h-5 text-gray-500 transition-transform transform shrink-0', grupoAbierto('op', g.proveedor) ? 'rotate-90' : '']" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                  <span :class="['font-black uppercase', g.asignado ? 'text-gray-800' : 'text-red-500']">{{ g.proveedor }}</span>
                  <span class="text-sm text-gray-500 font-semibold whitespace-nowrap">{{ g.folios }} folio(s) · {{ g.filas.length }} cuenta(s) · {{ g.clientes }} cliente(s)</span>
                </div>
              </td>
              <td colspan="2" class="px-6 py-4 font-black text-gray-800 whitespace-nowrap">
                <div>$ {{ fmtMoneda(g.total_mxn) }} <span class="text-xs text-gray-400">MXN</span></div>
                <div v-if="g.total_usd > 0">$ {{ fmtMoneda(g.total_usd) }} <span class="text-xs text-gray-400">USD</span></div>
              </td>
              <td colspan="3" class="px-6 py-4">
                <div class="flex flex-wrap gap-1 text-xs">
                  <span v-if="g.pendientes" class="px-2 py-1 rounded-md font-bold bg-yellow-100 text-yellow-800">{{ g.pendientes }} pendiente(s)</span>
                  <span v-if="g.en_orden" class="px-2 py-1 rounded-md font-bold bg-indigo-100 text-indigo-800">{{ g.en_orden }} en orden</span>
                  <span v-if="g.sin_factura" class="px-2 py-1 rounded-md font-bold bg-orange-100 text-orange-700">{{ g.sin_factura }} sin factura</span>
                </div>
              </td>
            </tr>
            <tr v-for="row in g.filas" v-show="grupoAbierto('op', g.proveedor)" :key="row.id" class="hover:bg-gray-50 transition-colors">
              <td class="px-6 py-5 truncate" style="max-width: 250px;">
                {{ row.cliente }}
                <div class="mt-1 flex flex-wrap gap-1">
                  <span class="px-2 py-1 bg-blue-100 text-blue-800 text-xs rounded-md font-bold uppercase">{{ row.subconcepto || row.tipo }}</span>
                  <span :class="['px-2 py-1 text-xs rounded-md font-bold uppercase', estatusClase(row.estatus)]">
                    {{ etiquetaEstatus(row.estatus) }}<template v-if="row.orden_folio"> · {{ row.orden_folio }}</template>
                  </span>
                  <span v-if="row.revisar" class="px-2 py-1 bg-red-100 text-red-700 text-xs rounded-md font-bold uppercase"
                    title="El desglose del ingreso cambió después de meter esta cuenta en la orden">Revisar</span>
                </div>
              </td>
              <td class="px-6 py-5 text-blue-600 italic font-bold">{{ row.pedimento }}</td>
              <td class="px-6 py-5 uppercase text-sm leading-tight max-w-[200px]">{{ row.transportista }}</td>

              <td class="px-6 py-5 font-bold text-orange-600 max-w-[150px] truncate" :title="row.fProveedor">{{
                row.fProveedor }}</td>

              <!-- MONTO DE LA FACTURA -->
              <td class="px-6 py-5 font-bold text-gray-800 whitespace-nowrap">$ {{ (Number(row.costo) ||
                0).toLocaleString('en-US', { minimumFractionDigits: 2 }) }}</td>

              <td class="px-6 py-5 text-center">{{ row.moneda || 'MXN' }}</td>

              <!-- FOLIO SC OBTENIDO DEL XML -->
              <td class="px-6 py-5 font-bold text-indigo-600 max-w-[150px] truncate" :title="row.fInTactics">{{
                row.fInTactics }}</td>

              <td class="px-6 py-5 text-center">
                <button v-if="row.hasAnticipo" @click="toggleAnticipo(row.id, true)"
                  class="w-10 h-10 rounded-full bg-green-500 flex items-center justify-center mx-auto text-white shadow-sm hover:bg-green-600 transition-colors">
                  <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path>
                  </svg>
                </button>
                <span v-else class="text-gray-300">--</span>
              </td>
              <td class="px-6 py-5 text-center">
                <div class="flex items-center justify-center gap-4">
                  <button class="p-2 text-blue-400 hover:text-blue-600"><svg class="w-8 h-8" fill="none"
                      stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg></button>
                  <button @click="openEditModal(row)" class="p-2 text-blue-400 hover:text-blue-600"><svg class="w-8 h-8"
                      fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z">
                      </path>
                    </svg></button>
                  <button @click="invoiceToInTactics(row)" class="p-2 text-green-500 hover:text-green-700"
                    title="Facturar">
                    <div
                      class="w-8 h-8 rounded-full border-2 border-current flex items-center justify-center font-bold text-sm">
                      $</div>
                  </button>
                </div>
              </td>
            </tr>
            </template>
            <tr v-if="!isLoading && relevantControlFlete.length === 0">
              <td colspan="9" class="px-6 py-12 text-center text-gray-400 text-xl font-normal">No hay registros de ingresos
                registrados {{ textoRango }}.
                <button v-if="!esTodas" @click="ponerRango('TODAS')" class="text-blue-600 hover:underline font-bold ml-2">Ver todas las fechas</button></td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else-if="subView === 'ORDENES DE PAGO' || subView === 'ORDENES PAGADAS'" class="overflow-x-auto flex-1">
        <table class="w-full text-left text-lg border-collapse">
          <thead class="border-y border-gray-200 font-bold uppercase tracking-wider"
            style="background-color: #E4E9F0; color: #4A5568;">
            <tr>
              <th class="px-6 py-5">OPERACION</th>
              <th class="px-6 py-5">PROVEEDOR</th>
              <th class="px-6 py-5">FACTURAS</th>
              <th class="px-6 py-5">SUB-TOTAL</th>
              <th class="px-6 py-5">IVA</th>
              <th class="px-6 py-5">RETENCION</th>
              <th class="px-6 py-5">TOTAL</th>
              <th class="px-6 py-5">{{ subView === 'ORDENES DE PAGO' ? 'FECHA A PAGARSE' : 'FECHA PAGADA' }}</th>
              <th class="px-6 py-5 text-right">ACCIONES</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-200 font-semibold bg-white" style="color: #4A5568;">
            <tr v-for="row in (subView === 'ORDENES DE PAGO' ? orderData : paidOrders)" :key="row.id"
              class="hover:bg-gray-50 transition-colors">
              <td class="px-6 py-5">
                {{ row.op }}
                <div class="mt-1 flex flex-wrap gap-1">
                  <span :class="['px-2 py-1 text-xs rounded-md font-bold uppercase', estatusOrdenClase(row.estatus)]">{{ etiquetaEstatusOrden(row.estatus) }}</span>
                  <span v-if="row.estatus !== 'PAGADA'" class="px-2 py-1 bg-gray-100 text-gray-700 text-xs rounded-md font-bold"
                    :title="row.aprobadores && row.aprobadores.length ? 'Aprobó: ' + row.aprobadores.join(', ') : 'Sin aprobaciones'">
                    {{ row.aprobaciones }}/{{ row.aprobaciones_requeridas }} aprob.
                  </span>
                </div>
                <div v-for="(a, i) in (row.aprobaciones_detalle || [])" :key="'ap-' + row.id + '-' + i"
                  class="mt-1 text-xs text-green-700 font-semibold whitespace-nowrap" :title="a.comentario || ''">
                  ✓ {{ a.usuario }} · {{ a.fecha }}
                </div>
                <div v-if="row.autorizada_at" class="mt-1 text-xs text-teal-700 font-bold whitespace-nowrap">Autorizada {{ row.autorizada_at }}</div>
              </td>
              <td class="px-6 py-5 uppercase">{{ row.proveedor }}<div class="text-xs text-gray-400 normal-case">{{ row.sucursal }} · {{ row.moneda }}</div></td>
              <td class="px-6 py-5 max-w-[260px]">
                <div class="font-bold">{{ row.facturas || 0 }} folio(s)</div>
                <div class="mt-1 flex flex-wrap gap-1" :title="(row.folios || []).join(', ')">
                  <span v-for="f in (row.folios || []).slice(0, 4)" :key="f"
                    class="px-2 py-0.5 bg-orange-50 text-orange-700 border border-orange-200 text-xs rounded font-bold">{{ f }}</span>
                  <span v-if="(row.folios || []).length > 4" class="text-xs text-gray-400 self-center">+{{ row.folios.length - 4 }}</span>
                </div>
                <div v-if="row.auditoria" class="mt-1">
                  <button @click="openDocModal(row)"
                    :class="['px-2 py-0.5 text-xs rounded font-bold whitespace-nowrap', row.auditoria.lista ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-800 hover:bg-yellow-200']"
                    :title="textoAuditoria(row)">
                    {{ row.auditoria.lista ? '✓ Facturas completas' : 'Facturas ' + row.auditoria.cargados + '/' + row.auditoria.folios }}
                  </button>
                </div>
              </td>
              <td class="px-6 py-5">$ {{ (Number(row.subtotal) || 0).toLocaleString('en-US', {
                minimumFractionDigits: 2
                }) }}</td>
              <td class="px-6 py-5">$ {{ (Number(row.iva) || 0).toLocaleString('en-US', { minimumFractionDigits: 2 }) }}
              </td>
              <td class="px-6 py-5">$ {{ (Number(row.retencion) || 0).toLocaleString('en-US', {
                minimumFractionDigits: 2
                }) }}</td>
              <td class="px-6 py-5 font-black text-gray-800">$ {{ (Number(row.total) || 0).toLocaleString('en-US', {
                minimumFractionDigits: 2 }) }}</td>
              <td class="px-6 py-5">{{ row.fecha || '--' }}</td>
              <td class="px-6 py-5">
                <div class="flex items-center justify-end gap-4">
                  <!-- Un botón por aprobación; al completarlas se habilita Marcar pagada -->
                  <template v-if="row.estatus === 'EN_APROBACION' || row.estatus === 'AUTORIZADA'">
                    <button v-for="n in (row.aprobaciones_requeridas || 2)" :key="'apr-' + row.id + '-' + n"
                      @click="puedePresionarAprobacion(row, n) && aprobarOrden(row, n)"
                      :disabled="!puedePresionarAprobacion(row, n)"
                      :class="['rounded-lg px-3 py-2 text-sm font-bold uppercase flex items-center shadow-sm transition-colors whitespace-nowrap', claseAprobacion(row, n)]"
                      :title="tituloAprobacion(row, n)">
                      <svg v-if="estadoAprobacion(row, n) === 'HECHA'" class="w-4 h-4 mr-1" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path>
                      </svg>
                      {{ estadoAprobacion(row, n) === 'HECHA' ? 'APROBADA ' + n : 'APROBAR ' + n }}
                    </button>
                    <button @click="row.estatus === 'AUTORIZADA' && pagarOrden(row)" :disabled="row.estatus !== 'AUTORIZADA'"
                      :class="['rounded-lg px-4 py-2 text-sm font-bold uppercase shadow-sm transition-colors whitespace-nowrap',
                        row.estatus === 'AUTORIZADA' ? 'bg-blue-600 hover:bg-blue-700 text-white' : 'bg-gray-200 text-gray-400 cursor-not-allowed']"
                      :title="row.estatus === 'AUTORIZADA' ? 'Registrar el pago de la orden' : 'Se habilita cuando la orden tiene sus ' + (row.aprobaciones_requeridas || 2) + ' aprobaciones'">
                      MARCAR PAGADA
                    </button>
                  </template>
                  <button @click="verDetalleOrden(row)"
                    class="w-12 h-12 rounded-full border-2 border-gray-300 flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100"
                    title="Ver detalle"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg></button>
                  <button @click="openEmailModal(row)"
                    :class="['w-12 h-12 rounded-full border-2 flex items-center justify-center', puedeDescargar(row) ? 'border-gray-300 text-gray-400 hover:text-gray-600 hover:bg-gray-100' : 'border-gray-200 text-gray-300 cursor-not-allowed']"
                    :title="puedeDescargar(row) ? 'Enviar orden con facturas por correo' : 'Primero hay que cargar las facturas de todos los folios'"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z">
                      </path>
                    </svg></button>
                  <button @click="openDocModal(row)"
                    class="w-12 h-12 rounded-full border-2 border-gray-300 flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100"
                    title="Facturas del proveedor (PDF / XML)"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z">
                      </path>
                    </svg></button>
                  <button @click="descargarOrden(row)"
                    :class="['w-12 h-12 rounded-full border-2 flex items-center justify-center', puedeDescargar(row) ? 'border-gray-300 text-gray-400 hover:text-gray-600 hover:bg-gray-100' : 'border-gray-200 text-gray-300 cursor-not-allowed']"
                    :title="puedeDescargar(row) ? 'Descargar orden de pago con facturas (ZIP)' : 'Primero hay que cargar las facturas de todos los folios'"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path>
                    </svg></button>
                  <button v-if="row.estatus !== 'PAGADA'" @click="editarOrden(row)"
                    class="w-12 h-12 rounded-full bg-blue-500 flex items-center justify-center text-white hover:bg-blue-600 shadow-sm"
                    title="IVA, retención y fecha programada"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z">
                      </path>
                    </svg></button>
                </div>
              </td>
            </tr>
            <tr v-if="!isLoading && (subView === 'ORDENES DE PAGO' ? orderData : paidOrders).length === 0">
              <td colspan="9" class="px-6 py-12 text-center text-gray-400 text-xl font-normal">No hay registros para
                mostrar.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="overflow-x-auto flex-1">
        <table class="w-full text-left text-lg border-collapse">
          <thead class="border-y border-gray-200 font-bold uppercase tracking-wider"
            style="background-color: #E4E9F0; color: #4A5568;">
            <tr>
              <th class="px-4 py-5 text-center">
                <input type="checkbox" :checked="todosSeleccionados" @change="toggleTodos($event.target.checked)"
                  class="w-5 h-5 cursor-pointer" title="Seleccionar todas las que se pueden enviar" />
              </th>
              <th class="px-6 py-5">CLIENTE</th>
              <th class="px-6 py-5">OP</th>
              <th class="px-6 py-5">PEDIMENTO</th>
              <th class="px-6 py-5">PROVEEDOR {{ activeTab !== 'GENERAL' ? activeTab : '' }}</th>
              <th class="px-6 py-5">COSTO {{ activeTab !== 'GENERAL' ? activeTab : '' }}</th>
              <th class="px-6 py-5">VENTA</th>
              <th class="px-6 py-5">GANANCIA</th>
              <th class="px-6 py-5 text-center">ACCIONES</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-200 font-semibold bg-white" style="color: #4A5568;">
            <template v-for="g in gruposCuentas">
            <!-- ENCABEZADO DEL PROVEEDOR -->
            <tr :key="'g-cx-' + g.proveedor" style="background-color: #F1F5F9;">
              <td class="px-4 py-4 text-center">
                <input type="checkbox" :checked="grupoSeleccionado(g)" :disabled="g.listas.length === 0"
                  @change="toggleGrupoSeleccion(g, $event.target.checked)"
                  :class="['w-5 h-5', g.listas.length ? 'cursor-pointer' : 'cursor-not-allowed opacity-40']"
                  title="Seleccionar todas las cuentas listas de este proveedor" />
              </td>
              <td colspan="4" @click="toggleGrupo('cx', g.proveedor)" class="px-6 py-4 cursor-pointer">
                <div class="flex items-center gap-3">
                  <svg :class="['w-5 h-5 text-gray-500 transition-transform transform shrink-0', grupoAbierto('cx', g.proveedor) ? 'rotate-90' : '']" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                  <span :class="['font-black uppercase', g.asignado ? 'text-gray-800' : 'text-red-500']">{{ g.proveedor }}</span>
                  <span class="text-sm text-gray-500 font-semibold whitespace-nowrap">{{ g.folios }} folio(s) · {{ g.filas.length }} cuenta(s) · {{ g.clientes }} cliente(s)</span>
                  <span v-if="g.sin_factura" class="px-2 py-1 text-xs rounded-md font-bold bg-orange-100 text-orange-700 whitespace-nowrap">{{ g.sin_factura }} sin factura</span>
                </div>
              </td>
              <td colspan="3" class="px-6 py-4 font-black text-gray-800 whitespace-nowrap">
                <div>$ {{ fmtMoneda(g.total_mxn) }} <span class="text-xs text-gray-400">MXN</span></div>
                <div v-if="g.total_usd > 0">$ {{ fmtMoneda(g.total_usd) }} <span class="text-xs text-gray-400">USD</span></div>
              </td>
              <td class="px-6 py-4 text-center">
                <button @click="generarOrdenGrupo(g)" :disabled="g.listas.length === 0"
                  :class="['rounded-lg px-4 py-2 text-sm font-bold uppercase text-white shadow-sm whitespace-nowrap', g.listas.length ? 'hover:opacity-90' : 'bg-gray-300 cursor-not-allowed']"
                  :style="g.listas.length ? 'background-color: #00C09F;' : ''"
                  :title="g.listas.length ? 'Generar orden con las cuentas listas de este proveedor' : 'Ninguna cuenta tiene todos los datos'">
                  Generar orden ({{ g.listas.length }})
                </button>
              </td>
            </tr>
            <tr v-for="row in g.filas" v-show="grupoAbierto('cx', g.proveedor)" :key="row.id" class="hover:bg-gray-50 transition-colors">
              <td class="px-4 py-5 text-center">
                <input type="checkbox" :value="row.id" v-model="selectedIds" :disabled="!canAuthorize(row)"
                  :class="['w-5 h-5', canAuthorize(row) ? 'cursor-pointer' : 'cursor-not-allowed opacity-40']"
                  :title="canAuthorize(row) ? 'Incluir en la orden de pago' : 'Faltan datos por llenar'" />
              </td>
              <td class="px-6 py-5">
                {{ row.cliente }}
                <div class="mt-1">
                  <span class="px-2 py-1 bg-blue-100 text-blue-800 text-xs rounded-md font-bold uppercase">{{ row.subconcepto || row.tipo }}</span>
                </div>
              </td>
              <td class="px-6 py-5 text-blue-500 italic">{{ row.op }}</td>
              <td class="px-6 py-5">{{ row.pedimento || '--' }}</td>
              <td class="px-6 py-5 uppercase text-sm max-w-[200px] leading-tight">{{ row.transportista || row.proveedor
                }}</td>
              <td class="px-6 py-5 font-bold text-gray-700">$ {{ (Number(row.costo) || 0).toLocaleString('en-US', {
                minimumFractionDigits: 0 }) }}</td>
              <td class="px-6 py-5 font-bold text-gray-700">$ {{ (Number(row.venta) || 0).toLocaleString('en-US', {
                minimumFractionDigits: 0 }) }}</td>
              <td class="px-6 py-5 font-bold text-2xl" style="color: #00C09F;">$ {{ (Number(row.ganancia) ||
                0).toLocaleString('en-US', { minimumFractionDigits: 0 }) }}</td>
              <td class="px-6 py-5 text-center">
                <div class="flex items-center justify-center gap-4">
                  <button class="p-2 text-blue-400 hover:text-blue-600 transition-colors" title="Buscar"><svg
                      class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg></button>
                  <button @click="openEditModal(row)" class="p-2 text-blue-400 hover:text-blue-600 transition-colors"
                    title="Editar"><svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z">
                      </path>
                    </svg></button>
                  <button @click="canAuthorize(row) ? enviarAOrden(row) : showMissingDataAlert()"
                    :class="['w-12 h-12 rounded-full flex items-center justify-center text-white transition-colors', canAuthorize(row) ? 'hover:bg-teal-500 shadow-sm' : 'bg-gray-300 cursor-not-allowed opacity-50']"
                    :style="canAuthorize(row) ? 'background-color: #00C09F;' : ''"
                    :title="canAuthorize(row) ? 'Enviar a Orden de Pago' : 'Faltan datos por llenar'">
                    <!-- Flecha: enviar la cuenta a la orden de pago -->
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"></path>
                    </svg>
                  </button>
                </div>
              </td>
            </tr>
            </template>
            <tr v-if="!isLoading && tableData.length === 0">
              <td colspan="9" class="px-6 py-12 text-center text-gray-400 text-xl font-normal">No hay cuentas por pagar
                pendientes de ingresos registrados {{ textoRango }}.
                <button v-if="!esTodas" @click="ponerRango('TODAS')" class="text-blue-600 hover:underline font-bold ml-2">Ver todas las fechas</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <ModalEditarOperacion :show="editingRow !== null" :row-data="editForm" @close="closeModal" @save="handleSaveEdit" />
    <ModalNotificacion :show="showEmailModal" :row-data="selectedRow || {}"
      @close="showEmailModal = false" @send="handleSendEmail" @bloqueado="buscarDatos" />
    <ModalDocumentos :show="showDocModal" :orden="selectedRow" @close="handleCloseDocModal" />
    <ModalDetalleOrden :show="showDetalleOrden" :orden="ordenActiva" @close="showDetalleOrden = false"
      @descargar="r => { showDetalleOrden = false; descargarOrden(r); }"
      @facturas="r => { showDetalleOrden = false; openDocModal(r); }" />
    <ModalPagarOrden :show="showPagarOrden" :orden="ordenActiva" @close="showPagarOrden = false" @pagada="alTerminarAccion('Pagada', $event)" />
    <ModalEditarOrdenPago :show="showEditarOrden" :orden="ordenActiva" @close="showEditarOrden = false" @guardado="alTerminarAccion('Guardado', $event)" />
    <ModalGenerarOrden :show="showGenerarOrden" :cuentas="cuentasParaOrden" :fuera="cuentasFuera"
      @close="showGenerarOrden = false" @generada="alGenerarOrden" />

  </div>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';
import ModalEditarOperacion from './ModalEditarOperacion.vue';
import ModalNotificacion from './ModalNotificacion.vue';
import ModalDocumentos from './ModalDocumentos.vue';
import ModalDetalleOrden from './ModalDetalleOrden.vue';
import ModalPagarOrden from './ModalPagarOrden.vue';
import ModalEditarOrdenPago from './ModalEditarOrdenPago.vue';
import ModalGenerarOrden from './ModalGenerarOrden.vue';
import VueCtkDateTimePicker from 'vue-ctk-date-time-picker';
import Multiselect from 'vue-multiselect';
import 'vue-multiselect/dist/vue-multiselect.min.css';

export default {
  name: 'PaymentControlView',
  components: {
    ModalEditarOperacion,
    ModalDetalleOrden,
    ModalPagarOrden,
    ModalEditarOrdenPago,
    ModalGenerarOrden,
    VueCtkDateTimePicker,
    ModalNotificacion,
    ModalDocumentos,
    Multiselect
  },
  props: {
    isPXCC: { type: Boolean, default: false }
  },
  data() {
    return {
      subView: 'CUENTAS POR PAGAR',
      isLoading: false,
      controlFleteData: [],
      tableData: [],
      orderData: [],
      paidOrders: [],
      gruposAbiertos: {},

      searchTerm: '',
      opType: 'TODOS',
      activeTab: 'GENERAL',
      activeLocation: 'TODAS',
      selectedIds: [],
      editingRow: null,
      showEmailModal: false,
      showDocModal: false,
      selectedRow: null,
      // Modales de órdenes de pago
      ordenActiva: null,
      showDetalleOrden: false,
      showPagarOrden: false,
      showEditarOrden: false,
      showGenerarOrden: false,
      cuentasParaOrden: [],
      cuentasFuera: 0,
      archivosCompartidos: [],
      filters: {
        // Rango por fecha de registro del ingreso; al iniciar, el día de hoy
        desde: '',
        hasta: '',
        proveedor: null,
        pedimento: '',
        fInte: '',
        status: null
      },
      editForm: {
        id: '',
        cliente: '',
        op: '',
        costo: 0,
        venta: 0,
        moneda: 'MXN',
        transportista: '',
        fProveedor: '',
        facturaInterna: '',
        comentario: '',
        fecha: '',
        pagadaCliente: false
      },
      // Se llenan con las sucursales de la base de datos (respuesta del index) + TODAS
      locations: ['TODAS'],
      providers: ['ORALIA NAVARRO TERAN', 'ERBEY GARCIA GARCIA', 'TRANSPORTACTICS SA DE CV', 'PEDRO MUÑOZ DURAN'],
      statusOptions: [{ label: 'Sin Facturar', value: 'sin_facturar' }, { label: 'Facturado', value: 'facturado' }]
    };
  },
  computed: {
    // Puente entre el datetimepicker (rango {start, end}) y filters.desde / filters.hasta
    rangoPicker: {
      get() {
        const { desde, hasta } = this.filters;
        return (desde || hasta) ? { start: desde || null, end: hasta || null } : null;
      },
      set(valor) {
        const antes = `${this.filters.desde}|${this.filters.hasta}`;
        this.filters.desde = (valor && valor.start) || '';
        this.filters.hasta = (valor && valor.end) || '';
        // Busca al completar el rango o al borrarlo (= todas las fechas); con solo el inicio espera el segundo clic
        const completo = !valor || (valor.start && valor.end);
        if (completo && antes !== `${this.filters.desde}|${this.filters.hasta}`) this.buscarDatos();
      }
    },
    // Accesos rápidos dentro del calendario
    atajosRango() {
      return [
        { key: 'hoy', label: 'Hoy', value: 'day' },
        { key: 'ayer', label: 'Ayer', value: '-day' },
        { key: 'semana', label: 'Esta semana', value: 'isoWeek' },
        { key: 'semanaPasada', label: 'Semana pasada', value: '-isoWeek' },
        { key: 'mes', label: 'Este mes', value: 'month' },
        { key: 'mesPasado', label: 'Mes pasado', value: '-month' },
        { key: 'ultimos30', label: 'Últimos 30 días', value: 30 }
      ];
    },
    esHoy() {
      const hoy = this.hoyLocal();
      return this.filters.desde === hoy && this.filters.hasta === hoy;
    },
    esTodas() {
      return !this.filters.desde && !this.filters.hasta;
    },
    // "hoy", "el 22/12/2026", "del 01/12/2026 al 22/12/2026", "en todas las fechas"
    textoRango() {
      const { desde, hasta } = this.filters;
      if (!desde && !hasta) return 'en todas las fechas';
      if (desde && desde === hasta) return desde === this.hoyLocal() ? 'hoy' : `el ${this.fechaCorta(desde)}`;
      if (desde && hasta) return `del ${this.fechaCorta(desde)} al ${this.fechaCorta(hasta)}`;
      return desde ? `desde el ${this.fechaCorta(desde)}` : `hasta el ${this.fechaCorta(hasta)}`;
    },
    totalCosto() {
      return this.relevantControlFlete.reduce((acc, curr) => acc + (Number(curr.costo) || 0), 0);
    },
    totalVenta() {
      return this.relevantControlFlete.reduce((acc, curr) => acc + (Number(curr.venta) || 0), 0);
    },
    totalGanancia() {
      return this.totalVenta - this.totalCosto;
    },

    // Siempre agrupado por proveedor, sin importar cliente u operación
    gruposOperaciones() {
      return this.agruparPorProveedor(this.relevantControlFlete);
    },
    gruposCuentas() {
      return this.agruparPorProveedor(this.tableData);
    },

    cuentasSeleccionables() {
      return this.tableData.filter(r => this.canAuthorize(r)).map(r => r.id);
    },
    todosSeleccionados() {
      return this.cuentasSeleccionables.length > 0
        && this.cuentasSeleccionables.every(id => this.selectedIds.includes(id));
    },

    currentStats() {
      return {
        sinFacturar: this.controlFleteData.filter(f => f.status === 'sin_facturar').length,
        ordenesPago: this.orderData.length,
        cuentasPagar: this.tableData.length
      };
    },

    relevantControlFlete() {
      let filtered = this.controlFleteData;
      if (this.subView === 'OPERACIONES SIN FACTURAR') {
        filtered = filtered.filter(r => r.status === 'sin_facturar');
      }
      return filtered;
    },

    metrics() {
      return [
        { label: 'CUENTAS POR PAGAR', count: this.currentStats.cuentasPagar || 0, color: '#2E5A88', view: 'CUENTAS POR PAGAR', icon: '<path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path>' },
        { label: 'ÓRDENES DE PAGO', count: this.currentStats.ordenesPago || 0, color: '#3A6B9C', view: 'ORDENES DE PAGO', icon: '<path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path>' },
        { label: 'ÓRDENES PAGADAS', count: this.paidOrders.length || 0, color: '#00C09F', view: 'ORDENES PAGADAS', icon: '<path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>' },
        { label: 'OPERACIONES SIN FACTURAR', count: this.currentStats.sinFacturar || 0, color: '#00C09F', view: 'OPERACIONES SIN FACTURAR', icon: '<path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>' }
      ];
    }
  },
  mounted() {
    this.aplicarRango('HOY');
    this.buscarDatos();
  },
  methods: {
    // =========================================================
    // AGRUPACIÓN POR PROVEEDOR
    // =========================================================
    agruparPorProveedor(filas) {
      const grupos = {};
      filas.forEach(r => {
        const nombre = (r.proveedor && String(r.proveedor).trim()) ? String(r.proveedor).trim() : 'SIN ASIGNAR';
        if (!grupos[nombre]) {
          grupos[nombre] = {
            proveedor: nombre, asignado: nombre !== 'SIN ASIGNAR', filas: [], clientesSet: new Set(), foliosSet: new Set(),
            total_mxn: 0, total_usd: 0, pendientes: 0, en_orden: 0, sin_factura: 0, listas: []
          };
        }
        const g = grupos[nombre];
        const monto = Number(r.costo) || 0;
        g.filas.push(r);
        g.clientesSet.add(r.cliente);
        if (r.fProveedor && r.fProveedor !== '--') g.foliosSet.add(this.normalizarFolio(r.fProveedor));
        if (r.moneda === 'USD') g.total_usd += monto; else g.total_mxn += monto;
        if (!r.fProveedor || r.fProveedor === '--') g.sin_factura++;
        if (r.estatus === 'PENDIENTE') {
          g.pendientes++;
          if (this.canAuthorize(r)) g.listas.push(r.id);
        } else {
          g.en_orden++;
        }
      });

      return Object.values(grupos)
        .map(({ clientesSet, foliosSet, ...g }) => ({
          ...g,
          clientes: clientesSet.size,
          folios: foliosSet.size,
          // Las cuentas del mismo folio quedan juntas
          filas: [...g.filas].sort((a, b) => this.normalizarFolio(a.fProveedor).localeCompare(this.normalizarFolio(b.fProveedor)))
        }))
        // Mayor monto primero; SIN ASIGNAR al final
        .sort((a, b) => {
          if (a.asignado !== b.asignado) return a.asignado ? -1 : 1;
          return (b.total_mxn + b.total_usd) - (a.total_mxn + a.total_usd);
        });
    },

    grupoAbierto(tabla, proveedor) {
      return !!this.gruposAbiertos[`${tabla}|${proveedor}`];
    },
    toggleGrupo(tabla, proveedor) {
      const clave = `${tabla}|${proveedor}`;
      this.$set(this.gruposAbiertos, clave, !this.gruposAbiertos[clave]);
    },

    grupoSeleccionado(g) {
      return g.listas.length > 0 && g.listas.every(id => this.selectedIds.includes(id));
    },
    toggleGrupoSeleccion(g, marcar) {
      const otros = this.selectedIds.filter(id => !g.listas.includes(id));
      this.selectedIds = marcar ? [...otros, ...g.listas] : otros;
    },

    generarOrdenGrupo(g) {
      if (!g.listas.length) return;
      this.cuentasParaOrden = g.filas.filter(r => g.listas.includes(r.id));
      this.cuentasFuera = g.filas.length - g.listas.length;
      this.showGenerarOrden = true;
    },

    alGenerarOrden(data, ids) {
      this.selectedIds = this.selectedIds.filter(id => !ids.includes(id));
      Swal.fire({ title: 'Orden generada', text: data.message, icon: 'success', confirmButtonColor: '#3182CE' });
      this.buscarDatos();
    },

    // =========================================================
    // RANGO DE FECHAS Y UTILERÍAS
    // =========================================================
    // Botones Hoy / Todas
    ponerRango(valor) {
      this.aplicarRango(valor);
      this.buscarDatos();
    },

    aplicarRango(valor) {
      const { desde, hasta } = this.calcularRango(valor);
      this.filters.desde = desde;
      this.filters.hasta = hasta;
    },

    // Si se cierra el calendario con solo la fecha de inicio, se toma ese único día
    cerrarRango() {
      if (this.filters.desde && !this.filters.hasta) {
        this.filters.hasta = this.filters.desde;
        this.buscarDatos();
      }
    },

    // Fechas de cada opción (semana de lunes a domingo)
    calcularRango(valor) {
      const hoy = new Date();
      hoy.setHours(0, 0, 0, 0);
      const dia = d => this.hoyLocal(d);
      const sumar = (d, n) => { const r = new Date(d); r.setDate(r.getDate() + n); return r; };
      const lunes = sumar(hoy, -((hoy.getDay() + 6) % 7));

      switch (valor) {
        case 'AYER': return { desde: dia(sumar(hoy, -1)), hasta: dia(sumar(hoy, -1)) };
        case 'SEMANA': return { desde: dia(lunes), hasta: dia(hoy) };
        case 'SEMANA_PASADA': return { desde: dia(sumar(lunes, -7)), hasta: dia(sumar(lunes, -1)) };
        case 'MES': return { desde: dia(new Date(hoy.getFullYear(), hoy.getMonth(), 1)), hasta: dia(hoy) };
        case 'MES_PASADO': return {
          desde: dia(new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1)),
          hasta: dia(new Date(hoy.getFullYear(), hoy.getMonth(), 0))
        };
        case 'ULTIMOS_30': return { desde: dia(sumar(hoy, -29)), hasta: dia(hoy) };
        case 'TODAS': return { desde: '', hasta: '' };
        default: return { desde: dia(hoy), hasta: dia(hoy) };
      }
    },

    fechaCorta(f) {
      const [a, m, d] = String(f).split('-');
      return `${d}/${m}/${a}`;
    },

    // Fecha local YYYY-MM-DD (hoy si no se pasa una)
    hoyLocal(fecha = null) {
      const d = fecha || new Date();
      const pad = n => String(n).padStart(2, '0');
      return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    },

    fmtMoneda(n) {
      return (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },

    cambiarConcepto(tab) {
      this.activeTab = tab;
      this.buscarDatos();
    },

    async buscarDatos() {
      this.isLoading = true;
      try {
        const params = {
          concepto: this.activeTab,
          tipo_operacion: this.opType,
          sucursal: this.activeLocation,
          pedimento: this.filters.pedimento,
          fInte: this.filters.fInte,
          proveedor: this.filters.proveedor,
          status: this.filters.status ? this.filters.status.value : null,
          desde: this.filters.desde || '',
          hasta: this.filters.hasta || ''
        };

        const response = await axios.get('/control-proveedores', { params });

        this.controlFleteData = response.data.controlFleteData || [];
        this.tableData = response.data.tableData || [];
        this.orderData = response.data.orderData || [];
        this.paidOrders = response.data.paidOrders || [];
        if (Array.isArray(response.data.sucursales) && response.data.sucursales.length) {
          this.locations = [...response.data.sucursales, 'TODAS'];
        }
        if (Array.isArray(response.data.providers) && response.data.providers.length) {
          this.providers = response.data.providers;
        }
        // Se conservan solo las seleccionadas que siguen pendientes
        const pendientes = this.tableData.map(r => r.id);
        this.selectedIds = this.selectedIds.filter(id => pendientes.includes(id));

      } catch (error) {
        console.error("Error consultando operaciones:", error);
        Swal.fire({
          title: 'Error de Conexión',
          text: 'Hubo un problema al consultar la información con el servidor.',
          icon: 'error',
          confirmButtonColor: '#3182CE'
        });
      } finally {
        this.isLoading = false;
      }
    },

    limpiarFiltros() {
      this.filters = { desde: '', hasta: '', proveedor: null, pedimento: '', fInte: '', status: null };
      this.aplicarRango('HOY');
      this.opType = 'TODOS';
      this.buscarDatos();
    },

    async handleSaveEdit(updatedData) {
      try {
        await axios.put(`/control-proveedores/${updatedData.id}`, updatedData);

        Swal.fire({ title: '¡Éxito!', text: 'Cuenta actualizada (también en el desglose del ingreso).', icon: 'success', timer: 1500, showConfirmButton: false });
        this.closeModal();
        this.buscarDatos();
      } catch (error) {
        this.mostrarError(error, 'No se pudo guardar la información');
      }
    },

    // =========================================================
    // CUENTAS → ÓRDENES DE PAGO
    // =========================================================
    toggleTodos(marcar) {
      this.selectedIds = marcar ? [...this.cuentasSeleccionables] : [];
    },

    generarOrdenesSeleccionadas() {
      if (this.selectedIds.length === 0) return;
      this.cuentasParaOrden = this.tableData.filter(r => this.selectedIds.includes(r.id));
      this.cuentasFuera = 0;
      this.showGenerarOrden = true;
    },

    // Una sola cuenta: se agrega a la orden abierta de su proveedor (o se crea una)
    async enviarAOrden(row) {
      const res = await Swal.fire({
        title: 'Enviar a orden de pago',
        text: `${row.transportista} · ${row.subconcepto || row.tipo} · $${(Number(row.costo) || 0).toLocaleString('en-US', { minimumFractionDigits: 2 })} ${row.moneda}`,
        icon: 'question', showCancelButton: true, confirmButtonColor: '#00C09F',
        confirmButtonText: 'Enviar', cancelButtonText: 'Cancelar'
      });
      if (!res.isConfirmed) return;

      try {
        const { data } = await axios.post(`/control-proveedores/${row.id}/enviar-orden`);
        Swal.fire({ title: 'Enviada', text: data.message, icon: 'success', confirmButtonColor: '#3182CE' });
        this.buscarDatos();
      } catch (error) {
        this.mostrarError(error, 'No se pudo enviar la cuenta a la orden de pago.');
      }
    },

    /**
     * Quién dio cada aprobación: { 1: detalle, 2: detalle }.
     * Las aprobaciones se pueden dar en cualquier orden; las viejas sin número ocupan los lugares libres.
     */
    aprobacionesPorNumero(row) {
      const total = row.aprobaciones_requeridas || 2;
      const mapa = {};
      const detalle = row.aprobaciones_detalle || [];
      detalle.filter(a => a.numero).forEach(a => { mapa[a.numero] = a; });
      detalle.filter(a => !a.numero).forEach(a => {
        for (let n = 1; n <= total; n++) if (!mapa[n]) { mapa[n] = a; break; }
      });
      return mapa;
    },

    /**
     * Estado del botón de la aprobación n (1, 2...), en cualquier orden:
     *  HECHA      ya la dio alguien
     *  SIGUIENTE  se puede dar
     *  BLOQUEADA  faltan facturas o el usuario ya dio otra aprobación
     */
    estadoAprobacion(row, n) {
      if (row.estatus === 'AUTORIZADA' || this.aprobacionesPorNumero(row)[n]) return 'HECHA';
      return (row.ya_aprobe || !this.puedeDescargar(row)) ? 'BLOQUEADA' : 'SIGUIENTE';
    },

    // Si solo faltan facturas se deja presionar: aprobarOrden muestra qué folios faltan
    puedePresionarAprobacion(row, n) {
      const estado = this.estadoAprobacion(row, n);
      return estado === 'SIGUIENTE' || (estado === 'BLOQUEADA' && !row.ya_aprobe);
    },

    claseAprobacion(row, n) {
      return {
        HECHA: 'bg-green-100 text-green-700 border border-green-300 cursor-default',
        SIGUIENTE: 'bg-green-500 hover:bg-green-600 text-white',
        BLOQUEADA: row.ya_aprobe ? 'bg-gray-300 text-white cursor-not-allowed' : 'bg-gray-300 text-white hover:bg-gray-400'
      }[this.estadoAprobacion(row, n)];
    },

    tituloAprobacion(row, n) {
      const detalle = this.aprobacionesPorNumero(row)[n];
      switch (this.estadoAprobacion(row, n)) {
        case 'HECHA': return detalle ? `Aprobó ${detalle.usuario || 's/d'} · ${detalle.fecha}` : 'Aprobada';
        case 'SIGUIENTE': return `Registrar la aprobación ${n}`;
        default: return row.ya_aprobe ? 'Ya registraste una aprobación; la otra debe darla otra persona'
          : 'Primero hay que cargar las facturas de todos los folios';
      }
    },

    async aprobarOrden(row, numero = null) {
      // Sin todas las facturas cargadas no se aprueba
      if (!(await this.verificarFacturas(row, 'aprobar la orden'))) return;

      const res = await Swal.fire({
        title: numero ? `Aprobación ${numero} · ${row.op}` : `Aprobar ${row.op}`,
        html: `<p class="text-sm text-gray-600 mb-3">${row.proveedor} · $${(Number(row.total) || 0).toLocaleString('en-US', { minimumFractionDigits: 2 })} ${row.moneda}<br>
               Aprobaciones: <b>${row.aprobaciones}/${row.aprobaciones_requeridas}</b></p>
               ${(row.aprobaciones_detalle || []).map(a => `<p class="text-xs text-green-700">✓ ${this.esc(a.usuario)} · ${this.esc(a.fecha)}</p>`).join('')}
               ${row.aprobaciones + 1 >= row.aprobaciones_requeridas ? '<p class="text-sm font-bold text-teal-700 mt-2">Con tu aprobación la orden queda AUTORIZADA.</p>' : ''}`,
        input: 'text', inputPlaceholder: 'Comentario (opcional)',
        icon: 'info', showCancelButton: true, confirmButtonColor: '#00C09F',
        confirmButtonText: 'Aprobar', cancelButtonText: 'Cancelar'
      });
      if (!res.isConfirmed) return;

      try {
        const { data } = await axios.post(`/control-proveedores/ordenes/${row.id}/aprobar`, { comentario: res.value || null, numero });
        Swal.fire({ title: 'Aprobación registrada', text: data.message, icon: 'success', confirmButtonColor: '#3182CE' });
        this.buscarDatos();
      } catch (error) {
        this.mostrarError(error, 'No se pudo registrar la aprobación.');
      }
    },

    pagarOrden(row) {
      this.ordenActiva = row;
      this.showPagarOrden = true;
    },

    editarOrden(row) {
      this.ordenActiva = row;
      this.showEditarOrden = true;
    },

    verDetalleOrden(row) {
      this.ordenActiva = row;
      this.showDetalleOrden = true;
    },

    // Después de pagar o editar en su modal
    alTerminarAccion(titulo, data) {
      Swal.fire({ title: titulo, text: (data && data.message) || '', icon: 'success', confirmButtonColor: '#3182CE' });
      this.buscarDatos();
    },

    // Descarga el ZIP: orden de pago en PDF + facturas del proveedor por folio + comprobante
    async descargarOrden(row, regenerar = false) {
      if (!(await this.verificarFacturas(row, 'descargar el ZIP'))) return;

      Swal.fire({
        title: 'Generando paquete',
        html: `Reuniendo la orden <b>${this.esc(row.op)}</b> y sus facturas.<br>
               <span class="text-sm text-gray-500">Puede tardar si la orden tiene muchos folios.</span>`,
        allowOutsideClick: false,
        showConfirmButton: false
      });
      Swal.showLoading();

      try {
        const res = await axios.get(`/control-proveedores/ordenes/${row.id}/descargar`, {
          params: regenerar ? { regenerar: 1 } : {},
          responseType: 'blob',
          timeout: 0
        });

        const disposicion = res.headers['content-disposition'] || '';
        const coincide = disposicion.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i);
        const nombre = coincide ? decodeURIComponent(coincide[1]) : `OP_${row.op}.zip`;

        const url = URL.createObjectURL(res.data);
        const enlace = document.createElement('a');
        enlace.href = url;
        enlace.download = nombre;
        document.body.appendChild(enlace);
        enlace.click();
        enlace.remove();
        setTimeout(() => URL.revokeObjectURL(url), 3000);

        const total = Number(res.headers['x-folios-total'] || 0);
        const faltan = Number(res.headers['x-folios-faltantes'] || 0);
        const lista = decodeURIComponent(res.headers['x-folios-faltantes-lista'] || '');

        if (faltan > 0) {
          Swal.fire({
            title: 'Descargado con faltantes',
            html: `<p>${nombre}</p><p class="mt-2 text-orange-600">No se pudieron incluir archivos de: <b>${this.esc(lista)}</b></p>
                   <p class="text-xs text-gray-500 mt-2">El detalle viene en LEEME.txt dentro del ZIP.</p>`,
            icon: 'warning', confirmButtonColor: '#3182CE'
          });
        } else {
          Swal.fire({ title: 'Descargado', text: `${nombre} con ${total} folio(s) y sus facturas.`, icon: 'success', confirmButtonColor: '#3182CE' });
        }
      } catch (error) {
        let mensaje = 'No se pudo descargar la orden de pago.';
        try {
          if (error.response && error.response.data instanceof Blob) {
            const datos = JSON.parse(await error.response.data.text());
            if (datos.error) mensaje = datos.error;
          }
        } catch (e) { /* respuesta no JSON */ }
        const porAuditar = error.response && error.response.status === 422;
        const r = await Swal.fire({
          title: porAuditar ? 'Faltan facturas' : 'Error',
          html: this.esc(mensaje).replace(/\n/g, '<br>'),
          icon: porAuditar ? 'info' : 'error',
          showCancelButton: porAuditar, confirmButtonText: porAuditar ? 'Ir a las facturas' : 'OK',
          cancelButtonText: 'Cerrar', confirmButtonColor: '#3182CE'
        });
        if (porAuditar && r.isConfirmed) this.openDocModal(row);
        if (porAuditar) this.buscarDatos();
      }
    },

    // Tabla de la orden: una fila por folio (total) y debajo su desglose de operaciones
    normalizarFolio(folio) {
      const f = String(folio == null ? '' : folio).trim().toUpperCase();
      return f === '--' ? '' : f;
    },

    esc(s) {
      return String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    },

    mostrarError(error, mensajeDefault) {
      const msg = (error && error.response && error.response.data && error.response.data.error) || mensajeDefault;
      Swal.fire({ title: 'Error', html: String(msg).replace(/\n/g, '<br>'), icon: 'error', confirmButtonColor: '#3182CE' });
    },

    etiquetaEstatus(estatus) {
      return { PENDIENTE: 'Pendiente', EN_ORDEN: 'En orden', AUTORIZADA: 'Autorizada', PAGADA: 'Pagada' }[estatus] || estatus;
    },
    estatusClase(estatus) {
      return {
        PENDIENTE: 'bg-yellow-100 text-yellow-800',
        EN_ORDEN: 'bg-indigo-100 text-indigo-800',
        AUTORIZADA: 'bg-teal-100 text-teal-800',
        PAGADA: 'bg-green-100 text-green-800'
      }[estatus] || 'bg-gray-100 text-gray-700';
    },
    etiquetaEstatusOrden(estatus) {
      return { EN_APROBACION: 'En aprobación', AUTORIZADA: 'Autorizada', PAGADA: 'Pagada', RECHAZADA: 'Rechazada' }[estatus] || estatus;
    },
    estatusOrdenClase(estatus) {
      return {
        EN_APROBACION: 'bg-yellow-100 text-yellow-800',
        AUTORIZADA: 'bg-teal-100 text-teal-800',
        PAGADA: 'bg-green-100 text-green-800',
        RECHAZADA: 'bg-red-100 text-red-700'
      }[estatus] || 'bg-gray-100 text-gray-700';
    },

    changeSubView(view) {
      this.subView = view;
      this.$emit('sub-view-change', view);
    },
    toggleAnticipo(id, isControlFlete) {
      this.$emit('toggle-anticipo', { id, isControlFlete });
    },
    openEditModal(row) {
      this.editForm = { ...row };
      this.editingRow = row;
    },
    async openEmailModal(row) {
      if (!(await this.verificarFacturas(row, 'enviar la orden por correo'))) return;
      this.selectedRow = row;
      this.showEmailModal = true;
    },

    /**
     * Revisa en el servidor que todos los folios tengan su factura cargada.
     * Si falta algo, avisa qué folios y ofrece ir a cargarlas. Devuelve true si se puede continuar.
     */
    async verificarFacturas(row, accion) {
      let datos;
      try {
        ({ data: datos } = await axios.get(`/control-proveedores/ordenes/${row.id}/facturas`));
      } catch (error) {
        this.mostrarError(error, 'No se pudieron revisar las facturas de la orden.');
        return false;
      }

      const r = datos.resumen || {};
      this.$set(row, 'auditoria', r);
      if (r.lista) return true;

      const filas = (datos.folios || [])
        .filter(f => f.estado === 'SIN_ARCHIVOS')
        .map(f => `<tr class="border-b"><td class="p-2 font-bold">${this.esc(f.folio)}</td>
          <td class="p-2 text-red-600">Sin factura cargada</td></tr>`).join('');

      const res = await Swal.fire({
        title: 'Faltan facturas por cargar',
        width: 600,
        html: `<p class="text-sm text-gray-600 mb-3">No se puede ${accion} hasta que todos los folios tengan su factura cargada
               (${r.cargados || 0}/${r.folios || 0} listos).</p>
               <table class="w-full text-sm text-left"><tbody>${filas}</tbody></table>`,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#3182CE',
        confirmButtonText: 'Ir a las facturas', cancelButtonText: 'Cerrar'
      });
      if (res.isConfirmed) this.openDocModal(row);
      return false;
    },
    openDocModal(row) {
      this.selectedRow = row;
      this.showDocModal = true;
    },
    closeModal() {
      this.editingRow = null;
    },
    async handleCloseDocModal(archivos, opciones = {}) {
      this.archivosCompartidos = archivos || [];
      this.showDocModal = false;
      const fila = this.selectedRow;
      if (opciones.descargar && fila) await this.descargarOrden(fila, opciones.cambios);
      if (opciones.cambios) this.buscarDatos();
    },

    puedeDescargar(row) {
      return !row.auditoria || row.auditoria.lista;
    },

    textoAuditoria(row) {
      const a = row.auditoria;
      if (!a) return '';
      if (a.lista) return `${a.folios} folio(s) con factura`;
      const partes = [`${a.cargados}/${a.folios} folio(s) con factura`];
      if (a.sin_archivos) partes.push(`${a.sin_archivos} sin factura`);
      return partes.join(' · ');
    },
    handleSendEmail(data) {
      Swal.fire({
        title: '¡Enviado!',
        text: (data && data.message) || 'Correo enviado.',
        icon: 'success',
        confirmButtonColor: '#3182CE'
      });
    },

    canAuthorize(row) {
      const isMissing = (val) => !val || val === 'N/A' || val === '--' || String(val).trim() === '';
      if (isMissing(row.pedimento)) {
        return false;
      }
      if (isMissing(row.transportista) && isMissing(row.proveedor)) {
        return false;
      }
      if (isMissing(row.fProveedor)) {
        return false;
      }
      if (isMissing(row.fInTactics)) {
        return false;
      }
      return true;
    },
    showMissingDataAlert() {
      Swal.fire({
        title: 'Datos Incompletos',
        text: 'Faltan datos por llenar para poder autorizar.',
        icon: 'warning',
        confirmButtonColor: '#3182CE'
      });
    },
    invoiceToInTactics(row) {
      Swal.fire({
        title: 'Facturar',
        text: `¿Facturar ${row.op}?`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#00C09F',
        confirmButtonText: 'Sí'
      })
        .then((res) => {
          if (res.isConfirmed) {
            this.$emit('facturar', row.id);
            Swal.fire('Facturado', '', 'success');
          }
        });
    }
  }
};
</script>

<style scoped>
@import '~vue-ctk-date-time-picker/dist/vue-ctk-date-time-picker.css';
@import '~vue-multiselect/dist/vue-multiselect.min.css';

/* ============================================== */
/* FIX PARA TAMAÑOS CON HTML EN 10PX SIN JIT      */
/* ============================================== */

::v-deep .custom-datepicker .field-input {
  min-height: 48px !important;
  height: 48px !important;
  font-size: 16px !important;
  border-radius: 8px !important;
  border-color: #D1D5DB !important;
}

::v-deep .custom-datepicker .field-label {
  display: none !important;
}

::v-deep .filtro-multiselect .multiselect__tags {
  min-height: 48px !important;
  height: 48px !important;
  padding: 10px 40px 0 16px !important;
  border-color: #E5E7EB !important;
  border-radius: 8px !important;
  font-size: 16px !important;
  display: flex;
  align-items: center;
}

::v-deep .filtro-multiselect .multiselect__select {
  height: 46px !important;
  padding: 8px !important;
  top: 1px;
}

::v-deep .filtro-multiselect .multiselect__placeholder {
  color: #9CA3AF !important;
  margin-bottom: 0 !important;
  padding-top: 4px !important;
  font-size: 16px !important;
}

::v-deep .filtro-multiselect .multiselect__input {
  font-size: 16px !important;
  padding: 0 !important;
  margin-bottom: 0 !important;
  background: transparent !important;
}

::v-deep .filtro-multiselect .multiselect__single {
  font-size: 16px !important;
  margin-bottom: 0 !important;
  padding-top: 4px !important;
  color: #6B7280 !important;
}
</style>