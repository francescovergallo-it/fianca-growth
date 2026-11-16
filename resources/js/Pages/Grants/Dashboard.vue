<script setup>
/*
 * Cruscotto di finanza agevolata.
 *
 * L'ordine dei widget risponde a «cosa devo sbloccare oggi»: prima le code di
 * lavoro (documenti da verificare, fatture da confermare, bandi da valutare),
 * poi le scadenze, poi i numeri d'insieme. Gli importi totali stanno in fondo
 * di proposito: sono il dato che si guarda una volta al mese, non quello su
 * cui si decide la giornata.
 *
 * Ogni riquadro porta all'elenco filtrato: un numero su cui non si può
 * cliccare obbliga a rifare a mano il filtro che il numero già esprime.
 */
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    applicationsByStatus: { type: Array, default: () => [] },
    deadlines: { type: Array, default: () => [] },
    deadlineWindowDays: { type: Number, default: 30 },
    alertsBySeverity: { type: Array, default: () => [] },
    documentsToVerify: { type: Object, required: true },
    expensesToConfirm: { type: Object, required: true },
    opportunitiesToApprove: { type: Object, required: true },
    workload: { type: Array, default: null },
    amounts: { type: Object, required: true },
    can: { type: Object, required: true },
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

const openApplications = computed(() =>
    props.applicationsByStatus
        .filter((row) => row.is_open)
        .reduce((sum, row) => sum + row.total, 0)
);

const overdue = computed(() => props.deadlines.filter((row) => row.days < 0));
const upcoming = computed(() => props.deadlines.filter((row) => row.days >= 0));

const blockingAlerts = computed(
    () => props.alertsBySeverity.find((row) => row.blocks_progress)?.total ?? 0
);

// Il link di una riga di scadenza: il server salva nome di rotta e parametro,
// così un URL non resta scritto a mano in due posti.
const linkFor = (row) =>
    row.parameter === null ? route(row.route) : route(row.route, row.parameter);

const daysLabel = (days) => {
    if (days < 0) return `${Math.abs(days)} giorni fa`;
    if (days === 0) return 'oggi';
    if (days === 1) return 'domani';
    return `fra ${days} giorni`;
};
</script>

<template>
    <Head title="Cruscotto finanza agevolata" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Cruscotto finanza agevolata
                </h2>
                <Link
                    :href="route('grant-applications.index')"
                    class="text-sm text-indigo-600 hover:underline"
                >
                    Tutte le pratiche &rarr;
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <!-- Riga di sintesi: i numeri che fanno aprire la pagina. -->
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Link
                        :href="route('grant-applications.index', { only_open: 1 })"
                        class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm transition hover:border-indigo-300"
                    >
                        <p class="text-xs uppercase tracking-wide text-gray-500">Pratiche aperte</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">
                            {{ openApplications }}
                        </p>
                        <p class="text-xs text-gray-500">
                            su {{ amounts.applications }} in totale
                        </p>
                    </Link>

                    <Link
                        :href="route('alerts.index')"
                        class="rounded-lg border p-4 shadow-sm transition"
                        :class="
                            blockingAlerts > 0
                                ? 'border-red-300 bg-red-50 hover:border-red-400'
                                : 'border-gray-200 bg-white hover:border-indigo-300'
                        "
                    >
                        <p class="text-xs uppercase tracking-wide text-gray-500">Da sbloccare</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">
                            {{ blockingAlerts }}
                        </p>
                        <p class="text-xs text-gray-500">avvisi bloccanti aperti</p>
                    </Link>

                    <div
                        class="rounded-lg border p-4 shadow-sm"
                        :class="
                            overdue.length > 0
                                ? 'border-amber-300 bg-amber-50'
                                : 'border-gray-200 bg-white'
                        "
                    >
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Scadenze passate
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">
                            {{ overdue.length }}
                        </p>
                        <p class="text-xs text-gray-500">negli ultimi 30 giorni</p>
                    </div>

                    <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Da incassare
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">
                            {{ formatMoney(amounts.to_be_disbursed) }}
                        </p>
                        <p class="text-xs text-gray-500">concesso ma non ancora erogato</p>
                    </div>
                </div>

                <!-- Le code di lavoro -->
                <div class="grid gap-6 lg:grid-cols-3">
                    <!-- Documenti da verificare -->
                    <section class="rounded-lg bg-white p-4 shadow">
                        <div class="flex items-baseline justify-between gap-2">
                            <h3 class="font-semibold text-gray-900">Documenti da verificare</h3>
                            <span class="text-2xl font-semibold text-gray-900">
                                {{ documentsToVerify.total }}
                            </span>
                        </div>
                        <p
                            v-if="documentsToVerify.from_client > 0"
                            class="mt-1 text-xs text-amber-700"
                        >
                            {{ documentsToVerify.from_client }} caricati dal cliente: sta
                            aspettando una risposta
                        </p>

                        <ul
                            v-if="documentsToVerify.rows.length"
                            class="mt-3 divide-y divide-gray-100 text-sm"
                        >
                            <li
                                v-for="document in documentsToVerify.rows"
                                :key="document.id"
                                class="py-2"
                            >
                                <Link
                                    :href="route('clients.documents.index', document.client_id)"
                                    class="block hover:bg-gray-50"
                                >
                                    <p class="font-medium text-gray-900">{{ document.title }}</p>
                                    <p class="text-xs text-gray-500">
                                        {{ document.client_name }}
                                        <span v-if="document.from_client"> · dal cliente</span>
                                        · {{ formatDate(document.uploaded_at) }}
                                    </p>
                                </Link>
                            </li>
                        </ul>
                        <p v-else class="mt-3 text-sm text-gray-500">Niente in attesa.</p>
                    </section>

                    <!-- Fatture da confermare -->
                    <section class="rounded-lg bg-white p-4 shadow">
                        <div class="flex items-baseline justify-between gap-2">
                            <h3 class="font-semibold text-gray-900">Fatture da confermare</h3>
                            <span class="text-2xl font-semibold text-gray-900">
                                {{ expensesToConfirm.total }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ formatMoney(expensesToConfirm.amount) }} di imponibile
                        </p>
                        <p
                            v-if="expensesToConfirm.without_category > 0"
                            class="mt-1 text-xs text-amber-700"
                        >
                            {{ expensesToConfirm.without_category }} senza capitolo: non entrano
                            in nessun totale
                        </p>

                        <ul
                            v-if="expensesToConfirm.rows.length"
                            class="mt-3 divide-y divide-gray-100 text-sm"
                        >
                            <li
                                v-for="expense in expensesToConfirm.rows"
                                :key="expense.id"
                                class="py-2"
                            >
                                <Link
                                    :href="
                                        route('grant-applications.expenses.index', expense.application_id)
                                    "
                                    class="block hover:bg-gray-50"
                                >
                                    <p class="font-medium text-gray-900">
                                        {{ expense.supplier_name || 'Fornitore da completare' }}
                                        <span v-if="expense.needs_category" class="text-amber-700"
                                            >·</span
                                        >
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        {{ expense.client_name }} ·
                                        {{ formatMoney(expense.taxable_amount) }} ·
                                        {{ formatDate(expense.invoice_date) }}
                                    </p>
                                </Link>
                            </li>
                        </ul>
                        <p v-else class="mt-3 text-sm text-gray-500">Niente in attesa.</p>
                    </section>

                    <!-- Opportunità da valutare -->
                    <section class="rounded-lg bg-white p-4 shadow">
                        <div class="flex items-baseline justify-between gap-2">
                            <h3 class="font-semibold text-gray-900">Bandi da valutare</h3>
                            <span class="text-2xl font-semibold text-gray-900">
                                {{ opportunitiesToApprove.total }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            Proposte del sistema e opportunità approvate ma non ancora inviate
                        </p>

                        <ul
                            v-if="opportunitiesToApprove.rows.length"
                            class="mt-3 divide-y divide-gray-100 text-sm"
                        >
                            <li
                                v-for="opportunity in opportunitiesToApprove.rows"
                                :key="opportunity.id"
                                class="py-2"
                            >
                                <Link
                                    :href="
                                        route('clients.opportunities.index', opportunity.client_id)
                                    "
                                    class="block hover:bg-gray-50"
                                >
                                    <p class="font-medium text-gray-900">
                                        {{ opportunity.program_name }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        {{ opportunity.client_name }} ·
                                        {{ opportunity.status_label }}
                                        <span v-if="opportunity.window_closes_at">
                                            · chiude il
                                            {{ formatDate(opportunity.window_closes_at) }}</span
                                        >
                                    </p>
                                </Link>
                            </li>
                        </ul>
                        <p v-else class="mt-3 text-sm text-gray-500">Niente da valutare.</p>
                    </section>
                </div>

                <!-- Scadenze -->
                <section class="rounded-lg bg-white p-4 shadow">
                    <h3 class="font-semibold text-gray-900">
                        Scadenze dei prossimi {{ deadlineWindowDays }} giorni
                    </h3>

                    <p
                        v-if="deadlines.length === 0"
                        class="mt-3 text-sm text-gray-500"
                    >
                        Nessuna scadenza in questa finestra.
                    </p>

                    <div v-else class="mt-3 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase text-gray-500">
                                    <th class="py-2 pr-4">Quando</th>
                                    <th class="py-2 pr-4">Cosa</th>
                                    <th class="py-2 pr-4">Chi</th>
                                    <th class="py-2">Dettaglio</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <!-- Le passate prima, in rosso: sono quelle su cui si agisce. -->
                                <tr
                                    v-for="(row, index) in [...overdue, ...upcoming]"
                                    :key="index"
                                    :class="row.days < 0 ? 'bg-red-50' : ''"
                                >
                                    <td class="whitespace-nowrap py-2 pr-4">
                                        <span
                                            class="font-medium"
                                            :class="row.days < 0 ? 'text-red-700' : 'text-gray-900'"
                                        >
                                            {{ formatDate(row.date) }}
                                        </span>
                                        <span class="block text-xs text-gray-500">
                                            {{ daysLabel(row.days) }}
                                        </span>
                                    </td>
                                    <td class="py-2 pr-4 text-gray-700">{{ row.kind }}</td>
                                    <td class="py-2 pr-4 text-gray-700">{{ row.subject }}</td>
                                    <td class="py-2">
                                        <Link
                                            :href="linkFor(row)"
                                            class="text-indigo-600 hover:underline"
                                        >
                                            {{ row.detail }}
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="grid gap-6 lg:grid-cols-2">
                    <!-- Pratiche per stato -->
                    <section class="rounded-lg bg-white p-4 shadow">
                        <h3 class="font-semibold text-gray-900">Pratiche per stato</h3>

                        <ul
                            v-if="applicationsByStatus.length"
                            class="mt-3 space-y-2 text-sm"
                        >
                            <li v-for="row in applicationsByStatus" :key="row.status">
                                <Link
                                    :href="route('grant-applications.index', { status: row.status })"
                                    class="flex items-center justify-between gap-3 rounded px-2 py-1.5 hover:bg-gray-50"
                                >
                                    <span
                                        class="rounded-full px-2.5 py-0.5 text-xs font-medium ring-1"
                                        :class="row.classes"
                                    >
                                        {{ row.label }}
                                    </span>
                                    <span class="font-semibold text-gray-900">{{ row.total }}</span>
                                </Link>
                            </li>
                        </ul>
                        <p v-else class="mt-3 text-sm text-gray-500">Nessuna pratica.</p>
                    </section>

                    <!-- Avvisi per severità -->
                    <section class="rounded-lg bg-white p-4 shadow">
                        <h3 class="font-semibold text-gray-900">Avvisi aperti</h3>

                        <ul class="mt-3 space-y-2 text-sm">
                            <li
                                v-for="row in alertsBySeverity"
                                :key="row.severity"
                                class="flex items-center justify-between gap-3"
                            >
                                <span
                                    :class="
                                        row.blocks_progress
                                            ? 'font-medium text-red-700'
                                            : 'text-gray-700'
                                    "
                                >
                                    {{ row.label }}
                                </span>
                                <span class="font-semibold text-gray-900">{{ row.total }}</span>
                            </li>
                        </ul>

                        <Link
                            :href="route('alerts.index')"
                            class="mt-3 inline-block text-sm text-indigo-600 hover:underline"
                        >
                            Apri gli avvisi &rarr;
                        </Link>
                    </section>
                </div>

                <!-- Carico per operatore: solo admin -->
                <section v-if="workload" class="rounded-lg bg-white p-4 shadow">
                    <h3 class="font-semibold text-gray-900">Carico per operatore</h3>
                    <p class="mt-1 text-xs text-gray-500">
                        Pratiche aperte di cui è responsabile e avvisi assegnati. Non sono ore
                        lavorate: la domanda è chi è sommerso, non quanto ha lavorato.
                    </p>

                    <div class="mt-3 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase text-gray-500">
                                    <th class="py-2 pr-4">Operatore</th>
                                    <th class="py-2 pr-4 text-right">Pratiche aperte</th>
                                    <th class="py-2 text-right">Avvisi assegnati</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="row in workload"
                                    :key="row.id ?? 'nessuno'"
                                    :class="row.id === null ? 'bg-amber-50' : ''"
                                >
                                    <td class="py-2 pr-4">
                                        <Link
                                            v-if="row.id !== null"
                                            :href="
                                                route('grant-applications.index', {
                                                    owner_id: row.id,
                                                    only_open: 1,
                                                })
                                            "
                                            class="text-indigo-600 hover:underline"
                                        >
                                            {{ row.name }}
                                        </Link>
                                        <Link
                                            v-else
                                            :href="
                                                route('grant-applications.index', {
                                                    owner_id: 'nessuno',
                                                    only_open: 1,
                                                })
                                            "
                                            class="font-medium text-amber-800 hover:underline"
                                        >
                                            {{ row.name }}
                                        </Link>
                                    </td>
                                    <td class="py-2 pr-4 text-right font-medium text-gray-900">
                                        {{ row.applications }}
                                    </td>
                                    <td class="py-2 text-right text-gray-700">{{ row.alerts }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Importi: in fondo, perché si guardano una volta al mese. -->
                <section class="rounded-lg bg-white p-4 shadow">
                    <h3 class="font-semibold text-gray-900">Importi</h3>
                    <dl class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Investimento previsto
                            </dt>
                            <dd class="mt-1 text-lg font-semibold text-gray-900">
                                {{ formatMoney(amounts.planned_investment) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Richiesto
                            </dt>
                            <dd class="mt-1 text-lg font-semibold text-gray-900">
                                {{ formatMoney(amounts.requested) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Concesso</dt>
                            <dd class="mt-1 text-lg font-semibold text-gray-900">
                                {{ formatMoney(amounts.granted) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Erogato</dt>
                            <dd class="mt-1 text-lg font-semibold text-gray-900">
                                {{ formatMoney(amounts.disbursed) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Da incassare
                            </dt>
                            <dd class="mt-1 text-lg font-semibold text-indigo-700">
                                {{ formatMoney(amounts.to_be_disbursed) }}
                            </dd>
                        </div>
                    </dl>

                    <!--
                        Perché tre somme e non una: la differenza fra richiesto e
                        concesso dice quanto l'ente ha tagliato, quella fra
                        concesso ed erogato dice quanti soldi i clienti stanno
                        ancora aspettando.
                    -->
                    <p class="mt-3 text-xs text-gray-500">
                        Calcolati sulle pratiche che vedi: un operatore assegnato a una parte dei
                        clienti vede i totali di quella parte.
                    </p>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
