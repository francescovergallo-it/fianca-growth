<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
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
    options: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const tabs = [
    { key: 'acquisti', label: 'Acquisti' },
    { key: 'coda', label: 'Da abbinare' },
    { key: 'titoli', label: 'Titoli tecnici' },
    { key: 'integrazioni', label: 'Integrazioni' },
    { key: 'ente', label: "Riepilogo per l'ente" },
];
const tab = ref('acquisti');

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
</script>

<template>
    <Head title="Dossier di spesa" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Dossier di spesa · {{ application.client_name }}
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ application.code || `Pratica #${application.id}` }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ application.program_name }}
                    </p>
                </div>
                <Link :href="route('grant-applications.show', application.id)">
                    <SecondaryButton>Torna alla pratica</SecondaryButton>
                </Link>
            </div>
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
                                : 'border-transparent text-gray-500 hover:text-gray-700'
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
                            <TextInput
                                v-model="newForm.contract_amount"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="newForm.errors.contract_amount" />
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
                                    <TextInput
                                        v-model="allocateForm.amount"
                                        type="number"
                                        step="0.01"
                                        class="mt-1 block w-full"
                                    />
                                    <InputError :message="allocateForm.errors.amount" />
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

                <!-- ============ TITOLI TECNICI ============ -->
                <section v-if="tab === 'titoli'" class="space-y-3">
                    <p class="text-sm text-gray-600">
                        Un suggerimento non è un requisito: diventa tale quando
                        lo confermi. «Presentato» chiede il protocollo, «non
                        necessario» chiede il motivo.
                    </p>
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
