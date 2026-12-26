const once = (run) => new Promise((resolve, reject) => run(resolve, reject));

/** Il browser consegna una cartella a pezzi: si chiede finché non ne resta. */
const children = async (directory) => {
    const reader = directory.createReader();
    const all = [];
    for (;;) {
        const some = await once((resolve, reject) => reader.readEntries(resolve, reject));
        if (!some.length) return all;
        all.push(...some);
    }
};

const walk = async (entry, folder) => {
    if (entry.isFile) return [{ file: await once((resolve, reject) => entry.file(resolve, reject)), folder }];

    const path = [folder, entry.name].filter(Boolean).join('/');
    const found = [];
    for (const child of await children(entry)) found.push(...(await walk(child, path)));
    return found;
};

/** I file trascinati, anche dentro le cartelle, ognuno con la cartella da cui viene. */
export const droppedFiles = async (transfer) => {
    // Subito: finito l'evento, il browser svuota l'elenco.
    const entries = [...transfer.items].map((item) => item.webkitGetAsEntry?.()).filter(Boolean);
    const files = [...transfer.files].map((file) => ({ file, folder: '' }));
    if (!entries.length) return files;

    const found = [];
    for (const entry of entries) found.push(...(await walk(entry, '')));
    return found;
};
