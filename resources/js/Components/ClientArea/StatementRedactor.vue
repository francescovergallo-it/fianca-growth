<script setup>
/*
 * L'oscuramento dell'estratto conto, nel browser (§6.4).
 *
 * L'impresa apre il PDF della banca, copre con rettangoli neri i movimenti che
 * non c'entrano ed evidenzia quello del pagamento. Poi si genera un PDF NUOVO,
 * fatto solo delle immagini delle pagine con i rettangoli già sopra: sotto un
 * rettangolo non resta niente da selezionare o copiare.
 *
 * L'originale non lascia mai il browser: si legge in locale, e al server
 * arriva soltanto il file oscurato. Il server comunque lo ricontrolla — un
 * estratto conto che ha ancora il testo viene rifiutato.
 */
import { buildRasterPdf } from '@/lib/rasterPdf.js';
import { nextTick, ref } from 'vue';

const emit = defineEmits(['ready', 'cancel']);

const MAX_PAGINE = 30;
const SCALA = 2; // risoluzione delle immagini: leggibile, non enorme

const pages = ref([]); // { base: HTMLCanvasElement, widthPt, heightPt, rects: [] }
const mode = ref('black');
const loading = ref(false);
const generating = ref(false);
const error = ref('');
const confirmed = ref(false);
const displayRefs = ref([]);
let drag = null;

async function loadPdfjs() {
    const pdfjs = await import('pdfjs-dist');
    const worker = await import('pdfjs-dist/build/pdf.worker.min.mjs?url');
    pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
    return pdfjs;
}

async function onFile(event) {
    const file = event.target.files?.[0];
    error.value = '';
    pages.value = [];
    confirmed.value = false;

    if (!file) return;

    if (file.type && file.type !== 'application/pdf') {
        error.value = 'Serve il PDF dell\'estratto conto scaricato dalla banca.';
        return;
    }

    loading.value = true;

    try {
        const pdfjs = await loadPdfjs();
        const doc = await pdfjs.getDocument({ data: await file.arrayBuffer() }).promise;

        if (doc.numPages > MAX_PAGINE) {
            error.value = `L'estratto conto ha ${doc.numPages} pagine: caricate solo quelle con il movimento (al massimo ${MAX_PAGINE}).`;
            return;
        }

        const lette = [];

        for (let n = 1; n <= doc.numPages; n++) {
            const page = await doc.getPage(n);
            const inPunti = page.getViewport({ scale: 1 });
            const viewport = page.getViewport({ scale: SCALA });

            const base = document.createElement('canvas');
            base.width = Math.floor(viewport.width);
            base.height = Math.floor(viewport.height);

            await page.render({ canvasContext: base.getContext('2d'), viewport }).promise;

            lette.push({ base, widthPt: inPunti.width, heightPt: inPunti.height, rects: [] });
        }

        pages.value = lette;
        await nextTick();
        pages.value.forEach((_, i) => redraw(i));
    } catch (e) {
        error.value = 'Il PDF non si apre: forse è protetto da password o danneggiato. Scaricatelo di nuovo dalla banca.';
    } finally {
        loading.value = false;
    }
}

function paint(ctx, page) {
    ctx.drawImage(page.base, 0, 0);

    for (const r of page.rects) {
        if (r.mode === 'black') {
            ctx.fillStyle = '#000000';
            ctx.globalAlpha = 1;
        } else {
            ctx.fillStyle = '#facc15';
            ctx.globalAlpha = 0.35;
        }
        ctx.fillRect(r.x, r.y, r.w, r.h);
    }

    ctx.globalAlpha = 1;
}

function redraw(i) {
    const canvas = displayRefs.value[i];
    const page = pages.value[i];
    if (!canvas || !page) return;

    canvas.width = page.base.width;
    canvas.height = page.base.height;
    const ctx = canvas.getContext('2d');
    paint(ctx, page);

    if (drag && drag.page === i) {
        ctx.strokeStyle = drag.mode === 'black' ? '#dc2626' : '#ca8a04';
        ctx.lineWidth = 4;
        ctx.strokeRect(drag.x, drag.y, drag.w, drag.h);
    }
}

// Le coordinate del puntatore, nel sistema dell'immagine (non dello schermo).
function point(event, i) {
    const canvas = displayRefs.value[i];
    const box = canvas.getBoundingClientRect();
    return {
        x: ((event.clientX - box.left) / box.width) * canvas.width,
        y: ((event.clientY - box.top) / box.height) * canvas.height,
    };
}

function down(event, i) {
    const p = point(event, i);
    drag = { page: i, ox: p.x, oy: p.y, x: p.x, y: p.y, w: 0, h: 0, mode: mode.value };
    event.target.setPointerCapture?.(event.pointerId);
}

function move(event, i) {
    if (!drag || drag.page !== i) return;
    const p = point(event, i);
    drag.x = Math.min(drag.ox, p.x);
    drag.y = Math.min(drag.oy, p.y);
    drag.w = Math.abs(p.x - drag.ox);
    drag.h = Math.abs(p.y - drag.oy);
    redraw(i);
}

function up(i) {
    if (!drag || drag.page !== i) return;
    if (drag.w > 4 && drag.h > 4) {
        pages.value[i].rects.push({ x: drag.x, y: drag.y, w: drag.w, h: drag.h, mode: drag.mode });
        confirmed.value = false;
    }
    drag = null;
    redraw(i);
}

function undo(i) {
    pages.value[i].rects.pop();
    confirmed.value = false;
    redraw(i);
}

function blackCount() {
    return pages.value.reduce((t, p) => t + p.rects.filter((r) => r.mode === 'black').length, 0);
}

async function generate() {
    generating.value = true;
    error.value = '';

    try {
        const out = [];

        for (const page of pages.value) {
            const canvas = document.createElement('canvas');
            canvas.width = page.base.width;
            canvas.height = page.base.height;
            const ctx = canvas.getContext('2d');

            // Fondo bianco: il JPEG non ha trasparenza.
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            paint(ctx, page);

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));
            out.push({
                jpeg: new Uint8Array(await blob.arrayBuffer()),
                width: canvas.width,
                height: canvas.height,
                widthPt: page.widthPt,
                heightPt: page.heightPt,
            });
        }

        const pdf = buildRasterPdf(out);
        emit('ready', new File([pdf], 'estratto-conto-oscurato.pdf', { type: 'application/pdf' }));
    } catch (e) {
        error.value = 'Non sono riuscito a generare il PDF oscurato. Riprovate, o caricate meno pagine.';
    } finally {
        generating.value = false;
    }
}
</script>

<template>
    <div class="space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
        <p class="text-sm text-gray-700">
            Aprite il PDF dell'estratto conto: <strong>coprite in nero</strong> i movimenti che
            non riguardano il pagamento ed <strong>evidenziate</strong> quello che serve. Il file
            originale resta sul vostro computer: a noi arriva solo la versione oscurata.
        </p>

        <input
            type="file"
            accept="application/pdf"
            class="block w-full text-sm"
            @change="onFile"
        />

        <p v-if="loading" class="text-sm text-gray-600">Apro il PDF…</p>
        <p v-if="error" class="text-sm text-red-700">{{ error }}</p>

        <template v-if="pages.length">
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-md px-3 py-1.5 text-sm font-medium"
                    :class="mode === 'black' ? 'bg-gray-900 text-white' : 'border border-gray-300 bg-white text-gray-700'"
                    @click="mode = 'black'"
                >
                    Copri in nero
                </button>
                <button
                    type="button"
                    class="rounded-md px-3 py-1.5 text-sm font-medium"
                    :class="mode === 'highlight' ? 'bg-yellow-400 text-gray-900' : 'border border-gray-300 bg-white text-gray-700'"
                    @click="mode = 'highlight'"
                >
                    Evidenzia
                </button>
                <span class="self-center text-xs text-gray-500">
                    Trascinate sulla pagina per tracciare un rettangolo.
                </span>
            </div>

            <div v-for="(page, i) in pages" :key="i" class="space-y-1">
                <div class="flex items-center justify-between text-xs text-gray-500">
                    <span>Pagina {{ i + 1 }} di {{ pages.length }}</span>
                    <button
                        v-if="page.rects.length"
                        type="button"
                        class="text-indigo-700 hover:underline"
                        @click="undo(i)"
                    >
                        Annulla l'ultimo rettangolo
                    </button>
                </div>
                <canvas
                    :ref="(el) => (displayRefs[i] = el)"
                    class="block w-full cursor-crosshair touch-none rounded border border-gray-200 bg-white"
                    @pointerdown="(e) => down(e, i)"
                    @pointermove="(e) => move(e, i)"
                    @pointerup="up(i)"
                    @pointerleave="up(i)"
                ></canvas>
            </div>

            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input v-model="confirmed" type="checkbox" class="mt-1 rounded border-gray-300" />
                <span>
                    Ho coperto tutti i movimenti che non riguardano il pagamento.
                    <span v-if="!blackCount()" class="block text-xs text-amber-700">
                        Non avete coperto niente: va bene solo se nella pagina c'è soltanto il
                        movimento del pagamento.
                    </span>
                </span>
            </label>

            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    :disabled="!confirmed || generating"
                    class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                    @click="generate"
                >
                    {{ generating ? 'Preparo il file…' : 'Usa la versione oscurata' }}
                </button>
                <button
                    type="button"
                    class="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700"
                    @click="emit('cancel')"
                >
                    Annulla
                </button>
            </div>
        </template>
    </div>
</template>
