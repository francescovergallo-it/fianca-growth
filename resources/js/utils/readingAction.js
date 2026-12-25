/**
 * Che cosa resta da fare sulla lettura dei documenti di un bando.
 *
 * `null` quando non c'è niente da fare, o chi guarda non può farlo: allora
 * basta un link discreto.
 */
export function readingAction(reading, { canUpdate, canStart }) {
    if (!canUpdate || reading?.running) {
        return null;
    }
    if (reading?.approve_up_to) {
        return { kind: 'approve', label: 'Decidi se leggere' };
    }
    if (!reading || reading.status === 'errore') {
        if (!canStart) {
            return { kind: 'upload', label: 'Carica i documenti' };
        }

        return { kind: 'start', label: reading ? 'Riprova la lettura' : 'Leggi i documenti' };
    }

    return reading.pending > 0 ? { kind: 'confirm', label: `Controlla e conferma (${reading.pending})` } : null;
}
