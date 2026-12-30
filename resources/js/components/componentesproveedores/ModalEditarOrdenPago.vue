<template>
  <transition name="modal">
    <div v-if="show" class="fixed inset-0 bg-black bg-opacity-40 backdrop-blur-sm z-[100] flex items-center justify-center p-6 md:p-10">
      <div class="bg-white rounded-xl shadow-2xl w-full max-w-xl flex flex-col mx-4">

        <!-- Encabezado -->
        <div class="flex items-center justify-between px-8 py-6 border-b border-gray-200">
          <div>
            <h2 class="text-2xl font-bold text-gray-800 tracking-wider">Editar orden</h2>
            <p v-if="orden" class="text-base text-gray-500 mt-1">{{ orden.op }} · {{ orden.proveedor }}</p>
          </div>
          <button @click="cerrar" class="text-gray-400 hover:text-gray-900 transition-colors focus:outline-none">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
          </button>
        </div>

        <!-- Cuerpo -->
        <div class="p-8 space-y-5 text-left custom-datepicker">
          <div class="grid grid-cols-2 gap-4">
            <div>
              <label class="block text-lg font-bold text-gray-700 mb-2">IVA</label>
              <input v-model.number="form.iva" type="number" step="0.01" min="0" :disabled="bloqueada"
                :class="['w-full h-12 border border-gray-300 rounded-lg px-4 text-base focus:outline-none focus:border-blue-400', bloqueada ? 'bg-gray-100 text-gray-400' : 'bg-white']">
            </div>
            <div>
              <label class="block text-lg font-bold text-gray-700 mb-2">Retención</label>
              <input v-model.number="form.retencion" type="number" step="0.01" min="0" :disabled="bloqueada"
                :class="['w-full h-12 border border-gray-300 rounded-lg px-4 text-base focus:outline-none focus:border-blue-400', bloqueada ? 'bg-gray-100 text-gray-400' : 'bg-white']">
            </div>
          </div>
          <p v-if="bloqueada" class="text-sm text-orange-600">
            La orden ya tiene aprobaciones: el IVA y la retención no se pueden cambiar.
          </p>

          <div>
            <label class="block text-lg font-bold text-gray-700 mb-2">Fecha a pagarse</label>
            <VueCtkDateTimePicker v-model="form.fecha_programada" only-date format="YYYY-MM-DD" formatted="DD/MM/YYYY"
              locale="es" label="Fecha a pagarse" button-now-translation="Hoy" color="#3182CE" button-color="#3182CE" input-size="lg" />
          </div>

          <!-- Vista previa del total -->
          <table v-if="orden" class="w-full text-base bg-gray-50 border rounded-lg">
            <tr><td class="px-4 pt-3 text-gray-600">Subtotal</td><td class="px-4 pt-3 text-right">${{ fmt(orden.subtotal) }}</td></tr>
            <tr><td class="px-4 text-gray-600">IVA</td><td class="px-4 text-right">${{ fmt(form.iva) }}</td></tr>
            <tr><td class="px-4 text-gray-600">Retención</td><td class="px-4 text-right">-${{ fmt(form.retencion) }}</td></tr>
            <tr class="font-bold text-lg">
              <td class="px-4 pb-3 pt-1">Total</td>
              <td class="px-4 pb-3 pt-1 text-right whitespace-nowrap">${{ fmt(totalNuevo) }} {{ orden.moneda }}</td>
            </tr>
          </table>
        </div>

        <!-- Pie -->
        <div class="px-8 py-6 border-t border-gray-100 flex justify-end gap-3 bg-gray-50 rounded-b-xl">
          <button @click="cerrar" class="bg-white border border-gray-300 text-gray-600 hover:bg-gray-100 px-6 py-3 rounded-lg text-base font-bold">
            Cancelar
          </button>
          <button @click="guardar" :disabled="guardando"
            :class="['px-8 py-3 rounded-lg text-base font-bold shadow-sm tracking-wide text-white', guardando ? 'bg-gray-300 cursor-wait' : 'bg-blue-500 hover:bg-blue-600']">
            {{ guardando ? 'Guardando...' : 'Guardar' }}
          </button>
        </div>
      </div>
    </div>
  </transition>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';
import VueCtkDateTimePicker from 'vue-ctk-date-time-picker';

export default {
  name: 'ModalEditarOrdenPago',
  components: { VueCtkDateTimePicker },
  props: {
    show: { type: Boolean, default: false },
    orden: { type: Object, default: null }
  },
  data() {
    return { form: { iva: 0, retencion: 0, fecha_programada: '' }, guardando: false };
  },
  computed: {
    // Con aprobaciones ya no se cambian los importes, solo la fecha
    bloqueada() {
      return !!this.orden && Number(this.orden.aprobaciones) > 0;
    },
    totalNuevo() {
      if (!this.orden) return 0;
      return (Number(this.orden.subtotal) || 0) + (Number(this.form.iva) || 0) - (Number(this.form.retencion) || 0);
    }
  },
  watch: {
    show(val) {
      if (val && this.orden) {
        this.form = {
          iva: Number(this.orden.iva) || 0,
          retencion: Number(this.orden.retencion) || 0,
          fecha_programada: this.orden.fecha || ''
        };
      }
    }
  },
  methods: {
    async guardar() {
      if (this.guardando) return;
      const datos = { fecha_programada: this.form.fecha_programada || null };
      if (!this.bloqueada) {
        datos.iva = Number(this.form.iva) || 0;
        datos.retencion = Number(this.form.retencion) || 0;
      }

      this.guardando = true;
      try {
        const { data } = await axios.put(`/control-proveedores/ordenes/${this.orden.id}`, datos);
        this.$emit('guardado', data);
        this.$emit('close');
      } catch (error) {
        const d = error.response && error.response.data;
        let msg = (d && d.error) || 'No se pudo actualizar la orden.';
        if (d && d.errors) msg = Object.values(d.errors).flat().join('\n');
        Swal.fire({ title: 'Error', text: msg, icon: 'error', confirmButtonColor: '#3182CE' });
      } finally {
        this.guardando = false;
      }
    },
    cerrar() {
      if (!this.guardando) this.$emit('close');
    },
    fmt(v) {
      return (Number(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
  }
};
</script>

<style scoped>
@import '~vue-ctk-date-time-picker/dist/vue-ctk-date-time-picker.css';

.modal-enter-active,
.modal-leave-active {
  transition: opacity 0.2s ease-in-out;
}

.modal-enter,
.modal-leave-to {
  opacity: 0;
}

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
</style>