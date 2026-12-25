<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatEuro } from '@/utils/number';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ReadingProgress from '../Partials/ReadingProgress.vue';
import SpaceTabs from '../Partials/SpaceTabs.vue';
import { useReadingRefresh } from '../Partials/useReadingRefresh';

// Il testo del modello si mostra come testo, mai come HTML.
const props = defineProps({
    program: { type: Object, required: true },
    validated: { type: Boolean, required: true },
    draft: { type: Object, required: true },
    companyDocuments: { type: Array, required: true },
    maxDocuments: { type: Number, required: true },
    versions: { type: Array, required: true },
    costs: { type: Object, required: true },
    blocked: { type: String, default: null },
    can: { type: Object, required: true },
});

const page = usePage();
const ids = [props.program.id, props.draft.id];
useReadingRefresh(() => Boolean(props.draft.working), ['draft', 'versions', 'costs', 'blocked']);

const sections = computed(() => props.draft.sections);
const empty = computed(() => sections.value.filter((section) => !section.body));
const hasText = computed(() => empty.value.length < sections.value.length);

// Una cosa aperta per volta: ogni salvataggio cambia la bozza sotto le altre.
const open = ref(null);
const busy = ref(false);
const canEdit = computed(() => props.can.write && !props.draft.working && !busy.value);
const free = computed(() => canEdit.value && open.value === null);
const failed = () => Boolean(page.props.flash?.error);
const options = (done) => ({
    preserveScroll: true,
    onStart: () => (busy.value = true),
    onFinish: () => (busy.value = false),
    // Se il salvataggio è rifiutato, quello che si è scritto resta aperto.
    onSuccess: () => !failed() && done?.(),
});
const close = () => (open.value = null);

const text = useForm({ body: '', revision: 0 });
const edit = (section) => {
    Object.assign(text, { body: section.body, revision: props.draft.revision });
    text.clearErrors();
    open.value = section.id;
};
const saveText = (section) => text.put(route('grant-programs.drafts.section', [...ids, section.id]), options(close));

const outline = useForm({ sections: [], revision: 0 });
const editOutline = () => {
    Object.assign(outline, { sections: sections.value.map(({ id, heading, guide, body }) => ({ id, heading, guide, written: Boolean(body) })), revision: props.draft.revision });
    outline.clearErrors();
    open.value = 'outline';
};
const move = (index, step) => outline.sections.splice(index + step, 0, ...outline.sections.splice(index, 1));
const saveOutline = () => outline.put(route('grant-programs.drafts.outline', ids), options(close));

const settings = useForm({ title: '', instructions: '', document_ids: [] });
const editSettings = () => {
    Object.assign(settings, { title: props.draft.title, instructions: props.draft.instructions ?? '', document_ids: props.draft.document_ids.filter((id) => props.companyDocuments.some((item) => item.id === id)) });
    settings.clearErrors();
    open.value = 'settings';
};
const saveSettings = () => settings.put(route('grant-programs.drafts.update', ids), options(close));

const write = (list) => router.post(route('grant-programs.drafts.write', ids), { revision: props.draft.revision, sections: list }, options(close));
const restore = (version) => router.post(route('grant-programs.drafts.restore', [...ids, version.id]), { revision: props.draft.revision }, options(close));
const destroy = () => router.delete(route('grant-programs.drafts.destroy', ids));

const citationLink = (citation) =>
    citation.kind === 'azienda' ? null : `${route(citation.kind === 'studio' ? 'grant-programs.space.file' : 'grant-programs.documents.show', [props.program.id, citation.document_id])}#page=${citation.page}`;
// I segnaposto si devono vedere: si separano dal resto del testo.
const pieces = (body) => body.split(/(\[DA [^\]]*\])/);
const when = (date) => new Date(date).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
const field = 'mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm';
const linkButton = 'font-medium text-growth-700 underline disabled:opacity-50';
</script>

<template>
    <Head :title="draft.title" />

    <AuthenticatedLayout>
        <template #header>
            <Link :href="route('grant-programs.drafts', program.id)" class="text-sm text-gray-600 hover:underline">← Documenti di progetto</Link>
            <h2 class="break-words text-xl font-semibold leading-tight text-gray-800">{{ draft.title }}</h2>
            <p class="mt-1 text-sm text-gray-600">
                {{ draft.kind }}, {{ program.name }}<template v-if="draft.client">, {{ draft.client }}</template>
                <template v-if="draft.application">
                    · <Link :href="route('grant-applications.show', draft.grant_application_id)" class="underline">{{ draft.application }}</Link>
                </template>
            </p>
            <SpaceTabs :program-id="program.id" current="grant-programs.drafts" />
        </template>

        <div class="py-8">
            <div class="mx-auto grid max-w-7xl gap-6 px-4 sm:px-6 lg:grid-cols-3 lg:px-8">
                <div class="min-w-0 space-y-4 lg:col-span-2">
                    <div v-if="page.props.flash?.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">{{ page.props.flash.success }}</div>
                    <div v-if="page.props.flash?.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">{{ page.props.flash.error }}</div>
                    <div v-if="draft.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200">{{ draft.error }}</div>
                    <div v-if="!validated" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">I dati di questo bando non sono ancora validati: controlla requisiti, limiti e scadenze prima di usare il documento.</div>
                    <div v-if="draft.skipped.length" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">Senza testo leggibile, quindi non usati: {{ draft.skipped.join(', ') }}.</div>

                    <div v-if="draft.working" class="rounded-lg bg-white p-6 shadow-sm" role="status">
                        <p class="text-sm font-semibold text-gray-800">{{ draft.working === 'indice' ? 'Sto preparando l\'indice' : 'Sto scrivendo le sezioni' }}</p>
                        <p class="mt-1 text-sm text-gray-700">Puoi chiudere la pagina. Finché scrivo, la bozza non si modifica.</p>
                        <ReadingProgress :since="draft.working_since" />
                    </div>

                    <form v-if="open === 'outline'" class="space-y-4 rounded-lg bg-white p-6 shadow-sm" @submit.prevent="saveOutline">
                        <h3 class="text-base font-semibold text-gray-800">Indice</h3>
                        <div v-for="(row, index) in outline.sections" :key="row.id ?? `n${index}`" class="rounded-md p-3 ring-1 ring-gray-200">
                            <label class="block text-sm font-medium text-gray-800">Titolo della sezione {{ index + 1 }}<input v-model="row.heading" type="text" maxlength="200" :class="field" /></label>
                            <InputError class="mt-1" :message="outline.errors[`sections.${index}.heading`]" />
                            <label class="mt-2 block text-sm font-medium text-gray-800">Che cosa ci va<textarea v-model="row.guide" rows="2" maxlength="1000" :class="field" /></label>
                            <div class="mt-2 flex flex-wrap gap-4 text-sm">
                                <button v-if="index > 0" type="button" :class="linkButton" @click="move(index, -1)">Sposta su</button>
                                <button v-if="index < outline.sections.length - 1" type="button" :class="linkButton" @click="move(index, 1)">Sposta giù</button>
                                <button v-if="outline.sections.length > 1" type="button" class="text-gray-700 underline" @click="outline.sections.splice(index, 1)">{{ row.written ? 'Togli, con il suo testo' : 'Togli' }}</button>
                            </div>
                        </div>
                        <InputError :message="outline.errors.sections" />
                        <div class="flex flex-wrap gap-3">
                            <PrimaryButton :disabled="outline.processing">Salva l'indice</PrimaryButton>
                            <SecondaryButton type="button" @click="outline.sections.push({ id: null, heading: '', guide: '' })">Aggiungi una sezione</SecondaryButton>
                            <SecondaryButton type="button" @click="close">Annulla</SecondaryButton>
                        </div>
                    </form>

                    <template v-else>
                        <div v-if="can.write && !draft.working" class="rounded-lg bg-white p-6 shadow-sm">
                            <p v-if="blocked" class="text-sm text-gray-800">{{ blocked }}</p>
                            <template v-else>
                                <p class="text-sm text-gray-700">{{ hasText ? 'Rileggi, correggi e completa i punti evidenziati.' : 'Controlla l\'indice, poi fai scrivere le sezioni.' }}</p>
                                <div class="mt-3 flex flex-wrap gap-3">
                                    <PrimaryButton v-if="empty.length" type="button" :disabled="!free" @click="write(empty.map((section) => section.id))">
                                        {{ empty.length === 1 ? 'Scrivi la sezione vuota' : `Scrivi le ${empty.length} sezioni vuote` }}, circa {{ formatEuro(costs.sezione * empty.length) }}
                                    </PrimaryButton>
                                    <SecondaryButton v-if="!hasText" type="button" :disabled="!free" @click="write(null)">Proponi l'indice dal bando, circa {{ formatEuro(costs.indice) }}</SecondaryButton>
                                </div>
                                <p class="mt-2 text-sm text-gray-600">Si scala dal credito AI.</p>
                            </template>
                            <SecondaryButton type="button" class="mt-3" :disabled="!free" @click="editOutline">Modifica l'indice</SecondaryButton>
                        </div>

                        <article v-for="(section, index) in sections" :key="section.id" class="rounded-lg bg-white p-6 shadow-sm">
                            <h3 class="break-words font-semibold text-gray-900">{{ index + 1 }}. {{ section.heading }}</h3>
                            <p v-if="section.guide" class="mt-1 text-sm text-gray-600">{{ section.guide }}</p>

                            <form v-if="open === section.id" class="mt-3" @submit.prevent="saveText(section)">
                                <label :for="`body-${section.id}`" class="sr-only">Testo della sezione</label>
                                <textarea :id="`body-${section.id}`" v-model="text.body" rows="14" maxlength="40000" :class="field" />
                                <InputError class="mt-1" :message="text.errors.body" />
                                <p class="mt-1 text-xs text-gray-600">Elenco: righe che iniziano con «- ». Tabella: righe come «| voce | importo |».</p>
                                <div class="mt-3 flex gap-3">
                                    <PrimaryButton :disabled="text.processing">Salva</PrimaryButton>
                                    <SecondaryButton type="button" @click="close">Annulla</SecondaryButton>
                                </div>
                            </form>
                            <template v-else>
                                <div v-if="can.write && !draft.working" class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                                    <SecondaryButton type="button" :disabled="!free" @click="edit(section)">{{ section.body ? 'Correggi' : 'Scrivi a mano' }}</SecondaryButton>
                                    <template v-if="!blocked">
                                        <span v-if="open === `ai-${section.id}`" class="flex flex-wrap items-center gap-2">
                                            Il testo di adesso resta fra le versioni.
                                            <PrimaryButton type="button" :disabled="busy" @click="write([section.id])">Riscrivi, circa {{ formatEuro(costs.sezione) }}</PrimaryButton>
                                            <SecondaryButton type="button" @click="close">Annulla</SecondaryButton>
                                        </span>
                                        <SecondaryButton v-else type="button" :disabled="!free" @click="section.body ? (open = `ai-${section.id}`) : write([section.id])">
                                            {{ section.body ? 'Riscrivi' : 'Scrivi' }} con l'AI, circa {{ formatEuro(costs.sezione) }}
                                        </SecondaryButton>
                                    </template>
                                </div>
                                <p v-if="section.body" class="mt-3 whitespace-pre-line break-words text-sm leading-relaxed text-gray-800"><template v-for="(piece, key) in pieces(section.body)" :key="key"><mark v-if="piece.startsWith('[DA ')" class="bg-amber-100 px-0.5 font-medium text-amber-900">{{ piece }}</mark><template v-else>{{ piece }}</template></template></p>
                                <p v-else class="mt-3 text-sm text-gray-600">Ancora vuota.</p>

                                <details v-if="section.citations.length" class="mt-3 text-sm">
                                    <summary class="cursor-pointer font-medium text-gray-800">{{ section.by === 'persona' ? 'Fonti del testo scritto dall\'AI, prima delle correzioni' : 'Fonti' }}: {{ section.citations.length }}</summary>
                                    <ul class="mt-2 space-y-2">
                                        <li v-for="(citation, key) in section.citations" :key="key" class="text-gray-700">
                                            <a v-if="citationLink(citation)" :href="citationLink(citation)" target="_blank" rel="noopener" class="font-medium text-growth-700 underline">{{ citation.document }}, pagina {{ citation.page }}</a>
                                            <span v-else class="font-medium">{{ citation.document }}, pagina {{ citation.page }}, documento dell'azienda</span>
                                            <span class="block break-words text-gray-600">«{{ citation.passage }}»</span>
                                            <span v-if="!citation.verified" class="block font-medium text-amber-900">Passaggio non ritrovato nel documento: controllalo.</span>
                                        </li>
                                    </ul>
                                </details>
                                <p v-else-if="section.by === 'ai'" class="mt-3 text-sm text-gray-600">Nessun passaggio citato dai documenti.</p>
                            </template>
                        </article>
                    </template>
                </div>

                <aside class="space-y-4">
                    <section class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">Documento</h3>
                        <a :href="route('grant-programs.drafts.word', ids)" class="mt-3 inline-flex items-center rounded-md bg-fianca-blu px-4 py-2 text-sm font-semibold text-white hover:bg-[#0E1C30] focus:outline-none focus-visible:ring-2 focus-visible:ring-fianca-ottone focus-visible:ring-offset-2">Scarica in Word</a>
                        <p class="mt-2 text-sm text-gray-700">
                            È una bozza: Growth non la manda a nessuno. L'AI può saltare un requisito: prima di usarla confronta ogni elenco con l'Avviso. Growth segnala le cifre che non trova nelle fonti; quelle non segnalate esistono nelle fonti, ma possono riferirsi ad altro: controllale tutte.
                            <template v-if="draft.open_points"> Punti da completare o verificare: <strong>{{ draft.open_points }}</strong>.</template>
                        </p>
                        <p v-if="draft.cost > 0" class="mt-2 text-sm text-gray-600">Speso finora: {{ formatEuro(draft.cost) }}</p>
                        <template v-if="can.delete && !draft.working">
                            <button v-if="open !== 'delete'" type="button" class="mt-3 block text-sm text-gray-700 underline disabled:opacity-50" :disabled="!free" @click="open = 'delete'">Elimina la bozza</button>
                            <div v-else class="mt-3 space-y-2 text-sm text-gray-800">
                                <p>Si eliminano la bozza e tutte le sue versioni. Non si recuperano.</p>
                                <div class="flex gap-2">
                                    <DangerButton type="button" @click="destroy">Elimina</DangerButton>
                                    <SecondaryButton type="button" @click="close">Annulla</SecondaryButton>
                                </div>
                            </div>
                        </template>
                    </section>

                    <section class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">Che cosa usa l'AI</h3>
                        <form v-if="open === 'settings'" class="mt-3 space-y-3" @submit.prevent="saveSettings">
                            <label class="block text-sm font-medium text-gray-800">Titolo<input v-model="settings.title" type="text" maxlength="200" :class="field" /></label>
                            <InputError :message="settings.errors.title" />
                            <label class="block text-sm font-medium text-gray-800">Indicazioni<textarea v-model="settings.instructions" rows="6" maxlength="5000" :class="field" /></label>
                            <InputError :message="settings.errors.instructions" />
                            <fieldset v-if="draft.client">
                                <legend class="text-sm font-medium text-gray-800">Documenti dell'azienda, al massimo {{ maxDocuments }}</legend>
                                <p v-if="!companyDocuments.length" class="mt-1 text-sm text-gray-600">Nessun PDF utilizzabile nell'archivio.</p>
                                <div class="mt-2 max-h-64 space-y-2 overflow-y-auto">
                                    <label v-for="item in companyDocuments" :key="item.id" class="flex items-start gap-2 text-sm text-gray-800">
                                        <input v-model="settings.document_ids" type="checkbox" :value="item.id" :disabled="settings.document_ids.length >= maxDocuments && !settings.document_ids.includes(item.id)" class="mt-0.5 rounded border-gray-300 text-growth-700" />
                                        <span class="min-w-0 break-words">{{ item.title }}<span v-if="item.type" class="block text-gray-600">{{ item.type }}</span></span>
                                    </label>
                                </div>
                                <p class="mt-2 text-xs text-gray-600">Identità, centrale rischi ed estratti conto non compaiono: all'AI non vanno mai.</p>
                            </fieldset>
                            <div class="flex gap-2">
                                <PrimaryButton :disabled="settings.processing || !settings.title.trim()">Salva</PrimaryButton>
                                <SecondaryButton type="button" @click="close">Annulla</SecondaryButton>
                            </div>
                        </form>
                        <template v-else>
                            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-700">
                                <li>I documenti del bando e quelli aggiunti dallo studio</li>
                                <li v-if="draft.client">I dati di {{ draft.client }} in Growth: anagrafica, sedi, bilanci confermati, piano e attività</li>
                                <li v-else>Nessun dato di aziende</li>
                                <li v-if="draft.document_ids.length">Documenti scelti dall'archivio dell'azienda: {{ draft.document_ids.length }}</li>
                            </ul>
                            <p v-if="draft.instructions" class="mt-3 whitespace-pre-line break-words text-sm text-gray-700"><span class="font-medium">Indicazioni:</span> {{ draft.instructions }}</p>
                            <SecondaryButton v-if="can.write && !draft.working" type="button" class="mt-3" :disabled="!free" @click="editSettings">Modifica</SecondaryButton>
                        </template>
                    </section>

                    <section v-if="versions.length" class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">Versioni</h3>
                        <ul class="mt-3 space-y-3 text-sm">
                            <li v-for="version in versions" :key="version.id" class="text-gray-700">
                                <span class="font-medium">{{ version.number }}. {{ version.reason }}</span>
                                <span class="block text-gray-600">{{ version.by || 'Persona non più presente' }}, {{ when(version.at) }}</span>
                                <template v-if="can.write && !draft.working">
                                    <span v-if="open === `v${version.id}`" class="mt-1 flex flex-wrap items-center gap-2">
                                        <PrimaryButton type="button" :disabled="busy" @click="restore(version)">Torna a questa</PrimaryButton>
                                        <SecondaryButton type="button" @click="close">Annulla</SecondaryButton>
                                    </span>
                                    <button v-else type="button" :class="linkButton" :disabled="!free" @click="open = `v${version.id}`">Torna a questa</button>
                                </template>
                            </li>
                        </ul>
                    </section>
                </aside>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
