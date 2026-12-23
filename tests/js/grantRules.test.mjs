import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    canBlock,
    chapterLabel,
    chapterLimits,
    ruleConsequence,
    ruleStatement,
} from '../../resources/js/utils/grantRules.js';

const chapters = [
    { code: '002', name: 'Attrezzatura', threshold_group: 'beni' },
    { code: '003', name: 'Software', threshold_group: 'beni' },
];

test('il capitolo mostra codice e nome', () => {
    assert.equal(chapterLabel(chapters[0]), '002 — Attrezzatura');
    assert.equal(chapterLabel({ code: '002', name: '' }), '002');
});

test('la quota dice su quale importo si calcola', () => {
    assert.equal(
        ruleStatement({ type: 'min_share', params: { percent: '30' }, scope: { category_codes: ['002'] } }, chapters),
        "La spesa in 002 — Attrezzatura deve essere almeno il 30% dell'investimento totale.",
    );
});

test('il gruppo nomina i capitoli che somma', () => {
    assert.match(
        ruleStatement({ type: 'max_share', params: { percent: 10 }, scope: { threshold_group: 'beni' } }, chapters),
        /^La somma di 002 — Attrezzatura \+ 003 — Software non può superare il 10%/,
    );
});

test('un capitolo inesistente si vede nella frase', () => {
    assert.match(
        ruleStatement({ type: 'max_amount', params: { amount: 50000 }, scope: { category_codes: ['999'] } }, chapters),
        /999 \(capitolo non trovato\).*50\.000 €/,
    );
});

test('un parametro mancante lascia i puntini', () => {
    assert.match(ruleStatement({ type: 'min_total' }), /almeno … €/);
});

test('solo le regole sugli importi possono bloccare', () => {
    assert.equal(canBlock('min_total'), true);
    assert.equal(canBlock('deadline'), false);
    assert.match(ruleConsequence({ type: 'min_total', severity: 'blocking' }), /non passa alla rendicontazione finale/);
    assert.match(ruleConsequence({ type: 'deadline', severity: 'blocking' }), /avvisa/);
    assert.match(ruleConsequence({ type: 'min_total', severity: 'warning' }), /avvisa/);
});

test('percentuale e importo insieme: vale il più restrittivo', () => {
    assert.equal(
        chapterLimits({ min_share_percent: 30, max_share_percent: 40, max_amount: 50000 }),
        "dal 30% al 40% dell'investimento totale · al massimo 50.000 € (vale il più restrittivo)",
    );
    assert.equal(chapterLimits({ min_share_percent: '', max_amount: null }), '');
});
