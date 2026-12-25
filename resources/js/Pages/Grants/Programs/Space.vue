<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatEuro } from '@/utils/number';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import AnswerText from './Partials/AnswerText.vue';
import CitationList from './Partials/CitationList.vue';
import FaqForm from './Partials/FaqForm.vue';
import GrantFaqs from './Partials/GrantFaqs.vue';
import SpaceTabs from './Partials/SpaceTabs.vue';
import ReadingProgress from './Partials/ReadingProgress.vue';
import { useReadingRefresh } from './Partials/useReadingRefresh';

// Le risposte sono testo del modello: si mostrano come testo, mai come HTML.
const props = defineProps({
    program: { type: Object, required: true },
    validated: { type: Boolean, required: true },
    documents: { type: Array, required: true },
    questions: { type: Array, required: true },
    faqs: { type: Array, required: true },
    similar: { type: Array, default: () => [] },
    costs: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const waiting = computed(() => props.questions.some((question) => question.running));
useReadingRefresh(() => waiting.value, ['questions', 'can']);

const usable = computed(() => props.documents.filter((document) => document.usable));

const scopes = [
    ['mirata', 'Ricerca mirata', 'Legge le pagine che parlano della domanda. Basta quasi sempre.'],
    ['completa', 'Ricerca completa', 'Legge tutti i documenti, o quanto ne entra. Costa di più.'],
];

const form = useForm({ question: '', scope: 'mirata', follows_id: null });
const box = ref(null);
const followed = computed(() => props.questions.find((question) => question.id === form.follows_id));

// «Richiedi» e «Cerca in tutti i documenti»: la scelta di rifarla è già fatta.
const again = ref(null);
const write = (values) => {
    again.value = values.question || null;
    Object.assign(form, values);
    nextTick(() => {
        box.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        box.value?.focus({ preventScroll: true });
    });
};
// Le risposte simili valgono per la domanda com'era quando si è premuto.
const asked = ref(null);
const suggested = computed(() => (asked.value !== null && asked.value === form.question ? props.similar : []));
// Non basta `reset`: dopo un invio riporta al testo appena inviato.
const clear = () => Object.assign(form, { question: '', scope: 'mirata', follows_id: null });
const canWiden = (question) => question.error || (question.scope === 'mirata' && question.consulted && question.consulted.pages < question.consulted.total);
// Una sola in evidenza. Con un avviso conviene cercare meglio, non salvare la risposta.
const mainAction = (question) => {
    const doubt = question.error || !question.found || question.claims_complete || unsupported(question);
    if (doubt) return canWiden(question) ? 'again' : null;

    return question.can_faq ? 'faq' : null;
};
// Se la migliore è incerta, la scelta in evidenza è chiedere di nuovo.
const doubtful = computed(() => suggested.value[0]?.claims_complete || suggested.value[0]?.stale);
const suggestion = ref(null);
const ask = (anyway = false) => {
    asked.value = form.question;
    form.transform((data) => ({ ...data, anyway: anyway || form.question === again.value })).post(route('grant-programs.space.ask', props.program.id), {
        preserveScroll: true,
        onSuccess: () => {
            if (props.similar.length) {
                nextTick(() => suggestion.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }));
            } else if (!page.props.flash?.error) {
                clear();
            }
        },
    });
};
const keep = () => {
    clear();
    asked.value = null;
};
const toFaq = ref(null);

const upload = useForm({ file: null, no_client_data: false });
const fileInput = ref(null);
const adding = ref(false);
const send = () =>
    upload.post(route('grant-programs.space.files.store', props.program.id), {
        preserveScroll: true,
        onSuccess: () => {
            upload.reset();
            fileInput.value.value = '';
            adding.value = false;
        },
    });

// Un file tolto non torna: lo si chiede due volte, sul posto.
const removing = ref(null);
const remove = (url) => router.delete(url, { preserveScroll: true, onFinish: () => (removing.value = null) });

const link = (document, pageNumber = 1) =>
    `${document.studio ? route('grant-programs.space.file', [props.program.id, document.id]) : route('grant-programs.documents.show', [props.program.id, document.id])}#page=${pageNumber}`;
const unsupported = (question) => question.found && !question.citations.some((citation) => citation.verified);
const when = (date) => new Date(date).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <Head :title="`Spazio AI · ${program.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <Link :href="route('grant-programs.show', program.id)" class="text-sm text-gray-600 hover:underline">← Scheda del bando</Link>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Spazio AI</h2>
            <p class="mt-1 text-sm text-gray-600">{{ program.name }}</p>
            <SpaceTabs :program-id="program.id" current="grant-programs.space" />
        </template>

        <div class="py-8">
            <div class="mx-auto grid max-w-7xl gap-6 px-4 sm:px-6 lg:grid-cols-3 lg:px-8">
                <div class="min-w-0 space-y-4 lg:col-span-2">
                    <div v-if="page.props.flash?.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">{{ page.props.flash.success }}</div>
                    <div v-if="page.props.flash?.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">{{ page.props.flash.error }}</div>

                    <GrantFaqs v-if="faqs.length" :program-id="program.id" :faqs="faqs" :can-write="can.faq" />

                    <form v-if="can.write && usable.length" class="rounded-lg bg-white p-6 shadow-sm" @submit.prevent="ask(false)">
                        <label for="question" class="text-base font-semibold text-gray-800">Chiedi ai documenti del bando</label>
                        <p v-if="followed" class="mt-2 flex items-start justify-between gap-3 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700">
                            <span>Continua da: «{{ followed.question }}»</span>
                            <button type="button" class="shrink-0 underline" @click="form.follows_id = null">Togli</button>
                        </p>
                        <textarea
                            id="question"
                            ref="box"
                            v-model="form.question"
                            rows="3"
                            maxlength="2000"
                            placeholder="Per esempio: quali spese di consulenza sono ammesse, e con quale limite?"
                            class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        />
                        <InputError class="mt-1" :message="form.errors.question" />
                        <p class="mt-1 text-xs text-gray-600">Non scrivere nomi o dati di aziende. Domande e risposte le vede tutto lo studio.</p>

                        <!-- Se tutto entra in una richiesta le due ricerche sono la stessa. -->
                        <fieldset v-if="costs.completa > costs.mirata" class="mt-4 grid gap-2 sm:grid-cols-2">
                            <legend class="sr-only">Quanto cercare</legend>
                            <label
                                v-for="[key, label, text] in scopes"
                                :key="key"
                                class="flex cursor-pointer items-start gap-2 rounded-md p-3 text-sm ring-1"
                                :class="form.scope === key ? 'bg-sky-50 ring-sky-300' : 'ring-gray-200'"
                            >
                                <input v-model="form.scope" type="radio" name="scope" :value="key" class="mt-0.5 border-gray-300 text-growth-700" />
                                <span>
                                    <span class="font-medium text-gray-900">{{ label }}: circa {{ formatEuro(costs[key]) }}</span>
                                    <span class="mt-0.5 block text-gray-700">{{ text }}</span>
                                </span>
                            </label>
                        </fieldset>

                        <div v-if="suggested.length" ref="suggestion" class="mt-4 rounded-md bg-sky-50 p-4 text-sm ring-1 ring-sky-200" role="status">
                            <p class="font-semibold text-gray-900">La tua domanda non è ancora partita</p>
                            <p class="mt-1 text-gray-700">
                                {{ suggested.length === 1 ? 'Una domanda simile ha già una risposta' : 'Alcune domande simili hanno già una risposta' }}: leggi se ti basta, oppure chiedi lo stesso. Finora non hai speso niente.
                            </p>
                            <div class="mt-3 flex flex-wrap items-center gap-3">
                                <component :is="doubtful ? SecondaryButton : PrimaryButton" type="button" :class="{ 'order-last': doubtful }" @click="keep">Mi basta questa risposta</component>
                                <component :is="doubtful ? PrimaryButton : SecondaryButton" type="button" :disabled="form.processing || waiting" @click="ask(true)">Chiedi lo stesso, circa {{ formatEuro(costs[form.scope]) }}</component>
                            </div>
                            <details v-for="row in suggested" :key="`${row.checked}-${row.id}`" class="group mt-3 rounded-md bg-white p-3 ring-1 ring-gray-200">
                                <summary class="cursor-pointer break-words font-medium text-gray-900">
                                    {{ row.question }}
                                    <span class="ml-1 whitespace-nowrap rounded px-1.5 py-0.5 text-xs font-medium" :class="row.checked && !row.stale ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900'">{{ row.stale ? 'FAQ da ricontrollare' : row.checked ? 'FAQ controllata' : 'Risposta dell\'AI, non controllata' }}</span>
                                    <span v-if="row.claims_complete" class="mt-1 block font-normal text-amber-900">Dice che non ci sono altri casi: le fonti non lo provano.</span>
                                    <span class="mt-1 block group-open:hidden">
                                        <span class="line-clamp-2 font-normal text-gray-700">{{ row.answer }}</span>
                                        <span class="font-medium text-growth-700 underline">Leggi tutto</span>
                                    </span>
                                </summary>
                                <AnswerText class="mt-3" :text="row.answer" />
                                <CitationList v-if="row.citations.length" :program-id="program.id" :citations="row.citations" />
                            </details>
                        </div>
                        <div v-else class="mt-4 flex flex-wrap items-center gap-3">
                            <PrimaryButton :disabled="form.processing || waiting || !form.question.trim()" :class="{ 'opacity-50': waiting || !form.question.trim() }">
                                Chiedi, circa {{ formatEuro(costs[form.scope]) }}
                            </PrimaryButton>
                            <span class="text-sm text-gray-600">Si scala dal credito AI.</span>
                        </div>
                    </form>
                    <div v-else-if="!usable.length" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">
                        <p class="font-semibold text-gray-800">Non c'è ancora niente da interrogare</p>
                        <p class="mt-1">
                            Servono i documenti del bando:
                            <Link :href="route('grant-programs.reading', program.id)" class="font-medium text-growth-700 underline">apri documenti e dati letti</Link>.
                        </p>
                    </div>

                    <article v-for="question in questions" :key="question.id" class="rounded-lg bg-white p-6 shadow-sm">
                        <p v-if="question.follows" class="text-xs text-gray-600">Continua da: «{{ question.follows }}»</p>
                        <h3 class="whitespace-pre-line break-words font-semibold text-gray-900">{{ question.question }}</h3>
                        <p class="mt-1 text-xs text-gray-600">
                            {{ question.by || 'Persona non più presente' }}, {{ when(question.at) }}<template v-if="question.cost !== null">. Costo: {{ formatEuro(question.cost) }}</template>
                        </p>
                        <p v-if="question.in_faqs" class="mt-2 text-sm font-medium text-emerald-800">È fra le domande frequenti del bando.</p>

                        <!-- Le azioni stanno prima della risposta: sotto un testo lungo non si vedono. -->
                        <div v-if="!question.running && (question.can_faq || can.write)" class="mt-3 flex flex-wrap gap-3">
                            <component :is="mainAction(question) === 'faq' ? PrimaryButton : SecondaryButton" v-if="question.can_faq && toFaq !== question.id" type="button" @click="toFaq = question.id">Metti nelle FAQ</component>
                            <component
                                :is="mainAction(question) === 'again' ? PrimaryButton : SecondaryButton"
                                v-if="can.write && canWiden(question)"
                                type="button"
                                @click="write({ question: question.question, scope: question.error ? question.scope : 'completa', follows_id: null })"
                            >{{ question.error ? 'Richiedi' : 'Cerca in tutti i documenti' }}</component>
                            <SecondaryButton v-if="can.write && question.answer" type="button" @click="write({ follows_id: question.id, question: '' })">Continua da qui</SecondaryButton>
                        </div>
                        <FaqForm
                            v-if="toFaq === question.id && question.can_faq"
                            method="post"
                            :url="route('grant-programs.faqs.store', [program.id, question.id])"
                            :question="question.question"
                            :answer="question.answer"
                            save="Metti nelle FAQ"
                            @close="toFaq = null"
                        />

                        <div v-if="question.running" role="status">
                            <p class="mt-3 text-sm text-gray-700">Sto cercando nei documenti. Puoi anche chiudere la pagina: la risposta resta qui.</p>
                            <ReadingProgress :since="question.at" />
                        </div>
                        <p v-else-if="question.error" class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-sm text-rose-800 ring-1 ring-rose-200">{{ question.error }}</p>
                        <template v-else>
                            <p v-if="!question.found" class="mt-3 text-sm font-semibold text-amber-900">Non l'ho trovato nelle pagine lette</p>
                            <p v-else-if="unsupported(question)" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">
                                Non ho ritrovato le fonti di questa risposta nei documenti: non usarla senza controllare.
                            </p>
                            <p v-if="question.claims_complete" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">
                                La risposta dice che non ci sono altri casi: le fonti non lo provano. Controllalo sull'Avviso.
                            </p>
                            <AnswerText class="mt-3" :text="question.answer" />

                            <div v-if="question.citations.length" class="mt-4 border-t border-gray-200 pt-3">
                                <p class="text-sm font-medium text-gray-800">Fonti</p>
                                <CitationList :program-id="program.id" :citations="question.citations" />
                                <p class="mt-3 text-sm text-gray-700">Le fonti ritrovate provano le frasi citate, non che la risposta sia completa: prima di decidere leggi l'articolo intero.</p>
                            </div>

                            <p v-if="question.consulted" class="mt-3 text-xs text-gray-600">
                                Pagine lette: {{ question.consulted.pages }} su {{ question.consulted.total }}.
                                <template v-if="question.consulted.left.length">Non considerati, perché senza testo leggibile: {{ question.consulted.left.join(', ') }}.</template>
                                <template v-if="question.consulted.blank?.length"> Pagine illeggibili o vuote, non considerate: {{ question.consulted.blank.join('; ') }}.</template>
                            </p>
                        </template>

                        <div v-if="can.write && !question.running && question.can_delete" class="mt-4 text-sm">
                            <button v-if="removing !== `q${question.id}`" type="button" class="text-gray-700 underline" @click="removing = `q${question.id}`">Elimina</button>
                            <span v-else class="flex flex-wrap items-center gap-2">
                                Eliminare domanda e risposta?
                                <DangerButton type="button" @click="remove(route('grant-programs.space.questions.destroy', [program.id, question.id]))">Elimina</DangerButton>
                                <SecondaryButton type="button" @click="removing = null">Annulla</SecondaryButton>
                            </span>
                        </div>
                    </article>
                </div>

                <aside class="space-y-4">
                    <section class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">Documenti</h3>
                        <p v-if="!validated" class="mt-2 text-sm text-gray-700">
                            Le risposte vengono dai documenti, non dalla scheda del bando, che è ancora da validare.
                        </p>
                        <ul class="mt-3 space-y-3 text-sm">
                            <li v-for="document in documents" :key="`${document.studio}-${document.id}`">
                                <a :href="link(document)" target="_blank" rel="noopener" class="break-words font-medium text-growth-700 underline">{{ document.title }}</a>
                                <span class="block text-gray-600">
                                    {{ document.studio ? 'Dello studio' : 'Ufficiale' }}<template v-if="document.pages">, {{ document.pages }} {{ document.pages === 1 ? 'pagina' : 'pagine' }}</template>
                                </span>
                                <span v-if="!document.usable" class="block text-amber-900">Senza testo leggibile: le risposte non lo considerano.</span>
                                <template v-if="document.studio && can.write">
                                    <button v-if="removing !== `f${document.id}`" type="button" class="text-gray-700 underline" @click="removing = `f${document.id}`">Togli</button>
                                    <span v-else class="mt-1 flex flex-wrap items-center gap-2">
                                        Il file si elimina.
                                        <DangerButton type="button" @click="remove(route('grant-programs.space.files.destroy', [program.id, document.id]))">Togli</DangerButton>
                                        <SecondaryButton type="button" @click="removing = null">Annulla</SecondaryButton>
                                    </span>
                                </template>
                            </li>
                            <li v-if="!documents.length" class="text-gray-600">Nessun documento.</li>
                        </ul>

                        <template v-if="can.write">
                            <SecondaryButton v-if="!adding" type="button" class="mt-4" @click="adding = true">Aggiungi un PDF</SecondaryButton>
                            <form v-else class="mt-4 space-y-3 border-t border-gray-200 pt-4" @submit.prevent="send">
                                <label for="space_file" class="text-sm font-medium text-gray-800">PDF, fino a 12 MB</label>
                                <input id="space_file" ref="fileInput" type="file" accept="application/pdf" class="block w-full text-sm" @input="upload.file = $event.target.files[0]" />
                                <InputError :message="upload.errors.file" />
                                <label class="flex items-start gap-2 text-sm text-gray-800">
                                    <input v-model="upload.no_client_data" type="checkbox" class="mt-0.5 rounded border-gray-300 text-growth-700" />
                                    Riguarda il bando e non contiene dati di aziende clienti o di persone.
                                </label>
                                <InputError :message="upload.errors.no_client_data" />
                                <div class="flex gap-2">
                                    <PrimaryButton :disabled="upload.processing || !upload.file || !upload.no_client_data" :class="{ 'opacity-50': !upload.file || !upload.no_client_data }">Aggiungi</PrimaryButton>
                                    <SecondaryButton type="button" @click="adding = false">Annulla</SecondaryButton>
                                </div>
                            </form>
                        </template>
                    </section>
                </aside>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
