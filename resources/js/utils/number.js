// Numeri scritti all'italiana.
//
// Stessa logica di app/Support/ItalianNumber.php (lato server): l'anteprima
// che l'operatore vede e la normalizzazione del server devono coincidere.
// Se cambi una, cambia l'altra.
//
// L'ambiguità che conta: «1.800» all'italiana è milleottocento, non 1,8.
// Un punto da solo è separatore di migliaia solo quando il numero è a gruppi
// di tre cifre; altrimenti è un decimale all'inglese e resta.

export function parseItalianNumber(raw) {
    if (raw === null || raw === undefined) {
        return null;
    }

    if (typeof raw === 'number') {
        return Number.isFinite(raw) ? raw : null;
    }

    let s = String(raw)
        .replace(/\u00A0/g, '')
        .replace(/[\s€]/g, '')
        .trim();

    if (s === '') {
        return null;
    }

    const hasComma = s.includes(',');
    const hasDot = s.includes('.');

    if (hasComma && hasDot) {
        // Italiano pieno: punto migliaia, virgola decimali.
        s = s.replace(/\./g, '').replace(',', '.');
    } else if (hasComma) {
        s = s.replace(',', '.');
    } else if (hasDot) {
        if (/^\d{1,3}(\.\d{3})+$/.test(s)) {
            s = s.replace(/\./g, '');
        }
    }

    const n = Number(s);

    return Number.isFinite(n) ? n : null;
}

export function formatEuro(value) {
    const n = typeof value === 'number' ? value : parseItalianNumber(value);

    if (n === null) {
        return '';
    }

    return new Intl.NumberFormat('it-IT', {
        style: 'currency',
        currency: 'EUR',
    }).format(n);
}
