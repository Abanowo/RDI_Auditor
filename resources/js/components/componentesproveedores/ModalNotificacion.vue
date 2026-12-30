<template>
  <transition name="modal">
    <div v-if="show"
      class="fixed inset-0 bg-black bg-opacity-40 backdrop-blur-sm z-[100] flex items-center justify-center p-6 md:p-10">
      
      <!-- CONTENEDOR PRINCIPAL DEL MODAL (Aumentado a max-w-2xl) -->
      <div class="bg-white rounded-xl shadow-2xl w-full max-w-2xl overflow-hidden flex flex-col mx-4">

        <!-- Header Modal -->
        <div class="flex items-center justify-between px-8 py-6 border-b border-gray-200">
          <div>
            <h2 class="text-2xl font-bold text-gray-800 tracking-wider">Enviar orden por correo</h2>
            <p v-if="rowData && rowData.op" class="text-base text-gray-500 mt-1">{{ rowData.op }} · {{ rowData.proveedor }}</p>
          </div>
          <button @click="close" class="text-gray-400 hover:text-gray-900 transition-colors focus:outline-none">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
          </button>
        </div>

        <!-- Body Modal -->
        <div class="p-8 overflow-y-auto text-left space-y-8 custom-multiselect-modal">

          <div>
            <label class="block text-lg font-bold text-gray-700 mb-2">Usuarios:</label>
            <Multiselect v-model="form.usuarios" :options="opcionesUsuarios" :multiple="true" :taggable="true"
              @tag="addUsuarioTag" placeholder="Buscar o agregar correos" select-label="Enter para seleccionar"
              deselect-label="Enter para remover" tag-placeholder="Enter para agregar nuevo correo" class="w-full text-lg">
            </Multiselect>
          </div>

          <div>
            <label class="block text-lg font-bold text-gray-700 mb-2">Contactos Proveedor:</label>
            <Multiselect v-model="form.contactos" :options="opcionesContactos" :multiple="true" :taggable="true"
              @tag="addContactoTag" placeholder="Buscar o agregar correos" select-label="Enter para seleccionar"
              deselect-label="Enter para remover" tag-placeholder="Enter para agregar nuevo correo" class="w-full text-lg">
            </Multiselect>
          </div>

          <div>
            <label class="block text-lg font-bold text-gray-700 mb-2">Mensaje (opcional)</label>
            <textarea v-model="form.mensaje" rows="3" maxlength="2000"
              class="w-full border border-gray-300 rounded-lg p-3 text-base focus:outline-none focus:ring-2 focus:ring-purple-300"
              placeholder="Se agrega al inicio del correo"></textarea>
          </div>

          <!-- Solo con la orden pagada: archivos extra (orden pagada firmada, transferencia, etc.) -->
          <div v-if="esPagada">
            <label class="block text-lg font-bold text-gray-700 mb-2">Archivos de la orden pagada</label>
            <div @click="$refs.inputAdjuntos.click()" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false"
              @drop.prevent="soltarAdjuntos"
              :class="['border-2 border-dashed rounded-lg p-5 text-center cursor-pointer transition-colors',
                arrastrando ? 'border-purple-400 bg-purple-50' : 'border-gray-300 hover:border-purple-300 hover:bg-gray-50']">
              <p class="text-base text-gray-600">Arrastra aquí los archivos o <span class="text-purple-600 font-bold">haz clic para elegirlos</span></p>
              <p class="text-xs text-gray-400 mt-1">PDF, imagen, XML, ZIP, Excel o Word · máx. 10 MB por archivo · hasta 10 archivos</p>
              <input ref="inputAdjuntos" type="file" multiple class="hidden"
                accept=".pdf,.jpg,.jpeg,.png,.xml,.zip,.xlsx,.docx" @change="elegirAdjuntos">
            </div>
            <div v-for="(archivo, i) in adjuntos" :key="archivo.name + i"
              class="flex items-center gap-3 mt-2 px-4 py-2 bg-purple-50 border border-purple-100 rounded-lg text-sm text-gray-700">
              <span class="flex-1 truncate font-medium">{{ archivo.name }}</span>
              <span class="text-gray-400">{{ tamano(archivo.size) }}</span>
              <button @click="adjuntos.splice(i, 1)" class="text-red-500 hover:text-red-700 font-bold" title="Quitar">✕</button>
            </div>
          </div>

          <div>
            <h3 class="text-base font-bold text-gray-500 uppercase mb-3">Adjunto</h3>
            <div v-if="cargando" class="text-base text-gray-400">Revisando facturas...</div>
            <div v-else-if="!lista" class="p-4 rounded-lg bg-red-50 border border-red-200 text-red-700 text-base">
              No se puede enviar: {{ pendientes }} folio(s) sin factura cargada.
            </div>
            <div v-else class="p-4 rounded-lg bg-gray-50 border space-y-2">
              <p class="text-base font-bold text-gray-800">OP_{{ rowData.op }}.zip</p>
              <p class="text-sm text-gray-500">Orden de pago en PDF{{ rowData.comprobante ? ', comprobante de pago' : '' }} y {{ files.length }} factura(s) en carpetas por cliente:</p>
              <div v-for="(file, index) in files" :key="index" class="flex items-center gap-3 text-sm font-medium text-gray-700 ml-2">
                <svg class="w-5 h-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z">
                  </path>
                </svg>
                <span class="text-gray-400 w-24 truncate">{{ file.folio }}</span>
                <span>{{ file.name }}</span>
              </div>
            </div>
          </div>

        </div>

        <!-- Footer Modal -->
        <div class="px-8 py-6 border-t border-gray-100 flex justify-end bg-gray-50 rounded-b-xl">
          <button @click="submit" :disabled="!lista || enviando || cargando"
            :class="['px-8 py-4 rounded-lg text-lg font-bold transition-colors shadow-sm tracking-wide text-white',
              (!lista || enviando || cargando) ? 'bg-gray-300 cursor-not-allowed' : 'bg-purple-500 hover:bg-purple-600']">
            {{ enviando ? 'Enviando...' : 'Enviar correo' }}
          </button>
        </div>

      </div>
    </div>
  </transition>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';
import Multiselect from 'vue-multiselect';
import 'vue-multiselect/dist/vue-multiselect.min.css';

export default {
  name: 'ModalNotificacion',
  components: {
    Multiselect
  },
  props: {
    show: { type: Boolean, default: false },
    // Fila de la orden de pago
    rowData: { type: Object, default: () => ({}) }
  },
  data() {
    return {
      form: { usuarios: [], contactos: [], mensaje: '' },
      opcionesUsuarios: ['admin@empresa.com', 'finanzas@empresa.com', 'gerencia@empresa.com'],
      opcionesContactos: ['ventas@proveedor.com', 'cobranza@proveedor.com'],
      files: [],
      lista: false,
      pendientes: 0,
      cargando: false,
      enviando: false,
      adjuntos: [],
      arrastrando: false
    };
  },
  computed: {
    esPagada() {
      return !!this.rowData && this.rowData.estatus === 'PAGADA';
    }
  },
  watch: {
    show(val) {
      if (val) {
        this.form = { usuarios: [], contactos: [], mensaje: '' };
        this.adjuntos = [];
        this.cargarFacturas();
      }
    }
  },
  methods: {
    // Se vuelve a revisar en el servidor: todas las facturas deben estar cargadas
    async cargarFacturas() {
      this.files = [];
      this.lista = false;
      if (!this.rowData || !this.rowData.id) return;
      this.cargando = true;
      try {
        const { data } = await axios.get(`/control-proveedores/ordenes/${this.rowData.id}/facturas`);
        this.lista = !!(data.resumen && data.resumen.lista);
        this.pendientes = data.resumen ? data.resumen.folios - data.resumen.cargados : 0;
        this.files = (data.folios || []).flatMap(f => f.archivos
          .map(a => ({ name: a.nombre, folio: f.folio })));
      } catch (error) {
        this.lista = false;
      } finally {
        this.cargando = false;
      }
    },
    close() {
      this.$emit('close');
    },
    addUsuarioTag(newTag) {
      this.opcionesUsuarios.push(newTag);
      this.form.usuarios.push(newTag);
    },
    addContactoTag(newTag) {
      this.opcionesContactos.push(newTag);
      this.form.contactos.push(newTag);
    },
    elegirAdjuntos(evento) {
      this.agregarAdjuntos(Array.from(evento.target.files || []));
      evento.target.value = '';
    },
    soltarAdjuntos(evento) {
      this.arrastrando = false;
      this.agregarAdjuntos(Array.from(evento.dataTransfer.files || []));
    },
    agregarAdjuntos(archivos) {
      const permitidos = /\.(pdf|jpe?g|png|xml|zip|xlsx|docx)$/i;
      const rechazados = [];
      archivos.forEach(a => {
        if (!permitidos.test(a.name)) rechazados.push(`${a.name}: tipo no permitido`);
        else if (a.size > 10 * 1024 * 1024) rechazados.push(`${a.name}: pesa más de 10 MB`);
        else if (this.adjuntos.length >= 10) rechazados.push(`${a.name}: máximo 10 archivos`);
        else if (!this.adjuntos.some(x => x.name === a.name && x.size === a.size)) this.adjuntos.push(a);
      });
      if (rechazados.length) {
        Swal.fire({ title: 'Algunos archivos no se agregaron', html: rechazados.join('<br>'), icon: 'warning', confirmButtonColor: '#3182CE' });
      }
    },
    tamano(bytes) {
      return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
    },
    async submit() {
      if (!this.lista || this.enviando) return;
      if (!this.form.usuarios.length && !this.form.contactos.length) {
        Swal.fire({ title: 'Faltan correos', text: 'Agrega al menos un usuario o contacto del proveedor.', icon: 'warning', confirmButtonColor: '#3182CE' });
        return;
      }

      this.enviando = true;
      try {
        // FormData para poder mandar los archivos junto con los correos
        const datos = new FormData();
        this.form.usuarios.forEach(c => datos.append('usuarios[]', c));
        this.form.contactos.forEach(c => datos.append('contactos[]', c));
        if (this.form.mensaje) datos.append('mensaje', this.form.mensaje);
        if (this.esPagada) this.adjuntos.forEach(a => datos.append('adjuntos[]', a));

        const { data } = await axios.post(`/control-proveedores/ordenes/${this.rowData.id}/enviar-correo`, datos, {
          headers: { 'Content-Type': 'multipart/form-data' },
          timeout: 0
        });
        this.$emit('send', data);
        this.close();
      } catch (error) {
        const d = error.response && error.response.data;
        let msg = (d && d.error) || 'No se pudo enviar el correo.';
        if (d && d.errors) msg = Object.values(d.errors).flat().join('\n');
        const esc = t => String(t).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
        Swal.fire({ title: d && d.bloqueo_facturas ? 'Facturas incompletas' : 'Error', html: esc(msg).replace(/\n/g, '<br>'), icon: 'error', confirmButtonColor: '#3182CE' });
        if (d && d.bloqueo_facturas) {
          this.$emit('bloqueado', d);
          this.close();
        }
      } finally {
        this.enviando = false;
      }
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

/* ============================================== */
/* AJUSTES PARA QUE EL MULTISELECT RESPETE LA ESCALA */
/* ============================================== */
::v-deep .custom-multiselect-modal .multiselect__tags {
  border-color: #D1D5DB !important;
  border-radius: 0.5rem !important; 
  font-size: 16px !important;
  min-height: 48px !important;
  padding-top: 10px !important;
  padding-left: 12px !important;
}

::v-deep .custom-multiselect-modal .multiselect__select {
  height: 48px !important;
}

::v-deep .custom-multiselect-modal .multiselect__single,
::v-deep .custom-multiselect-modal .multiselect__input {
  font-size: 16px !important;
  margin-bottom: 0px !important;
  padding-top: 2px !important;
}

::v-deep .custom-multiselect-modal .multiselect__tag {
  background-color: #9B8AF2 !important;
  font-size: 14px !important;
  margin-top: 2px !important;
}

::v-deep .custom-multiselect-modal .multiselect__tag-icon:focus,
::v-deep .custom-multiselect-modal .multiselect__tag-icon:hover {
  background-color: #7B68EE !important;
}

::v-deep .custom-multiselect-modal .multiselect__tag-icon:after {
  color: white !important;
}

::v-deep .custom-multiselect-modal .multiselect__option {
  font-size: 16px !important;
  padding: 12px 16px !important;
}

::v-deep .custom-multiselect-modal .multiselect__option--highlight {
  background: #9B8AF2 !important;
  outline: none;
  color: white;
}

::v-deep .custom-multiselect-modal .multiselect__option--highlight:after {
  background: #9B8AF2 !important;
  color: white;
}
</style>