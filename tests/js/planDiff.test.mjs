import assert from 'node:assert/strict';
import { test } from 'node:test';
import { planDiff } from '../../resources/js/utils/planDiff.js';

const item = (id, description, planned_amount, extra = {}) => ({ id, description, planned_amount, grant_expense_category_id: 1, supplier_id: null, ...extra });

test('voce rinominata: si riconosce dalla provenienza', () => {
    const diff = planDiff([item(1, 'Tornio', 1000)], [item(9, 'Tornio nuovo', '1.500,00', { previous_item_id: 1 })]);

    assert.equal(diff.rows.length, 1);
    assert.deepEqual(diff.rows[0].changed, ['Descrizione', 'Importo']);
    assert.equal(diff.delta, 500);
});

test('voci nuove, tolte e uguali', () => {
    const diff = planDiff([item(1, 'Tornio', 1000), item(2, 'Software', 300)], [item(8, ' tornio ', 1000), item(9, 'Pressa', 700)]);

    assert.deepEqual(diff.rows.map((row) => [row.description, row.status]).sort(), [['Pressa', 'nuova'], ['Software', 'tolta'], [' tornio ', 'cambiata']].sort());
    assert.equal(planDiff([item(1, 'Tornio', 1000)], [item(8, 'Tornio', 1000)]).unchanged, 1);
});

test('due voci uguali: nel dubbio non si abbinano', () => {
    const diff = planDiff([item(1, 'Tornio', 1000), item(2, 'Tornio', 2000)], [item(9, 'Tornio', 1000)]);

    assert.equal(diff.rows.filter((row) => row.status === 'tolta').length, 2);
    assert.equal(diff.after - diff.before, -2000);
});
