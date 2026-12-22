<script setup>
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    reports: { type: Array, required: true },
    reportable: { type: Array, required: true },
    templates: { type: Array, required: true },
    kindOptions: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatAmount = (value) =>
    new Intl.NumberFormat('it-IT', {
        style: 'currency',
        currency: 'EUR',
    }).format(value || 0);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

// Tutte selezionate per default: il caso normale è rendicontare tutto il
// rendicontabile, e deselezionare è più rapido che selezionare ottanta righe.
const selected = ref(props.reportable.map((row) => row.expense_id));

const allSelected = computed(
    () => selected.value.length === props.reportable.length,
);

const toggleAll = () => {
    selected.value = allSelected.value
        ? []
        : props.reportable.map((row) => row.expense_id);
};

const selectedTotal = computed(() =>
    props.reportable
        .filter((row) => selected.value.includes(row.expense_id))
        .reduce((sum, row) => sum + row.remaining, 0),
);

const unpaidSelected = computed(() =>
    props.reportable.filter(
        (row) => selected.value.includes(row.expense_id) && !row.is_fully_paid,
    ),
);

const form = useForm({
    kind: 'interim',
    reference_date: new Date().toISOString().slice(0, 10),
    grant_report_template_id: '',
    expense_ids: [],
});

const submit = () => {
    form.expense_ids = selected.value;
    form.post(route('grant-applications.reports.store', props.application.id));
};
</script>

<template>
    <Head title="Rendicontazione" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Rendicontazione · {{ application.client_name }}
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ application.code || `Pratica #${application.id}` }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ application.program_name }}
                        <span v-if="application.cup">
                            · CUP {{ application.cup }}</span
                        >
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link
                        :href="
                            route(
                                'grant-applications.expenses.index',
                                application.id,
                            )
                        "
                    >
                        <SecondaryButton>Spese e bussola</SecondaryButton>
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

                <div
                    class="rounded-lg border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900"
                >
                    La compilazione dei moduli sul portale dell'ente resta
                    manuale. Qui si preparano i <strong>dati</strong> e i
                    <strong>file</strong> nel formato richiesto: quadro spese
                    per capitolo, elenco pagamenti, allegati nominati secondo
                    la convenzione del bando.
                </div>

                <!-- SAL esistenti -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            SAL e rendicontazioni
                        </h3>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="report in reports"
                            :key="report.id"
                            class="flex flex-wrap items-start justify-between gap-3 px-6 py-4"
                        >
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <Link
                                        :href="
                                            route(
                                                'grant-applications.reports.show',
                                                [application.id, report.id],
                                            )
                                        "
                                        class="font-medium text-indigo-600 hover:underline"
                                    >
                                        {{ report.kind_label }}
                                    </Link>
                                    <span
                                        class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                        :class="
                                            report.is_frozen
                                                ? 'bg-indigo-50 text-indigo-700 ring-indigo-200'
                                                : report.status === 'generato'
                                                  ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                                  : 'bg-gray-100 text-gray-600 ring-gray-200'
                                        "
                                    >
                                        {{ report.status_label }}
                                    </span>
                                </div>
                                <p class="mt-1 text-sm text-gray-700">
                                    {{ formatAmount(report.reported_amount) }}
                                    su {{ report.expense_count }} fatture ·
                                    riferimento
                                    {{ formatDate(report.reference_date) }}
                                </p>
                                <p
                                    v-if="report.submitted_at"
                                    class="text-xs text-gray-500"
                                >
                                    Inviato il
                                    {{ formatDate(report.submitted_at) }}
                                </p>
                            </div>

                            <div
                                v-if="report.files.length"
                                class="flex flex-wrap gap-2"
                            >
                                <a
                                    v-for="file in report.files"
                                    :key="file.index"
                                    :href="
                                        route(
                                            'grant-applications.reports.download',
                                            [
                                                application.id,
                                                report.id,
                                                file.index,
                                            ],
                                        )
                                    "
                                    class="rounded-md bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50"
                                >
                                    {{ file.label }}
                                </a>
                            </div>
                        </li>

                        <li
                            v-if="reports.length === 0"
                            class="px-6 py-8 text-center text-sm text-gray-500"
                        >
                            Nessun SAL preparato.
                        </li>
                    </ul>
                </div>

                <!-- Nuovo SAL -->
                <div
                    v-if="can.manage"
                    class="space-y-4 rounded-lg bg-white p-6 shadow-sm"
                >
                    <h3 class="text-base font-semibold text-gray-800">
                        Prepara un SAL
                    </h3>

                    <div
                        v-if="reportable.length === 0"
                        class="rounded-md bg-gray-50 p-4 text-sm text-gray-600"
                    >
                        Nessuna spesa rendicontabile. Servono spese
                        <strong>confermate</strong>, con il capitolo assegnato e
                        non già rendicontate per intero.
                    </div>

                    <template v-else>
                        <!--
                            I problemi si mostrano PRIMA del pulsante:
                            scoprirli dopo l'invio significa una comunicazione
                            di rettifica all'ente.
                        -->
                        <div
                            v-if="unpaidSelected.length"
                            class="rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            <strong
                                >{{ unpaidSelected.length }} fatture
                                selezionate non risultano saldate.</strong
                            >
                            Una fattura non pagata l'ente la rifiuta. Registra
                            i pagamenti o deselezionala.
                            <ul class="mt-2 list-inside list-disc text-xs">
                                <li
                                    v-for="row in unpaidSelected"
                                    :key="row.expense_id"
                                >
                                    {{ row.invoice_number || '(senza numero)' }}
                                    — {{ row.supplier_name || 'fornitore non indicato' }}
                                </li>
                            </ul>
                        </div>

                        <form class="space-y-4" @submit.prevent="submit">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <InputLabel for="kind" value="Tipo" />
                                    <select
                                        id="kind"
                                        v-model="form.kind"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                    >
                                        <option
                                            v-for="(
                                                label, value
                                            ) in kindOptions"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                </div>
                                <div>
                                    <InputLabel
                                        for="reference_date"
                                        value="Data di riferimento"
                                    />
                                    <TextInput
                                        id="reference_date"
                                        v-model="form.reference_date"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        class="mt-1 block w-full"
                                    />
                                    <InputError class="mt-2" :message="form.errors.reference_date" />
                                </div>
                                <div>
                                    <InputLabel
                                        for="template"
                                        value="Modello di export"
                                    />
                                    <select
                                        id="template"
                                        v-model="form.grant_report_template_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                    >
                                        <option value="">
                                            Convenzione predefinita
                                        </option>
                                        <option
                                            v-for="template in templates"
                                            :key="template.id"
                                            :value="template.id"
                                        >
                                            {{ template.name }}
                                            <template
                                                v-if="template.is_generic"
                                            >
                                                (generico)
                                            </template>
                                        </option>
                                    </select>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table
                                    class="min-w-full divide-y divide-gray-200 text-sm"
                                >
                                    <thead
                                        class="bg-gray-50 text-xs uppercase text-gray-500"
                                    >
                                        <tr>
                                            <th class="px-3 py-2 text-left">
                                                <label
                                                    class="flex items-center gap-2"
                                                >
                                                    <Checkbox
                                                        :checked="allSelected"
                                                        @update:checked="
                                                            toggleAll
                                                        "
                                                    />
                                                    Tutte
                                                </label>
                                            </th>
                                            <th class="px-3 py-2 text-left">
                                                Capitolo
                                            </th>
                                            <th class="px-3 py-2 text-left">
                                                Fornitore
                                            </th>
                                            <th class="px-3 py-2 text-left">
                                                Fattura
                                            </th>
                                            <th class="px-3 py-2 text-right">
                                                Ammissibile
                                            </th>
                                            <th class="px-3 py-2 text-right">
                                                Già rendicontato
                                            </th>
                                            <th class="px-3 py-2 text-right">
                                                Residuo
                                            </th>
                                            <th class="px-3 py-2 text-left">
                                                Pagata
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <tr
                                            v-for="row in reportable"
                                            :key="row.expense_id"
                                        >
                                            <td class="px-3 py-2">
                                                <Checkbox
                                                    v-model:checked="selected"
                                                    :value="row.expense_id"
                                                />
                                            </td>
                                            <td class="px-3 py-2">
                                                <span class="font-mono text-xs">{{
                                                    row.category_code || '—'
                                                }}</span>
                                                <p class="text-xs text-gray-500">
                                                    {{ row.category_name }}
                                                </p>
                                            </td>
                                            <td class="px-3 py-2">
                                                {{ row.supplier_name || '—' }}
                                            </td>
                                            <td class="px-3 py-2">
                                                {{
                                                    row.invoice_number ||
                                                    '(senza numero)'
                                                }}
                                                <p
                                                    class="text-xs text-gray-500"
                                                >
                                                    {{
                                                        formatDate(
                                                            row.invoice_date,
                                                        )
                                                    }}
                                                </p>
                                            </td>
                                            <td class="px-3 py-2 text-right">
                                                {{
                                                    formatAmount(
                                                        row.reportable_amount,
                                                    )
                                                }}
                                            </td>
                                            <td
                                                class="px-3 py-2 text-right text-gray-500"
                                            >
                                                {{
                                                    formatAmount(
                                                        row.already_reported,
                                                    )
                                                }}
                                            </td>
                                            <td
                                                class="px-3 py-2 text-right font-medium"
                                            >
                                                {{
                                                    formatAmount(row.remaining)
                                                }}
                                            </td>
                                            <td class="px-3 py-2">
                                                <span
                                                    v-if="row.is_fully_paid"
                                                    class="text-xs text-emerald-700"
                                                    >sì</span
                                                >
                                                <span
                                                    v-else
                                                    class="text-xs font-medium text-amber-800"
                                                    >no</span
                                                >
                                            </td>
                                        </tr>
                                    </tbody>
                                    <tfoot class="bg-gray-50 font-semibold">
                                        <tr>
                                            <td colspan="6" class="px-3 py-2">
                                                Selezionate
                                                {{ selected.length }} su
                                                {{ reportable.length }}
                                            </td>
                                            <td
                                                colspan="2"
                                                class="px-3 py-2 text-right"
                                            >
                                                {{
                                                    formatAmount(selectedTotal)
                                                }}
                                            </td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <PrimaryButton
                                :disabled="
                                    form.processing || selected.length === 0
                                "
                            >
                                Prepara la bozza
                            </PrimaryButton>
                        </form>
                    </template>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
