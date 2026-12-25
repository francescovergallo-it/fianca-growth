<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    board: { type: Object, required: true },
    filters: { type: Object, required: true },
    programOptions: { type: Array, required: true },
    clientOptions: { type: Array, required: true },
});

const program = ref(props.filters.program || '');
const client = ref(props.filters.client || '');
const open = ref(props.filters.open);

const euro = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
              maximumFractionDigits: 0,
          }).format(value);

const applica = () => {
    router.get(
        route('grants.expense-chapters'),
        {
            program: program.value || undefined,
            client: client.value || undefined,
            open: open.value ? undefined : '0',
        },
        { preserveState: true, preserveScroll: true },
    );
};

// La barra mostra il confermato sul pianificato, e a parte quello in verifica:
// «al 60%» e «al 60% più un 15% in verifica» portano a decisioni diverse.
const larghezza = (parte, totale) =>
    totale > 0 ? `${Math.min(100, (parte / totale) * 100)}%` : '0%';

const totali = computed(() => props.board.totals);
</script>

<template>
    <Head title="Spese di tutte le pratiche" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Spese di tutte le pratiche
                </h2>
                <p class="mt-1 text-sm text-gray-500">
                    Il totale di ogni capitolo, sommando le pratiche. Per una
                    pratica sola apri la pratica e poi «Spese».
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <!-- Filtri -->
                <div class="rounded-lg bg-white p-4 shadow-sm">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                        <div>
                            <label
                                for="filtro-bando"
                                class="block text-xs font-medium text-gray-600"
                                >Bando</label
                            >
                            <select
                                id="filtro-bando"
                                v-model="program"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                @change="applica"
                            >
                                <option value="">Tutti</option>
                                <option
                                    v-for="opzione in programOptions"
                                    :key="opzione.value"
                                    :value="opzione.value"
                                >
                                    {{ opzione.label }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <label
                                for="filtro-cliente"
                                class="block text-xs font-medium text-gray-600"
                                >Azienda</label
                            >
                            <select
                                id="filtro-cliente"
                                v-model="client"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                @change="applica"
                            >
                                <option value="">Tutte</option>
                                <option
                                    v-for="opzione in clientOptions"
                                    :key="opzione.value"
                                    :value="opzione.value"
                                >
                                    {{ opzione.label }}
                                </option>
                            </select>
                        </div>

                        <div class="flex items-end">
                            <label
                                class="flex items-center gap-2 text-sm text-gray-700"
                            >
                                <input
                                    v-model="open"
                                    type="checkbox"
                                    class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                    @change="applica"
                                />
                                Solo pratiche aperte
                            </label>
                        </div>

                        <div class="flex items-end justify-end">
                            <p class="text-xs text-gray-500">
                                {{ board.applications_counted }} pratiche
                                considerate
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Totali -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Pianificato
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-gray-800">
                            {{ euro(totali.planned) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Confermato
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-emerald-700">
                            {{ euro(totali.confirmed) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            In verifica
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-amber-700">
                            {{ euro(totali.pending) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Atteso dal piano
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-sky-700">
                            {{ euro(totali.expected) }}
                        </p>
                    </div>
                </div>

                <!--
                    Le due righe che impediscono di leggere male i totali.
                    Senza, «lo studio ha pianificato un milione» si leggerebbe
                    come se riguardasse tutte le pratiche.
                -->
                <div
                    v-if="
                        board.applications_without_plan > 0 ||
                        totali.unclassified > 0
                    "
                    class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <p v-if="board.applications_without_plan > 0">
                        {{ board.applications_without_plan }} delle
                        {{ board.applications_counted }} pratiche considerate
                        <strong>non hanno ancora un piano</strong>: il
                        pianificato qui sopra non le comprende.
                    </p>
                    <p v-if="totali.unclassified > 0">
                        {{ euro(totali.unclassified) }} di spese
                        <strong>senza capitolo</strong>: non entrano in nessuna
                        riga qui sotto, ed è il motivo per cui la somma dei
                        capitoli può non quadrare con l'archivio spese.
                    </p>
                </div>

                <!-- I capitoli -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Capitolo
                                </th>
                                <th
                                    class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Pianificato
                                </th>
                                <th
                                    class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Confermato
                                </th>
                                <th
                                    class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    In verifica
                                </th>
                                <th
                                    class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Atteso
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Avanzamento
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr
                                v-for="riga in board.chapters"
                                :key="`${riga.program_id}:${riga.category_id}`"
                            >
                                <td class="px-4 py-3">
                                    <p class="text-sm font-medium text-gray-800">
                                        {{ riga.code }} — {{ riga.name }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        {{ riga.program_name }} ·
                                        {{ riga.applications }}
                                        {{
                                            riga.applications === 1
                                                ? 'pratica'
                                                : 'pratiche'
                                        }}
                                    </p>
                                    <!-- Il tetto e' per pratica: si dice
                                         quante lo sforano, non si somma. -->
                                    <p
                                        v-if="riga.over_cap_applications > 0"
                                        class="mt-1 text-xs font-medium text-rose-700"
                                    >
                                        {{ riga.over_cap_applications }}
                                        {{
                                            riga.over_cap_applications === 1
                                                ? 'pratica supera'
                                                : 'pratiche superano'
                                        }}
                                        il tetto di
                                        {{
                                            euro(
                                                riga.max_amount_per_application,
                                            )
                                        }}
                                        per pratica
                                    </p>
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-sm text-gray-800"
                                >
                                    {{ euro(riga.planned) }}
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-sm font-medium text-emerald-700"
                                >
                                    {{ euro(riga.confirmed) }}
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-sm text-amber-700"
                                >
                                    {{
                                        riga.pending > 0
                                            ? euro(riga.pending)
                                            : '—'
                                    }}
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-sm text-sky-700"
                                >
                                    {{
                                        riga.expected > 0
                                            ? euro(riga.expected)
                                            : '—'
                                    }}
                                </td>
                                <td class="px-4 py-3">
                                    <div
                                        v-if="riga.planned > 0"
                                        class="h-2 w-40 overflow-hidden rounded-full bg-gray-100"
                                    >
                                        <div
                                            class="h-full bg-emerald-500"
                                            :style="{
                                                width: larghezza(
                                                    riga.confirmed,
                                                    riga.planned,
                                                ),
                                            }"
                                        ></div>
                                    </div>
                                    <p class="mt-1 text-xs text-gray-500">
                                        <template
                                            v-if="
                                                riga.progress_percent !== null
                                            "
                                        >
                                            {{ riga.progress_percent }}% ·
                                            residuo
                                            {{ euro(riga.remaining) }}
                                        </template>
                                        <template v-else>
                                            speso senza piano
                                        </template>
                                    </p>
                                </td>
                            </tr>
                            <tr v-if="board.chapters.length === 0">
                                <td
                                    colspan="6"
                                    class="px-4 py-8 text-center text-sm text-gray-500"
                                >
                                    Nessun movimento sui capitoli di spesa con
                                    questi filtri.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p class="text-xs text-gray-500">
                    I capitoli sono raggruppati per <strong>bando</strong>: lo
                    stesso codice su due bandi diversi è due cose diverse, e
                    sommarle darebbe un totale che non significa niente. Gli
                    importi sono quelli della bussola di ogni pratica —
                    «confermato» sono le spese che una persona ha verificato.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
