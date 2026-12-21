/*
 * number.js deve decidere come app/Support/ItalianNumber.php: gli stessi
 * esempi dei test PHP, stesso esito.
 *
 * node --test tests/js
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { parseItalianNumber } from '../../resources/js/utils/number.js';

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
