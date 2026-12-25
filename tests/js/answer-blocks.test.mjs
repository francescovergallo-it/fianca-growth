import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answerBlocks } from '../../resources/js/utils/answerBlocks.js';

test('gli elenchi diventano elenchi e il resto paragrafi', () => {
    assert.deepEqual(answerBlocks('Sono ammesse:\n- le consulenze [1]\n\n- i brevetti [2]\nEntro il 4%.\n\nAltro paragrafo\nsu due righe'), [
        { text: 'Sono ammesse:' },
        { items: ['le consulenze [1]', 'i brevetti [2]'] },
        { text: 'Entro il 4%.' },
        { text: 'Altro paragrafo\nsu due righe' },
    ]);
});

test('un trattino dentro la frase non è un elenco', () => {
    assert.deepEqual(answerBlocks('Bando 2026-2027 - seconda finestra'), [{ text: 'Bando 2026-2027 - seconda finestra' }]);
    assert.deepEqual(answerBlocks(null), []);
});
