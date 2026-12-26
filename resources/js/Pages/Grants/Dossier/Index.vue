<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PracticeNav from '@/Components/PracticeNav.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FileUploader from '@/Pages/DocumentIntakes/Partials/FileUploader.vue';
import ArchivedInvoices from './Partials/ArchivedInvoices.vue';
import ImportFacts from './Partials/ImportFacts.vue';
import PurchaseSimulator from './Partials/PurchaseSimulator.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/*
 * Il dossier di rendicontazione di una pratica.
 *
 * Cinque sezioni che si guardano insieme: chi prepara una rendicontazione
 * passa dagli acquisti alla coda, dai titoli alle integrazioni, e separarle in
 * cinque pagine costringerebbe a tenere a mente quello che si è appena visto.
 *
 * La pagina non calcola niente: stati, motivi e importi arrivano dai servizi.
 * Ricalcolarli qui sarebbe il modo di avere due risposte diverse alla stessa
 * domanda.
 */
const props = defineProps({
    application: { type: Object, required: true },
    procurements: { type: Array, required: true },
    queue: { type: Array, required: true },
    technical: { type: [Array, Object], required: true },
    integrations: { type: Object, required: true },
    regional: { type: Object, required: true },
    planItems: { type: Array, required: true },
    variations: { type: Array, default: () => [] },
    imports: { type: Array, default: () => [] },
    importProgress: { type: Object, default: null },
    importFacts: { type: Object, required: true },
    archivedInvoices: { type: Array, required: true },
    aiConsent: { type: Boolean, default: false },
    /** Gruppi di file già portati, che aspettano una conferma. */
    waitingFiles: { type: Array, default: () => [] },
    upload: { type: Object, required: true },
    /** Lo studio ha il suo Drive collegato. */
    drive: { type: Boolean, default: false },
    chapters: { type: Array, default: () => [] },
    subcategories: { type: Array, default: () => [] },
    integrationResponseDays: { type: Number, default: null },
    options: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const tabs = [
    { key: 'import', label: 'Carica documenti' },
    { key: 'acquisti', label: 'Acquisti' },
    { key: 'coda', label: 'Da abbinare' },
    { key: 'variazioni', label: 'Simula e varia' },
    { key: 'titoli', label: 'Titoli tecnici' },
    { key: 'integrazioni', label: 'Integrazioni' },
    { key: 'ente', label: "Riepilogo per l'ente" },
];
const asked = new URLSearchParams(window.location.search).get('scheda');
const tab = ref(tabs.some((item) => item.key === asked) ? asked : 'acquisti');

const formatAmount = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

// La checklist del servizio può arrivare come elenco o come oggetto con le
// righe dentro: la pagina accetta entrambe le forme.
const technicalRows = computed(() =>
    Array.isArray(props.technical)
        ? props.technical
        : props.technical.requirements || props.technical.rows || [],
);

const statusTone = (status) =>
    ({
        aperto: 'bg-gray-100 text-gray-700',
        documentazione_in_corso: 'bg-amber-50 text-amber-800',
        pagamenti_parziali: 'bg-amber-50 text-amber-800',
        pagato_integralmente: 'bg-sky-50 text-sky-800',
        completo: 'bg-emerald-50 text-emerald-800',
        rendicontato: 'bg-indigo-50 text-indigo-800',
    })[status] || 'bg-gray-100 text-gray-700';

// --- Nuovo acquisto ---
const showNew = ref(false);
const newForm = useForm({
    description: '',
    investment_plan_item_id: '',
    contract_amount: '',
    nature: '',
    invoicing_mode: '',
    notes: '',
});
const submitNew = () =>
    newForm.post(
        route('grant-applications.dossier.store', props.application.id),
        { preserveScroll: true, onSuccess: () => newForm.reset() },
    );

// --- Coda: conferma o imputazione a mano ---
const confirmAllocation = (id) =>
    router.post(
        route('grant-applications.dossier.allocation.confirm', [
            props.application.id,
            id,
        ]),
        {},
        { preserveScroll: true },
    );

const allocating = ref(null);
const allocateForm = useForm({
    amount: '',
    investment_plan_item_id: '',
    procurement_id: '',
    notes: '',
});
const openAllocate = (row) => {
    allocating.value = row.line_id;
    allocateForm.reset();
    allocateForm.amount = row.unallocated;
};
const submitAllocate = () =>
    allocateForm.post(
        route('grant-applications.dossier.line.allocate', [
            props.application.id,
            allocating.value,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                allocating.value = null;
            },
        },
    );

// --- Titoli tecnici ---
const confirmTechnical = (id) =>
    router.post(
        route('grant-applications.dossier.technical.confirm', [
            props.application.id,
            id,
        ]),
        {},
        { preserveScroll: true },
    );

const editingTechnical = ref(null);
const technicalForm = useForm({
    status: '',
    not_needed_reason: '',
    protocol_reference: '',
    actual_date: '',
});
const openTechnical = (row) => {
    editingTechnical.value = row.id;
    technicalForm.status = row.status;
    technicalForm.not_needed_reason = row.not_needed_reason || '';
    technicalForm.protocol_reference = row.protocol_reference || '';
    technicalForm.actual_date = row.actual_date || '';
};
const submitTechnical = () =>
    technicalForm.post(
        route('grant-applications.dossier.technical.transition', [
            props.application.id,
            editingTechnical.value,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                editingTechnical.value = null;
            },
        },
    );

// --- Integrazioni ---
const provideItem = (id) =>
    router.post(
        route('grant-applications.dossier.integration.provide', [
            props.application.id,
            id,
        ]),
        {},
        { preserveScroll: true },
    );

const dismissing = ref(null);
const dismissForm = useForm({ reason: '' });
const submitDismiss = () =>
    dismissForm.post(
        route('grant-applications.dossier.integration.dismiss', [
            props.application.id,
            dismissing.value,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                dismissing.value = null;
                dismissForm.reset();
            },
        },
    );

const markSent = (id) =>
    router.post(
        route('grant-applications.dossier.integration.sent', [
            props.application.id,
            id,
        ]),
        {},
        { preserveScroll: true },
    );

// --- Registrare una PEC ricevuta dallo studio ---
const showPecForm = ref(false);
const pecForm = useForm({
    received_at: '',
    due_date: '',
    subject: '',
    portal_reference: '',
});

/*
 * Il termine si PROPONE, non si impone.
 *
 * Se il bando dichiara i giorni per rispondere, al cambio della data di
 * ricezione il campo del termine si riempie con la proposta — visibile e
 * modificabile. Chi registra la PEC lo confronta con quello scritto nella PEC:
 * se l'ente ne indica un altro, vince quello.
 */
const proposedDueDate = computed(() => {
    if (!props.integrationResponseDays || !pecForm.received_at) return '';
    const d = new Date(pecForm.received_at);
    d.setDate(d.getDate() + props.integrationResponseDays);
    return d.toISOString().slice(0, 10);
});
const applyProposal = () => {
    pecForm.due_date = proposedDueDate.value;
};
const submitPec = () =>
    pecForm.post(
        route('grant-applications.dossier.integration.store', props.application.id),
        {
            preserveScroll: true,
            onSuccess: () => {
                pecForm.reset();
                showPecForm.value = false;
            },
        },
    );

const addingItemTo = ref(null);
const itemForm = useForm({ description: '', responsible: 'impresa' });
const submitItem = () =>
    itemForm.post(
        route('grant-applications.dossier.integration.item', [
            props.application.id,
            addingItemTo.value,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => itemForm.reset('description'),
        },
    );

// --- Titoli: suggerimenti dal piano ---
const suggestTechnical = () =>
    router.post(
        route('grant-applications.dossier.technical.suggest', props.application.id),
        {},
        { preserveScroll: true },
    );

// --- Variazioni: il simulatore e le richieste ---
const simForm = ref({
    from_investment_plan_item_id: '',
    amount: '',
    to_grant_expense_category_id: '',
    to_expense_taxonomy_subcategory_id: '',
});
const simulation = ref(null);
const simulating = ref(false);
const simError = ref('');

const simulate = async () => {
    simulating.value = true;
    simError.value = '';
    simulation.value = null;
    try {
        const { data } = await window.axios.post(
            route('grant-applications.dossier.variation.simulate', props.application.id),
            simForm.value,
        );
        simulation.value = data;
    } catch (e) {
        const errors = e.response?.data?.errors;
        simError.value = errors
            ? Object.values(errors).flat().join(' ')
            : e.response?.data?.message || 'La simulazione non è riuscita.';
    } finally {
        simulating.value = false;
    }
};

const ruleText = (v) =>
    typeof v === 'string'
        ? v
        : v.message || v.description || v.label || v.rule || JSON.stringify(v);

const variationForm = useForm({
    type: 'cambio_bene',
    description: '',
    reason: '',
    from_investment_plan_item_id: '',
    to_grant_expense_category_id: '',
    to_expense_taxonomy_subcategory_id: '',
    amount: '',
});
/** Che cosa si simula: un acquisto nuovo o uno spostamento fra voci. */
const simulationKind = ref('acquisto');
const variationSection = ref(null);

const fromPurchase = (data) => {
    variationForm.reset();
    Object.assign(variationForm, data);
    variationSection.value?.scrollIntoView({ behavior: 'smooth' });
};

const fromSimulation = () => {
    variationForm.from_investment_plan_item_id = simForm.value.from_investment_plan_item_id;
    variationForm.to_grant_expense_category_id = simForm.value.to_grant_expense_category_id;
    variationForm.to_expense_taxonomy_subcategory_id =
        simForm.value.to_expense_taxonomy_subcategory_id;
    variationForm.amount = simForm.value.amount;
    variationForm.type = simForm.value.to_grant_expense_category_id
        ? 'cambio_categoria'
        : 'cambio_bene';
};
const submitVariation = () =>
    variationForm.post(
        route('grant-applications.dossier.variation.store', props.application.id),
        { preserveScroll: true, onSuccess: () => variationForm.reset() },
    );

const variationNote = ref({});
const moveVariation = (v, status) =>
    router.post(
        route('grant-applications.dossier.variation.transition', [
            props.application.id,
            v.id,
        ]),
        { status, note: variationNote.value[v.id] || '' },
        { preserveScroll: true },
    );

// --- Import di documenti ---
const driveForm = useForm({ folder: '' });
const submitDrive = () =>
    driveForm.post(
        route('grant-applications.dossier.import.drive', props.application.id),
        { preserveScroll: true, onSuccess: () => driveForm.reset() },
    );
const confirmImport = (id) =>
    router.post(
        route('grant-applications.dossier.import.confirm', [props.application.id, id]),
        {},
        { preserveScroll: true },
    );
const completeImport = () =>
    router.post(
        route('grant-applications.dossier.import.complete', props.application.id),
        {},
        { preserveScroll: true },
    );
const readForm = useForm({ consent: false });
const readApplication = () =>
    readForm.post(
        route('grant-applications.dossier.import.read-application', props.application.id),
        { preserveScroll: true, onSuccess: () => readForm.reset() },
    );
const cancelNote = ref({});
const cancelImport = (id) =>
    router.post(
        route('grant-applications.dossier.import.cancel', [props.application.id, id]),
        { note: cancelNote.value[id] || '' },
        { preserveScroll: true },
    );
</script>

<template>
    <Head title="Acquisti e variazioni" />

    <AuthenticatedLayout>
        <template #header>
            <PracticeNav :application="application" current="grant-applications.dossier.index" :page="tab === 'import' ? 'Carica documenti' : ''" />
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashError"
                    class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-200"
                >
                    {{ flashError }}
                </div>

                <nav class="flex flex-wrap gap-2 border-b border-gray-200">
                    <button
                        v-for="t in tabs"
                        :key="t.key"
                        type="button"
                        class="-mb-px border-b-2 px-3 py-2 text-sm font-medium"
                        :class="
                            tab === t.key
                                ? 'border-indigo-600 text-indigo-700'
                                : 'border-transparent text-gray-700 hover:border-gray-300 hover:text-gray-900'
                        "
                        @click="tab = t.key"
                    >
                        {{ t.label }}
                        <span
                            v-if="t.key === 'coda' && queue.length"
                            class="ml-1 rounded-full bg-amber-100 px-2 text-xs text-amber-800"
                            >{{ queue.length }}</span
                        >
                        <span
                            v-if="t.key === 'integrazioni' && integrations.overdue_count"
                            class="ml-1 rounded-full bg-red-100 px-2 text-xs text-red-800"
                            >{{ integrations.overdue_count }} scadute</span
                        >
                    </button>
                </nav>

                <!-- ============ ACQUISTI ============ -->
                <section v-if="tab === 'acquisti'" class="space-y-4">
                    <div class="flex items-center justify-between">
                        <p class="text-sm text-gray-600">
                            Ogni acquisto ha il suo ciclo documentale: avvio,
                            fatture, consegna, pagamento. Lo stato si ricalcola
                            dai documenti, non si imposta a mano.
                        </p>
                        <PrimaryButton
                            v-if="can.update"
                            type="button"
                            @click="showNew = !showNew"
                        >
                            Nuovo acquisto
                        </PrimaryButton>
                    </div>

                    <form
                        v-if="showNew"
                        class="grid gap-4 rounded-lg bg-white p-4 shadow-sm sm:grid-cols-2"
                        @submit.prevent="submitNew"
                    >
                        <div class="sm:col-span-2">
                            <InputLabel for="description" value="Descrizione" />
                            <TextInput
                                id="description"
                                v-model="newForm.description"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="newForm.errors.description" />
                        </div>
                        <div>
                            <InputLabel value="Voce del piano" />
                            <select
                                v-model="newForm.investment_plan_item_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                            >
                                <option value="">— nessuna —</option>
                                <option
                                    v-for="v in planItems"
                                    :key="v.id"
                                    :value="v.id"
                                >
                                    {{ v.description }} ({{ formatAmount(v.planned_amount) }})
                                </option>
                            </select>
                            <p
                                v-if="!planItems.length"
                                class="mt-1 text-xs text-amber-700"
                            >
                                Non c'è un piano confermato: senza voce di piano
                                il confronto progetto ↔ fatture non si può fare.
                            </p>
                        </div>
                        <div>
                            <InputLabel value="Importo del contratto (€)" />
                            <MoneyInput
                                v-model="newForm.contract_amount"
                                :error="newForm.errors.contract_amount"
                            />
                        </div>
                        <div>
                            <InputLabel value="Natura" />
                            <select
                                v-model="newForm.nature"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                            >
                                <option value="">
                                    — dalla sottocategoria —
                                </option>
                                <option
                                    v-for="(label, value) in options.natures"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel value="Fatturazione" />
                            <select
                                v-model="newForm.invoicing_mode"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                            >
                                <option value="">— fattura unica —</option>
                                <option
                                    v-for="(label, value) in options.invoicingModes"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <PrimaryButton :disabled="newForm.processing">
                                Registra acquisto
                            </PrimaryButton>
                        </div>
                    </form>

                    <p
                        v-if="!procurements.length"
                        class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                    >
                        Nessun acquisto registrato.
                    </p>

                    <div
                        v-for="a in procurements"
                        :key="a.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <Link
                                    :href="
                                        route('grant-applications.dossier.show', [
                                            application.id,
                                            a.id,
                                        ])
                                    "
                                    class="font-medium text-indigo-700 hover:underline"
                                >
                                    {{ a.description }}
                                </Link>
                                <p class="text-xs text-gray-500">
                                    {{ a.supplier || 'fornitore non indicato' }} ·
                                    {{ a.nature_label }} ·
                                    {{ a.invoicing_mode_label }}
                                </p>
                            </div>
                            <span
                                class="rounded-full px-2 py-0.5 text-xs font-medium"
                                :class="statusTone(a.status)"
                            >
                                {{ a.status_label }}
                            </span>
                        </div>

                        <dl class="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                            <div>
                                <dt class="text-xs text-gray-500">Contratto</dt>
                                <dd>{{ formatAmount(a.amounts.contract) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-gray-500">Fatturato</dt>
                                <dd>{{ formatAmount(a.amounts.invoiced) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-gray-500">Pagato</dt>
                                <dd>{{ formatAmount(a.amounts.paid) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-gray-500">
                                    Rendicontabile
                                </dt>
                                <dd>
                                    {{ formatAmount(a.reportable?.amount) }}
                                </dd>
                            </div>
                        </dl>

                        <ul
                            v-if="a.missing?.length"
                            class="mt-3 list-inside list-disc text-sm text-amber-800"
                        >
                            <li v-for="(m, i) in a.missing" :key="i">
                                {{ m.label || m }}<span v-if="m.detail">: {{ m.detail }}</span>
                            </li>
                        </ul>
                    </div>
                </section>

                <!-- ============ CODA ============ -->
                <section v-if="tab === 'coda'" class="space-y-3">
                    <p class="text-sm text-gray-600">
                        Le righe di fattura che nessuno ha ancora confermato.
                        Una proposta non vale finché una persona non la
                        conferma: la conferma porta il tuo nome e la data.
                    </p>

                    <p
                        v-if="!queue.length"
                        class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                    >
                        Niente da abbinare.
                    </p>

                    <div
                        v-for="r in queue"
                        :key="r.line_id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-medium text-gray-800">
                                    {{ r.description || 'Riga senza descrizione' }}
                                </p>
                                <p class="text-xs text-gray-500">
                                    Fattura {{ r.invoice_number || '—' }} ·
                                    {{ formatAmount(r.total) }} · da imputare
                                    {{ formatAmount(r.unallocated) }}
                                </p>
                            </div>
                            <span
                                class="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-800"
                            >
                                {{ r.reason }}
                            </span>
                        </div>

                        <ul v-if="r.proposals.length" class="mt-3 space-y-2">
                            <li
                                v-for="p in r.proposals"
                                :key="p.id"
                                class="flex flex-wrap items-center justify-between gap-2 rounded border border-gray-100 p-2 text-sm"
                            >
                                <div>
                                    <span class="font-medium">
                                        {{ p.plan_item || p.subcategory || 'senza voce' }}
                                    </span>
                                    · {{ formatAmount(p.amount) }}
                                    <span class="text-xs text-gray-500">
                                        ({{ p.source_label }}<span
                                            v-if="p.confidence !== null"
                                            >, confidenza {{ p.confidence }}</span
                                        >)
                                    </span>
                                    <span
                                        v-if="p.low_confidence"
                                        class="ml-1 text-xs text-red-700"
                                        >confidenza bassa: controlla il
                                        documento</span
                                    >
                                    <p
                                        v-if="p.explanation"
                                        class="text-xs text-gray-500"
                                    >
                                        {{ p.explanation }}
                                    </p>
                                </div>
                                <PrimaryButton
                                    v-if="can.update"
                                    type="button"
                                    @click="confirmAllocation(p.id)"
                                >
                                    Conferma
                                </PrimaryButton>
                            </li>
                        </ul>

                        <div v-if="can.update" class="mt-3">
                            <SecondaryButton
                                v-if="allocating !== r.line_id"
                                type="button"
                                @click="openAllocate(r)"
                            >
                                Imputa a mano
                            </SecondaryButton>
                            <form
                                v-else
                                class="grid gap-3 sm:grid-cols-4"
                                @submit.prevent="submitAllocate"
                            >
                                <div>
                                    <InputLabel value="Importo (€)" />
                                    <MoneyInput
                                        v-model="allocateForm.amount"
                                        :error="allocateForm.errors.amount"
                                    />
                                </div>
                                <div>
                                    <InputLabel value="Voce del piano" />
                                    <select
                                        v-model="allocateForm.investment_plan_item_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                    >
                                        <option value="">—</option>
                                        <option
                                            v-for="v in planItems"
                                            :key="v.id"
                                            :value="v.id"
                                        >
                                            {{ v.description }}
                                        </option>
                                    </select>
                                </div>
                                <div>
                                    <InputLabel value="Acquisto" />
                                    <select
                                        v-model="allocateForm.procurement_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                    >
                                        <option value="">—</option>
                                        <option
                                            v-for="a in procurements"
                                            :key="a.id"
                                            :value="a.id"
                                        >
                                            {{ a.description }}
                                        </option>
                                    </select>
                                </div>
                                <div class="flex items-end gap-2">
                                    <PrimaryButton :disabled="allocateForm.processing">
                                        Imputa e conferma
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="allocating = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </form>
                        </div>
                    </div>
                </section>

                <!-- ============ VARIAZIONI ============ -->
                <section v-if="tab === 'variazioni'" class="space-y-4">
                    <div class="rounded-lg border-2 border-dashed border-sky-400 bg-sky-50 p-4">
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="rounded-full bg-sky-700 px-3 py-1 text-xs font-semibold uppercase text-white">Simulazione</span>
                            <p class="text-sm text-sky-950">Qui non si salva niente: spese, piano e disponibilità restano come sono.</p>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-4 text-sm text-gray-800">
                            <label class="flex items-center gap-2"><input v-model="simulationKind" type="radio" value="acquisto" /> E se comprassi qualcosa?</label>
                            <label class="flex items-center gap-2"><input v-model="simulationKind" type="radio" value="spostamento" /> E se spostassi un importo?</label>
                        </div>
                        <PurchaseSimulator
                            v-if="simulationKind === 'acquisto'"
                            class="mt-3"
                            :application-id="application.id"
                            :plan-items="planItems"
                            :chapters="chapters"
                            :can-propose="can.update"
                            @propose="fromPurchase"
                        />
                        <div v-show="simulationKind === 'spostamento'">
                        <div class="mt-3 grid gap-3 sm:grid-cols-4">
                            <div>
                                <InputLabel value="Dalla voce" />
                                <select
                                    v-model="simForm.from_investment_plan_item_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                >
                                    <option value="">— scegli —</option>
                                    <option v-for="v in planItems" :key="v.id" :value="v.id">
                                        {{ v.description }} ({{ formatAmount(v.planned_amount) }})
                                    </option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Importo (€)" />
                                <MoneyInput
                                    v-model="simForm.amount"
                                />
                            </div>
                            <div>
                                <InputLabel value="Verso il capitolo" />
                                <select
                                    v-model="simForm.to_grant_expense_category_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                >
                                    <option value="">— lo stesso —</option>
                                    <option v-for="c in chapters" :key="c.id" :value="c.id">
                                        {{ c.name }}
                                    </option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Che cosa (sottocategoria)" />
                                <select
                                    v-model="simForm.to_expense_taxonomy_subcategory_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                >
                                    <option value="">—</option>
                                    <option v-for="s in subcategories" :key="s.id" :value="s.id">
                                        {{ s.name }}
                                    </option>
                                </select>
                            </div>
                        </div>
                        <div class="mt-3">
                            <PrimaryButton
                                type="button"
                                :disabled="simulating"
                                @click="simulate"
                            >
                                Simula
                            </PrimaryButton>
                        </div>
                        <p v-if="simError" class="mt-2 text-sm text-red-700">{{ simError }}</p>

                        <div v-if="simulation" class="mt-4 space-y-3 text-sm">
                            <p v-if="!simulation.ok" class="text-amber-800">
                                {{ simulation.message }}
                            </p>
                            <template v-else>
                                <p
                                    v-if="simulation.exceeds_source"
                                    class="font-medium text-red-700"
                                >
                                    L'importo supera quello disponibile sulla voce
                                    ({{ formatAmount(simulation.source?.available) }}).
                                </p>
                                <table class="w-full text-left text-xs">
                                    <thead class="text-gray-500">
                                        <tr>
                                            <th class="py-1">Capitolo</th>
                                            <th>Prima</th>
                                            <th>Dopo</th>
                                            <th>Quota prima → dopo</th>
                                            <th>Tetto</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <tr v-for="q in simulation.shares" :key="q.category_id">
                                            <td class="py-1">{{ q.category }}</td>
                                            <td>{{ formatAmount(q.before) }}</td>
                                            <td>{{ formatAmount(q.after) }}</td>
                                            <td>
                                                {{ q.share_before ?? '—' }}% →
                                                {{ q.share_after ?? '—' }}%
                                            </td>
                                            <td>
                                                <template v-if="q.limit_max === null">—</template>
                                                <span v-else :class="q.over_by ? 'font-semibold text-red-700' : ''">
                                                    {{ formatAmount(q.limit_max) }}
                                                    <template v-if="q.over_by">(superato di {{ formatAmount(q.over_by) }})</template>
                                                </span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p v-if="simulation.formal_request">
                                    <strong>
                                        {{
                                            simulation.formal_request.required
                                                ? 'Serve una richiesta di variazione.'
                                                : 'Non risulta necessaria una richiesta formale.'
                                        }}
                                    </strong>
                                    {{ simulation.formal_request.reason }}
                                </p>
                                <div v-if="simulation.new_violations?.length">
                                    <p class="font-medium text-red-700">
                                        Regole del bando che risulterebbero violate:
                                    </p>
                                    <ul class="list-inside list-disc text-red-700">
                                        <li v-for="(v, i) in simulation.new_violations" :key="i">
                                            {{ ruleText(v) }}
                                        </li>
                                    </ul>
                                </div>
                                <p v-else class="text-emerald-700">
                                    Nessuna regola nuova violata.
                                </p>
                                <p
                                    v-if="simulation.destination?.eligibility?.message"
                                    class="text-gray-700"
                                >
                                    Ammissibilità: {{ simulation.destination.eligibility.message }}
                                </p>
                                <div v-if="simulation.technical_requirements?.length">
                                    <p class="font-medium text-gray-800">
                                        Titoli tecnici da valutare (suggerimenti):
                                    </p>
                                    <ul class="list-inside list-disc text-gray-700">
                                        <li v-for="(t, i) in simulation.technical_requirements" :key="i">
                                            {{ ruleText(t) }}
                                        </li>
                                    </ul>
                                </div>
                                <div v-if="simulation.alternatives?.length">
                                    <p class="font-medium text-gray-800">Alternative possibili:</p>
                                    <ul class="list-inside list-disc text-gray-700">
                                        <li v-for="(a, i) in simulation.alternatives" :key="i">
                                            {{ a.category || ruleText(a) }}
                                            <span v-if="a.current_amount !== undefined">
                                                (oggi {{ formatAmount(a.current_amount) }})</span
                                            >
                                        </li>
                                    </ul>
                                </div>
                                <SecondaryButton
                                    v-if="can.update"
                                    type="button"
                                    @click="fromSimulation"
                                >
                                    Prepara una richiesta con questi dati
                                </SecondaryButton>
                            </template>
                        </div>
                    </div>
                    </div>

                    <form
                        v-if="can.update"
                        ref="variationSection"
                        class="grid gap-3 rounded-lg bg-white p-4 shadow-sm sm:grid-cols-3"
                        @submit.prevent="submitVariation"
                    >
                        <h3 class="text-sm font-semibold text-gray-800 sm:col-span-3">
                            Nuova richiesta di variazione
                        </h3>
                        <div>
                            <InputLabel value="Tipo" />
                            <select
                                v-model="variationForm.type"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                            >
                                <option
                                    v-for="(label, value) in options.variationTypes"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Che cosa cambia" />
                            <TextInput v-model="variationForm.description" class="mt-1 block w-full" />
                            <InputError :message="variationForm.errors.description" />
                        </div>
                        <div>
                            <InputLabel for="variation_from" value="Dalla voce" />
                            <select id="variation_from" v-model="variationForm.from_investment_plan_item_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">Non indicata</option>
                                <option v-for="item in planItems" :key="item.id" :value="item.id">{{ item.description }} ({{ formatAmount(item.planned_amount) }})</option>
                            </select>
                            <p class="mt-1 text-xs text-gray-600">Se non la indichi, dopo l'approvazione il piano va aggiornato a mano.</p>
                        </div>
                        <div>
                            <InputLabel for="variation_to" value="Verso il capitolo" />
                            <select id="variation_to" v-model="variationForm.to_grant_expense_category_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">Lo stesso</option>
                                <option v-for="chapter in chapters" :key="chapter.id" :value="chapter.id">{{ chapter.name }}</option>
                            </select>
                            <InputError :message="variationForm.errors.to_grant_expense_category_id" />
                        </div>
                        <div>
                            <InputLabel for="variation_amount" value="Importo" />
                            <MoneyInput id="variation_amount" v-model="variationForm.amount" :error="variationForm.errors.amount" />
                        </div>
                        <div class="sm:col-span-3">
                            <InputLabel value="Perché" />
                            <TextInput v-model="variationForm.reason" class="mt-1 block w-full" />
                        </div>
                        <div class="sm:col-span-3">
                            <PrimaryButton :disabled="variationForm.processing">
                                Registra in bozza
                            </PrimaryButton>
                        </div>
                    </form>

                    <p
                        v-if="!variations.length"
                        class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                    >
                        Nessuna richiesta di variazione aperta.
                    </p>
                    <div
                        v-for="v in variations"
                        :key="v.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-medium text-gray-800">{{ v.description }}</p>
                                <p class="text-xs text-gray-500">
                                    {{ v.type_label }}
                                    <span v-if="v.from"> · da «{{ v.from }}»</span>
                                    <span v-if="v.to_category"> → {{ v.to_category }}</span>
                                    <span v-if="v.amount"> · {{ formatAmount(v.amount) }}</span>
                                    <span v-if="v.from_client"> · chiesta dal cliente</span>
                                </p>
                            </div>
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">
                                {{ v.status_label }}
                            </span>
                        </div>
                        <div
                            v-if="can.update && v.allowed_next.length"
                            class="mt-3 flex flex-wrap items-center gap-2"
                        >
                            <TextInput
                                v-model="variationNote[v.id]"
                                placeholder="Nota (risposta dell'ente, motivo…)"
                                class="w-72"
                            />
                            <SecondaryButton
                                v-for="n in v.allowed_next"
                                :key="n.value"
                                type="button"
                                @click="moveVariation(v, n.value)"
                            >
                                {{ n.label }}
                            </SecondaryButton>
                        </div>
                    </div>
                </section>

                <!-- ============ TITOLI TECNICI ============ -->
                <section v-if="tab === 'titoli'" class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="text-sm text-gray-600">
                            Un suggerimento non è un requisito: diventa tale
                            quando lo confermi. «Presentato» chiede il
                            protocollo, «non necessario» chiede il motivo.
                        </p>
                        <SecondaryButton
                            v-if="can.update"
                            type="button"
                            @click="suggestTechnical"
                        >
                            Suggerisci dal piano
                        </SecondaryButton>
                    </div>
                    <p
                        v-if="!technicalRows.length"
                        class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                    >
                        Nessun titolo tecnico registrato.
                    </p>
                    <div
                        v-for="t in technicalRows"
                        :key="t.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-medium text-gray-800">
                                    {{ t.type }}
                                </p>
                                <p
                                    v-if="t.plan_items?.length"
                                    class="text-xs text-gray-500"
                                >
                                    Per: {{ t.plan_items.join('; ') }}
                                </p>
                                <p
                                    v-if="t.presented_without_protocol"
                                    class="text-xs text-red-700"
                                >
                                    Risulta presentato ma senza protocollo.
                                </p>
                                <p
                                    v-if="t.near_deadline"
                                    class="text-xs text-red-700"
                                >
                                    Ancora da ottenere a ridosso della fine
                                    del periodo di realizzazione.
                                </p>
                                <p
                                    v-if="t.not_needed_reason"
                                    class="text-xs text-gray-500"
                                >
                                    Motivo: {{ t.not_needed_reason }}
                                </p>
                            </div>
                            <span
                                class="rounded-full px-2 py-0.5 text-xs"
                                :class="
                                    t.is_suggestion
                                        ? 'bg-gray-100 text-gray-600'
                                        : 'bg-sky-50 text-sky-800'
                                "
                            >
                                {{ t.status_label }}
                            </span>
                        </div>

                        <div v-if="can.update" class="mt-3 flex flex-wrap gap-2">
                            <PrimaryButton
                                v-if="t.is_suggestion"
                                type="button"
                                @click="confirmTechnical(t.id)"
                            >
                                Conferma come requisito
                            </PrimaryButton>
                            <SecondaryButton
                                v-if="editingTechnical !== t.id"
                                type="button"
                                @click="openTechnical(t)"
                            >
                                Cambia stato
                            </SecondaryButton>
                        </div>

                        <form
                            v-if="editingTechnical === t.id"
                            class="mt-3 grid gap-3 sm:grid-cols-4"
                            @submit.prevent="submitTechnical"
                        >
                            <div>
                                <InputLabel value="Stato" />
                                <select
                                    v-model="technicalForm.status"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                >
                                    <option
                                        v-for="(label, value) in options.technicalStatuses"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <div v-if="technicalForm.status === 'presentato'">
                                <InputLabel value="Protocollo" />
                                <TextInput
                                    v-model="technicalForm.protocol_reference"
                                    class="mt-1 block w-full"
                                />
                            </div>
                            <div
                                v-if="['presentato', 'ottenuto'].includes(technicalForm.status)"
                            >
                                <InputLabel value="Data" />
                                <TextInput
                                    v-model="technicalForm.actual_date"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                />
                            </div>
                            <div
                                v-if="technicalForm.status === 'non_necessario'"
                                class="sm:col-span-2"
                            >
                                <InputLabel value="Perché non serve" />
                                <TextInput
                                    v-model="technicalForm.not_needed_reason"
                                    class="mt-1 block w-full"
                                />
                            </div>
                            <div class="flex items-end gap-2">
                                <PrimaryButton :disabled="technicalForm.processing">
                                    Salva
                                </PrimaryButton>
                                <SecondaryButton
                                    type="button"
                                    @click="editingTechnical = null"
                                >
                                    Annulla
                                </SecondaryButton>
                            </div>
                        </form>
                    </div>
                </section>

                <!-- ============ INTEGRAZIONI ============ -->
                <section v-if="tab === 'integrazioni'" class="space-y-3">
                    <div v-if="can.update" class="flex justify-end">
                        <PrimaryButton type="button" @click="showPecForm = !showPecForm">
                            Registra una PEC dall'ente
                        </PrimaryButton>
                    </div>
                    <form
                        v-if="showPecForm"
                        class="grid gap-3 rounded-lg bg-white p-4 shadow-sm sm:grid-cols-4"
                        @submit.prevent="submitPec"
                    >
                        <div>
                            <InputLabel value="Ricevuta il" />
                            <TextInput
                                v-model="pecForm.received_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="pecForm.errors.received_at" />
                        </div>
                        <div>
                            <InputLabel value="Termine per rispondere" />
                            <TextInput
                                v-model="pecForm.due_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="pecForm.errors.due_date" />
                            <p v-if="proposedDueDate" class="mt-1 text-xs text-gray-500">
                                Il bando indica {{ integrationResponseDays }} giorni:
                                <button
                                    type="button"
                                    class="text-indigo-700 underline"
                                    @click="applyProposal"
                                >
                                    usa {{ formatDate(proposedDueDate) }}
                                </button>
                                — verifica sulla PEC.
                            </p>
                            <p
                                v-else-if="!integrationResponseDays"
                                class="mt-1 text-xs text-gray-500"
                            >
                                Il bando non dichiara un termine: scrivi quello della PEC.
                            </p>
                        </div>
                        <div>
                            <InputLabel value="Oggetto" />
                            <TextInput v-model="pecForm.subject" class="mt-1 block w-full" />
                        </div>
                        <div>
                            <InputLabel value="Riferimento sul portale" />
                            <TextInput v-model="pecForm.portal_reference" class="mt-1 block w-full" />
                        </div>
                        <div class="sm:col-span-4">
                            <PrimaryButton :disabled="pecForm.processing">Registra</PrimaryButton>
                        </div>
                    </form>

                    <p
                        v-if="!integrations.requests.length"
                        class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                    >
                        Nessuna richiesta d'integrazione.
                    </p>
                    <div
                        v-for="r in integrations.requests"
                        :key="r.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-medium text-gray-800">
                                    {{ r.subject || 'Richiesta d\'integrazione' }}
                                </p>
                                <p class="text-xs text-gray-500">
                                    Ricevuta il {{ formatDate(r.received_at) }}
                                    <span v-if="r.from_client">
                                        · arrivata dal cliente</span
                                    >
                                </p>
                                <p
                                    v-if="r.due_date_missing"
                                    class="text-xs font-medium text-red-700"
                                >
                                    Termine non registrato: la scadenza non è
                                    nota, non è «senza fretta».
                                </p>
                                <p
                                    v-else
                                    class="text-xs"
                                    :class="r.is_overdue ? 'font-medium text-red-700' : 'text-gray-600'"
                                >
                                    Scadenza {{ formatDate(r.due_date) }}
                                    <span v-if="r.is_overdue"> · SCADUTA</span>
                                    <span v-else-if="r.days_left !== null">
                                        · {{ r.days_left }} giorni</span
                                    >
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                <span
                                    class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700"
                                >
                                    {{ r.status_label }}
                                </span>
                                <PrimaryButton
                                    v-if="can.update && r.items_total && !r.items_pending"
                                    type="button"
                                    @click="markSent(r.id)"
                                >
                                    Risposta inviata
                                </PrimaryButton>
                            </div>
                        </div>

                        <ul class="mt-3 divide-y divide-gray-100 text-sm">
                            <li
                                v-for="i in r.items"
                                :key="i.id"
                                class="flex flex-wrap items-center justify-between gap-2 py-2"
                            >
                                <div>
                                    {{ i.description }}
                                    <span class="text-xs text-gray-500">
                                        · {{ i.responsible_label }} ·
                                        {{ i.status_label }}</span
                                    >
                                    <p
                                        v-if="i.provided_without_document"
                                        class="text-xs text-amber-700"
                                    >
                                        Segnato fornito senza documento.
                                    </p>
                                </div>
                                <div
                                    v-if="can.update && i.status === 'richiesto'"
                                    class="flex gap-2"
                                >
                                    <SecondaryButton
                                        type="button"
                                        @click="provideItem(i.id)"
                                    >
                                        Fornito
                                    </SecondaryButton>
                                    <DangerButton
                                        v-if="dismissing !== i.id"
                                        type="button"
                                        @click="dismissing = i.id"
                                    >
                                        Non serve
                                    </DangerButton>
                                    <form
                                        v-else
                                        class="flex gap-2"
                                        @submit.prevent="submitDismiss"
                                    >
                                        <TextInput
                                            v-model="dismissForm.reason"
                                            placeholder="Motivo"
                                        />
                                        <PrimaryButton :disabled="dismissForm.processing">
                                            Scarta
                                        </PrimaryButton>
                                    </form>
                                </div>
                            </li>
                        </ul>
                        <InputError
                            v-if="dismissing && r.items.some((i) => i.id === dismissing)"
                            :message="dismissForm.errors.reason"
                        />

                        <div v-if="can.update && r.status !== 'inviata' && r.status !== 'chiusa'" class="mt-3">
                            <button
                                v-if="addingItemTo !== r.id"
                                type="button"
                                class="text-xs font-medium text-indigo-700 hover:underline"
                                @click="addingItemTo = r.id"
                            >
                                + Aggiungi un elemento richiesto
                            </button>
                            <form
                                v-else
                                class="flex flex-wrap items-end gap-2"
                                @submit.prevent="submitItem"
                            >
                                <TextInput
                                    v-model="itemForm.description"
                                    placeholder="Che cosa chiede l'ente"
                                    class="w-72"
                                />
                                <select
                                    v-model="itemForm.responsible"
                                    class="rounded-md border-gray-300 text-sm"
                                >
                                    <option
                                        v-for="(label, value) in options.itemResponsibles"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                                <PrimaryButton :disabled="itemForm.processing">Aggiungi</PrimaryButton>
                                <SecondaryButton type="button" @click="addingItemTo = null">
                                    Chiudi
                                </SecondaryButton>
                            </form>
                            <InputError :message="itemForm.errors.description" />
                        </div>
                    </div>
                </section>

                <!-- ============ IMPORT ============ -->
                <section v-if="tab === 'import'" class="space-y-4">
                    <div v-if="can.update" class="space-y-4 rounded-lg bg-white p-4 shadow-sm sm:p-6">
                        <div>
                            <h3 class="text-base font-semibold text-gray-900">Carica i documenti della pratica</h3>
                            <p class="mt-1 text-sm text-gray-700">
                                Growth propone che cosa è ogni file. In archivio entra solo quello che confermi.
                            </p>
                        </div>
                        <FileUploader primary :destination="{ grant_application_id: application.id }" :limits="upload" />
                        <ul v-if="waitingFiles.length" class="space-y-2">
                            <li
                                v-for="w in waitingFiles"
                                :key="w.id"
                                class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900"
                            >
                                <span>{{ w.files === 1 ? 'Un file aspetta' : `${w.files} file aspettano` }} la tua conferma ({{ w.label }}).</span>
                                <Link :href="route('document-intakes.show', w.id)"><SecondaryButton>Controlla e conferma</SecondaryButton></Link>
                            </li>
                        </ul>
                    </div>

                    <form
                        v-if="can.update && drive"
                        class="rounded-lg bg-white p-4 shadow-sm"
                        @submit.prevent="submitDrive"
                    >
                        <h3 class="text-sm font-semibold text-gray-800">
                            Oppure da una cartella del Drive
                        </h3>
                        <p class="mt-1 text-xs text-gray-600">
                            Incolla il link della cartella di questo bando, non di quella con tutte le pratiche. Growth legge anche le
                            sottocartelle; sul Drive non sposta e non cancella niente.
                        </p>
                        <div class="mt-3 flex flex-wrap items-end gap-2">
                            <div class="min-w-[18rem] flex-1">
                                <InputLabel value="Link o id della cartella" />
                                <TextInput v-model="driveForm.folder" class="mt-1 block w-full" />
                                <InputError :message="driveForm.errors.folder" />
                            </div>
                            <SecondaryButton type="submit" :disabled="driveForm.processing">
                                Leggi la cartella
                            </SecondaryButton>
                        </div>
                    </form>

                    <div v-if="importProgress" class="rounded-lg bg-white p-4 shadow-sm">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <h3 class="text-sm font-semibold text-gray-800">A che punto è</h3>
                                <p class="text-xs text-gray-500">
                                    Domanda → piano → documenti → verifica. I passi si calcolano dai
                                    dati: non si spuntano.
                                </p>
                            </div>
                            <Link :href="route('grant-applications.imports.overview')" class="text-xs text-indigo-700 hover:underline">
                                Tutte le pratiche da caricare
                            </Link>
                        </div>
                        <ol class="mt-3 space-y-2 text-sm">
                            <li v-for="(s, i) in importProgress.steps" :key="s.key" class="flex gap-2">
                                <span
                                    class="mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs"
                                    :class="s.done ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-500'"
                                >{{ s.done ? '✓' : i + 1 }}</span>
                                <div>
                                    <p class="font-medium text-gray-800">{{ s.label }}</p>
                                    <p class="text-xs text-gray-500">{{ s.detail }}</p>
                                    <form
                                        v-if="s.key === 'piano' && !s.done && importProgress.steps[0].done && can.update"
                                        class="mt-2 space-y-1 rounded border border-gray-100 p-2"
                                        @submit.prevent="readApplication"
                                    >
                                        <label class="flex items-start gap-2 text-xs text-gray-700">
                                            <input v-model="readForm.consent" type="checkbox" class="mt-0.5 rounded border-gray-300" />
                                            <span>
                                                So che la domanda viene letta da un modello AI. Serve anche il consenso
                                                AI dell'impresa; il risultato è una bozza da controllare voce per voce.
                                            </span>
                                        </label>
                                        <InputError :message="readForm.errors.consent" />
                                        <SecondaryButton type="submit" :disabled="!readForm.consent || readForm.processing">
                                            {{ readForm.processing ? 'Leggo la domanda…' : 'Leggi il piano dalla domanda' }}
                                        </SecondaryButton>
                                    </form>
                                </div>
                            </li>
                        </ol>
                        <p v-if="importProgress.completed_at" class="mt-3 text-sm text-emerald-700">
                            Caricamento chiuso il {{ formatDate(importProgress.completed_at) }}
                            <span v-if="importProgress.completed_by">da {{ importProgress.completed_by }}</span>.
                        </p>
                        <div v-else-if="can.update" class="mt-3">
                            <SecondaryButton :disabled="!importProgress.can_complete" @click="completeImport">
                                Chiudi il caricamento
                            </SecondaryButton>
                            <p class="mt-1 text-xs text-gray-500">
                                Si chiude quando tutti i passi sono fatti, e conferma insieme gli
                                caricamenti ancora da confermare: da lì non si annullano più.
                            </p>
                        </div>
                    </div>

                    <template v-if="can.update">
                        <ImportFacts :application="application" :facts="importFacts" :ai-consent="aiConsent" />
                        <ArchivedInvoices :application="application" :invoices="archivedInvoices" :ai-consent="aiConsent" />
                    </template>

                    <p
                        v-if="!imports.length"
                        class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                    >
                        Nessun documento caricato in blocco, per ora.
                    </p>
                    <div
                        v-for="i in imports"
                        :key="i.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-medium text-gray-800">
                                    Import n. {{ i.id }} ·
                                    {{ i.source === 'drive' ? 'Drive' : 'cartella' }}
                                    <span class="text-xs font-normal text-gray-500">{{ i.source_label }}</span>
                                </p>
                                <p class="text-xs text-gray-500">
                                    {{ i.files_imported }} importati,
                                    {{ i.files_skipped }} saltati ·
                                    {{ i.created_by || '—' }} · {{ formatDate(i.created_at) }}
                                </p>
                                <p v-if="i.in_use" class="text-xs text-amber-700">
                                    {{ i.in_use }} documenti già usati: l'annullamento non è
                                    possibile finché non li stacchi.
                                </p>
                            </div>
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">
                                {{ i.status_label }}
                            </span>
                        </div>
                        <div
                            v-if="can.update && i.status === 'da_confermare'"
                            class="mt-3 flex flex-wrap items-center gap-2"
                        >
                            <PrimaryButton type="button" @click="confirmImport(i.id)">
                                Conferma
                            </PrimaryButton>
                            <TextInput
                                v-model="cancelNote[i.id]"
                                placeholder="Motivo dell'annullamento"
                                class="w-64"
                            />
                            <DangerButton
                                type="button"
                                :disabled="i.in_use > 0"
                                @click="cancelImport(i.id)"
                            >
                                Annulla l'import
                            </DangerButton>
                        </div>
                    </div>
                </section>

                <!-- ============ RIEPILOGO ENTE ============ -->
                <section v-if="tab === 'ente'" class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="rounded-lg bg-white p-4 shadow-sm">
                            <p class="text-xs text-gray-500">Nel riepilogo</p>
                            <p class="text-2xl font-semibold text-gray-800">
                                {{ regional.reportable }} /
                                {{ regional.total }}
                            </p>
                            <p class="text-sm text-gray-600">
                                {{ formatAmount(regional.reportable_total) }}
                            </p>
                        </div>
                        <div class="rounded-lg bg-white p-4 shadow-sm">
                            <p class="text-xs text-gray-500">Restano fuori</p>
                            <p class="text-2xl font-semibold text-amber-700">
                                {{ regional.pending }}
                            </p>
                            <p class="text-sm text-gray-600">
                                {{ formatAmount(regional.pending_total) }}
                            </p>
                        </div>
                        <div class="flex items-center rounded-lg bg-white p-4 shadow-sm">
                            <a
                                :href="
                                    route(
                                        'grant-applications.dossier.summary',
                                        application.id,
                                    )
                                "
                            >
                                <PrimaryButton type="button">
                                    Scarica il riepilogo (Excel)
                                </PrimaryButton>
                            </a>
                        </div>
                    </div>

                    <p class="text-sm text-gray-600">
                        Nel foglio per l'ente entrano solo gli acquisti
                        completi. Gli altri vanno nel foglio «Da completare»,
                        con il motivo — qui sotto.
                    </p>

                    <div
                        v-for="r in regional.pending_rows"
                        :key="r.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <p class="font-medium text-gray-800">
                                {{ r.description }}
                            </p>
                            <span
                                class="rounded-full px-2 py-0.5 text-xs"
                                :class="statusTone(r.status)"
                            >
                                {{ r.status_label }}
                            </span>
                        </div>
                        <ul class="mt-2 list-inside list-disc text-sm text-amber-800">
                            <li v-for="(m, i) in r.missing" :key="i">
                                {{ m.label || m }}<span v-if="m.detail">: {{ m.detail }}</span>
                            </li>
                        </ul>
                    </div>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
