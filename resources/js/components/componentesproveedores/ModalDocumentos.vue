<template>
  <transition name="modal">
    <div v-if="show"
      class="fixed inset-0 bg-black bg-opacity-40 backdrop-blur-sm z-[100] flex items-center justify-center p-6 md:p-10">

      <div class="bg-white rounded-xl shadow-2xl w-full max-w-4xl overflow-hidden flex flex-col mx-4" style="max-height: 90vh;">

        <!-- Header -->
        <div class="flex items-center justify-between px-8 py-6 border-b border-gray-200">
          <div>
            <h2 class="text-2xl font-bold text-gray-800 tracking-wider">Facturas del proveedor</h2>
            <p v-if="info" class="text-base text-gray-500 mt-1">
              {{ info.op }} · {{ info.proveedor }} ·
              <span :class="lista ? 'text-green-600 font-bold' : 'text-orange-600 font-bold'">
                {{ cargados }}/{{ folios.length }} folio(s) con factura
              </span>
            </p>
          </div>
          <button @click="close" class="text-gray-400 hover:text-gray-900 transition-colors focus:outline-none">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
          </button>
        </div>

        <!-- Body -->
        <div class="p-8 overflow-y-auto text-left space-y-5">
          <p class="text-sm text-gray-500">
            Sube el PDF y el XML de cada folio. Con todos los folios cargados se puede aprobar la orden, descargar el ZIP y enviarlo por correo.
          </p>

          <div v-if="cargando" class="text-center text-gray-400 py-10 text-lg">Cargando folios...</div>
          <div v-else-if="folios.length === 0" class="text-center text-gray-400 py-10 text-lg italic">La orden no tiene folios.</div>

          <div v-for="f in folios" :key="f.folio_clave"
            :class="['rounded-xl border-2 p-5 transition-colors', arrastrando === f.folio_clave ? 'border-blue-400 bg-blue-50' : estadoFolioInfo(f).borde]"
            @dragover.prevent="arrastrando = f.folio_clave"
            @dragleave.prevent="arrastrando = null"
            @drop.prevent="soltar($event, f)">

            <div class="flex items-start justify-between gap-4">
              <div>
                <p class="text-lg font-bold text-gray-800">
                  Folio {{ f.folio }}
                  <span :class="['ml-2 text-xs font-bold uppercase px-2 py-1 rounded', estadoFolioInfo(f).chip]">{{ estadoFolioInfo(f).texto }}</span>
                </p>
                <p class="text-sm text-gray-500">
                  {{ f.operaciones }} operación(es) · ${{ fmt(f.total) }} {{ f.moneda }}
                  <span v-if="f.pedimentos.length"> · Ped. {{ f.pedimentos.join(', ') }}</span>
                </p>
              </div>

              <label :class="['shrink-0 rounded-lg px-4 py-2 text-sm font-bold uppercase shadow-sm transition-colors cursor-pointer',
                subiendo === f.folio_clave ? 'bg-gray-300 text-white cursor-wait' : 'bg-blue-500 hover:bg-blue-600 text-white']">
                {{ subiendo === f.folio_clave ? 'Subiendo...' : 'Subir PDF / XML' }}
                <input type="file" multiple accept=".pdf,.xml" class="hidden" :disabled="subiendo !== null"
                  @change="elegir($event, f)">
              </label>
            </div>

            <div class="mt-3 space-y-2">
              <div v-for="a in f.archivos" :key="a.id" class="px-4 py-3 rounded-lg border bg-gray-50">
                <div class="flex items-center gap-3 text-base text-gray-800">
                  <span :class="['text-xs font-black uppercase px-2 py-1 rounded', a.extension === 'pdf' ? 'bg-red-100 text-red-700' : 'bg-indigo-100 text-indigo-700']">
                    {{ a.extension }}
                  </span>
                  <a :href="a.url" target="_blank" rel="noopener" class="flex-1 truncate hover:underline text-blue-700" title="Abrir">{{ a.nombre }}</a>
                  <span v-if="a.folio_xml" class="text-xs text-gray-500">XML: {{ a.folio_xml }}</span>
                  <button @click="eliminar(a, f)" class="text-[#E74C3C] hover:text-red-700 transition-colors" title="Eliminar archivo">
                    <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24">
                      <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM7 9a1 1 0 000 2h6a1 1 0 100-2H7z" clip-rule="evenodd"></path>
                    </svg>
                  </button>
                </div>
                <p class="text-xs text-gray-500 mt-1 ml-12">Subió {{ a.subio || 's/d' }} · {{ a.fecha }}</p>
              </div>
              <p v-if="f.archivos.length === 0" class="text-sm text-gray-400 italic">
                Arrastra aquí los archivos de este folio o usa el botón.
              </p>
            </div>
          </div>
        </div>

        <!-- Footer -->
        <div class="px-8 py-6 border-t border-gray-100 flex justify-between items-center bg-gray-50 rounded-b-xl">
          <span class="text-sm text-gray-500">
            <template v-if="lista">Todos los folios tienen factura: ya puedes descargar el ZIP.</template>
            <template v-else>Faltan {{ folios.length - cargados }} folio(s) sin factura. Solo PDF o XML, máx. 10 MB.</template>
          </span>
          <div class="flex gap-3">
            <button v-if="folios.length" @click="cerrarYDescargar" :disabled="!lista"
              :class="['border-2 px-6 py-3 rounded-lg text-base font-bold tracking-wide', lista ? 'bg-white border-blue-500 text-blue-600 hover:bg-blue-50' : 'bg-gray-100 border-gray-300 text-gray-400 cursor-not-allowed']"
              :title="lista ? 'Descargar la orden con sus facturas' : 'Todos los folios deben tener su factura cargada'">
              Descargar ZIP
            </button>
            <button @click="close"
              class="bg-blue-500 hover:bg-blue-600 text-white px-8 py-3 rounded-lg text-base font-bold transition-colors shadow-sm tracking-wide">
              Cerrar
            </button>
          </div>
        </div>

      </div>
    </div>
  </transition>
</template>

<script>
import axios from 'axios';
import Swal from 'sweetalert2';

export default {
  name: 'ModalDocumentos',
  props: {
    show: { type: Boolean, default: false },
    // Fila de la orden de pago (necesita id)
    orden: { type: Object, default: null }
  },
  data() {
    return {
      info: null,
      folios: [],
      cargando: false,
      subiendo: null,
      arrastrando: null,
      huboCambios: false
    };
  },
  computed: {
    cargados() {
      return this.folios.filter(f => f.archivos.length > 0).length;
    },
    lista() {
      return this.folios.length > 0 && this.cargados === this.folios.length;
    }
  },
  watch: {
    show(val) {
      if (val) {
        this.huboCambios = false;
        this.cargar();
      }
    }
  },
  methods: {
    async cargar() {
      if (!this.orden || !this.orden.id) return;
      this.cargando = true;
      try {
        const { data } = await axios.get(`/control-proveedores/ordenes/${this.orden.id}/facturas`);
        this.info = data.orden;
        this.folios = data.folios || [];
      } catch (error) {
        this.error(error, 'No se pudieron cargar las facturas de la orden.');
      } finally {
        this.cargando = false;
      }
    },

    elegir(evento, folio) {
      const archivos = Array.from(evento.target.files || []);
      evento.target.value = '';
      this.subir(folio, archivos);
    },

    soltar(evento, folio) {
      this.arrastrando = null;
      this.subir(folio, Array.from(evento.dataTransfer.files || []));
    },

    async subir(folio, archivos) {
      if (!archivos.length || this.subiendo) return;

      const invalidos = archivos.filter(a => !/\.(pdf|xml)$/i.test(a.name));
      if (invalidos.length) {
        Swal.fire({ title: 'Archivo no permitido', text: `Solo PDF o XML: ${invalidos.map(a => a.name).join(', ')}`, icon: 'warning', confirmButtonColor: '#3182CE' });
        return;
      }
      const pesados = archivos.filter(a => a.size > 10 * 1024 * 1024);
      if (pesados.length) {
        Swal.fire({ title: 'Archivo muy pesado', text: `Máximo 10 MB: ${pesados.map(a => a.name).join(', ')}`, icon: 'warning', confirmButtonColor: '#3182CE' });
        return;
      }

      const form = new FormData();
      form.append('proveedor', this.info.proveedor);
      form.append('folio', folio.folio);
      archivos.forEach(a => form.append('archivos[]', a));

      this.subiendo = folio.folio_clave;
      try {
        const { data } = await axios.post('/control-proveedores/facturas', form, {
          headers: { 'Content-Type': 'multipart/form-data' }
        });
        folio.archivos.push(...data.archivos);
        this.huboCambios = true;

        if (data.advertencias && data.advertencias.length) {
          Swal.fire({
            title: 'Revisa el folio',
            html: `<p>${this.esc(data.message)}</p><p class="text-sm text-orange-600 mt-2">${data.advertencias.map(this.esc).join('<br>')}</p>`,
            icon: 'warning', confirmButtonColor: '#3182CE'
          });
        }
      } catch (error) {
        this.error(error, 'No se pudieron subir los archivos.');
      } finally {
        this.subiendo = null;
      }
    },

    async eliminar(archivo, folio) {
      const res = await Swal.fire({
        title: 'Eliminar archivo',
        text: `${archivo.nombre} del folio ${folio.folio}`,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#E74C3C',
        confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar'
      });
      if (!res.isConfirmed) return;

      try {
        await axios.delete(`/control-proveedores/facturas/${archivo.id}`);
        folio.archivos = folio.archivos.filter(a => a.id !== archivo.id);
        this.huboCambios = true;
      } catch (error) {
        this.error(error, 'No se pudo eliminar el archivo.');
      }
    },

    // Mismo criterio que AuditoriaFacturasService::estadoFolio
    estadoFolio(f) {
      return f.archivos.length ? 'CARGADO' : 'SIN_ARCHIVOS';
    },

    estadoFolioInfo(f) {
      return {
        SIN_ARCHIVOS: { texto: 'Sin archivos', chip: 'bg-orange-100 text-orange-700', borde: 'border-orange-200' },
        CARGADO: { texto: 'Con factura', chip: 'bg-green-100 text-green-700', borde: 'border-green-300' }
      }[this.estadoFolio(f)];
    },

    // El padre recibe los nombres (para el modal de correo) y si hubo cambios
    archivosSubidos() {
      return this.folios.flatMap(f => f.archivos.map(a => ({ name: a.nombre, url: a.url, folio: f.folio })));
    },

    close() {
      this.$emit('close', this.archivosSubidos(), { cambios: this.huboCambios, descargar: false });
    },

    cerrarYDescargar() {
      if (!this.lista) return;
      this.$emit('close', this.archivosSubidos(), { cambios: this.huboCambios, descargar: true });
    },

    fmt(v) {
      return (Number(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },

    esc(s) {
      return String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    },

    error(error, mensaje) {
      const d = error && error.response && error.response.data;
      let msg = (d && d.error) || mensaje;
      if (d && d.errors) msg = Object.values(d.errors).flat().join('\n');
      Swal.fire({ title: 'Error', html: this.esc(msg).replace(/\n/g, '<br>'), icon: 'error', confirmButtonColor: '#3182CE' });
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