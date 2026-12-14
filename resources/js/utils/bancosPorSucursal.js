// Claves que aparecen en el nombre de cada banco receptor
const CLAVES_SUCURSAL = {
  NOGALES: ['NOG'],
  LAREDO: ['LRD', 'NLD', 'LAREDO', 'REY', 'REYNOSA'],
  TIJUANA: ['TIJ'],
  MEXICALI: ['MXL'],
  MANZANILLO: ['ZLO', 'MANZ'],
  VERACRUZ: ['VER'],
  ALTAMIRA: ['ALT'],
  ENSENADA: ['ENS'],
  REYNOSA: ['REY', 'REYNOSA']
};
const CLAVES_TRANSPORTACTICS = ['TRANSPO'];
const CLAVES_INTSHIPPERTS = ['INTSHIPP'];
const CLAVES_DOLARES = ['DLLS', 'DLL', 'USD', 'DOLARES'];
const CUENTA_DOLARES_COMUN = '2628';

const TODAS_LAS_CLAVES = [
  ...Object.values(CLAVES_SUCURSAL).flat(),
  ...CLAVES_TRANSPORTACTICS,
  ...CLAVES_INTSHIPPERTS
];

function nombreBanco(banco) {
  return String(typeof banco === 'object' && banco !== null ? (banco.nombre || banco.label || '') : banco || '').toUpperCase();
}

// La clave debe ser una palabra completa del nombre ("VER" no debe coincidir con "VERDE")
function tieneClave(nombre, claves) {
  const palabras = nombre.split(/[^A-Z0-9]+/);
  return claves.some(clave => palabras.some(p => p === clave || (clave.length > 4 && p.startsWith(clave))));
}

function esCuentaDolares(nombre) {
  return tieneClave(nombre, CLAVES_DOLARES);
}

function esDeOtraEmpresa(nombre) {
  return tieneClave(nombre, CLAVES_TRANSPORTACTICS) || tieneClave(nombre, CLAVES_INTSHIPPERTS);
}

/**
 * Bancos que corresponden a la sucursal o al servicio.
 * - Transportactics / Intshipperts: solo sus cuentas (pesos y dólares).
 * - Manzanillo (InTactics): sus cuentas en pesos y su cuenta en dólares (ZLO).
 * - Resto de InTactics: sus cuentas en pesos y la cuenta en dólares común
 *   (todas las de dólares que no son de Manzanillo).
 * - Siempre se agregan las cuentas generales (sin clave de sucursal ni de servicio).
 * Si no hay ninguna coincidencia, regresa todos.
 */
export function filtrarBancos(bancos, sucursal, esTransportactics, esIntshipperts) {
  const lista = Array.isArray(bancos) ? bancos : [];
  if (!sucursal && !esTransportactics && !esIntshipperts) {
    return lista;
  }

  let filtrados;
  if (esTransportactics) {
    filtrados = lista.filter(b => tieneClave(nombreBanco(b), CLAVES_TRANSPORTACTICS));
  } else if (esIntshipperts) {
    filtrados = lista.filter(b => tieneClave(nombreBanco(b), CLAVES_INTSHIPPERTS));
  } else {
    const texto = String(sucursal || '').toUpperCase();
    const ciudad = Object.keys(CLAVES_SUCURSAL).find(c => texto.includes(c));
    const clavesCiudad = ciudad ? CLAVES_SUCURSAL[ciudad] : [];
    const esManzanillo = ciudad === 'MANZANILLO';

    filtrados = lista.filter(b => {
      const nombre = nombreBanco(b);

      // Las cuentas de Transportactics e Intshipperts nunca salen en InTactics
      if (esDeOtraEmpresa(nombre)) {
        return false;
      }

      // Dólares: Manzanillo usa la suya; las demás sucursales, la común (cualquiera que no sea de ZLO)
      if (esCuentaDolares(nombre)) {
        if (esManzanillo) {
          return tieneClave(nombre, CLAVES_SUCURSAL.MANZANILLO);
        }
        return nombre.split(/[^A-Z0-9]+/).includes(CUENTA_DOLARES_COMUN);
      }

      // Pesos: las de la ciudad
      if (tieneClave(nombre, clavesCiudad)) {
        return true;
      }

      // Cuentas generales (sin clave de sucursal ni de servicio)
      return !tieneClave(nombre, TODAS_LAS_CLAVES);
    });
  }

  return filtrados.length > 0 ? filtrados : lista;
}