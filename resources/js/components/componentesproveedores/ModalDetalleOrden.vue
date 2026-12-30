<template>
  <transition name="modal">
    <div v-if="show" class="fixed inset-0 bg-black bg-opacity-40 backdrop-blur-sm z-[100] flex items-center justify-center p-6 md:p-10">
      <div class="bg-white rounded-xl shadow-2xl w-full max-w-6xl overflow-hidden flex flex-col mx-4" style="max-height: 90vh;">

        <!-- Encabezado -->
        <div class="flex items-center justify-between px-8 py-6 border-b border-gray-200">
          <div>
            <h2 class="text-2xl font-bold text-gray-800 tracking-wider">
              {{ datos ? datos.orden.op : (orden && orden.op) }}
              <span v-if="datos" :class="['ml-2 align-middle text-xs font-bold uppercase px-3 py-1 rounded-full', claseEstatus(datos.orden.estatus)]">
                {{ etiquetaEstatus(datos.orden.estatus) }}
              </span>
            </h2>
            <p v-if="datos" class="text-base text-gray-500 mt-1">
              {{ datos.orden.proveedor }} · {{ datos.folios.length }} folio(s) · {{ datos.cuentas.length }} operación(es) · {{ datos.orden.moneda }}
            </p>
          </div>
          <button @click="$emit('close')" class="text-gray-400 hover:text-gray-900 transition-colors focus:outline-none">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
          </button>
        </div>

        <!-- Cuerpo -->
        <div class="p-8 overflow-y-auto text-left">
          <div v-if="cargando" class="text-center text-gray-400 py-12 text-lg">Cargando detalle...</div>

          <template v-else-if="datos">
            <!-- Folios con su desglose -->
            <div class="overflow-x-auto border border-gray-200 rounded-lg" style="max-height: 50vh;">
              <table class="w-full text-sm">
                <thead class="bg-gray-100 sticky top-0 text-gray-600 uppercase text-xs">
                  <tr>
                    <th class="p-3 text-left">Folio / Fecha</th>
                    <th class="p-3 text-left">Cliente</th>
                    <th class="p-3 text-left">Pedimento</th>
                    <th class="p-3 text-left">Concepto</th>
                    <th class="p-3 text-right">Monto</th>
                  </tr>
                </thead>
                <tbody>
                  <template v-for="f in datos.folios">
                    <tr :key="'f-' + f.folio" class="bg-slate-100 font-bold border-t border-slate-300">
                      <td class="p-3">
                        Folio {{ f.folio }}
                        <span v-if="f.revisar" class="text-red-600 font-normal">(revisar)</span>
                      </td>
                      <td class="p-3" colspan="3">{{ f.operaciones }} operación(es) · {{ (f.clientes || []).join(', ') }}</td>
                      <td class="p-3 text-right whitespace-nowrap">${{ fmt(f.total) }} {{ f.moneda || datos.orden.moneda }}</td>
                    </tr>
                    <tr v-for="(d, i) in f.desglose" :key="'d-' + f.folio + '-' + i" class="text-gray-600 border-b">
                      <td class="p-3 pl-8">{{ d.fecha || '' }}</td>
                      <td class="p-3">{{ d.cliente }}</td>
                      <td class="p-3">{{ d.pedimento }}</td>
                      <td class="p-3">
                        {{ d.concepto }}
                        <span v-if="d.revisar" class="text-red-600">(revisar)</span>
                      </td>
                      <td class="p-3 text-right whitespace-nowrap">${{ fmt(d.monto) }}</td>
                    </tr>
                  </template>
                  <tr v-if="!datos.folios.length">
                    <td colspan="5" class="p-6 text-center text-gray-400">Sin folios</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div class="flex flex-col md:flex-row gap-8 mt-6">
              <!-- Facturas y aprobaciones -->
              <div class="flex-1 space-y-5">
                <div>
                  <p class="text-sm font-bold text-gray-500 uppercase mb-1">Facturas</p>
                  <p :class="['text-base font-bold', facturasCompletas ? 'text-green-700' : 'text-orange-600']">{{ textoFacturas }}</p>
                </div>
                <div>
                  <p class="text-sm font-bold text-gray-500 uppercase mb-1">
                    Aprobaciones ({{ datos.orden.aprobaciones }}/{{ datos.orden.aprobaciones_requeridas }})
                  </p>
                  <ul v-if="datos.aprobaciones.length" class="space-y-1">
                    <li v-for="(a, i) in datos.aprobaciones" :key="'a-' + i" class="text-sm text-gray-700">
                      <span class="text-green-600 font-bold">✓</span>
                      <b>{{ a.usuario }}</b> · {{ a.fecha }} · {{ a.decision }}
                      <span v-if="a.comentario" class="text-gray-500"> — {{ a.comentario }}</span>
                    </li>
                  </ul>
                  <p v-else class="text-sm text-gray-400">Sin aprobaciones</p>
                </div>
              </div>

              <!-- Totales -->
              <table class="text-base self-start" style="min-width: 320px;">
                <tr><td class="py-1 text-gray-600">Subtotal</td><td class="py-1 text-right">${{ fmt(datos.orden.subtotal) }}</td></tr>
                <tr><td class="py-1 text-gray-600">IVA</td><td class="py-1 text-right">${{ fmt(datos.orden.iva) }}</td></tr>
                <tr><td class="py-1 text-gray-600">Retención</td><td class="py-1 text-right">-${{ fmt(datos.orden.retencion) }}</td></tr>
                <tr class="font-bold text-lg border-t-2 border-gray-800">
                  <td class="pt-2">Total</td>
                  <td class="pt-2 text-right whitespace-nowrap">${{ fmt(datos.orden.total) }} {{ datos.orden.moneda }}</td>
                </tr>
              </table>
            </div>
          </template>
        </div>

        <!-- Pie -->
        <div class="px-8 py-6 border-t border-gray-100 flex justify-end gap-3 bg-gray-50 rounded-b-xl">
          <button @click="$emit('facturas', orden)" :disabled="!datos"
            class="bg-[#00C09F] hover:opacity-90 text-white px-6 py-3 rounded-lg text-base font-bold tracking-wide shadow-sm">
            Facturas
          </button>
          <button @click="$emit('descargar', orden)" :disabled="!datos"
            :class="['border-2 px-6 py-3 rounded-lg text-base font-bold tracking-wide',
              facturasCompletas ? 'bg-white border-blue-500 text-blue-600 hover:bg-blue-50' : 'bg-gray-100 border-gray-300 text-gray-400']"
            :title="facturasCompletas ? 'Descargar la orden con sus facturas' : 'Faltan facturas por cargar'">
            Descargar ZIP
          </button>
          <button @click="$emit('close')"
            class="bg-blue-500 hover:bg-blue-600 text-white px-8 py-3 rounded-lg text-base font-bold transition-colors shadow-sm tracking-wide">
            Cerrar
          </button>
        </div>
      </div>
    </div>
  </transition>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';

export default {
  name: 'ModalDetalleOrden',
  props: {
    show: { type: Boolean, default: false },
    // Fila de la orden de pago (necesita id)
    orden: { type: Object, default: null }
  },
  data() {
    return { datos: null, cargando: false };
  },
  computed: {
    resumenFacturas() {
      return (this.datos && this.datos.orden.auditoria) || null;
    },
    facturasCompletas() {
      return !this.resumenFacturas || this.resumenFacturas.lista;
    },
    textoFacturas() {
      const a = this.resumenFacturas;
      if (!a) return '';
      if (a.lista) return `${a.folios} folio(s) con factura`;
      return `${a.cargados}/${a.folios} folio(s) con factura · ${a.sin_archivos} sin factura`;
    }
  },
  watch: {
    show(val) {
      if (val) this.cargar();
      else this.datos = null;
    }
  },
  methods: {
    async cargar() {
      if (!this.orden || !this.orden.id) return;
      this.cargando = true;
      this.datos = null;
      try {
        const { data } = await axios.get(`/control-proveedores/ordenes/${this.orden.id}`);
        this.datos = data;
      } catch (error) {
        const d = error.response && error.response.data;
        Swal.fire({ title: 'Error', text: (d && d.error) || 'No se pudo cargar el detalle de la orden.', icon: 'error', confirmButtonColor: '#3182CE' });
        this.$emit('close');
      } finally {
        this.cargando = false;
      }
    },
    fmt(v) {
      return (Number(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
    etiquetaEstatus(estatus) {
      return { EN_APROBACION: 'En aprobación', AUTORIZADA: 'Autorizada', PAGADA: 'Pagada', RECHAZADA: 'Rechazada' }[estatus] || estatus;
    },
    claseEstatus(estatus) {
      return {
        EN_APROBACION: 'bg-yellow-100 text-yellow-800',
        AUTORIZADA: 'bg-blue-100 text-blue-800',
        PAGADA: 'bg-green-100 text-green-700',
        RECHAZADA: 'bg-red-100 text-red-700'
      }[estatus] || 'bg-gray-100 text-gray-700';
    }
  }
};
</script>

<style scoped>
.modal-enter-active,
.modal-leave-active {
  transition: opacity 0.2s ease-in-out;
}

.modal-enter,
.modal-leave-to {
  opacity: 0;
}
</style>
