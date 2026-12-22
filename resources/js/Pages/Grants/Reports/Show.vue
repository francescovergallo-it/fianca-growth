<script setup>
import DangerButton from '@/Components/DangerButton.vue';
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
    report: { type: Object, required: true },
    summary: { type: Object, required: true },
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

const generate = () =>
    router.post(
        route('grant-applications.reports.generate', [
            props.application.id,
            props.report.id,
        ]),
        {},
        { preserveScroll: true },
    );

const showSubmitForm = ref(false);

const submitForm = useForm({
    submitted_at: new Date().toISOString().slice(0, 10),
    requested_amount: props.report.requested_amount ?? '',
    notes: props.report.notes ?? '',
});

const submitToAuthority = () =>
    submitForm.post(
        route('grant-applications.reports.submit', [
            props.application.id,
            props.report.id,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                showSubmitForm.value = false;
            },
        },
    );

const destroy = () =>
    router.delete(
        route('grant-applications.reports.destroy', [
            props.application.id,
            props.report.id,
        ]),
    );

// I problemi che l'ente rifiuterebbe: si mostrano prima di tutto il resto.
const hasBlockers = computed(
    () =>
        props.summary.unpaid.length > 0 ||
        props.summary.rule_violations.length > 0,
);
</script>

<template>
    <Head :title="report.kind_label" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        {{ application.client_name }} ·
                        {{ application.code }}
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ report.kind_label }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ report.status_label }} · riferimento
                        {{ formatDate(report.reference_date) }}
                    </p>
                </div>
                <Link
                    :href="
                        route(
                            'grant-applications.reports.index',
                            application.id,
                        )
                    "
                >
                    <SecondaryButton>Tutte le rendicontazioni</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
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

                <!-- Cosa non va: prima di tutto il resto -->
                <div
                    v-if="hasBlockers"
                    class="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4"
                >
                    <h3 class="text-sm font-semibold text-amber-900">
                        Da sistemare prima di inviare
                    </h3>

                    <div v-if="summary.unpaid.length">
                        <p class="text-sm text-amber-900">
                            {{ summary.unpaid.length }} fatture non risultano
                            saldate. Una fattura non pagata l'ente la rifiuta.
                        </p>
                        <ul
                            class="mt-1 list-inside list-disc text-xs text-amber-800"
                        >
                            <li
                                v-for="row in summary.unpaid"
                                :key="row.expense_id"
                            >
                                {{ row.invoice_number || '(senza numero)' }} —
                                {{ row.supplier_name || 'fornitore non indicato' }}:
                                mancano {{ formatAmount(row.missing) }}
                            </li>
                        </ul>
                    </div>

                    <div v-if="summary.rule_violations.length">
                        <p class="text-sm text-amber-900">
                            Regole del bando non rispettate:
                        </p>
                        <ul
                            class="mt-1 list-inside list-disc text-xs text-amber-800"
                        >
                            <li
                                v-for="rule in summary.rule_violations"
                                :key="rule.rule_id"
                            >
                                {{ rule.message }} {{ rule.detail }}
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Quadro -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Quadro riepilogativo
                    </h3>

                    <dl class="mt-4 grid grid-cols-2 gap-4 text-sm lg:grid-cols-4">
                        <div>
                            <dt class="text-gray-500">Rendicontato</dt>
                            <dd class="text-lg font-semibold text-gray-800">
                                {{ formatAmount(summary.total_reported) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Fatture</dt>
                            <dd class="text-lg font-semibold text-gray-800">
                                {{ summary.expense_count }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Pagamenti</dt>
                            <dd class="text-lg font-semibold text-gray-800">
                                {{ summary.payments_count }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Previsto in piano</dt>
                            <dd class="text-lg font-semibold text-gray-700">
                                {{ formatAmount(summary.planned_total) }}
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-5 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Capitolo</th>
                                    <th class="px-4 py-2 text-left">
                                        Descrizione
                                    </th>
                                    <th class="px-4 py-2 text-right">Fatture</th>
                                    <th class="px-4 py-2 text-right">
                                        Rendicontato
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="row in summary.by_category"
                                    :key="row.code"
                                >
                                    <td class="px-4 py-2 font-mono text-xs">
                                        {{ row.code }}
                                    </td>
                                    <td class="px-4 py-2">{{ row.name }}</td>
                                    <td class="px-4 py-2 text-right">
                                        {{ row.count }}
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right font-medium"
                                    >
                                        {{ formatAmount(row.reported) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- File -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                File per l'ente
                            </h3>
                            <p class="mt-1 text-sm text-gray-500">
                                Quadro spese, elenco pagamenti e ZIP degli
                                allegati nominati secondo la convenzione.
                            </p>
                        </div>
                        <PrimaryButton
                            v-if="can.manage && !report.is_frozen"
                            type="button"
                            @click="generate"
                        >
                            {{
                                report.files.length
                                    ? 'Rigenera i file'
                                    : 'Genera i file'
                            }}
                        </PrimaryButton>
                    </div>

                    <ul
                        v-if="report.files.length"
                        class="mt-4 space-y-2 text-sm"
                    >
                        <li
                            v-for="file in report.files"
                            :key="file.index"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-gray-200 px-3 py-2"
                        >
                            <span class="text-gray-800">{{ file.label }}</span>
                            <a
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
                                class="text-sm font-medium text-indigo-600 hover:underline"
                                >Scarica {{ file.filename }}</a
                            >
                        </li>
                    </ul>

                    <p
                        v-if="report.generated_at"
                        class="mt-3 text-xs text-gray-500"
                    >
                        Generati il {{ report.generated_at }}
                        <span v-if="report.generated_by_name">
                            da {{ report.generated_by_name }}</span
                        >
                    </p>
                </div>

                <!-- Invio -->
                <div
                    v-if="can.manage && !report.is_frozen"
                    class="rounded-lg bg-white p-6 shadow-sm"
                >
                    <h3 class="text-base font-semibold text-gray-800">
                        Dichiara inviato
                    </h3>
                    <p class="mt-1 text-sm text-gray-500">
                        Da questo momento le spese coperte per intero passano a
                        «rendicontate» e non si modificano più: quello che
                        l'ente ha ricevuto deve restare ricostruibile.
                    </p>

                    <SecondaryButton
                        v-if="!showSubmitForm"
                        class="mt-3"
                        type="button"
                        @click="showSubmitForm = true"
                    >
                        Ho inviato all'ente
                    </SecondaryButton>

                    <form
                        v-else
                        class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3"
                        @submit.prevent="submitToAuthority"
                    >
                        <div>
                            <InputLabel
                                for="submitted_at"
                                value="Data di invio"
                            />
                            <TextInput
                                id="submitted_at"
                                v-model="submitForm.submitted_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="requested_amount"
                                value="Agevolazione richiesta con questo SAL"
                            />
                            <MoneyInput
                                id="requested_amount"
                                v-model="submitForm.requested_amount"
                                :error="submitForm.errors.requested_amount"
                            />
                        </div>
                        <div>
                            <InputLabel for="notes" value="Note" />
                            <TextInput
                                id="notes"
                                v-model="submitForm.notes"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div class="flex gap-2 sm:col-span-3">
                            <PrimaryButton :disabled="submitForm.processing">
                                Conferma invio
                            </PrimaryButton>
                            <SecondaryButton
                                type="button"
                                @click="showSubmitForm = false"
                            >
                                Annulla
                            </SecondaryButton>
                        </div>
                    </form>
                </div>

                <div
                    v-if="report.is_frozen"
                    class="rounded-lg border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-900"
                >
                    SAL inviato all'ente il
                    {{ formatDate(report.submitted_at) }}. Le spese incluse
                    sono congelate: non si modificano senza una comunicazione
                    all'ente.
                    <span v-if="report.notes" class="mt-1 block"
                        >Note: {{ report.notes }}</span
                    >
                </div>

                <div
                    v-if="can.manage && !report.is_frozen"
                    class="rounded-lg border border-rose-200 bg-rose-50 p-4"
                >
                    <h3 class="text-sm font-semibold text-rose-900">
                        Elimina la bozza
                    </h3>
                    <p class="mt-1 text-sm text-rose-800">
                        Si può eliminare solo finché non è stata dichiarata
                        inviata.
                    </p>
                    <DangerButton class="mt-3" @click="destroy">
                        Elimina
                    </DangerButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
