<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PracticeNav from '@/Components/PracticeNav.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { chapterLimits } from '@/utils/grantRules';
import { formatEuro } from '@/utils/money';
import { parseItalianNumber, sumMoney } from '@/utils/number';
import { planDiff } from '@/utils/planDiff';
import PlanDiff from './Partials/PlanDiff.vue';
import PlanImport from './Partials/PlanImport.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    versions: { type: Array, required: true },
    currentVersionId: { type: Number, default: null },
    categories: { type: Array, required: true },
    suppliers: { type: Array, required: true },
    /** Documenti dell'azienda che si possono collegare come preventivo. */
    quoteDocuments: { type: Array, default: () => [] },
    kindOptions: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();

const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const currentVersion = computed(() =>
    props.versions.find((version) => version.id === props.currentVersionId),
);

const formatAmount = formatEuro;

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

// Il piano si compila da zero oppure partendo dalla versione vigente: una
// variante cambia poche voci, riscriverle tutte a mano è un invito a sbagliare.
const emptyItem = () => ({
    grant_expense_category_id: '',
    description: '',
    planned_amount: '',
    supplier_id: '',
    quote_reference: '',
    quote_document_id: '',
    expected_invoice_date: '',
    notes: '',
});

// Dopo la presentazione si va avanti solo per varianti: qui si offrono i soli
// tipi che il server accetta.
const confirmedKinds = computed(() => props.versions.filter((version) => !version.is_draft).map((version) => version.kind));
const kindOptions = computed(() =>
    Object.fromEntries(
        Object.entries(props.kindOptions).filter(
            ([kind]) =>
                !(kind === 'submitted' && props.application.is_submitted && confirmedKinds.value.length) &&
                !(kind === 'admitted' && confirmedKinds.value.includes('admitted')) &&
                !(kind === 'variant' && !currentVersion.value),
        ),
    ),
);

const defaultKind = computed(() => (kindOptions.value.submitted ? 'submitted' : 'variant'));

const form = useForm({
    kind: defaultKind.value,
    reason: '',
    items: [emptyItem()],
});

// Le fatture seguono la riga anche se la descrizione cambia (`previous_item_id`);
// `origin` è la voce del piano vigente con cui si mostrano le differenze.
const copyItems = (version, origin) =>
    version.items.map((item) => ({
        grant_expense_category_id: item.grant_expense_category_id,
        description: item.description,
        planned_amount: item.planned_amount,
        supplier_id: item.supplier_id ?? '',
        quote_reference: item.quote_reference ?? '',
        quote_document_id: item.quote_document_id ?? '',
        expected_invoice_date: item.expected_invoice_date ?? '',
        notes: item.notes ?? '',
        previous_item_id: item.id,
        origin: origin(item),
    }));

/** La versione che si sta correggendo; null quando se ne scrive una nuova. */
const editing = ref(null);
const showForm = ref(props.versions.length === 0);
const formSection = ref(null);

const openForm = () => {
    showForm.value = true;
    nextTick(() => formSection.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
};

const startNew = () => {
    editing.value = null;
    form.clearErrors();
    form.kind = defaultKind.value;
    form.reason = '';
    // Una variante parte sempre dal piano vigente.
    form.items = currentVersion.value ? copyItems(currentVersion.value, (item) => item.id) : [emptyItem()];
    openForm();
};

const startEdit = (version) => {
    editing.value = version;
    form.clearErrors();
    form.kind = version.kind;
    form.reason = version.reason ?? '';
    form.items = version.items.length ? copyItems(version, (item) => (version.is_draft ? item.previous_item_id : item.id)) : [emptyItem()];
    openForm();
};

const diff = computed(() =>
    currentVersion.value
        ? planDiff(
              currentVersion.value.items,
              form.items
                  .filter((item) => item.grant_expense_category_id && item.description.trim())
                  .map((item) => ({ ...item, previous_item_id: item.origin })),
          )
        : null,
);

const addItem = () => form.items.push(emptyItem());

// Gli importi sono testo all'italiana («180.000,50»): parseFloat li
// leggerebbe 180. Il totale passa dal parser condiviso.
const formTotal = computed(() => sumMoney(form.items, 'planned_amount'));

// Le quote per capitolo si mostrano mentre si compila: scoprire in
// rendicontazione che innovazione è al 4% invece del 10% è troppo tardi.
const formTotalsByCategory = computed(() => {
    const totals = new Map();

    form.items.forEach((item) => {
        const id = Number(item.grant_expense_category_id);
        if (!id) return;
        totals.set(
            id,
            (totals.get(id) || 0) + (parseItalianNumber(item.planned_amount) ?? 0),
        );
    });

    return props.categories
        .filter((category) => totals.has(category.id))
        .map((category) => {
            const amount = totals.get(category.id);
            const share = formTotal.value > 0 ? (amount / formTotal.value) * 100 : 0;

            return {
                ...category,
                amount,
                share,
                belowMin:
                    (category.min_share_percent !== null &&
                        share < category.min_share_percent) ||
                    (category.min_amount !== null && amount < category.min_amount),
                aboveMax:
                    (category.max_share_percent !== null &&
                        share > category.max_share_percent) ||
                    (category.max_amount !== null && amount > category.max_amount),
                limits: chapterLimits(category),
            };
        });
});

const submit = (asDraft = false) => {
    form.transform((data) => ({
        ...data,
        is_draft: asDraft,
        items: data.items
            .filter((item) => item.grant_expense_category_id && item.description.trim())
            .map((item, index) => ({ ...item, sort_order: index })),
    }));

    const options = {
        preserveScroll: true,
        onSuccess: (result) => {
            // Il server può rifiutare con un messaggio: allora il lavoro resta qui.
            if (result.props.flash?.error) return;
            editing.value = null;
            showForm.value = false;
            form.items = [emptyItem()];
            form.reason = '';
        },
    };

    return editing.value
        ? form.put(route('grant-applications.plan.update', [props.application.id, editing.value.id]), options)
        : form.post(route('grant-applications.plan.store', props.application.id), options);
};

// Una bozza diventa il piano vigente: tipo e motivo si decidono adesso.
const confirming = ref(null);
const confirmForm = useForm({ kind: '', reason: '' });

const askConfirm = (version) => {
    confirming.value = version;
    confirmForm.kind = kindOptions.value[version.kind] ? version.kind : defaultKind.value;
    confirmForm.reason = version.reason ?? '';
};

const confirmDiff = computed(() =>
    confirming.value && currentVersion.value ? planDiff(currentVersion.value.items, confirming.value.items) : null,
);

const confirmDraft = () => {
    confirmForm.post(route('grant-applications.plan.confirm', [props.application.id, confirming.value.id]), {
        preserveScroll: true,
        onSuccess: (result) => {
            if (!result.props.flash?.error) confirming.value = null;
        },
    });
};

const discardDraft = (versionId) => {
    router.delete(
        route('grant-applications.plan.destroy', [
            props.application.id,
            versionId,
        ]),
        { preserveScroll: true },
    );
};

// Confronto fra versioni.
const compareFrom = ref(null);
const compareTo = ref(null);

const runCompare = () => {
    router.get(route('grant-applications.plan.compare', props.application.id), {
        from: compareFrom.value,
        to: compareTo.value,
    });
};

// Inserimento rapido di un fornitore, senza uscire dalla pagina: costringere
// a cambiare schermata è il modo più sicuro per farlo scrivere nella
// descrizione della voce.
const supplierForm = useForm({
    name: '',
    vat_number: '',
    city: '',
});

const showSupplierForm = ref(false);

const submitSupplier = () => {
    supplierForm.post(
        route('grant-applications.suppliers.store', props.application.id),
        {
            preserveScroll: true,
            onSuccess: () => {
                supplierForm.reset();
                showSupplierForm.value = false;
            },
        },
    );
};
</script>

<template>
    <Head title="Piano investimenti" />

    <AuthenticatedLayout>
        <template #header>
            <PracticeNav :application="application" current="grant-applications.plan.index" />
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
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    {{ flashError }}
                </div>

                <div
                    v-if="categories.length === 0"
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    Il bando di questa pratica non ha capitoli di spesa
                    configurati: senza capitoli il piano non si può compilare,
                    perché il capitolo è l'unità su cui si rendiconta.
                </div>

                <!-- Piano vigente -->
                <div
                    v-if="currentVersion"
                    class="overflow-hidden rounded-lg bg-white shadow-sm"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b px-6 py-4"
                    >
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Piano vigente — versione
                                {{ currentVersion.version_number }}
                                ({{ currentVersion.kind_label }})
                            </h3>
                            <p class="mt-1 text-xs text-gray-500">
                                {{ currentVersion.source_label }} ·
                                dal
                                {{ formatDate(currentVersion.effective_from) }}
                                <span v-if="currentVersion.created_by_name">
                                    · {{ currentVersion.created_by_name }}
                                </span>
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <p class="text-2xl font-semibold text-gray-900">
                                {{ formatAmount(currentVersion.total_planned) }}
                            </p>
                            <PrimaryButton v-if="can.manage && currentVersion.can_edit" type="button" @click="startEdit(currentVersion)">Modifica importi e voci</PrimaryButton>
                            <PrimaryButton v-else-if="can.manage && categories.length" type="button" @click="startNew">Prepara una variante</PrimaryButton>
                            <a :href="route('grant-applications.plan.pdf', [application.id, currentVersion.id])"><SecondaryButton type="button">Scarica PDF</SecondaryButton></a>
                            <a :href="route('grant-applications.plan.pdf', { grantApplication: application.id, planVersion: currentVersion.id, stampa: 1 })" target="_blank" rel="noopener">
                                <SecondaryButton type="button">Stampa</SecondaryButton>
                            </a>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Capitolo</th>
                                    <th class="px-4 py-2 text-left">Voce</th>
                                    <th class="px-4 py-2 text-left">
                                        Fornitore previsto
                                    </th>
                                    <th class="px-4 py-2 text-left">
                                        Fattura attesa
                                    </th>
                                    <th class="px-4 py-2 text-right">
                                        Previsto
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="item in currentVersion.items"
                                    :key="item.id"
                                >
                                    <td class="px-4 py-2">
                                        <span class="font-mono text-xs">{{
                                            item.category_code
                                        }}</span>
                                        <p class="text-xs text-gray-500">
                                            {{ item.category_name }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-2">
                                        {{ item.description }}
                                        <p v-if="item.quote_reference || item.quote_document_id" class="text-xs text-gray-600">
                                            Preventivo {{ item.quote_reference }}
                                            <a
                                                v-if="item.quote_document_id"
                                                :href="route('clients.documents.download', [application.client_id, item.quote_document_id])"
                                                class="text-indigo-700 underline"
                                                >{{ item.quote_document_title || 'apri il file' }}</a
                                            >
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-gray-700">
                                        {{ item.supplier_name || '—' }}
                                    </td>
                                    <td class="px-4 py-2 text-gray-700">
                                        {{
                                            formatDate(
                                                item.expected_invoice_date,
                                            )
                                        }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-2 text-right text-base font-semibold">
                                        {{ formatAmount(item.planned_amount) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-else
                    class="rounded-lg bg-white p-6 text-sm text-gray-600 shadow-sm"
                >
                    Nessun piano vigente. Compila la prima versione qui sotto:
                    è quella che va presentata all'ente.
                </div>

                <PlanImport v-if="can.manage && categories.length" :application-id="application.id" />

                <div
                    v-if="can.manage && categories.length && showForm"
                    ref="formSection"
                    class="space-y-4 rounded-lg bg-white p-6 shadow-sm"
                >
                    <div>
                        <h3 class="text-base font-semibold text-gray-800">
                            <template v-if="editing">Correggi la versione {{ editing.version_number }}{{ editing.is_draft ? ' (bozza)' : '' }}</template>
                            <template v-else>{{ currentVersion ? 'Nuova versione del piano' : 'Prima versione del piano' }}</template>
                        </h3>
                        <p class="mt-1 text-sm text-gray-600">
                            <template v-if="editing && !editing.is_draft">La domanda non è ancora stata presentata: puoi correggere il piano così com'è.</template>
                            <template v-else-if="currentVersion">Il piano vigente resta nello storico. Le voci qui sotto sono già quelle di oggi: cambia solo quello che serve.</template>
                            <template v-else>È il piano da presentare all'ente.</template>
                        </p>
                    </div>

                    <form class="space-y-4" @submit.prevent="submit(false)">
                        <div v-if="!editing" class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <InputLabel for="kind" value="Tipo di versione" />
                                <select
                                    id="kind"
                                    v-model="form.kind"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                >
                                    <option
                                        v-for="(label, value) in kindOptions"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.kind"
                                />
                            </div>
                            <div class="sm:col-span-2">
                                <InputLabel
                                    for="reason"
                                    :value="form.kind === 'variant' ? 'Motivo della variante (obbligatorio)' : 'Nota (facoltativa)'"
                                />
                                <TextInput
                                    id="reason"
                                    v-model="form.reason"
                                    class="mt-1 block w-full"
                                    placeholder="Es. Il macchinario preventivato non è più disponibile; sostituito con modello equivalente."
                                />
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.reason"
                                />
                            </div>
                        </div>

                        <div class="space-y-3">
                            <div
                                v-for="(item, index) in form.items"
                                :key="index"
                                class="grid grid-cols-1 gap-3 rounded-md border border-gray-200 p-3 sm:grid-cols-12"
                            >
                                <div class="sm:col-span-2">
                                    <InputLabel
                                        :for="`cat_${index}`"
                                        value="Capitolo"
                                    />
                                    <select
                                        :id="`cat_${index}`"
                                        v-model="item.grant_expense_category_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option value="">Seleziona</option>
                                        <option
                                            v-for="category in categories"
                                            :key="category.id"
                                            :value="category.id"
                                        >
                                            {{ category.code }} — {{ category.name }}
                                        </option>
                                    </select>
                                    <InputError
                                        class="mt-1"
                                        :message="
                                            form.errors[
                                                `items.${index}.grant_expense_category_id`
                                            ]
                                        "
                                    />
                                </div>
                                <div class="sm:col-span-4">
                                    <InputLabel
                                        :for="`desc_${index}`"
                                        value="Bene o servizio"
                                    />
                                    <TextInput
                                        :id="`desc_${index}`"
                                        v-model="item.description"
                                        class="mt-1 block w-full"
                                    />
                                    <InputError
                                        class="mt-1"
                                        :message="
                                            form.errors[
                                                `items.${index}.description`
                                            ]
                                        "
                                    />
                                </div>
                                <div class="sm:col-span-2">
                                    <InputLabel
                                        :for="`amount_${index}`"
                                        value="Importo (imponibile)"
                                    />
                                    <MoneyInput
                                        :id="`amount_${index}`"
                                        v-model="item.planned_amount"
                                        :error="
                                            form.errors[
                                                `items.${index}.planned_amount`
                                            ]
                                        "
                                    />
                                </div>
                                <div class="sm:col-span-2">
                                    <InputLabel
                                        :for="`sup_${index}`"
                                        value="Fornitore previsto"
                                    />
                                    <select
                                        :id="`sup_${index}`"
                                        v-model="item.supplier_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option value="">Non indicato</option>
                                        <option
                                            v-for="supplier in suppliers"
                                            :key="supplier.id"
                                            :value="supplier.id"
                                        >
                                            {{ supplier.name }}
                                        </option>
                                    </select>
                                </div>
                                <div class="sm:col-span-2">
                                    <InputLabel
                                        :for="`exp_${index}`"
                                        value="Fattura attesa il"
                                    />
                                    <TextInput
                                        :id="`exp_${index}`"
                                        v-model="item.expected_invoice_date"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        class="mt-1 block w-full"
                                    />
                                    <InputError class="mt-2" :message="form.errors[`items.${index}.expected_invoice_date`]" />
                                </div>
                                <div class="sm:col-span-4">
                                    <InputLabel :for="`quote_${index}`" value="Numero o data del preventivo" />
                                    <TextInput :id="`quote_${index}`" v-model="item.quote_reference" class="mt-1 block w-full" />
                                    <InputError class="mt-1" :message="form.errors[`items.${index}.quote_reference`]" />
                                </div>
                                <div class="sm:col-span-6">
                                    <InputLabel :for="`quote_doc_${index}`" value="File del preventivo, dall'archivio dell'azienda" />
                                    <select :id="`quote_doc_${index}`" v-model="item.quote_document_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                        <option value="">Nessun file collegato</option>
                                        <option v-for="document in quoteDocuments" :key="document.id" :value="document.id">{{ document.label }}</option>
                                    </select>
                                    <InputError class="mt-1" :message="form.errors[`items.${index}.quote_document_id`]" />
                                </div>
                                <div class="flex items-end sm:col-span-2">
                                    <DangerButton
                                        type="button"
                                        @click="form.items.splice(index, 1)"
                                    >
                                        Rimuovi voce
                                    </DangerButton>
                                </div>
                            </div>
                        </div>

                        <SecondaryButton type="button" @click="addItem">
                            Aggiungi voce
                        </SecondaryButton>

                        <!-- Quote per capitolo, mentre si compila -->
                        <div
                            v-if="formTotalsByCategory.length"
                            class="rounded-md bg-gray-50 p-4"
                        >
                            <h4 class="text-sm font-semibold text-gray-700">
                                Composizione del piano —
                                {{ formatAmount(formTotal) }}
                            </h4>
                            <p class="mt-1 text-xs text-gray-500">
                                Le quote si vedono ora: scoprire in
                                rendicontazione che un capitolo è sotto la
                                soglia minima è troppo tardi.
                            </p>
                            <ul class="mt-3 space-y-1 text-sm">
                                <li
                                    v-for="row in formTotalsByCategory"
                                    :key="row.id"
                                    class="flex flex-wrap items-center gap-2"
                                >
                                    <span class="font-mono text-xs">{{
                                        row.code
                                    }}</span>
                                    <span class="text-gray-700">{{
                                        row.name
                                    }}</span>
                                    <span class="text-gray-600">
                                        {{ formatAmount(row.amount) }} ({{
                                            row.share.toFixed(1)
                                        }}%)
                                    </span>
                                    <span
                                        v-if="row.belowMin"
                                        class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                                    >
                                        sotto il minimo
                                    </span>
                                    <span
                                        v-if="row.aboveMax"
                                        class="inline-flex rounded-full bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
                                    >
                                        oltre il massimo
                                    </span>
                                    <span
                                        v-if="row.limits"
                                        class="w-full text-xs text-gray-500"
                                        >{{ row.limits }}</span
                                    >
                                </li>
                            </ul>
                        </div>

                        <div v-if="currentVersion && diff" class="rounded-md border border-gray-200 p-4">
                            <h4 class="mb-2 text-sm font-semibold text-gray-800">Differenze rispetto al piano vigente</h4>
                            <PlanDiff :diff="diff" />
                        </div>

                        <div class="flex flex-wrap gap-3">
                            <PrimaryButton :disabled="form.processing">{{ editing ? 'Salva le modifiche' : 'Salva e rendi vigente' }}</PrimaryButton>
                            <SecondaryButton v-if="!editing" type="button" :disabled="form.processing" @click="submit(true)">Salva come bozza</SecondaryButton>
                            <SecondaryButton v-if="versions.length" type="button" :disabled="form.processing" @click="showForm = false">Annulla</SecondaryButton>
                        </div>
                    </form>
                </div>

                <!-- Fornitori -->
                <div
                    v-if="can.manage"
                    class="rounded-lg bg-white p-6 shadow-sm"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Fornitori dell'azienda
                            </h3>
                            <p class="mt-1 text-sm text-gray-500">
                                {{ suppliers.length }} in anagrafica. Il
                                fornitore è un'informazione di controllo:
                                cambiarlo è ammesso, il criterio di
                                rendicontazione è il capitolo di spesa.
                            </p>
                        </div>
                        <SecondaryButton
                            type="button"
                            @click="showSupplierForm = !showSupplierForm"
                        >
                            Aggiungi fornitore
                        </SecondaryButton>
                    </div>

                    <form
                        v-if="showSupplierForm"
                        class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-4"
                        @submit.prevent="submitSupplier"
                    >
                        <div class="sm:col-span-2">
                            <InputLabel
                                for="supplier_name"
                                value="Ragione sociale"
                            />
                            <TextInput
                                id="supplier_name"
                                v-model="supplierForm.name"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-1"
                                :message="supplierForm.errors.name"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="supplier_vat"
                                value="Partita IVA"
                            />
                            <TextInput
                                id="supplier_vat"
                                v-model="supplierForm.vat_number"
                                class="mt-1 block w-full font-mono"
                            />
                        </div>
                        <div>
                            <InputLabel for="supplier_city" value="Città" />
                            <TextInput
                                id="supplier_city"
                                v-model="supplierForm.city"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <PrimaryButton :disabled="supplierForm.processing">
                                Salva fornitore
                            </PrimaryButton>
                        </div>
                    </form>
                </div>

                <!-- Storico versioni -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Storico delle versioni
                        </h3>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="version in versions"
                            :key="version.id"
                            class="flex flex-wrap items-start justify-between gap-3 px-6 py-4"
                        >
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-gray-800">
                                        v{{ version.version_number }} —
                                        {{ version.kind_label }}
                                    </span>
                                    <span
                                        v-if="version.is_current"
                                        class="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200"
                                        >vigente</span
                                    >
                                    <span
                                        v-if="version.is_draft"
                                        class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                                        >bozza da confermare</span
                                    >
                                </div>
                                <p class="mt-1 text-xs text-gray-500">
                                    {{ formatAmount(version.total_planned) }} ·
                                    {{ version.items.length }} voci ·
                                    {{ version.source_label }} ·
                                    {{ formatDate(version.effective_from) }}
                                </p>
                                <p
                                    v-if="version.reason"
                                    class="mt-1 text-xs text-gray-600"
                                >
                                    Motivo: {{ version.reason }}
                                </p>
                            </div>
                            <div
                                v-if="can.manage && version.is_draft"
                                class="flex gap-2"
                            >
                                <PrimaryButton type="button" @click="askConfirm(version)">Rendi vigente</PrimaryButton>
                                <SecondaryButton type="button" @click="startEdit(version)">Apri e correggi</SecondaryButton>
                                <DangerButton
                                    type="button"
                                    @click="discardDraft(version.id)"
                                >
                                    Elimina bozza
                                </DangerButton>
                            </div>
                        </li>
                        <li
                            v-if="versions.length === 0"
                            class="px-6 py-10 text-center text-sm text-gray-500"
                        >
                            Nessuna versione salvata.
                        </li>
                    </ul>

                    <div
                        v-if="versions.length > 1"
                        class="flex flex-wrap items-end gap-3 border-t px-6 py-4"
                    >
                        <div>
                            <InputLabel for="compare_from" value="Confronta" />
                            <select
                                id="compare_from"
                                v-model="compareFrom"
                                class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option :value="null">Seleziona</option>
                                <option
                                    v-for="version in versions"
                                    :key="version.id"
                                    :value="version.id"
                                >
                                    v{{ version.version_number }} —
                                    {{ version.kind_label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="compare_to" value="con" />
                            <select
                                id="compare_to"
                                v-model="compareTo"
                                class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option :value="null">Seleziona</option>
                                <option
                                    v-for="version in versions"
                                    :key="version.id"
                                    :value="version.id"
                                >
                                    v{{ version.version_number }} —
                                    {{ version.kind_label }}
                                </option>
                            </select>
                        </div>
                        <SecondaryButton
                            type="button"
                            :disabled="!compareFrom || !compareTo"
                            @click="runCompare"
                        >
                            Mostra differenze
                        </SecondaryButton>
                    </div>
                </div>
            </div>
        </div>

        <Modal :show="confirming !== null" @close="confirming = null">
            <form v-if="confirming" class="space-y-4 p-6" @submit.prevent="confirmDraft">
                <h3 class="text-lg font-semibold text-gray-900">Rendi vigente la bozza v{{ confirming.version_number }}</h3>
                <p class="text-sm text-gray-600">Da qui in poi spese e controlli si misurano su questa versione. Quella di prima resta nello storico.</p>
                <div>
                    <InputLabel for="confirm_kind" value="Che piano è" />
                    <select id="confirm_kind" v-model="confirmForm.kind" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                        <option v-for="(label, value) in kindOptions" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
                <div>
                    <InputLabel for="confirm_reason" :value="confirmForm.kind === 'variant' ? 'Motivo della variante (obbligatorio)' : 'Nota (facoltativa)'" />
                    <TextInput id="confirm_reason" v-model="confirmForm.reason" class="mt-1 block w-full" :required="confirmForm.kind === 'variant'" />
                    <InputError class="mt-1" :message="confirmForm.errors.reason" />
                </div>
                <div v-if="confirmDiff" class="max-h-64 overflow-y-auto rounded-md border border-gray-200 p-4"><PlanDiff :diff="confirmDiff" /></div>
                <p v-if="flashError" class="text-sm text-rose-700" role="alert">{{ flashError }}</p>
                <div class="flex flex-wrap gap-3">
                    <PrimaryButton :disabled="confirmForm.processing">Conferma</PrimaryButton>
                    <SecondaryButton type="button" @click="confirming = null">Annulla</SecondaryButton>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
