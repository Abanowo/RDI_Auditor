export const TIPOS_OPERACION = [
  { value: 'IMPO', label: 'Importación' },
  { value: 'EXPO', label: 'Exportación' }
];

const SERVICIOS = ['TRANSPORTACTICS', 'INTSHIPPERTS'];

function limpiar(texto) {
  return String(texto || '').toUpperCase().replace(/\s+/g, ' ').trim();
}

// "NOGALES IMPO/EXPO" → { base: 'NOGALES', tipos: ['IMPO', 'EXPO'], servicio: '' }
export function partirSucursal(valor) {
  const texto = limpiar(valor);
  let servicio = '';
  SERVICIOS.forEach(svc => {
    if (texto.includes(svc.substring(0, 12))) {
      servicio = svc;
    }
  });
  const tipos = [];
  if (/\bIMPO\b/.test(texto)) {
    tipos.push('IMPO');
  }
  if (/\bEXPO\b/.test(texto)) {
    tipos.push('EXPO');
  }
  const base = texto
    .replace(/\b(IMPO|EXPO)\b/g, ' ')
    .replace(/TRANSPORTACTICS?|INTSHIPPERTS?/g, ' ')
    .replace(/\//g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  return { base, tipos, servicio };
}

// Ciudades del catálogo (sin IMPO/EXPO). Marítima = la que viene sola, sin variantes IMPO / EXPO.
export function basesSucursal(opciones) {
  const lista = (opciones || []).map(o => limpiar(typeof o === 'object' && o !== null ? (o.nombre || o.label) : o)).filter(Boolean);
  const bases = [];
  const maritimas = new Set();
  lista.forEach(op => {
    const { base, tipos } = partirSucursal(op);
    if (!base) {
      return;
    }
    if (!bases.includes(base)) {
      bases.push(base);
    }
    if (tipos.length === 0) {
      maritimas.add(base);
    }
  });
  // Si una ciudad viene sola y también con IMPO/EXPO, no es marítima
  lista.forEach(op => {
    const { base, tipos } = partirSucursal(op);
    if (tipos.length) {
      maritimas.delete(base);
    }
  });
  return { bases, maritimas };
}

// Arma el valor que se guarda
export function componerSucursal(base, tipos, esMaritima, servicio = '') {
  const b = limpiar(base);
  if (!b) {
    return '';
  }
  if (servicio) {
    return `${b} ${servicio}`;
  }
  if (esMaritima) {
    return b;
  }
  const t = (tipos || []).filter(x => x === 'IMPO' || x === 'EXPO');
  if (t.includes('IMPO') && t.includes('EXPO')) {
    return `${b} IMPO/EXPO`;
  }
  return `${b} ${t[0] || 'IMPO'}`;
}

// Quita el tipo de operación (para armar "CIUDAD TRANSPORTACTICS" / "CIUDAD INTSHIPPERTS")
export function sinTipoOperacion(valor) {
  return limpiar(valor).replace(/\s*\b(IMPO\/EXPO|IMPO|EXPO)\b/g, '').replace(/\s+/g, ' ').trim();
}