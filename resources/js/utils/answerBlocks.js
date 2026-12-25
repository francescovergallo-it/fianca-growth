/** Divide una risposta in paragrafi ed elenchi («- », «* », «• »). */
export function answerBlocks(text) {
    const blocks = [];

    for (const line of (text ?? '').split(/\r?\n/)) {
        const item = line.match(/^\s*[-*•]\s+(.+)$/)?.[1];
        const last = blocks.at(-1);

        if (item !== undefined) {
            last?.items ? last.items.push(item) : blocks.push({ items: [item] });
        } else if (line.trim() === '') {
            // Una riga vuota fra due voci non spezza l'elenco.
            if (last && !last.items) last.closed = true;
        } else if (last && !last.items && !last.closed) {
            last.text += `\n${line}`;
        } else {
            blocks.push({ text: line });
        }
    }

    return blocks.map(({ items, text: body }) => (items ? { items } : { text: body }));
}
