<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import DangerButton from '@/Components/DangerButton.vue';
import DriveCopyStatus from '@/Components/DriveCopyStatus.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    expenses: { type: Array, required: true },
    compass: { type: Object, required: true },
    aiService: { type: String, default: '' },
    filters: { type: Object, required: true },
    statusOptions: { type: Object, required: true },
    categories: { type: Array, required: true },
    suppliers: { type: Array, required: true },
    planItems: { type: Array, required: true },
    paymentMethods: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
// Riuscito, ma con qualcosa da controllare: una fattura letta dal PDF.
const flashWarning = computed(() => page.props.flash?.warning || '');

const formatAmount = (value) =>
    new Intl.NumberFormat('it-IT', {
        style: 'currency',
        currency: 'EUR',
    }).format(value || 0);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

// --- Import fattura elettronica ---
const importForm = useForm({ file: null });

const submitImport = () => {
    importForm.post(
        route('grant-applications.expenses.import', props.application.id),
        {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => importForm.reset(),
        },
    );
};

// --- Spesa a mano ---
const showManualForm = ref(false);

const manualForm = useForm({
    supplier_id: '',
    grant_expense_category_id: '',
    investment_plan_item_id: '',
    invoice_number: '',
    invoice_date: '',
    taxable_amount: '',
    vat_amount: '',
    total_amount: '',
    due_date: '',
    cup: '',
    cig: '',
    notes: '',
});

const submitManual = () => {
    manualForm.post(
        route('grant-applications.expenses.store', props.application.id),
        {
            preserveScroll: true,
            onSuccess: () => {
                manualForm.reset();
                showManualForm.value = false;
            },
        },
    );
};

// --- Classificazione e conferma ---
const editing = ref(null);

const editForm = useForm({
    grant_expense_category_id: '',
    investment_plan_item_id: '',
    eligible_amount: '',
    eligible_amount_note: '',
    due_date: '',
    cup: '',
    cig: '',
    notes: '',
});

const startEdit = (expense) => {
    editing.value = expense.id;
    editForm.grant_expense_category_id = expense.grant_expense_category_id ?? '';
    editForm.investment_plan_item_id = expense.investment_plan_item_id ?? '';
    editForm.eligible_amount = expense.eligible_amount ?? '';
    editForm.eligible_amount_note = expense.eligible_amount_note ?? '';
    editForm.due_date = expense.due_date ?? '';
    editForm.cup = expense.cup ?? '';
    editForm.cig = expense.cig ?? '';
    editForm.notes = expense.notes ?? '';
};

const submitEdit = (expenseId) => {
    editForm.put(
        route('grant-applications.expenses.update', [
            props.application.id,
            expenseId,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                editing.value = null;
            },
        },
    );
};

const confirmExpense = (expenseId) => {
    router.post(
        route('grant-applications.expenses.confirm', [
            props.application.id,
            expenseId,
        ]),
        {},
        { preserveScroll: true },
    );
};

const acceptSuggestion = (expenseId) => {
    router.post(
        route('grant-applications.expenses.accept-suggestion', [
            props.application.id,
            expenseId,
        ]),
        {},
        { preserveScroll: true },
    );
};

const refreshSuggestions = () => {
    router.post(
        route('grant-applications.expenses.suggestions', props.application.id),
        {},
        { preserveScroll: true },
    );
};

// --- CUP e CIG: avvisare il cliente è una scelta, mai automatica ---
const notifying = ref(null);
const noticeForm = useForm({ notice: 'platform' });

const submitNotice = (expenseId) =>
    noticeForm.post(route('grant-applications.expenses.notify-codes', [props.application.id, expenseId]), {
        preserveScroll: true,
        onSuccess: () => (notifying.value = null),
    });

// --- Scarto ---
const discarding = ref(null);
const discardReason = ref('');

const submitDiscard = (expenseId) => {
    router.post(
        route('grant-applications.expenses.discard', [
            props.application.id,
            expenseId,
        ]),
        { reason: discardReason.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                discarding.value = null;
                discardReason.value = '';
            },
        },
    );
};

// --- Pagamenti ---
const payingFor = ref(null);

const paymentForm = useForm({
    paid_at: '',
    amount: '',
    method: 'bonifico',
    bank_reference: '',
    has_grant_reference: false,
    notes: '',
});

const submitPayment = (expenseId) => {
    paymentForm.post(
        route('grant-applications.expenses.payments.store', [
            props.application.id,
            expenseId,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                paymentForm.reset();
                payingFor.value = null;
            },
        },
    );
};

const status = ref(props.filters.status || '');

const applyFilter = () => {
    router.get(
        route('grant-applications.expenses.index', props.application.id),
        { status: status.value || undefined },
        { preserveState: true, replace: true },
    );
};
</script>

<template>
    <Head title="Spese e bussola" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Spese e bussola · {{ application.client_name }}
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ application.code || `Pratica #${application.id}` }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ application.program_name }} ·
                        {{ application.status_label }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link
                        :href="
                            route(
                                'grant-applications.plan.index',
                                application.id,
                            )
                        "
                    >
                        <SecondaryButton>Piano investimenti</SecondaryButton>
                    </Link>
                    <Link
                        :href="route('grant-applications.show', application.id)"
                    >
                        <SecondaryButton>Torna alla pratica</SecondaryButton>
                    </Link>
                </div>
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
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    {{ flashError }}
                </div>
                <!--
                    Riuscito, ma da controllare.

                    Ambra e non verde: una fattura letta dal PDF con l'AI e'
                    una bozza, e un messaggio verde insegna a non leggerlo.
                -->
                <div
                    v-if="flashWarning"
                    class="rounded-md bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900 ring-1 ring-amber-300"
                >
                    {{ flashWarning }}
                </div>

                <!-- ============ BUSSOLA ============ -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Dove siamo
                    </h3>

                    <div
                        v-if="!compass.has_plan"
                        class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                    >
                        Nessun piano investimenti vigente: senza il piano la
                        bussola non ha un riferimento su cui misurare
                        l'avanzamento.
                        <Link
                            :href="
                                route(
                                    'grant-applications.plan.index',
                                    application.id,
                                )
                            "
                            class="font-medium underline"
                            >Compila il piano</Link
                        >.
                    </div>

                    <dl
                        v-else
                        class="mt-4 grid grid-cols-2 gap-4 text-sm lg:grid-cols-5"
                    >
                        <div>
                            <dt class="text-gray-500">Previsto</dt>
                            <dd class="text-lg font-semibold text-gray-800">
                                {{ formatAmount(compass.totals.planned) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Confermato</dt>
                            <dd class="text-lg font-semibold text-emerald-700">
                                {{ formatAmount(compass.totals.confirmed) }}
                                <span
                                    v-if="
                                        compass.totals.progress_percent !== null
                                    "
                                    class="text-sm font-normal text-gray-500"
                                >
                                    ({{ compass.totals.progress_percent }}%)
                                </span>
                            </dd>
                        </div>
                        <!--
                            «In verifica» si mostra a parte: sapere che ci sono
                            cambia la lettura. «Siamo al 60%» e «siamo al 60%
                            più un 15% in verifica» portano a decisioni diverse.
                        -->
                        <div>
                            <dt class="text-gray-500">In verifica</dt>
                            <dd class="text-lg font-semibold text-sky-700">
                                {{ formatAmount(compass.totals.pending) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Fatture attese</dt>
                            <dd class="text-lg font-semibold text-gray-700">
                                {{ formatAmount(compass.totals.expected) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Ancora da spendere</dt>
                            <dd class="text-lg font-semibold text-gray-800">
                                {{ formatAmount(compass.totals.remaining) }}
                            </dd>
                        </div>
                    </dl>

                    <p
                        v-if="compass.totals.unclassified > 0"
                        class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900"
                    >
                        {{ formatAmount(compass.totals.unclassified) }} di spese
                        non hanno ancora un capitolo assegnato: non entrano in
                        nessuno dei numeri qui sopra.
                    </p>

                    <p
                        v-if="compass.totals.differs_from_application"
                        class="mt-2 text-xs text-gray-500"
                    >
                        L'importo dichiarato sulla pratica
                        ({{ formatAmount(compass.totals.application_reference) }})
                        non coincide con la somma del piano: verifica quale dei
                        due è corretto.
                    </p>
                </div>

                <!-- Regole del bando -->
                <div
                    v-if="compass.rules.length"
                    class="rounded-lg bg-white p-6 shadow-sm"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-base font-semibold text-gray-800">
                            Regole del bando
                        </h3>
                        <p class="text-xs text-gray-500">
                            Verificate sul totale proiettato: al 30%
                            dell'investimento ogni quota minima risulterebbe
                            violata a torto.
                        </p>
                    </div>

                    <ul class="mt-4 space-y-2">
                        <li
                            v-for="rule in compass.rules"
                            :key="rule.rule_id"
                            class="rounded-md border p-3 text-sm"
                            :class="
                                rule.satisfied
                                    ? 'border-emerald-200 bg-emerald-50'
                                    : 'border-amber-200 bg-amber-50'
                            "
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                    :class="rule.severity_classes"
                                >
                                    {{ rule.severity_label }}
                                </span>
                                <span class="text-xs text-gray-500">{{
                                    rule.type_label
                                }}</span>
                                <span
                                    v-if="rule.satisfied"
                                    class="text-xs font-medium text-emerald-700"
                                    >rispettata</span
                                >
                                <span
                                    v-else
                                    class="text-xs font-medium text-amber-800"
                                    >non rispettata</span
                                >
                                <span
                                    v-if="rule.validation_state !== 'validata'"
                                    class="inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900"
                                    :title="rule.validation_notice"
                                >
                                    Regola da validare
                                </span>
                            </div>
                            <p class="mt-2 text-gray-800">{{ rule.message }}</p>
                            <!--
                                Il numero accanto al messaggio: «mancano circa
                                4.200 €» dice cosa fare, «sotto soglia» no.
                            -->
                            <p
                                v-if="rule.detail"
                                class="mt-1 text-xs font-medium text-gray-700"
                            >
                                {{ rule.detail }}
                            </p>
                            <p
                                v-if="rule.not_evaluated"
                                class="mt-1 text-xs text-gray-500"
                            >
                                La regola non è stata verificata: controlla la
                                sua configurazione nel catalogo.
                            </p>
                        </li>
                    </ul>
                </div>

                <!-- Capitoli -->
                <div
                    v-if="compass.categories.length"
                    class="overflow-hidden rounded-lg bg-white shadow-sm"
                >
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Avanzamento per capitolo
                        </h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Capitolo</th>
                                    <th class="px-4 py-2 text-right">Previsto</th>
                                    <th class="px-4 py-2 text-right">
                                        Confermato
                                    </th>
                                    <th class="px-4 py-2 text-right">
                                        In verifica
                                    </th>
                                    <th class="px-4 py-2 text-right">Residuo</th>
                                    <th class="px-4 py-2 text-left">
                                        Avanzamento
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="category in compass.categories"
                                    :key="category.id"
                                >
                                    <td class="px-4 py-2">
                                        <span class="font-mono text-xs">{{
                                            category.code
                                        }}</span>
                                        <p class="text-xs text-gray-500">
                                            {{ category.name }}
                                        </p>
                                        <p
                                            v-if="!category.is_active"
                                            class="text-xs text-gray-400"
                                        >
                                            capitolo disattivato nel catalogo
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(category.planned) }}
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right font-medium text-emerald-700"
                                    >
                                        {{ formatAmount(category.confirmed) }}
                                    </td>
                                    <td class="px-4 py-2 text-right text-sky-700">
                                        {{ formatAmount(category.pending) }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(category.remaining) }}
                                    </td>
                                    <td class="px-4 py-2">
                                        <div
                                            v-if="
                                                category.progress_percent !==
                                                null
                                            "
                                        >
                                            <div
                                                class="h-2 w-32 overflow-hidden rounded-full bg-gray-200"
                                            >
                                                <div
                                                    class="h-2 rounded-full bg-emerald-500"
                                                    :style="{
                                                        width:
                                                            category.progress_percent +
                                                            '%',
                                                    }"
                                                ></div>
                                            </div>
                                            <span class="text-xs text-gray-500"
                                                >{{
                                                    category.progress_percent
                                                }}%</span
                                            >
                                        </div>
                                        <span
                                            v-else
                                            class="text-xs text-gray-400"
                                            >non previsto in piano</span
                                        >
                                        <p
                                            v-if="category.over_category_max"
                                            class="mt-1 text-xs font-medium text-rose-700"
                                        >
                                            oltre il massimo del capitolo
                                            ({{ formatAmount(category.limit_max) }})
                                        </p>
                                        <p
                                            v-else-if="category.plan_over_max"
                                            class="mt-1 text-xs text-amber-800"
                                        >
                                            il piano supera il massimo del capitolo
                                            ({{ formatAmount(category.limit_max) }})
                                        </p>
                                        <p
                                            v-if="category.plan_below_min"
                                            class="mt-1 text-xs text-amber-800"
                                        >
                                            sotto il minimo del capitolo
                                            ({{ formatAmount(category.limit_min) }})
                                        </p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Fatture attese per voce di piano -->
                <div
                    v-if="compass.plan_items.length"
                    class="overflow-hidden rounded-lg bg-white shadow-sm"
                >
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Avanzamento per voce di piano
                        </h3>
                        <p class="mt-1 text-sm text-gray-500">
                            Un preventivo da 70.000 € con una fattura da 20.000
                            € non è una voce conclusa: ne mancano 50.000.
                        </p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Voce</th>
                                    <th class="px-4 py-2 text-right">Previsto</th>
                                    <th class="px-4 py-2 text-right">
                                        Fatturato
                                    </th>
                                    <th class="px-4 py-2 text-right">
                                        Atteso
                                    </th>
                                    <th class="px-4 py-2 text-left">Fornitore</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="item in compass.plan_items"
                                    :key="item.id"
                                >
                                    <td class="px-4 py-2">
                                        <span class="font-mono text-xs">{{
                                            item.category_code
                                        }}</span>
                                        <p class="text-xs text-gray-500">
                                            {{ item.category_name }}
                                        </p>
                                        <p>{{ item.description }}</p>
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(item.planned_amount) }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(item.invoiced_amount) }}
                                        <p class="text-xs text-gray-500">
                                            {{ item.invoice_count }} fatture
                                        </p>
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right font-medium"
                                        :class="
                                            item.remaining_amount > 0
                                                ? 'text-amber-800'
                                                : 'text-gray-400'
                                        "
                                    >
                                        {{
                                            formatAmount(item.remaining_amount)
                                        }}
                                        <p
                                            v-if="
                                                item.expected_invoice_date &&
                                                item.remaining_amount > 0
                                            "
                                            class="text-xs font-normal text-gray-500"
                                        >
                                            attesa
                                            {{
                                                formatDate(
                                                    item.expected_invoice_date,
                                                )
                                            }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-xs">
                                        <span class="text-gray-700">{{
                                            item.planned_supplier_name || '—'
                                        }}</span>
                                        <!--
                                            Avviso informativo, non blocco: il
                                            criterio di rendicontazione è il
                                            capitolo, il fornitore è
                                            un'informazione di controllo.
                                        -->
                                        <p
                                            v-if="
                                                item.different_suppliers.length
                                            "
                                            class="mt-1 text-amber-800"
                                        >
                                            Fatturato anche da
                                            {{
                                                item.different_suppliers.join(
                                                    ', ',
                                                )
                                            }}: verifica se serve una variante.
                                        </p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Pagamenti mancanti -->
                <div
                    v-if="
                        compass.payments.unpaid.length ||
                        compass.payments.without_grant_reference.length
                    "
                    class="rounded-lg border border-amber-200 bg-amber-50 p-6"
                >
                    <h3 class="text-base font-semibold text-amber-900">
                        Pagamenti da sistemare
                    </h3>
                    <p class="mt-1 text-sm text-amber-800">
                        Una fattura non pagata non si rendiconta, e scoprirlo in
                        sede di SAL significa rifare il lavoro.
                    </p>

                    <ul
                        v-if="compass.payments.unpaid.length"
                        class="mt-3 space-y-1 text-sm text-amber-900"
                    >
                        <li
                            v-for="row in compass.payments.unpaid"
                            :key="row.expense_id"
                        >
                            Fattura {{ row.invoice_number || '(senza numero)' }}
                            <span v-if="row.supplier_name"
                                >di {{ row.supplier_name }}</span
                            >: pagati
                            {{ formatAmount(row.paid_amount) }} su
                            {{ formatAmount(row.total_amount) }} — mancano
                            {{ formatAmount(row.missing_amount) }}.
                        </li>
                    </ul>

                    <ul
                        v-if="compass.payments.without_grant_reference.length"
                        class="mt-3 space-y-1 text-sm text-amber-900"
                    >
                        <li
                            v-for="row in compass.payments
                                .without_grant_reference"
                            :key="`ref-${row.expense_id}`"
                        >
                            Fattura {{ row.invoice_number || '(senza numero)' }}:
                            {{ row.count }} pagamenti senza il riferimento al
                            bando in causale. Verifica se questo bando lo
                            richiede.
                        </li>
                    </ul>
                </div>

                <!-- ============ CARICAMENTO ============ -->
                <div
                    v-if="can.manage"
                    class="grid grid-cols-1 gap-6 lg:grid-cols-2"
                >
                    <div class="space-y-3 rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">
                            Importa una fattura elettronica
                        </h3>
                        <p class="text-sm text-gray-500">
                            XML o P7M: i dati si leggono dal file, senza inviare
                            niente a servizi esterni. Un PDF viene letto da un
                            servizio AI ({{ aiService }}), solo se il cliente ha
                            dato il consenso: se hai l'XML, usa quello.
                        </p>
                        <form class="space-y-3" @submit.prevent="submitImport">
                            <input
                                type="file"
                                class="block w-full text-sm"
                                @input="
                                    importForm.file = $event.target.files[0]
                                "
                            />
                            <InputError :message="importForm.errors.file" />
                            <PrimaryButton :disabled="importForm.processing">
                                Importa
                            </PrimaryButton>
                        </form>
                    </div>

                    <div class="space-y-3 rounded-lg bg-white p-6 shadow-sm">
                        <div class="flex items-center justify-between">
                            <h3 class="text-base font-semibold text-gray-800">
                                Registra una spesa a mano
                            </h3>
                            <SecondaryButton
                                type="button"
                                @click="showManualForm = !showManualForm"
                            >
                                {{ showManualForm ? 'Chiudi' : 'Apri' }}
                            </SecondaryButton>
                        </div>

                        <form
                            v-if="showManualForm"
                            class="grid grid-cols-1 gap-3 sm:grid-cols-2"
                            @submit.prevent="submitManual"
                        >
                            <div>
                                <InputLabel
                                    for="m_supplier"
                                    value="Fornitore"
                                />
                                <select
                                    id="m_supplier"
                                    v-model="manualForm.supplier_id"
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
                            <div>
                                <InputLabel
                                    for="m_number"
                                    value="Numero fattura"
                                />
                                <TextInput
                                    id="m_number"
                                    v-model="manualForm.invoice_number"
                                    class="mt-1 block w-full"
                                />
                            </div>
                            <div>
                                <InputLabel for="m_date" value="Data fattura" />
                                <TextInput
                                    id="m_date"
                                    v-model="manualForm.invoice_date"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    :message="manualForm.errors.invoice_date"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="m_taxable"
                                    value="Imponibile"
                                />
                                <MoneyInput
                                    id="m_taxable"
                                    v-model="manualForm.taxable_amount"
                                    :error="manualForm.errors.taxable_amount"
                                />
                            </div>
                            <div>
                                <InputLabel for="m_vat" value="IVA" />
                                <MoneyInput
                                    id="m_vat"
                                    v-model="manualForm.vat_amount"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="m_total"
                                    value="Totale documento"
                                />
                                <MoneyInput
                                    id="m_total"
                                    v-model="manualForm.total_amount"
                                />
                            </div>
                            <div>
                                <InputLabel for="m_due" value="Scadenza del pagamento" />
                                <TextInput
                                    id="m_due"
                                    v-model="manualForm.due_date"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="manualForm.errors.due_date" />
                            </div>
                            <div>
                                <InputLabel for="m_cup" value="CUP scritto in fattura" />
                                <TextInput id="m_cup" v-model="manualForm.cup" class="mt-1 block w-full" />
                            </div>
                            <div>
                                <InputLabel for="m_cig" value="CIG scritto in fattura" />
                                <TextInput id="m_cig" v-model="manualForm.cig" class="mt-1 block w-full" />
                            </div>
                            <div class="sm:col-span-2">
                                <PrimaryButton
                                    :disabled="manualForm.processing"
                                >
                                    Registra
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- ============ ELENCO SPESE ============ -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div
                        class="flex flex-wrap items-end justify-between gap-3 border-b px-6 py-4"
                    >
                        <h3 class="text-base font-semibold text-gray-800">
                            Spese ({{ expenses.length }})
                        </h3>
                        <div class="flex flex-wrap items-end gap-3">
                            <div>
                                <label
                                    for="status"
                                    class="block text-xs text-gray-500"
                                    >Stato</label
                                >
                                <select
                                    id="status"
                                    v-model="status"
                                    class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                                    @change="applyFilter"
                                >
                                    <option value="">Tutti</option>
                                    <option
                                        v-for="(label, value) in statusOptions"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <SecondaryButton
                                v-if="can.manage"
                                type="button"
                                @click="refreshSuggestions"
                            >
                                Ricalcola suggerimenti
                            </SecondaryButton>
                        </div>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="expense in expenses"
                            :key="expense.id"
                            class="px-6 py-4"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-3"
                            >
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span class="font-medium text-gray-800">
                                            {{
                                                expense.supplier_name ||
                                                'Fornitore non indicato'
                                            }}
                                        </span>
                                        <span class="text-sm text-gray-600">
                                            fatt.
                                            {{
                                                expense.invoice_number ||
                                                '(senza numero)'
                                            }}
                                            del
                                            {{
                                                formatDate(
                                                    expense.invoice_date,
                                                )
                                            }}
                                        </span>
                                        <span
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                            :class="expense.status_classes"
                                        >
                                            {{ expense.status_label }}
                                        </span>
                                        <!--
                                            Letta dal PDF con l'AI.

                                            In elenco, senza questo segno, una
                                            bozza estratta da un modello
                                            sarebbe indistinguibile da una
                                            fattura elettronica letta in modo
                                            esatto — e un numero plausibile
                                            non si nota.
                                        -->
                                        <span
                                            v-if="expense.source === 'ai_pdf'"
                                            class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-900 ring-1 ring-amber-300"
                                            title="Importi estratti da un PDF: controllali sul documento prima di confermare."
                                        >
                                            da PDF, da controllare
                                        </span>
                                    </div>

                                    <p class="mt-1 text-sm text-gray-700">
                                        Imponibile
                                        {{
                                            formatAmount(expense.taxable_amount)
                                        }}
                                        · totale
                                        {{ formatAmount(expense.total_amount) }}
                                        <span
                                            v-if="
                                                expense.eligible_amount !== null
                                            "
                                            class="font-medium"
                                        >
                                            · ammissibile
                                            {{
                                                formatAmount(
                                                    expense.eligible_amount,
                                                )
                                            }}
                                        </span>
                                    </p>

                                    <p
                                        v-if="expense.due_date || expense.cup || expense.cig"
                                        class="mt-1 text-xs text-gray-700"
                                    >
                                        {{
                                            [
                                                expense.due_date && `Da pagare entro il ${formatDate(expense.due_date)}`,
                                                expense.cup && `CUP ${expense.cup}`,
                                                expense.cig && `CIG ${expense.cig}`,
                                            ]
                                                .filter(Boolean)
                                                .join(', ')
                                        }}
                                    </p>

                                    <div
                                        v-if="expense.code_problems.length"
                                        class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900"
                                    >
                                        <p v-for="problem in expense.code_problems" :key="problem">{{ problem }}</p>
                                        <p v-if="expense.codes_notified_at" class="mt-1 text-xs">
                                            Cliente avvisato il {{ formatDate(expense.codes_notified_at) }}.
                                        </p>
                                        <template v-if="can.manage && expense.can_notify_codes">
                                            <SecondaryButton
                                                v-if="notifying !== expense.id"
                                                class="mt-2"
                                                type="button"
                                                @click="notifying = expense.id"
                                            >
                                                Avvisa il cliente
                                            </SecondaryButton>
                                            <form v-else class="mt-2 space-y-2" @submit.prevent="submitNotice(expense.id)">
                                                <label class="flex items-center gap-2">
                                                    <input v-model="noticeForm.notice" type="radio" value="platform" class="border-gray-300 text-growth-700" />
                                                    Solo in piattaforma
                                                </label>
                                                <label class="flex items-center gap-2">
                                                    <input v-model="noticeForm.notice" type="radio" value="platform_email" class="border-gray-300 text-growth-700" />
                                                    In piattaforma e nel prossimo riepilogo email
                                                </label>
                                                <div class="flex flex-wrap gap-2">
                                                    <PrimaryButton :disabled="noticeForm.processing">Invia</PrimaryButton>
                                                    <SecondaryButton type="button" @click="notifying = null">Annulla</SecondaryButton>
                                                </div>
                                            </form>
                                        </template>
                                    </div>

                                    <p class="mt-1 text-xs">
                                        <span
                                            v-if="expense.category_code"
                                            class="text-gray-700"
                                        >
                                            Capitolo
                                            <span class="font-mono">{{
                                                expense.category_code
                                            }}</span>
                                            — {{ expense.category_name }}
                                        </span>
                                        <span
                                            v-else
                                            class="font-medium text-amber-800"
                                        >
                                            Capitolo non assegnato
                                        </span>
                                        <span
                                            v-if="expense.plan_item_description"
                                            class="text-gray-500"
                                        >
                                            · voce di piano:
                                            {{ expense.plan_item_description }}
                                        </span>
                                    </p>

                                    <!--
                                        Il suggerimento è una proposta, con la
                                        sua motivazione e la confidenza:
                                        l'operatore deve poter decidere se
                                        fidarsi.
                                    -->
                                    <div
                                        v-if="
                                            expense.suggestion &&
                                            !expense.grant_expense_category_id
                                        "
                                        class="mt-2 rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-900"
                                    >
                                        Il sistema propone
                                        <span class="font-mono">{{
                                            expense.suggestion.category_code
                                        }}</span>
                                        — {{ expense.suggestion.category_name }}
                                        (confidenza
                                        {{
                                            Math.round(
                                                expense.suggestion.confidence *
                                                    100,
                                            )
                                        }}%).
                                        <span class="block"
                                            >{{
                                                expense.suggestion.reason
                                            }}</span
                                        >
                                        <PrimaryButton
                                            v-if="can.manage"
                                            class="mt-2"
                                            type="button"
                                            @click="acceptSuggestion(expense.id)"
                                        >
                                            Accetta il suggerimento
                                        </PrimaryButton>
                                    </div>

                                    <p
                                        v-if="expense.payments.length"
                                        class="mt-1 text-xs text-gray-600"
                                    >
                                        Pagato
                                        {{ formatAmount(expense.total_paid) }}
                                        <span v-if="expense.awaiting_verification > 0">
                                            (più
                                            {{ formatAmount(expense.awaiting_verification) }}
                                            da verificare)</span
                                        >
                                        <span
                                            v-if="!expense.is_fully_paid"
                                            class="font-medium text-amber-800"
                                            >— non saldata</span
                                        >
                                    </p>
                                    <p
                                        v-else
                                        class="mt-1 text-xs font-medium text-amber-800"
                                    >
                                        Nessun pagamento registrato
                                    </p>

                                    <DriveCopyStatus
                                        :copy="expense.drive_copy"
                                        :can-retry="can.manage"
                                        :retry-url="
                                            route(
                                                'grant-applications.expenses.drive-copy',
                                                [application.id, expense.id],
                                            )
                                        "
                                    />

                                    <p
                                        v-if="expense.discard_reason"
                                        class="mt-2 rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-800"
                                    >
                                        Scartata: {{ expense.discard_reason }}
                                    </p>

                                    <ul
                                        v-if="expense.blockers.length"
                                        class="mt-2 space-y-0.5 text-xs text-amber-800"
                                    >
                                        <li
                                            v-for="(
                                                blocker, i
                                            ) in expense.blockers"
                                            :key="i"
                                        >
                                            {{ blocker }}
                                        </li>
                                    </ul>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <a
                                        v-if="expense.has_file"
                                        :href="
                                            route(
                                                'grant-applications.expenses.download',
                                                [application.id, expense.id],
                                            )
                                        "
                                        class="rounded-md bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50"
                                    >
                                        Originale
                                    </a>
                                    <template v-if="can.manage">
                                        <SecondaryButton
                                            type="button"
                                            @click="startEdit(expense)"
                                        >
                                            Classifica
                                        </SecondaryButton>
                                        <PrimaryButton
                                            v-if="
                                                expense.status !==
                                                    'confermata' &&
                                                expense.status !==
                                                    'rendicontata' &&
                                                expense.blockers.length === 0
                                            "
                                            type="button"
                                            @click="confirmExpense(expense.id)"
                                        >
                                            Conferma
                                        </PrimaryButton>
                                        <SecondaryButton
                                            type="button"
                                            @click="payingFor = expense.id"
                                        >
                                            Pagamento
                                        </SecondaryButton>
                                        <DangerButton
                                            v-if="expense.status !== 'scartata'"
                                            type="button"
                                            @click="discarding = expense.id"
                                        >
                                            Scarta
                                        </DangerButton>
                                    </template>
                                </div>
                            </div>

                            <!-- Classificazione -->
                            <form
                                v-if="editing === expense.id"
                                class="mt-3 grid grid-cols-1 gap-3 rounded-md border border-gray-200 p-3 sm:grid-cols-2"
                                @submit.prevent="submitEdit(expense.id)"
                            >
                                <div>
                                    <InputLabel
                                        :for="`e_cat_${expense.id}`"
                                        value="Capitolo di spesa"
                                    />
                                    <select
                                        :id="`e_cat_${expense.id}`"
                                        v-model="
                                            editForm.grant_expense_category_id
                                        "
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option value="">Non assegnato</option>
                                        <option
                                            v-for="category in categories"
                                            :key="category.id"
                                            :value="category.id"
                                        >
                                            {{ category.code }} —
                                            {{ category.name }}
                                        </option>
                                    </select>
                                    <InputError
                                        :message="
                                            editForm.errors
                                                .grant_expense_category_id
                                        "
                                    />
                                </div>
                                <div>
                                    <InputLabel
                                        :for="`e_item_${expense.id}`"
                                        value="Voce di piano"
                                    />
                                    <select
                                        :id="`e_item_${expense.id}`"
                                        v-model="
                                            editForm.investment_plan_item_id
                                        "
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option value="">Nessuna</option>
                                        <option
                                            v-for="item in planItems"
                                            :key="item.id"
                                            :value="item.id"
                                        >
                                            {{ item.label }}
                                        </option>
                                    </select>
                                </div>
                                <div>
                                    <InputLabel
                                        :for="`e_elig_${expense.id}`"
                                        value="Importo ammissibile"
                                    />
                                    <MoneyInput
                                        :id="`e_elig_${expense.id}`"
                                        v-model="editForm.eligible_amount"
                                    />
                                    <p class="mt-1 text-xs text-gray-500">
                                        Lascia vuoto se coincide con
                                        l'imponibile.
                                    </p>
                                </div>
                                <div>
                                    <InputLabel
                                        :for="`e_note_${expense.id}`"
                                        value="Motivo della differenza"
                                    />
                                    <TextInput
                                        :id="`e_note_${expense.id}`"
                                        v-model="editForm.eligible_amount_note"
                                        class="mt-1 block w-full"
                                    />
                                    <p class="mt-1 text-xs text-gray-500">
                                        Obbligatorio se l'ammissibile differisce
                                        dall'imponibile: in rendicontazione va
                                        spiegato.
                                    </p>
                                </div>
                                <div class="grid gap-3 sm:col-span-2 sm:grid-cols-3">
                                    <div>
                                        <InputLabel :for="`e_due_${expense.id}`" value="Scadenza del pagamento" />
                                        <TextInput
                                            :id="`e_due_${expense.id}`"
                                            v-model="editForm.due_date"
                                            type="date"
                                            min="1900-01-01"
                                            max="9999-12-31"
                                            class="mt-1 block w-full"
                                        />
                                        <InputError :message="editForm.errors.due_date" />
                                    </div>
                                    <div>
                                        <InputLabel :for="`e_cup_${expense.id}`" value="CUP scritto in fattura" />
                                        <TextInput :id="`e_cup_${expense.id}`" v-model="editForm.cup" class="mt-1 block w-full" />
                                    </div>
                                    <div>
                                        <InputLabel :for="`e_cig_${expense.id}`" value="CIG scritto in fattura" />
                                        <TextInput :id="`e_cig_${expense.id}`" v-model="editForm.cig" class="mt-1 block w-full" />
                                    </div>
                                </div>
                                <div class="flex gap-2 sm:col-span-2">
                                    <PrimaryButton :disabled="editForm.processing">
                                        Salva
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="editing = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </form>

                            <!-- Pagamento -->
                            <form
                                v-if="payingFor === expense.id"
                                class="mt-3 grid grid-cols-1 gap-3 rounded-md border border-gray-200 p-3 sm:grid-cols-5"
                                @submit.prevent="submitPayment(expense.id)"
                            >
                                <div>
                                    <InputLabel
                                        :for="`p_date_${expense.id}`"
                                        value="Data"
                                    />
                                    <TextInput
                                        :id="`p_date_${expense.id}`"
                                        v-model="paymentForm.paid_at"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        class="mt-1 block w-full"
                                    />
                                    <InputError
                                        :message="paymentForm.errors.paid_at"
                                    />
                                </div>
                                <div>
                                    <InputLabel
                                        :for="`p_amount_${expense.id}`"
                                        value="Importo"
                                    />
                                    <MoneyInput
                                        :id="`p_amount_${expense.id}`"
                                        v-model="paymentForm.amount"
                                        :error="paymentForm.errors.amount"
                                    />
                                </div>
                                <div>
                                    <InputLabel
                                        :for="`p_method_${expense.id}`"
                                        value="Metodo"
                                    />
                                    <select
                                        :id="`p_method_${expense.id}`"
                                        v-model="paymentForm.method"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option
                                            v-for="(
                                                label, value
                                            ) in paymentMethods"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                </div>
                                <div>
                                    <InputLabel
                                        :for="`p_ref_${expense.id}`"
                                        value="Riferimento bonifico"
                                    />
                                    <TextInput
                                        :id="`p_ref_${expense.id}`"
                                        v-model="paymentForm.bank_reference"
                                        class="mt-1 block w-full"
                                    />
                                </div>
                                <div class="flex items-end">
                                    <label
                                        class="flex items-center gap-2 text-xs text-gray-700"
                                    >
                                        <Checkbox
                                            v-model:checked="
                                                paymentForm.has_grant_reference
                                            "
                                        />
                                        CUP in causale
                                    </label>
                                </div>
                                <div class="flex gap-2 sm:col-span-5">
                                    <PrimaryButton
                                        :disabled="paymentForm.processing"
                                    >
                                        Registra pagamento
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="payingFor = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </form>

                            <!-- Scarto -->
                            <div
                                v-if="discarding === expense.id"
                                class="mt-3 rounded-md border border-rose-200 bg-rose-50 p-3"
                            >
                                <InputLabel
                                    :for="`d_reason_${expense.id}`"
                                    value="Motivo dello scarto (serve in sede di controllo)"
                                />
                                <textarea
                                    :id="`d_reason_${expense.id}`"
                                    v-model="discardReason"
                                    rows="2"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    placeholder="Es. Spesa sostenuta prima della data di ammissibilità."
                                ></textarea>
                                <div class="mt-2 flex gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="submitDiscard(expense.id)"
                                    >
                                        Conferma scarto
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="discarding = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </div>
                        </li>

                        <li
                            v-if="expenses.length === 0"
                            class="px-6 py-10 text-center text-sm text-gray-500"
                        >
                            Nessuna spesa registrata.
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
