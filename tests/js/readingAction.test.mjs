import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readingAction } from '../../resources/js/utils/readingAction.js';

const editor = { canUpdate: true, canStart: true };
const reading = (extra) => ({ status: 'da_confermare', running: false, pending: 0, ...extra });

test('mai letto: si legge da lì, o si caricano i documenti se non c\'è niente da leggere', () => {
    assert.deepEqual(readingAction(null, editor), { kind: 'start', label: 'Leggi i documenti' });
    assert.equal(readingAction(null, { canUpdate: true, canStart: false }).kind, 'upload');
});

test('dati da confermare: il pulsante dice quanti sono', () => {
    assert.deepEqual(readingAction(reading({ pending: 7 }), editor), { kind: 'confirm', label: 'Controlla e conferma (7)' });
});

test('lettura non riuscita: si riprova', () => {
    assert.equal(readingAction(reading({ status: 'errore' }), editor).label, 'Riprova la lettura');
    assert.equal(readingAction(reading({ status: 'errore' }), { canUpdate: true, canStart: false }).kind, 'upload');
});

test('spesa sopra il limite: prima si decide, non si riprova', () => {
    assert.equal(readingAction(reading({ status: 'errore', approve_up_to: 4 }), editor).kind, 'approve');
    assert.equal(readingAction(reading({ status: 'errore', approve_up_to: 4 }), { canUpdate: false, canStart: true }), null);
});

test('niente pulsante se è tutto controllato, se sta leggendo o se non si può modificare', () => {
    assert.equal(readingAction(reading(), editor), null);
    assert.equal(readingAction(reading({ status: 'lettura', running: true }), editor), null);
    assert.equal(readingAction(null, { canUpdate: false, canStart: true }), null);
    assert.equal(readingAction(reading({ pending: 3 }), { canUpdate: false, canStart: true }), null);
});
