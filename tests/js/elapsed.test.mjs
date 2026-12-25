import assert from 'node:assert/strict';
import test from 'node:test';
import { elapsed } from '../../resources/js/utils/elapsed.js';

const start = '2026-12-25T16:57:37+00:00';
const after = (seconds) => Date.parse(start) + seconds * 1000;

test('dice da quanto tempo si legge', () => {
    assert.equal(elapsed(start, after(9)), '9 s');
    assert.equal(elapsed(start, after(125)), '2 min 05 s');
});

test('non va sotto zero e tace senza una data', () => {
    assert.equal(elapsed(start, after(-30)), '0 s');
    assert.equal(elapsed(null), '');
});
