<script setup>
/*
 * Performance commerciali e conto economico.
 *
 * Maturato e incassato stanno affiancati di proposito: misurano due cose
 * diverse, e guardarne uno alla volta fa sembrare uguali chi vende bene e
 * incassa male e chi incassa bene e vende poco.
 */
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    board: { type: Object, required: true },
    accounting: { type: Object, required: true },
    year: { type: Number, required: true },
    years: { type: Array, required: true },
    attributable: { type: Array, required: true },
    measures: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const euro = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
              maximumFractionDigits: 0,
          }).format(value);

const cambiaAnno = (event) => {
    router.get(
        route('sales.performance'),
        { anno: event.target.value },
        { preserveState: true, preserveScroll: true },
    );
};

const apriObiettivo = ref(false);

const form = useForm({
    user_id: '',
    year: props.year,
    measure: 'accrued',
    amount: '',
    q1_amount: '',
    q2_amount: '',
    q3_amount: '',
    q4_amount: '',
    notes: '',
});

const salva = () => {
    form.post(route('sales.targets.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.year = props.year;
            apriObiettivo.value = false;
        },
    });
};

const larghezza = (parte, totale) =>
    totale > 0 ? `${Math.min(100, (parte / totale) * 100)}%` : '0%';

const righe = computed(() => props.board.people);

const senzaPadrone = computed(
    () =>
        props.board.unattributed.accrued > 0 ||
        props.board.unattributed.collected > 0,
);
</script>

<template>
    <Head title="Performance" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Performance e conto economico
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Chi ha venduto, quanto è entrato, e dove siamo rispetto
                        agli obiettivi.
                    </p>
                </div>

                <label class="text-sm text-gray-600">
                    Anno
                    <select
                        class="ml-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        :value="year"
                        @change="cambiaAnno"
                    >
                        <option v-for="anno in years" :key="anno" :value="anno">
                            {{ anno }}
                        </option>
                    </select>
                </label>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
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

                <!-- Il conto economico, in cinque numeri -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Maturato {{ year }}
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-gray-800">
                            {{ euro(board.totals.accrued) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Incassato {{ year }}
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-emerald-700">
                            {{ euro(board.totals.collected) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Atteso
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-sky-700">
                            {{ euro(accounting.expected) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Scaduto
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-rose-700">
                            {{ euro(accounting.overdue) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Mai pianificato
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-amber-700">
                            {{ euro(accounting.unscheduled) }}
                        </p>
                    </div>
                </div>

                <p class="text-xs text-gray-500">{{ accounting.note }}</p>

                <!-- Obiettivo dello studio -->
                <div
                    v-if="board.totals.target"
                    class="rounded-lg bg-white p-5 shadow-sm"
                >
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-base font-semibold text-gray-800">
                            Obiettivo dello studio —
                            {{ board.totals.target.measure_label }}
                        </h3>
                        <p class="text-sm text-gray-600">
                            {{ euro(board.totals.target.done) }} su
                            {{ euro(board.totals.target.amount) }}
                            <span
                                v-if="board.totals.target.percent !== null"
                                class="font-semibold"
                            >
                                ({{ board.totals.target.percent }}%)
                            </span>
                        </p>
                    </div>

                    <div
                        class="mt-3 h-3 overflow-hidden rounded-full bg-gray-100"
                    >
                        <div
                            class="h-full bg-indigo-500"
                            :style="{
                                width: larghezza(
                                    board.totals.target.done,
                                    board.totals.target.amount,
                                ),
                            }"
                        ></div>
                    </div>

                    <p
                        v-if="board.totals.target.expected_by_now !== null"
                        class="mt-2 text-sm"
                        :class="
                            board.totals.target.on_track
                                ? 'text-emerald-700'
                                : 'text-rose-700'
                        "
                    >
                        A oggi le tappe chiedevano
                        {{ euro(board.totals.target.expected_by_now) }}:
                        <template v-if="board.totals.target.on_track"
                            >siamo in linea.</template
                        >
                        <template v-else
                            >mancano
                            {{ euro(board.totals.target.behind_by) }}.</template
                        >
                    </p>
                    <p v-else class="mt-2 text-xs text-gray-500">
                        Nessuna tappa trimestrale: non c'è un «dove dovremmo
                        essere oggi». Aggiungerle è il modo di saperlo prima di
                        ottobre.
                    </p>

                    <p
                        v-if="board.totals.target.milestones_mismatch"
                        class="mt-2 text-xs text-amber-700"
                    >
                        Le tappe non sommano al totale: differenza
                        {{ euro(board.totals.target.milestones_mismatch) }}.
                        Non è necessariamente un errore — un anno stagionale ha
                        trimestri diversissimi — ma vale la pena saperlo.
                    </p>
                </div>

                <!-- Le persone -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-3"
                    >
                        <h3 class="text-base font-semibold text-gray-800">
                            Per persona
                        </h3>
                        <button
                            type="button"
                            class="text-sm font-semibold text-indigo-600 hover:text-indigo-500"
                            @click="apriObiettivo = !apriObiettivo"
                        >
                            {{ apriObiettivo ? 'Annulla' : 'Fissa un obiettivo' }}
                        </button>
                    </div>

                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Persona
                                </th>
                                <th
                                    class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Maturato
                                </th>
                                <th
                                    class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Incassato
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Obiettivo
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="riga in righe" :key="riga.user_id">
                                <td
                                    class="px-4 py-3 text-sm font-medium text-gray-800"
                                >
                                    {{ riga.name }}
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-sm text-gray-800"
                                >
                                    {{ euro(riga.accrued) }}
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-sm font-medium text-emerald-700"
                                >
                                    {{ euro(riga.collected) }}
                                </td>
                                <td class="px-4 py-3">
                                    <template v-if="riga.target">
                                        <div
                                            class="h-2 w-40 overflow-hidden rounded-full bg-gray-100"
                                        >
                                            <div
                                                class="h-full"
                                                :class="
                                                    riga.target.on_track ===
                                                    false
                                                        ? 'bg-rose-500'
                                                        : 'bg-indigo-500'
                                                "
                                                :style="{
                                                    width: larghezza(
                                                        riga.target.done,
                                                        riga.target.amount,
                                                    ),
                                                }"
                                            ></div>
                                        </div>
                                        <p class="mt-1 text-xs text-gray-600">
                                            {{ riga.target.percent }}% di
                                            {{ euro(riga.target.amount) }}
                                            <span
                                                class="text-gray-400"
                                                >·
                                                {{
                                                    riga.target.measure_label
                                                }}</span
                                            >
                                        </p>
                                        <p
                                            v-if="
                                                riga.target.expected_by_now !==
                                                null
                                            "
                                            class="text-xs"
                                            :class="
                                                riga.target.on_track
                                                    ? 'text-emerald-700'
                                                    : 'text-rose-700'
                                            "
                                        >
                                            <template v-if="riga.target.on_track"
                                                >in linea con le tappe</template
                                            >
                                            <template v-else
                                                >in ritardo di
                                                {{
                                                    euro(riga.target.behind_by)
                                                }}</template
                                            >
                                        </p>
                                    </template>
                                    <span v-else class="text-xs text-gray-400"
                                        >nessun obiettivo</span
                                    >
                                </td>
                            </tr>
                            <tr v-if="righe.length === 0">
                                <td
                                    colspan="4"
                                    class="px-4 py-8 text-center text-sm text-gray-500"
                                >
                                    Nessun fatturato attribuito in questo anno.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Il form dell'obiettivo -->
                <form
                    v-if="apriObiettivo"
                    class="space-y-3 rounded-lg bg-white p-5 shadow-sm"
                    @submit.prevent="salva"
                >
                    <p class="text-sm font-medium text-gray-800">
                        Obiettivo {{ year }}
                    </p>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <label class="block text-xs text-gray-600">
                            Persona
                            <select
                                v-model="form.user_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            >
                                <option value="">Tutto lo studio</option>
                                <option
                                    v-for="persona in attributable"
                                    :key="persona.value"
                                    :value="persona.value"
                                >
                                    {{ persona.label }}
                                </option>
                            </select>
                        </label>

                        <label class="block text-xs text-gray-600">
                            Misura
                            <select
                                v-model="form.measure"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            >
                                <option
                                    v-for="(label, key) in measures"
                                    :key="key"
                                    :value="key"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </label>

                        <label class="block text-xs text-gray-600">
                            Obiettivo annuo (€)
                            <input
                                v-model="form.amount"
                                type="number"
                                step="0.01"
                                min="1"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            />
                        </label>
                    </div>

                    <p class="text-xs text-gray-500">
                        Le tappe trimestrali sono facoltative, e sono l'unico
                        modo di sapere a maggio se si è in ritardo. Senza, la
                        pagina non inventa un «dove dovresti essere»: su un
                        anno in cui i bandi aprono a settembre sarebbe un
                        numero preciso e senza senso.
                    </p>

                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <label
                            v-for="t in [1, 2, 3, 4]"
                            :key="t"
                            class="block text-xs text-gray-600"
                        >
                            Q{{ t }} (€)
                            <input
                                v-model="form[`q${t}_amount`]"
                                type="number"
                                step="0.01"
                                min="0"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            />
                        </label>
                    </div>

                    <p v-if="form.errors.amount" class="text-xs text-rose-600">
                        {{ form.errors.amount }}
                    </p>

                    <PrimaryButton :disabled="form.processing">
                        Salva obiettivo
                    </PrimaryButton>
                </form>

                <!-- Il fatturato senza padrone -->
                <div
                    v-if="senzaPadrone"
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <p class="font-medium">Fatturato senza attribuzione</p>
                    <p class="mt-1">
                        {{ euro(board.unattributed.accrued) }} maturati e
                        {{ euro(board.unattributed.collected) }} incassati non
                        sono attribuiti a nessuno, quindi non contano in nessun
                        obiettivo. È la differenza fra la somma delle
                        performance e il conto economico: si corregge
                        dall'attribuzione della voce, o impostando chi ha
                        venduto sulla scheda del cliente perché le prossime
                        nascano già attribuite.
                    </p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
