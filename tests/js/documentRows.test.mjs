import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addTypes, toRequirements, toRows } from '../../resources/js/utils/documentRows.js';

const requirement = (extra = {}) => ({
    document_type_id: 1,
    phase: 'application',
    is_mandatory: true,
    client_instructions: 'Serve aggiornata.',
    is_active: true,
    ...extra,
});

test('lo stesso documento in due fasi è una riga sola', () => {
    const rows = toRows([requirement(), requirement({ phase: 'final_report' })]);

    assert.equal(rows.length, 1);
    assert.deepEqual(rows[0].phases, ['application', 'final_report']);
});

test('istruzioni diverse restano su due righe: nessuna si perde', () => {
    const rows = toRows([requirement(), requirement({ phase: 'final_report', client_instructions: 'Di fine lavori.' })]);

    assert.equal(rows.length, 2);
    assert.deepEqual(
        toRequirements(rows).map((r) => r.client_instructions),
        ['Serve aggiornata.', 'Di fine lavori.'],
    );
});

test('dieci documenti si aggiungono insieme, con una riga ciascuno', () => {
    const rows = [];
    addTypes(rows, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 'application');

    assert.equal(rows.length, 10);
    assert.equal(toRequirements(rows).length, 10);
});

test('un documento suggerito porta condizioni e obbligo letti dal bando', () => {
    const rows = [];
    const suggested = [{ id: 7, is_mandatory: false, client_instructions: 'Solo per le società.' }];
    addTypes(rows, [7, 8], 'application', suggested);

    assert.equal(rows[0].is_mandatory, false);
    assert.equal(rows[0].client_instructions, 'Solo per le società.');
    assert.equal('id' in rows[0], false);
    assert.equal(rows[1].is_mandatory, true);
});

test('un documento già presente prende la nuova fase e tiene le istruzioni', () => {
    const rows = toRows([requirement()]);
    addTypes(rows, [1], 'final_report');
    addTypes(rows, [1], 'final_report');

    assert.equal(rows.length, 1);
    assert.deepEqual(rows[0].phases, ['application', 'final_report']);
    assert.equal(rows[0].client_instructions, 'Serve aggiornata.');
});
