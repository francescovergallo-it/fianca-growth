<script setup>
/*
 * Dettaglio di una pratica, lato cliente.
 *
 * Tre cose, in quest'ordine: cosa devo fare, come va il progetto, cosa è già
 * stato fatto. La timeline sta in fondo perché è la parte che rassicura, non
 * quella che serve.
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import MoneyInput from '@/Components/MoneyInput.vue';
import ClientLayout from '@/Layouts/ClientLayout.vue';
import DocumentDateFields from '@/Components/ClientArea/DocumentDateFields.vue';
import RequestForm from '@/Components/ClientArea/RequestForm.vue';
import ReportingPanel from '@/Components/ClientArea/ReportingPanel.vue';

const props = defineProps({
    application: { type: Object, required: true },
    timeline: { type: Array, default: () => [] },
    documents: { type: Array, default: () => [] },
    // Solo le fasi aperte: di quelle future la pagina non sa niente.
    phases: { type: Array, default: () => [] },
    compass: { type: Object, required: true },
    expenses: { type: Array, default: () => [] },
    canUploadInvoices: { type: Boolean, default: false },
    // Formati e dimensioni ammessi, detti prima di scegliere il file.
    uploadRules: { type: Object, required: true },
    // I capitoli di spesa del bando, per nome.
    chapters: { type: Array, default: () => [] },
    // La rendicontazione, solo da pratica ammessa.
    reporting: { type: Object, default: null },
    // La classificazione dell'impresa (§5.3): null quando l'interruttore è spento.
    classification: { type: Object, default: null },
});

const formatMoney = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
              maximumFractionDigits: 0,
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const outstandingDocuments = computed(() =>
    props.documents.filter((document) => document.needs_upload)
);

const reviewedDocuments = computed(() =>
    props.documents.filter((document) => !document.needs_upload && !document.is_satisfied)
);

const satisfiedDocuments = computed(() =>
    props.documents.filter((document) => document.is_satisfied)
);

// Caricamento di un documento direttamente dal requisito: il tipo lo decide
// il catalogo del bando, al cliente resta da scegliere il file.
const uploadingRequirement = ref(null);

const documentForm = useForm({
    document_type_id: null,
    requirement_id: null,
    file: null,
    title: '',
    document_date: '',
    expires_at: '',
    has_no_expiry: false,
});

const startUpload = (document) => {
    uploadingRequirement.value = document.id;
    documentForm.document_type_id = document.document_type_id;
    documentForm.requirement_id = document.id;
    documentForm.title = document.title;
    documentForm.file = null;
    documentForm.document_date = '';
    documentForm.expires_at = '';
    documentForm.has_no_expiry = false;
    documentForm.clearErrors();
};

const submitDocument = () => {
    documentForm.post(route('client-area.documents.store'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            uploadingRequirement.value = null;
            documentForm.reset();
        },
    });
};

// Caricamento delle fatture: più file in una volta, perché è così che
// arrivano dal commercialista.
const invoiceForm = useForm({
    files: [],
    note: '',
    investment_plan_item_id: '',
    expense_taxonomy_subcategory_id: '',
    grant_expense_category_id: '',
    amount: '',
    accept_notices: false,
});

// Un PDF non dice da solo quanto vale: solo in quel caso si chiede l'importo.
const needsAmount = computed(() => invoiceForm.files.some((file) => /\.pdf$/i.test(file.name)));
const chosenChapter = computed(() =>
    props.chapters.find((chapter) => chapter.id === invoiceForm.grant_expense_category_id)
);

// Il server ha trovato un limite superato e non ha salvato: si decide qui.
const page = usePage();
const notices = ref([]);
const forgetNotices = () => (notices.value = []);

// --- Classificazione da parte dell'impresa (facoltativa) ---
const taxonomyQuery = ref('');
const taxonomyResults = ref([]);
const taxonomyChosen = ref(null);
let taxonomyTimer = null;
const searchTaxonomy = () => {
    clearTimeout(taxonomyTimer);
    if (taxonomyQuery.value.trim().length < 2) {
        taxonomyResults.value = [];
        return;
    }
    taxonomyTimer = setTimeout(async () => {
        const { data } = await window.axios.get(route('client-area.classification.search'), {
            params: { q: taxonomyQuery.value },
        });
        taxonomyResults.value = data;
    }, 250);
};
const chooseTaxonomy = (r) => {
    taxonomyChosen.value = r;
    invoiceForm.expense_taxonomy_subcategory_id = r.id;
    taxonomyResults.value = [];
    taxonomyQuery.value = '';
};
const clearTaxonomy = () => {
    taxonomyChosen.value = null;
    invoiceForm.expense_taxonomy_subcategory_id = '';
};

const answers = ref({});
const answerLine = (lineId) =>
    router.post(
        route('client-area.applications.lines.answer', [props.application.id, lineId]),
        { investment_plan_item_id: answers.value[lineId] },
        { preserveScroll: true },
    );

const onInvoiceFiles = (event) => {
    invoiceForm.files = Array.from(event.target.files ?? []);
    forgetNotices();
};

const fileInput = ref(null);
const submitInvoices = (accepted = false) => {
    invoiceForm.accept_notices = accepted;
    invoiceForm.post(
        route('client-area.applications.expenses.store', props.application.id),
        {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                notices.value = page.props.flash?.spending_notices ?? [];
                if (notices.value.length || page.props.flash?.error) return;
                invoiceForm.reset();
                fileInput.value.value = '';
                clearTaxonomy();
            },
        }
    );
};

// --- «Questa spesa è ammissibile?» ---
const asking = ref(null);
const askForm = useForm({ message: '' });
const startAsking = (id) => {
    askForm.reset();
    askForm.clearErrors();
    asking.value = id;
};
const submitQuestion = (id) =>
    askForm.post(route('client-area.applications.expenses.opinion', [props.application.id, id]), { preserveScroll: true });
</script>

<template>
    <Head :title="application.program_name || application.code" />

    <ClientLayout>
        <div class="space-y-6">
            <!-- Intestazione della pratica -->
            <header class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <Link
                    :href="route('client-area.index')"
                    class="text-sm text-indigo-600 hover:underline"
                >
                    &larr; Torna alla home
                </Link>

                <h1 class="mt-2 text-lg font-semibold text-gray-900 sm:text-xl">
                    {{ application.program_name || application.code }}
                </h1>
                <p v-if="application.funding_entity" class="text-sm text-gray-500">
                    {{ application.funding_entity }}
                </p>

                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <span
                        class="rounded-full bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-700"
                    >
                        {{ application.status_label }}
                    </span>
                </div>

                <p class="mt-2 text-sm text-gray-700">{{ application.status_description }}</p>
            </header>

            <!-- Il prossimo passo: una frase, in cima. -->
            <section
                class="rounded-xl border-2 p-4 sm:p-5"
                :class="application.needs_client ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-gray-200 bg-white text-gray-800'"
            >
                <h2 class="text-base font-semibold">Prossimo passo</h2>
                <p class="mt-1 text-sm">{{ application.next_step }}</p>
                <p v-if="application.deadline" class="mt-2 text-sm font-medium">
                    {{ application.deadline.label }}: {{ formatDate(application.deadline.date) }}
                    <span v-if="application.deadline.is_late" class="text-red-700">(già passata)</span>
                </p>
            </section>

            <!-- Gli importi -->
            <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Gli importi</h2>
                <dl class="mt-3 grid grid-cols-2 gap-4 text-sm sm:grid-cols-3">
                    <div>
                        <dt class="text-xs text-gray-500">Investimento previsto</dt>
                        <dd class="text-base font-semibold text-gray-900">
                            {{ formatMoney(application.planned_investment_amount) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500">Contributo concesso</dt>
                        <dd class="text-base font-semibold text-gray-900">
                            {{ formatMoney(application.granted_aid_amount) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500">Già incassato</dt>
                        <dd class="text-base font-semibold text-gray-900">
                            {{ formatMoney(application.disbursed_aid_amount) }}
                        </dd>
                    </div>
                </dl>

                <dl class="mt-4 grid grid-cols-2 gap-4 border-t border-gray-100 pt-4 text-sm">
                    <div v-if="application.submitted_at">
                        <dt class="text-xs text-gray-500">Domanda presentata il</dt>
                        <dd class="text-gray-900">{{ formatDate(application.submitted_at) }}</dd>
                    </div>
                    <div v-if="application.investment_end_date">
                        <dt class="text-xs text-gray-500">Gli acquisti vanno fatti entro</dt>
                        <dd class="font-medium text-gray-900">
                            {{ formatDate(application.investment_end_date) }}
                        </dd>
                    </div>
                    <div v-if="application.final_reporting_due_date">
                        <dt class="text-xs text-gray-500">Rendiconto finale entro</dt>
                        <dd class="font-medium text-gray-900">
                            {{ formatDate(application.final_reporting_due_date) }}
                        </dd>
                    </div>
                </dl>
            </section>

            <!-- A che punto sono i documenti, fase per fase -->
            <section v-if="phases.length" class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">I vostri documenti</h2>
                <ul class="mt-2 divide-y divide-gray-100 text-sm">
                    <li v-for="phase in phases" :key="phase.label" class="py-2">
                        <p class="flex flex-wrap justify-between gap-x-4">
                            <span class="font-medium text-gray-900">{{ phase.label }}</span>
                            <span v-if="phase.mandatory" class="text-gray-700">
                                {{ phase.mandatory_satisfied }} di {{ phase.mandatory }} documenti obbligatori
                            </span>
                        </p>
                        <p class="text-gray-600">{{ phase.message ?? phase.description }}</p>
                    </li>
                </ul>
            </section>

            <!-- I documenti che mancano -->
            <section v-if="outstandingDocuments.length" class="space-y-3">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Documenti da mandare
                </h2>

                <article
                    v-for="document in outstandingDocuments"
                    :key="document.id"
                    class="rounded-xl border border-gray-200 bg-white p-4"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="font-medium text-gray-900">{{ document.title }}</h3>
                            <p class="text-xs text-gray-500">
                                {{ document.phase_label }}
                                <span v-if="!document.is_mandatory"> · facoltativo</span>
                            </p>
                        </div>
                        <span class="shrink-0 text-xs font-medium text-gray-600">
                            {{ document.status_label }}
                        </span>
                    </div>

                    <p v-if="document.instructions" class="mt-2 text-sm text-gray-700">
                        {{ document.instructions }}
                    </p>
                    <p v-if="document.max_age_days" class="mt-2 text-sm text-gray-700">
                        Deve avere al massimo {{ document.max_age_days }} giorni.
                    </p>

                    <!-- Il motivo del rifiuto: senza, si ricarica lo stesso file. -->
                    <p
                        v-if="document.rejection_reason"
                        class="mt-2 rounded-lg bg-red-50 p-3 text-sm text-red-900"
                    >
                        <strong>Perché va sostituito:</strong> {{ document.rejection_reason }}
                    </p>

                    <a
                        v-if="document.template_url"
                        :href="document.template_url"
                        target="_blank"
                        rel="noopener"
                        class="mt-2 inline-block text-sm text-indigo-600 hover:underline"
                    >
                        Scarica il modulo da compilare
                    </a>

                    <p v-if="document.due_date" class="mt-2 text-sm text-gray-600">
                        Serve entro il {{ formatDate(document.due_date) }}.
                    </p>

                    <button
                        v-if="uploadingRequirement !== document.id"
                        type="button"
                        class="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 sm:w-auto"
                        @click="startUpload(document)"
                    >
                        Carica questo documento
                    </button>

                    <form v-else class="mt-3 space-y-3" @submit.prevent="submitDocument">
                        <input
                            type="file"
                            :accept="uploadRules.document.accept"
                            :aria-label="`File per ${document.title}`"
                            class="block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-indigo-700"
                            @change="documentForm.file = $event.target.files[0]"
                        />
                        <p class="text-xs text-gray-600">{{ uploadRules.document.text }}</p>
                        <p v-if="documentForm.errors.file" class="text-sm text-red-600">
                            {{ documentForm.errors.file }}
                        </p>

                        <DocumentDateFields
                            :form="documentForm"
                            :needed="document.date_needed"
                        />

                        <div class="flex flex-col gap-2 sm:flex-row">
                            <button
                                type="submit"
                                :disabled="documentForm.processing || !documentForm.file"
                                class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50"
                            >
                                {{ documentForm.processing ? 'Invio…' : 'Invia' }}
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700"
                                @click="uploadingRequirement = null"
                            >
                                Annulla
                            </button>
                        </div>
                    </form>
                </article>
            </section>

            <!-- Già mandati: ora tocca allo studio. -->
            <section v-if="reviewedDocuments.length" class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Documenti in verifica</h2>
                <p class="mt-1 text-sm text-gray-600">Li abbiamo ricevuti e li stiamo controllando.</p>
                <ul class="mt-2 list-inside list-disc text-sm text-gray-900">
                    <li v-for="document in reviewedDocuments" :key="document.id">{{ document.title }}</li>
                </ul>
            </section>

            <!-- Come va il progetto: la bussola, semplificata. -->
            <section
                v-if="compass.has_plan"
                class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5"
            >
                <h2 class="text-base font-semibold text-gray-900">Come va il progetto</h2>

                <div class="mt-3">
                    <div class="flex items-baseline justify-between text-sm">
                        <span class="text-gray-600">Fatture ricevute</span>
                        <span class="font-semibold text-gray-900">
                            {{ formatMoney(compass.spent) }} su {{ formatMoney(compass.planned) }}
                        </span>
                    </div>
                    <div class="mt-2 h-3 overflow-hidden rounded-full bg-gray-100">
                        <div
                            class="h-full rounded-full bg-indigo-600"
                            :style="{ width: `${Math.min(compass.progress_percent ?? 0, 100)}%` }"
                        />
                    </div>
                </div>

                <ul v-if="compass.categories.length" class="mt-4 space-y-3">
                    <li v-for="category in compass.categories" :key="category.name">
                        <div class="flex items-baseline justify-between text-sm">
                            <span class="text-gray-700">{{ category.name }}</span>
                            <span class="text-gray-600">
                                {{ formatMoney(category.spent) }} /
                                {{ formatMoney(category.planned) }}
                            </span>
                        </div>
                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-gray-100">
                            <div
                                class="h-full rounded-full bg-indigo-400"
                                :style="{
                                    width: `${Math.min(category.progress_percent ?? 0, 100)}%`,
                                }"
                            />
                        </div>
                    </li>
                </ul>

                <!-- Cosa manca per chiudere, in frasi. -->
                <div v-if="compass.todo_messages.length" class="mt-4 rounded-lg bg-amber-50 p-3">
                    <p class="text-sm font-medium text-amber-900">Per completare il progetto</p>
                    <ul class="mt-2 list-inside list-disc space-y-1 text-sm text-amber-900">
                        <li v-for="(message, index) in compass.todo_messages" :key="index">
                            {{ message }}
                        </li>
                    </ul>
                </div>
            </section>

            <!-- Le fatture -->
            <section v-if="canUploadInvoices" class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Le fatture degli acquisti</h2>
                <p class="mt-1 text-sm text-gray-600">
                    Caricate le fatture mano a mano che arrivano: le fatture elettroniche (XML o
                    P7M) le leggiamo automaticamente, i PDF li completiamo noi.
                </p>

                <form class="mt-3 space-y-3" @submit.prevent="submitInvoices()">
                    <input
                        ref="fileInput"
                        type="file"
                        multiple
                        :accept="uploadRules.invoice.accept"
                        aria-label="Le fatture da caricare"
                        class="block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-indigo-700"
                        @change="onInvoiceFiles"
                    />
                    <p class="text-xs text-gray-600">{{ uploadRules.invoice.text }}</p>
                    <p v-if="invoiceForm.errors.files" class="text-sm text-red-600">
                        {{ invoiceForm.errors.files }}
                    </p>

                    <div v-if="chapters.length">
                        <label for="chapter" class="block text-sm font-medium text-gray-700">Capitolo di spesa</label>
                        <select
                            id="chapter"
                            v-model="invoiceForm.grant_expense_category_id"
                            class="mt-1 block w-full rounded-lg border-gray-300 py-3 text-sm"
                            @change="forgetNotices"
                        >
                            <option value="">Non lo so</option>
                            <option v-for="chapter in chapters" :key="chapter.id" :value="chapter.id">{{ chapter.name }}</option>
                        </select>
                        <p class="mt-1 text-xs text-gray-600">
                            {{ chosenChapter?.description || 'È una vostra indicazione: il capitolo lo conferma lo studio.' }}
                        </p>
                        <p v-if="invoiceForm.errors.grant_expense_category_id" class="text-sm text-red-600">
                            {{ invoiceForm.errors.grant_expense_category_id }}
                        </p>
                    </div>

                    <div v-if="needsAmount">
                        <label for="invoice_amount" class="block text-sm font-medium text-gray-700">
                            Importo dei PDF senza IVA (€, facoltativo)
                        </label>
                        <MoneyInput id="invoice_amount" v-model="invoiceForm.amount" class="mt-1" @update:model-value="forgetNotices" />
                        <p class="mt-1 text-xs text-gray-600">Ci serve per dirvi subito se superate un limite. Se sono più PDF, scrivete il totale.</p>
                        <p v-if="invoiceForm.errors.amount" class="text-sm text-red-600">{{ invoiceForm.errors.amount }}</p>
                    </div>

                    <!-- Facoltativo: che cosa avete comprato. Lo studio controlla e conferma. -->
                    <div v-if="classification" class="space-y-2 rounded-lg bg-gray-50 p-3">
                        <p class="text-sm font-medium text-gray-700">
                            Ci dite a che cosa si riferiscono? (facoltativo)
                        </p>
                        <select
                            v-if="classification.plan.length"
                            v-model="invoiceForm.investment_plan_item_id"
                            class="block w-full rounded-lg border-gray-300 text-sm"
                        >
                            <option value="">— una voce del vostro piano —</option>
                            <option v-for="v in classification.plan" :key="v.id" :value="v.id">
                                {{ v.description }}
                            </option>
                        </select>
                        <div>
                            <p v-if="taxonomyChosen" class="text-sm text-gray-700">
                                Tipo di bene o servizio: <strong>{{ taxonomyChosen.name }}</strong>
                                <span class="text-xs text-gray-500">({{ taxonomyChosen.category }})</span>
                                <button type="button" class="ml-2 text-xs text-indigo-700 underline" @click="clearTaxonomy">cambia</button>
                            </p>
                            <template v-else>
                                <input
                                    v-model="taxonomyQuery"
                                    type="search"
                                    placeholder="…oppure cercate il tipo di bene (es. computer, scaffale)"
                                    class="block w-full rounded-lg border-gray-300 text-sm"
                                    @input="searchTaxonomy"
                                />
                                <ul v-if="taxonomyResults.length" class="mt-1 divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white text-sm">
                                    <li v-for="r in taxonomyResults" :key="r.id">
                                        <button type="button" class="w-full px-3 py-2 text-left hover:bg-gray-50" @click="chooseTaxonomy(r)">
                                            {{ r.name }} <span class="text-xs text-gray-500">· {{ r.category }}</span>
                                        </button>
                                    </li>
                                </ul>
                            </template>
                        </div>
                        <p class="text-xs text-gray-500">
                            Se non lo sapete, lasciate vuoto: lo abbiniamo noi.
                        </p>
                    </div>

                    <div v-if="notices.length" role="alert" class="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                        <p class="font-semibold">Prima di inviare, leggete qui</p>
                        <ul class="list-inside list-disc space-y-1">
                            <li v-for="notice in notices" :key="notice">{{ notice }}</li>
                        </ul>
                        <p>Non è un rifiuto: potete inviare lo stesso, e decide lo studio.</p>
                        <button
                            type="button"
                            :disabled="invoiceForm.processing"
                            class="w-full rounded-lg bg-amber-700 px-4 py-3 font-semibold text-white hover:bg-amber-800 disabled:opacity-50 sm:w-auto"
                            @click="submitInvoices(true)"
                        >
                            Invia lo stesso
                        </button>
                    </div>

                    <button
                        v-if="!notices.length"
                        type="submit"
                        :disabled="invoiceForm.processing || invoiceForm.files.length === 0"
                        class="w-full rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50 sm:w-auto"
                    >
                        {{ invoiceForm.processing ? 'Carico…' : 'Carica le fatture' }}
                    </button>
                </form>

                <ul v-if="expenses.length" class="mt-4 divide-y divide-gray-100 border-t border-gray-100">
                    <li v-for="expense in expenses" :key="expense.id" class="py-3 text-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate font-medium text-gray-900">
                                    {{ expense.supplier_name || expense.original_filename }}
                                </p>
                                <p class="text-xs text-gray-500">
                                    <span v-if="expense.invoice_number"
                                        >n. {{ expense.invoice_number }} ·
                                    </span>
                                    {{ formatDate(expense.invoice_date) }}
                                </p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="font-medium text-gray-900">
                                    {{ formatMoney(expense.taxable_amount) }}
                                </p>
                                <p
                                    class="text-xs"
                                    :class="expense.is_discarded ? 'text-red-600' : 'text-gray-500'"
                                >
                                    {{ expense.status_label }}
                                </p>
                            </div>
                        </div>
                        <p
                            v-if="!expense.is_fully_paid && expense.has_payment_awaiting_verification"
                            class="mt-1 text-xs text-gray-600"
                        >
                            Pagamento ricevuto, in verifica dallo studio.
                        </p>
                        <p v-else-if="!expense.is_fully_paid" class="mt-1 text-xs text-amber-700">
                            Manca la prova del pagamento.
                        </p>
                        <p v-if="expense.chapter_name" class="mt-1 text-xs text-gray-600">
                            Capitolo: {{ expense.chapter_name }}{{ expense.chapter_confirmed ? '' : ' (indicato da voi, da confermare)' }}
                        </p>

                        <Link
                            v-if="expense.question_thread_id"
                            :href="route('client-area.threads.show', expense.question_thread_id)"
                            class="mt-2 inline-block py-1 text-sm font-medium text-indigo-700 underline"
                        >
                            La vostra domanda su questa spesa
                        </Link>
                        <button
                            v-else-if="asking !== expense.id && !expense.is_discarded"
                            type="button"
                            class="mt-2 py-1 text-sm font-medium text-indigo-700 underline"
                            @click="startAsking(expense.id)"
                        >
                            Questa spesa è ammissibile?
                        </button>
                        <form v-else-if="asking === expense.id" class="mt-2 space-y-2 rounded-lg bg-gray-50 p-3" @submit.prevent="submitQuestion(expense.id)">
                            <label :for="`ask_${expense.id}`" class="block text-sm font-medium text-gray-800">
                                Volete aggiungere qualcosa? (facoltativo)
                            </label>
                            <textarea
                                :id="`ask_${expense.id}`"
                                v-model="askForm.message"
                                rows="3"
                                maxlength="1500"
                                class="block w-full rounded-lg border-gray-300 text-sm"
                            />
                            <p v-if="askForm.errors.message" class="text-sm text-red-600">{{ askForm.errors.message }}</p>
                            <p class="text-xs text-gray-600">Pratica, fattura e capitolo li alleghiamo noi. Vi risponde una persona dello studio.</p>
                            <div class="flex flex-col gap-2 sm:flex-row">
                                <button
                                    type="submit"
                                    :disabled="askForm.processing"
                                    class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                                >
                                    Chiedi allo studio
                                </button>
                                <button type="button" class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700" @click="asking = null">
                                    Annulla
                                </button>
                            </div>
                        </form>
                    </li>
                </ul>
            </section>

            <!-- Le domande semplici: righe di fattura che nessuno ha saputo abbinare -->
            <section
                v-if="classification && classification.questions.length && classification.plan.length"
                class="rounded-xl border border-indigo-200 bg-indigo-50 p-4 sm:p-5"
            >
                <h2 class="text-base font-semibold text-indigo-900">Ci aiutate ad abbinare?</h2>
                <p class="mt-1 text-sm text-indigo-900">
                    Per queste righe non sappiamo a quale voce del vostro piano corrispondono.
                    Se lo sapete, ditecelo: lo controlliamo noi prima che valga.
                </p>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="q in classification.questions" :key="q.line_id" class="rounded-lg bg-white p-3">
                        <p class="text-gray-900">
                            {{ q.description || 'Riga senza descrizione' }}
                            <span class="text-xs text-gray-500">
                                · fattura {{ q.invoice_number || '—' }} · {{ formatMoney(q.total) }}
                            </span>
                        </p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <select v-model="answers[q.line_id]" class="rounded-lg border-gray-300 text-sm">
                                <option :value="undefined">— a quale voce corrisponde —</option>
                                <option v-for="v in classification.plan" :key="v.id" :value="v.id">
                                    {{ v.description }}
                                </option>
                            </select>
                            <button
                                type="button"
                                :disabled="!answers[q.line_id]"
                                class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white disabled:opacity-50"
                                @click="answerLine(q.line_id)"
                            >
                                Invia
                            </button>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- La rendicontazione: acquisti, pagamenti, richieste dell'ente -->
            <ReportingPanel
                v-if="reporting"
                :application-id="application.id"
                :reporting="reporting"
            />

            <!-- I documenti già a posto -->
            <details
                v-if="satisfiedDocuments.length"
                class="rounded-xl border border-gray-200 bg-white"
            >
                <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-700">
                    Documenti già consegnati ({{ satisfiedDocuments.length }})
                </summary>
                <ul class="divide-y divide-gray-100 border-t border-gray-100">
                    <li
                        v-for="document in satisfiedDocuments"
                        :key="document.id"
                        class="px-4 py-3 text-sm"
                    >
                        <p class="font-medium text-gray-900">{{ document.title }}</p>
                        <p class="text-xs text-gray-500">
                            {{ document.status_label }}
                            <span v-if="document.expires_at">
                                · scade il {{ formatDate(document.expires_at) }}</span
                            >
                        </p>
                    </li>
                </ul>
            </details>

            <!-- Chiedete a noi, su questa pratica. -->
            <RequestForm
                :application-id="application.id"
                label="Avete una domanda su questa pratica?"
            />

            <!-- Cosa è già stato fatto -->
            <section v-if="timeline.length" class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Cosa è stato fatto</h2>
                <ol class="mt-3 space-y-4">
                    <li
                        v-for="(step, index) in timeline"
                        :key="index"
                        class="border-l-2 border-indigo-200 pl-4"
                    >
                        <p class="text-sm font-medium text-gray-900">{{ step.label }}</p>
                        <p class="text-xs text-gray-500">{{ formatDate(step.changed_at) }}</p>
                        <p class="mt-1 text-sm text-gray-600">{{ step.description }}</p>
                    </li>
                </ol>
            </section>
        </div>
    </ClientLayout>
</template>
