/*
 * Un PDF fatto SOLO di immagini.
 *
 * È il cuore dell'oscuramento dell'estratto conto. Coprire i movimenti con
 * rettangoli neri dentro il PDF originale non nasconde niente: il testo resta
 * sotto e si seleziona, si copia, si cerca. Qui invece ogni pagina diventa
 * un'immagine (con i rettangoli già «stampati» sopra) e il PDF nuovo contiene
 * quelle immagini e nient'altro: nessun font, nessun testo, nessun livello da
 * cui recuperare quello che è stato coperto.
 *
 * Il controllo lato server (RedactionGuard) rifiuta un estratto conto che
 * dichiara font: questo generatore produce esattamente il PDF che quel
 * controllo accetta.
 *
 * Scritto a mano e non con una libreria: sono una sessantina di righe di
 * formato PDF, e una dipendenza in più per scrivere immagini in un contenitore
 * è un pezzo in più da tenere aggiornato.
 *
 * Nessuna dipendenza dal browser: si esegue anche con Node, ed è così che lo
 * verificano i test.
 */

const encoder = new TextEncoder();

/**
 * @param {Array<{ jpeg: Uint8Array, width: number, height: number, widthPt?: number, heightPt?: number }>} pages
 *   jpeg: i byte dell'immagine JPEG della pagina; width/height in pixel;
 *   widthPt/heightPt: la dimensione della pagina in punti (default: A4 adattato).
 * @returns {Uint8Array} il file PDF
 */
export function buildRasterPdf(pages) {
    if (!Array.isArray(pages) || pages.length === 0) {
        throw new Error('Nessuna pagina da scrivere.');
    }

    const chunks = [];
    const offsets = [];
    let length = 0;

    const push = (data) => {
        const bytes = typeof data === 'string' ? encoder.encode(data) : data;
        chunks.push(bytes);
        length += bytes.length;
    };

    const startObject = (id) => {
        offsets[id] = length;
        push(`${id} 0 obj\n`);
    };

    // Intestazione, con i quattro byte binari che dichiarano il file binario.
    push('%PDF-1.4\n%\xE2\xE3\xCF\xD3\n');

    // 1: catalogo, 2: albero delle pagine; poi per ogni pagina tre oggetti.
    const pageIds = pages.map((_, i) => 3 + i * 3);

    startObject(1);
    push('<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');

    startObject(2);
    push(`<< /Type /Pages /Count ${pages.length} /Kids [${pageIds.map((id) => `${id} 0 R`).join(' ')}] >>\nendobj\n`);

    pages.forEach((page, i) => {
        const pageId = pageIds[i];
        const imageId = pageId + 1;
        const contentId = pageId + 2;

        const w = page.widthPt ?? 595.28;
        const h = page.heightPt ?? (595.28 * page.height) / page.width;
        const W = w.toFixed(2);
        const H = h.toFixed(2);

        startObject(pageId);
        push(
            `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${W} ${H}] ` +
                `/Resources << /XObject << /Im${i} ${imageId} 0 R >> >> ` +
                `/Contents ${contentId} 0 R >>\nendobj\n`,
        );

        // L'immagine: JPEG così com'è (DCTDecode), senza ricodifica.
        startObject(imageId);
        push(
            `<< /Type /XObject /Subtype /Image /Width ${page.width} /Height ${page.height} ` +
                `/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${page.jpeg.length} >>\nstream\n`,
        );
        push(page.jpeg);
        push('\nendstream\nendobj\n');

        // Il contenuto della pagina: disegna l'immagine a pagina piena. Niente altro.
        const content = `q\n${W} 0 0 ${H} 0 0 cm\n/Im${i} Do\nQ\n`;
        startObject(contentId);
        push(`<< /Length ${encoder.encode(content).length} >>\nstream\n${content}endstream\nendobj\n`);
    });

    const total = 3 + pages.length * 3;
    const xrefOffset = length;

    let xref = `xref\n0 ${total}\n0000000000 65535 f \n`;
    for (let id = 1; id < total; id++) {
        xref += `${String(offsets[id]).padStart(10, '0')} 00000 n \n`;
    }
    push(xref);
    push(`trailer\n<< /Size ${total} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF\n`);

    const out = new Uint8Array(length);
    let position = 0;
    for (const chunk of chunks) {
        out.set(chunk, position);
        position += chunk.length;
    }

    return out;
}
