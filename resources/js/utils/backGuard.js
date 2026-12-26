/**
 * Chi vuole dire la sua prima che la freccia «indietro» cambi pagina.
 *
 * Si importa in app.js: su `window` i listener girano nell'ordine in cui sono
 * nati, e questo deve arrivare prima di quello di Inertia, che la pagina la
 * cambia subito.
 */
let guard = null;

export const guardBack = (handler) => (guard = handler);

window.addEventListener('popstate', (event) => guard?.(event));
