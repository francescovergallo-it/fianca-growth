import assert from 'node:assert/strict';
import { test } from 'node:test';
import { droppedFiles } from '../../resources/js/utils/droppedFiles.js';

const file = (name) => ({ isFile: true, name, file: (ok) => ok({ name }) });
const folder = (name, ...batches) => ({
    isFile: false,
    name,
    createReader: () => ({ readEntries: (ok) => ok(batches.shift() ?? []) }),
});
const drop = (...entries) => ({ files: [], items: entries.map((entry) => ({ webkitGetAsEntry: () => entry })) });

test('una cartella trascinata porta tutti i suoi file, con il percorso', async () => {
    const found = await droppedFiles(drop(file('a.pdf'), folder('Bando', [file('b.pdf')], [folder('Fatture', [file('c.xml')])])));

    assert.deepEqual(
        found.map((row) => [row.folder, row.file.name]),
        [['', 'a.pdf'], ['Bando', 'b.pdf'], ['Bando/Fatture', 'c.xml']],
    );
});

test('dove le cartelle non si leggono restano i file', async () => {
    assert.equal((await droppedFiles({ items: [{}], files: [{ name: 'a.pdf' }] })).length, 1);
});
