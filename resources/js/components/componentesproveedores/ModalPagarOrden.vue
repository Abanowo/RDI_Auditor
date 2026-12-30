<template>
  <transition name="modal">
    <div v-if="show" class="fixed inset-0 bg-black bg-opacity-40 backdrop-blur-sm z-[100] flex items-center justify-center p-6 md:p-10">
      <div class="bg-white rounded-xl shadow-2xl w-full max-w-xl flex flex-col mx-4">

        <!-- Encabezado -->
        <div class="flex items-center justify-between px-8 py-6 border-b border-gray-200">
          <div>
            <h2 class="text-2xl font-bold text-gray-800 tracking-wider">Marcar como pagada</h2>
            <p v-if="orden" class="text-base text-gray-500 mt-1">
              {{ orden.op }} · {{ orden.proveedor }} · <b>${{ fmt(orden.total) }} {{ orden.moneda }}</b>
            </p>
          </div>
          <button @click="cerrar" class="text-gray-400 hover:text-gray-900 transition-colors focus:outline-none">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
          </button>
        </div>

        <!-- Cuerpo -->
        <div class="p-8 space-y-6 text-left custom-datepicker">
          <div>
            <label class="block text-lg font-bold text-gray-700 mb-2">Fecha de pago</label>
            <VueCtkDateTimePicker v-model="fechaPago" only-date format="YYYY-MM-DD" formatted="DD/MM/YYYY"
              locale="es" label="Fecha de pago" button-now-translation="Hoy" color="#3182CE" button-color="#3182CE" input-size="lg" no-clear-button />
          </div>

          <div>
            <label class="block text-lg font-bold text-gray-700 mb-2">Comprobante de pago</label>
            <div v-if="!comprobante" @click="$refs.archivo.click()" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false"
              @drop.prevent="soltar"
              :class="['border-2 border-dashed rounded-lg p-6 text-center cursor-pointer transition-colors',
                arrastrando ? 'border-blue-400 bg-blue-50' : 'border-gray-300 hover:border-blue-300 hover:bg-gray-50']">
              <p class="text-base text-gray-600">Arrastra aquí el comprobante o <span class="text-blue-600 font-bold">haz clic para elegirlo</span></p>
              <p class="text-xs text-gray-400 mt-1">PDF o imagen · máx. 10 MB</p>
              <input ref="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png" class="hidden" @change="elegir">
            </div>
            <div v-else class="flex items-center gap-3 px-4 py-3 bg-blue-50 border border-blue-100 rounded-lg text-sm text-gray-700">
              <span class="flex-1 truncate font-medium">{{ comprobante.name }}</span>
              <span class="text-gray-400">{{ tamano(comprobante.size) }}</span>
              <button @click="comprobante = null" class="text-red-500 hover:text-red-700 font-bold" title="Quitar">✕</button>
            </div>
          </div>
        </div>

        <!-- Pie -->
        <div class="px-8 py-6 border-t border-gray-100 flex justify-end gap-3 bg-gray-50 rounded-b-xl">
          <button @click="cerrar" class="bg-white border border-gray-300 text-gray-600 hover:bg-gray-100 px-6 py-3 rounded-lg text-base font-bold">
            Cancelar
          </button>
          <button @click="guardar" :disabled="guardando || !fechaPago"
            :class="['px-8 py-3 rounded-lg text-base font-bold shadow-sm tracking-wide text-white',
              guardando || !fechaPago ? 'bg-gray-300 cursor-not-allowed' : 'bg-blue-600 hover:bg-blue-700']">
            {{ guardando ? 'Guardando...' : 'Marcar pagada' }}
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
  name: 'ModalPagarOrden',
  components: { VueCtkDateTimePicker },
  props: {
    show: { type: Boolean, default: false },
    orden: { type: Object, default: null }
  },
  data() {
    return { fechaPago: '', comprobante: null, arrastrando: false, guardando: false };
  },
  watch: {
    show(val) {
      if (val) {
        this.fechaPago = this.hoy();
        this.comprobante = null;
      }
    }
  },
  methods: {
    hoy() {
      const d = new Date();
      return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    },
    elegir(evento) {
      this.validarYTomar((evento.target.files || [])[0]);
      evento.target.value = '';
    },
    soltar(evento) {
      this.arrastrando = false;
      this.validarYTomar((evento.dataTransfer.files || [])[0]);
    },
    validarYTomar(archivo) {
      if (!archivo) return;
      if (!/\.(pdf|jpe?g|png)$/i.test(archivo.name)) {
        Swal.fire({ title: 'Archivo no permitido', text: 'Solo PDF o imagen (JPG, PNG).', icon: 'warning', confirmButtonColor: '#3182CE' });
        return;
      }
      if (archivo.size > 10 * 1024 * 1024) {
        Swal.fire({ title: 'Archivo muy pesado', text: 'El comprobante puede pesar máximo 10 MB.', icon: 'warning', confirmButtonColor: '#3182CE' });
        return;
      }
      this.comprobante = archivo;
    },
    async guardar() {
      if (!this.fechaPago || this.guardando) return;
      const form = new FormData();
      form.append('fecha_pago', this.fechaPago);
      if (this.comprobante) form.append('comprobante', this.comprobante);

      this.guardando = true;
      try {
        const { data } = await axios.post(`/control-proveedores/ordenes/${this.orden.id}/pagar`, form, {
          headers: { 'Content-Type': 'multipart/form-data' }
        });
        this.$emit('pagada', data);
        this.$emit('close');
      } catch (error) {
        const d = error.response && error.response.data;
        let msg = (d && d.error) || 'No se pudo marcar la orden como pagada.';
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
    },
    tamano(bytes) {
      return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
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