const euro = new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR', useGrouping: 'always' });

export const formatEuro = (value) => euro.format(value || 0);

/** Con il segno: «+1.000,00 €». Zero è un trattino. */
export const formatDelta = (value) => (Math.abs(value ?? 0) < 0.005 ? '—' : (value > 0 ? '+' : '') + euro.format(value));
