import assert from 'node:assert/strict';
import { test } from 'node:test';
import { emptyRow, isEmptyRow, mergeRows, readyChoices } from '../../resources/js/utils/practiceRows.js';

test('il foglio si aggiunge a quello che è già scritto, e le righe vuote spariscono', () => {
    const mine = { ...emptyRow(), code: 'A1' };
    const { rows, left } = mergeRows([emptyRow(), mine], [{ client_id: null, code: 'B2', unread: ['Azienda: «X»'] }], 10);

    assert.equal(left, 0);
    assert.deepEqual(rows.map((row) => row.code), ['A1', 'B2']);
    assert.equal(rows[1].client_id, '');
    assert.deepEqual(rows[1].unread, ['Azienda: «X»']);
    assert.equal(isEmptyRow(emptyRow()), true);
});

test('quello che non ci sta si conta, non sparisce in silenzio', () => {
    assert.equal(mergeRows([], [{ code: '1' }, { code: '2' }, { code: '3' }], 2).left, 1);
});

test('si propone già scelto solo un dato senza dubbi', () => {
    const option = (id, found) => ({ document_id: id, found });
    const field = (key, current, options) => ({ key, current, options });

    assert.deepEqual(
        readyChoices([
            field('vuoto', null, [option(1, true)]),
            field('scansione', null, [option(1, null)]),
            field('non_ritrovato', null, [option(1, false)]),
            field('gia_scritto', 'X', [option(1, true)]),
            field('due_letture', null, [option(1, true), option(2, true)]),
        ]),
        { vuoto: 1, scansione: 1, non_ritrovato: '', gia_scritto: '', due_letture: '' },
    );
});
