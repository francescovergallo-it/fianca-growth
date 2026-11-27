/*
 * Il generatore del PDF oscurato: solo immagini, niente testo.
 *
 * node --test tests/js
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { buildRasterPdf } from '../../resources/js/lib/rasterPdf.js';

// Un "JPEG" finto: al generatore interessano solo i byte, che copia così come sono.
const finto = (n) => new Uint8Array([0xff, 0xd8, ...new Array(n).fill(7), 0xff, 0xd9]);

const testo = (bytes) => Buffer.from(bytes).toString('latin1');

test('il PDF contiene immagini e nessun font o testo', () => {
    const pdf = testo(buildRasterPdf([{ jpeg: finto(50), width: 100, height: 140 }]));

    assert.ok(pdf.startsWith('%PDF-1.4'));
    assert.ok(pdf.trimEnd().endsWith('%%EOF'));
    assert.match(pdf, /\/Filter \/DCTDecode/);

    // Il punto dell'oscuramento: nessun font, nessun operatore di testo.
    assert.doesNotMatch(pdf, /\/Font/);
    assert.doesNotMatch(pdf, /\bBT\b/);
    assert.doesNotMatch(pdf, /\bTj\b|\bTJ\b/);
});

test('ogni pagina diventa una pagina', () => {
    const pdf = testo(buildRasterPdf([
        { jpeg: finto(10), width: 10, height: 10 },
        { jpeg: finto(10), width: 10, height: 10 },
        { jpeg: finto(10), width: 10, height: 10 },
    ]));

    assert.match(pdf, /\/Count 3/);
    assert.equal((pdf.match(/\/Type \/Page /g) || []).length, 3);
});

test('la tabella dei riferimenti punta agli oggetti giusti', () => {
    const bytes = buildRasterPdf([{ jpeg: finto(30), width: 20, height: 20 }, { jpeg: finto(5), width: 20, height: 20 }]);
    const pdf = testo(bytes);

    const startxref = Number(pdf.match(/startxref\n(\d+)/)[1]);
    assert.ok(pdf.slice(startxref).startsWith('xref'));

    const voci = pdf.slice(startxref).split('\n').filter((r) => / 00000 n $/.test(r));
    voci.forEach((riga, i) => {
        const offset = Number(riga.slice(0, 10));
        assert.ok(pdf.slice(offset).startsWith(`${i + 1} 0 obj`), `oggetto ${i + 1} all'offset ${offset}`);
    });
});

test('senza pagine non scrive niente', () => {
    assert.throws(() => buildRasterPdf([]), /Nessuna pagina/);
});
