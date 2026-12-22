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

    // Non scalare (un array, per esempio): non è un numero.
    if (typeof raw !== 'string') {
        return null;
    }

    let s = raw
        .replace(/\u00A0/g, '')
        .replace(/[\s€]/g, '')
        // Il meno tipografico «−» (U+2212), che arriva incollando da un
        // bilancio in PDF, vale come il meno normale.
        .replace(/\u2212/g, '-')
        .trim();

    if (s === '') {
        return null;
    }

    // Il segno si mette da parte e si rimette alla fine: un importo può essere
    // negativo (un utile in perdita) e il meno non deve disturbare le migliaia.
    // Si toglie UN solo segno: se ne resta un altro («+-5», «--5») non è un
    // numero.
    let negative = false;

    if (s[0] === '+' || s[0] === '-') {
        negative = s[0] === '-';
        s = s.slice(1);
    }

    if (s === '' || s[0] === '+' || s[0] === '-') {
        return null;
    }

    const hasComma = s.includes(',');
    const hasDot = s.includes('.');

    if (hasComma && hasDot) {
        // Solo la forma italiana valida: migliaia a gruppi di tre col punto,
        // poi la virgola decimale. «1,234.56» non è italiano: lo lasciamo
        // com'è e Number() lo scarta, invece di leggerlo 1,23456.
        if (/^[1-9]\d{0,2}(\.\d{3})+,\d+$/.test(s)) {
            s = s.replace(/\./g, '').replace(',', '.');
        }
    } else if (hasComma) {
        s = s.replace(',', '.');
    } else if (hasDot) {
        // Migliaia solo a gruppi di tre e senza zero iniziale: «0.500» è 0,5.
        if (/^[1-9]\d{0,2}(\.\d{3})+$/.test(s)) {
            s = s.replace(/\./g, '');
        }
    }

    const n = Number(s);

    if (!Number.isFinite(n)) {
        return null;
    }

    return negative ? -n : n;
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

// La somma di importi scritti all'italiana. I totali in pagina (piano,
// canoni) leggono i campi di MoneyInput, che contengono testo come
// «180.000,50»: parseFloat/Number ci cascano (parseFloat → 180, Number →
// NaN). Qui si passa dal parser condiviso, così la somma e la
// normalizzazione del server coincidono. `field` è facoltativo: senza, somma
// i valori stessi.
export function sumMoney(rows, field) {
    if (!Array.isArray(rows)) {
        return 0;
    }

    return rows.reduce((total, row) => {
        const raw = field === undefined ? row : row?.[field];

        return total + (parseItalianNumber(raw) ?? 0);
    }, 0);
}
