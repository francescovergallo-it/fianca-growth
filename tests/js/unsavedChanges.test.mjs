import assert from 'node:assert/strict';
import { test } from 'node:test';
import { errorMessages, errorSummary, losesChanges } from '../../resources/js/utils/unsavedChanges.js';

const visit = { prefetch: false, preserveState: false };

test('si chiede conferma solo se si perde qualcosa', () => {
    assert.equal(losesChanges({ dirty: true, saving: false, visit }), true);
    assert.equal(losesChanges({ dirty: false, saving: false, visit }), false);
    assert.equal(losesChanges({ dirty: true, saving: true, visit }), false);
    assert.equal(losesChanges({ dirty: true, saving: false, visit: { ...visit, prefetch: true } }), false);
    assert.equal(losesChanges({ dirty: true, saving: false, visit: { ...visit, preserveState: true } }), false);
    // Un modulo che tiene lo stato solo in caso di errori porta comunque via la pagina.
    assert.equal(losesChanges({ dirty: true, saving: false, visit: { ...visit, preserveState: 'errors' } }), true);
});

test('la conferma chiesta dal server non è un errore, e un messaggio ripetuto vale uno', () => {
    assert.deepEqual(errorMessages({ documents_token: 'Conferma', a: 'Manca', b: 'Manca', c: 'Troppo lungo' }), ['Manca', 'Troppo lungo']);
    assert.deepEqual(errorMessages(undefined), []);
    assert.match(errorSummary(1), /un dato/);
    assert.match(errorSummary(3), /3 dati/);
});
