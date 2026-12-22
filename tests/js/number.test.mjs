/*
 * number.js deve decidere come app/Support/ItalianNumber.php: gli stessi
 * esempi dei test PHP, stesso esito.
 *
 * node --test tests/js
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { parseItalianNumber, sumMoney } from '../../resources/js/utils/number.js';

test('il decimale all italiana usa la virgola', () => {
    assert.equal(parseItalianNumber('1,8'), 1.8);
    assert.equal(parseItalianNumber('180.000,50'), 180000.5);
});

test('il punto a gruppi di tre e migliaia', () => {
    assert.equal(parseItalianNumber('1.800'), 1800);
    assert.equal(parseItalianNumber('180.000'), 180000);
    assert.equal(parseItalianNumber('1.000.000'), 1000000);
});

test('il punto decimale all inglese resta', () => {
    assert.equal(parseItalianNumber('180000.50'), 180000.5);
    assert.equal(parseItalianNumber('12.5'), 12.5);
});

test('con entrambi i separatori solo la forma italiana', () => {
    assert.equal(parseItalianNumber('1.800,5'), 1800.5);
    // Forma all'inglese: scartata (come numeric lato server).
    assert.equal(parseItalianNumber('1,234.56'), null);
});

test('un gruppo con zero iniziale non e migliaia', () => {
    assert.equal(parseItalianNumber('0.500'), 0.5);
});

test('i valori non numerici tornano null', () => {
    assert.equal(parseItalianNumber(['x']), null);
    assert.equal(parseItalianNumber(''), null);
    assert.equal(parseItalianNumber(null), null);
    assert.equal(parseItalianNumber(undefined), null);
});

test('gli interi e gli spazi e l euro', () => {
    assert.equal(parseItalianNumber('180000'), 180000);
    assert.equal(parseItalianNumber('  1.800 € '), 1800);
});

test('sumMoney somma importi scritti all italiana', () => {
    // Il bug del giro: parseFloat('180.000,50') = 180, Number('1.800,25') = NaN.
    const rows = [{ amount: '180.000,50' }, { amount: '1.800,25' }];
    assert.equal(sumMoney(rows, 'amount'), 181800.75);
});

test('sumMoney ignora righe vuote o non numeriche', () => {
    const rows = [{ amount: '1.800,25' }, { amount: '' }, { amount: null }, {}];
    assert.equal(sumMoney(rows, 'amount'), 1800.25);
    assert.equal(sumMoney([], 'amount'), 0);
    assert.equal(sumMoney(null, 'amount'), 0);
});

test('sumMoney senza campo somma i valori stessi', () => {
    assert.equal(sumMoney(['1.800,25', '180.000,50']), 181800.75);
});

test('gli importi negativi tengono il segno', () => {
    assert.equal(parseItalianNumber('-1.800'), -1800);
    assert.equal(parseItalianNumber('-1.000,50'), -1000.5);
    assert.equal(parseItalianNumber('-5000,50'), -5000.5);
    assert.equal(parseItalianNumber('-'), null);
    // Il meno tipografico vale come il meno normale.
    assert.equal(parseItalianNumber('\u22121.800,25'), -1800.25);
    // Un solo segno: un secondo segno non è un numero.
    assert.equal(parseItalianNumber('+-5'), null);
    assert.equal(parseItalianNumber('--5'), null);
    assert.equal(parseItalianNumber('+5'), 5);
});
