<template>
  <transition name="modal">
    <div v-if="show" class="fixed inset-0 bg-black bg-opacity-40 backdrop-blur-sm z-[100] flex items-center justify-center p-6 md:p-10">
      <div class="bg-white rounded-xl shadow-2xl w-full max-w-3xl overflow-hidden flex flex-col mx-4" style="max-height: 90vh;">

        <!-- Encabezado -->
        <div class="flex items-center justify-between px-8 py-6 border-b border-gray-200">
          <div>
            <h2 class="text-2xl font-bold text-gray-800 tracking-wider">Generar orden de pago</h2>
            <p class="text-base text-gray-500 mt-1">
              {{ cuentas.length }} cuenta(s) · {{ proveedores.length }} proveedor(es)
            </p>
          </div>
          <button @click="cerrar" class="text-gray-400 hover:text-gray-900 transition-colors focus:outline-none">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
          </button>
        </div>

        <!-- Cuerpo -->
        <div class="p-8 overflow-y-auto text-left space-y-6">
          <!-- Totales -->
          <div class="flex flex-wrap items-baseline gap-x-6 gap-y-1">
            <span v-for="t in totalesPorMoneda" :key="t.moneda" class="text-2xl font-bold text-gray-800">
              ${{ fmt(t.total) }} <span class="text-base text-gray-500">{{ t.moneda }}</span>
            </span>
          </div>
          <p class="text-sm text-gray-500 -mt-4">
            Se genera una orden por proveedor y moneda.
          </p>

          <!-- Folios por proveedor -->
          <div v-for="p in proveedores" :key="p.proveedor">
            <p class="text-lg font-bold text-gray-800 mb-2">{{ p.proveedor }}</p>
            <table class="w-full text-sm border border-gray-200 rounded-lg overflow-hidden">
              <thead class="bg-gray-100 text-gray-600 uppercase text-xs">
                <tr>
                  <th class="p-3 text-left">Folio</th>
                  <th class="p-3 text-center">Operaciones</th>
                  <th class="p-3 text-right">Total</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="f in p.folios" :key="f.clave" class="border-b">
                  <td class="p-3 font-bold">{{ f.folio }}</td>
                  <td class="p-3 text-center">{{ f.operaciones }}</td>
                  <td class="p-3 text-right whitespace-nowrap">${{ fmt(f.total) }} {{ f.moneda }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <p v-if="fuera > 0" class="text-sm text-orange-600">
            {{ fuera }} cuenta(s) con datos incompletos quedan fuera (si comparten folio con las de arriba, el folio se completa solo).
          </p>
          <p class="text-xs text-gray-500">
            Si otra cuenta pendiente comparte folio con las seleccionadas, se agrega sola para que el folio vaya completo.
          </p>
        </div>

        <!-- Pie -->
        <div class="px-8 py-6 border-t border-gray-100 flex justify-end gap-3 bg-gray-50 rounded-b-xl">
          <button @click="cerrar" class="bg-white border border-gray-300 text-gray-600 hover:bg-gray-100 px-6 py-3 rounded-lg text-base font-bold">
            Cancelar
          </button>
          <button @click="generar" :disabled="generando || !cuentas.length"
            :class="['px-8 py-3 rounded-lg text-base font-bold shadow-sm tracking-wide text-white', generando ? 'bg-gray-300 cursor-wait' : 'bg-green-500 hover:bg-green-600']">
            {{ generando ? 'Generando...' : 'Generar' }}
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
  name: 'ModalGenerarOrden',
  props: {
    show: { type: Boolean, default: false },
    // Filas de cuentas por pagar (id, transportista, fProveedor, costo, moneda)
    cuentas: { type: Array, default: () => [] },
    // Cuentas del grupo que quedan fuera por datos incompletos
    fuera: { type: Number, default: 0 }
  },
  data() {
    return { generando: false };
  },
  computed: {
    proveedores() {
      const porProveedor = {};
      this.cuentas.forEach(r => {
        const proveedor = r.transportista || 'SIN PROVEEDOR';
        const clave = this.normalizarFolio(r.fProveedor) || 'SIN FOLIO';
        porProveedor[proveedor] = porProveedor[proveedor] || {};
        const folios = porProveedor[proveedor];
        if (!folios[clave]) {
          folios[clave] = { clave, folio: r.fProveedor && r.fProveedor !== '--' ? r.fProveedor : 'SIN FOLIO', operaciones: 0, total: 0, moneda: r.moneda || 'MXN' };
        }
        folios[clave].operaciones++;
        folios[clave].total += Number(r.costo) || 0;
      });
      return Object.keys(porProveedor).sort().map(proveedor => ({
        proveedor,
        folios: Object.values(porProveedor[proveedor]).sort((a, b) => String(a.folio).localeCompare(String(b.folio)))
      }));
    },
    totalesPorMoneda() {
      const totales = {};
      this.cuentas.forEach(r => {
        const moneda = r.moneda === 'USD' ? 'USD' : 'MXN';
        totales[moneda] = (totales[moneda] || 0) + (Number(r.costo) || 0);
      });
      return Object.keys(totales).map(moneda => ({ moneda, total: totales[moneda] }));
    }
  },
  methods: {
    async generar() {
      if (this.generando || !this.cuentas.length) return;
      const ids = this.cuentas.map(r => r.id);
      this.generando = true;
      try {
        const { data } = await axios.post('/control-proveedores/ordenes', { cuentas: ids });
        this.$emit('generada', data, ids);
        this.$emit('close');
      } catch (error) {
        const d = error.response && error.response.data;
        let msg = (d && d.error) || 'No se pudo generar la orden de pago.';
        if (d && d.errors) msg = Object.values(d.errors).flat().join('\n');
        Swal.fire({ title: 'Error', text: msg, icon: 'error', confirmButtonColor: '#3182CE' });
      } finally {
        this.generando = false;
      }
    },
    cerrar() {
      if (!this.generando) this.$emit('close');
    },
    normalizarFolio(folio) {
      const f = String(folio == null ? '' : folio).trim().toUpperCase();
      return f === '--' ? '' : f;
    },
    fmt(v) {
      return (Number(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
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
