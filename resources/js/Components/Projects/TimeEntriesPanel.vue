<script setup>
/*
 * Ore lavorate su una commessa.
 *
 * Due blocchi, in quest'ordine: il confronto fra giornate previste e
 * consuntivate (la domanda per cui questa pagina esiste) e poi
 * l'inserimento. Chi apre la sezione vuole prima sapere come sta andando.
 *
 * Il campo «azione» è facoltativo di proposito: non tutte le ore di una
 * commessa cadono sotto un'azione del piano, e costringere a scegliere
 * porterebbe a scegliere l'azione sbagliata — falsando proprio il consuntivo
 * che serve a verificare le previsioni.
 */
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';

const props = defineProps({
    projectId: { type: Number, required: true },
    entries: { type: Array, default: () => [] },
    hoursByAction: { type: Array, default: () => [] },
    variance: { type: Object, default: null },
    actionOptions: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
});

const PHASES = [
    { value: 'ascolto', label: 'Ascolto' },
    { value: 'analisi', label: 'Analisi' },
    { value: 'azioni', label: 'Azioni' },
    { value: 'assistenza', label: 'Assistenza' },
];

const ACTIVITY_TYPES = [
    { value: 'field_visit', label: 'Visita in campo' },
    { value: 'analysis', label: 'Analisi' },
    { value: 'report_writing', label: 'Stesura report' },
    { value: 'meeting', label: 'Riunione' },
    { value: 'training', label: 'Formazione' },
    { value: 'audit', label: 'Audit' },
    { value: 'other', label: 'Altro' },
];

const showForm = ref(false);

const form = useForm({
    activity_date: new Date().toISOString().slice(0, 10),
    hours: '',
    phase: 'azioni',
    activity_type: 'other',
    action_plan_id: '',
    description: '',
    is_billable: true,
});

const submit = () =>
    form.post(route('projects.time-entries.store', props.projectId), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('hours', 'description', 'action_plan_id');
            showForm.value = false;
        },
    });

const destroy = (id) =>
    router.delete(route('projects.time-entries.destroy', [props.projectId, id]), {
        preserveScroll: true,
    });

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const phaseLabel = (value) =>
    PHASES.find((p) => p.value === value)?.label ?? value;

const activityLabel = (value) =>
    ACTIVITY_TYPES.find((t) => t.value === value)?.label ?? value;

const totalHours = computed(() =>
    props.entries.reduce((sum, entry) => sum + entry.hours, 0).toFixed(2)
);

// Lo scostamento: positivo vuol dire che si è consumato più del previsto.
const varianceClass = (value) => {
    if (value === null || value === undefined) return 'text-gray-500';
    if (value > 0) return 'text-rose-700';
    if (value < 0) return 'text-emerald-700';
    return 'text-gray-700';
};

const signed = (value) => {
    if (value === null || value === undefined) return '—';
    return value > 0 ? `+${value}` : `${value}`;
};
</script>

<template>
    <section class="rounded-lg bg-white p-4 shadow-sm">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 class="font-semibold text-gray-900">Ore lavorate</h3>
            <p class="text-sm text-gray-500">{{ totalHours }} ore registrate</p>
        </div>

        <!-- Previsto contro effettivo -->
        <div v-if="variance" class="mt-3 grid gap-3 sm:grid-cols-4">
            <div class="rounded border border-gray-200 p-3">
                <p class="text-xs uppercase tracking-wide text-gray-500">Giornate previste</p>
                <p class="mt-1 text-lg font-semibold text-gray-900">
                    {{ variance.planned_days }}
                </p>
            </div>
            <div class="rounded border border-gray-200 p-3">
                <p class="text-xs uppercase tracking-wide text-gray-500">Consuntivate</p>
                <p class="mt-1 text-lg font-semibold text-gray-900">
                    {{ variance.consumed_days }}
                </p>
                <p class="text-xs text-gray-500">
                    {{ variance.consumed_hours }} ore · {{ variance.hours_per_day }} h/giornata
                </p>
            </div>
            <div class="rounded border border-gray-200 p-3">
                <p class="text-xs uppercase tracking-wide text-gray-500">Scostamento</p>
                <p class="mt-1 text-lg font-semibold" :class="varianceClass(variance.days_variance)">
                    {{ signed(variance.days_variance) }} gg
                </p>
                <p v-if="variance.days_variance_percent !== null" class="text-xs text-gray-500">
                    {{ signed(variance.days_variance_percent) }}%
                </p>
            </div>
            <div class="rounded border border-gray-200 p-3">
                <p class="text-xs uppercase tracking-wide text-gray-500">Azioni in ritardo</p>
                <p
                    class="mt-1 text-lg font-semibold"
                    :class="variance.late > 0 ? 'text-rose-700' : 'text-gray-900'"
                >
                    {{ variance.late }}
                </p>
                <p class="text-xs text-gray-500">
                    {{ variance.completed }} completate su {{ variance.planned }}
                </p>
            </div>
        </div>

        <!--
            Le ore non imputate si dichiarano.

            Senza questo numero, un'azione che sembra costata poco potrebbe
            aver consumato giornate finite altrove, e il confronto
            previsto/effettivo direbbe il contrario della verità.
        -->
        <p
            v-if="variance && variance.unassigned_hours > 0"
            class="mt-2 text-xs text-amber-700"
        >
            {{ variance.unassigned_hours }} ore non sono imputate a nessuna azione: non sono un
            errore, sono il lavoro che non sta nel piano.
        </p>

        <!-- Ore per azione -->
        <div v-if="hoursByAction.length" class="mt-4 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead>
                    <tr class="text-left text-xs uppercase text-gray-500">
                        <th class="py-2 pr-4">Azione</th>
                        <th class="py-2 pr-4 text-right">Previste</th>
                        <th class="py-2 pr-4 text-right">Consuntivate</th>
                        <th class="py-2 text-right">Scostamento</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr
                        v-for="row in hoursByAction"
                        :key="row.action_plan_id ?? 'senza-azione'"
                        :class="row.action_plan_id === null ? 'bg-amber-50' : ''"
                    >
                        <td class="py-2 pr-4 text-gray-900">{{ row.title }}</td>
                        <td class="py-2 pr-4 text-right text-gray-700">
                            {{ row.planned_days }} gg
                        </td>
                        <td class="py-2 pr-4 text-right text-gray-700">
                            {{ row.consumed_days }} gg
                        </td>
                        <td
                            class="py-2 text-right font-medium"
                            :class="varianceClass(row.variance_hours)"
                        >
                            {{ signed(row.variance_hours) }} h
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Inserimento -->
        <div v-if="canManage" class="mt-4 border-t border-gray-100 pt-4">
            <button
                v-if="!showForm"
                type="button"
                class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700"
                @click="showForm = true"
            >
                Registra ore
            </button>

            <form v-else class="space-y-3" @submit.prevent="submit">
                <div class="grid gap-3 sm:grid-cols-4">
                    <div>
                        <label for="te_date" class="block text-sm font-medium text-gray-700">
                            Giorno
                        </label>
                        <input
                            id="te_date"
                            v-model="form.activity_date"
                            type="date"
                            min="1900-01-01"
                            max="9999-12-31"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                            required
                        />
                        <p v-if="form.errors.activity_date" class="mt-1 text-xs text-red-600">
                            {{ form.errors.activity_date }}
                        </p>
                    </div>
                    <div>
                        <label for="te_hours" class="block text-sm font-medium text-gray-700">
                            Ore
                        </label>
                        <input
                            id="te_hours"
                            v-model="form.hours"
                            type="number"
                            step="0.25"
                            min="0.25"
                            max="24"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                            required
                        />
                        <p v-if="form.errors.hours" class="mt-1 text-xs text-red-600">
                            {{ form.errors.hours }}
                        </p>
                    </div>
                    <div>
                        <label for="te_phase" class="block text-sm font-medium text-gray-700">
                            Fase
                        </label>
                        <select
                            id="te_phase"
                            v-model="form.phase"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                        >
                            <option v-for="phase in PHASES" :key="phase.value" :value="phase.value">
                                {{ phase.label }}
                            </option>
                        </select>
                    </div>
                    <div>
                        <label for="te_type" class="block text-sm font-medium text-gray-700">
                            Tipo
                        </label>
                        <select
                            id="te_type"
                            v-model="form.activity_type"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                        >
                            <option
                                v-for="type in ACTIVITY_TYPES"
                                :key="type.value"
                                :value="type.value"
                            >
                                {{ type.label }}
                            </option>
                        </select>
                    </div>
                </div>

                <div>
                    <label for="te_action" class="block text-sm font-medium text-gray-700">
                        Azione del piano <span class="font-normal text-gray-500">(facoltativa)</span>
                    </label>
                    <select
                        id="te_action"
                        v-model="form.action_plan_id"
                        class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                    >
                        <option value="">Nessuna azione</option>
                        <option
                            v-for="action in actionOptions"
                            :key="action.id"
                            :value="action.id"
                        >
                            {{ action.title
                            }}<span v-if="action.planned_days">
                                — {{ action.planned_days }} gg previste</span
                            >
                        </option>
                    </select>
                    <p class="mt-1 text-xs text-gray-500">
                        Serve a confrontare le giornate previste con quelle consumate. Una
                        riunione di avvio o una telefonata non sono un'azione: lasciare vuoto è
                        corretto.
                    </p>
                    <p v-if="form.errors.action_plan_id" class="mt-1 text-xs text-red-600">
                        {{ form.errors.action_plan_id }}
                    </p>
                </div>

                <div>
                    <label for="te_desc" class="block text-sm font-medium text-gray-700">
                        Cosa è stato fatto
                    </label>
                    <textarea
                        id="te_desc"
                        v-model="form.description"
                        rows="2"
                        class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                        required
                    />
                    <p v-if="form.errors.description" class="mt-1 text-xs text-red-600">
                        {{ form.errors.description }}
                    </p>
                </div>

                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input
                        v-model="form.is_billable"
                        type="checkbox"
                        class="rounded border-gray-300"
                    />
                    Fatturabile
                </label>

                <div class="flex gap-2">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                    >
                        Salva
                    </button>
                    <button
                        type="button"
                        class="rounded border border-gray-300 px-4 py-2 text-sm text-gray-700"
                        @click="showForm = false"
                    >
                        Annulla
                    </button>
                </div>
            </form>
        </div>

        <!-- Registrazioni -->
        <details v-if="entries.length" class="mt-4">
            <summary class="cursor-pointer text-sm font-medium text-gray-700">
                Ultime registrazioni ({{ entries.length }})
            </summary>
            <div class="mt-2 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase text-gray-500">
                            <th class="py-2 pr-4">Giorno</th>
                            <th class="py-2 pr-4 text-right">Ore</th>
                            <th class="py-2 pr-4">Fase</th>
                            <th class="py-2 pr-4">Azione</th>
                            <th class="py-2 pr-4">Attività</th>
                            <th v-if="canManage" class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-for="entry in entries" :key="entry.id">
                            <td class="whitespace-nowrap py-2 pr-4 text-gray-900">
                                {{ formatDate(entry.activity_date) }}
                            </td>
                            <td class="py-2 pr-4 text-right font-medium text-gray-900">
                                {{ entry.hours }}
                            </td>
                            <td class="py-2 pr-4 text-gray-700">{{ phaseLabel(entry.phase) }}</td>
                            <td class="py-2 pr-4 text-gray-700">
                                {{ entry.action_title || '—' }}
                            </td>
                            <td class="py-2 pr-4 text-gray-600">
                                {{ activityLabel(entry.activity_type) }}
                                <span v-if="!entry.is_billable" class="text-xs text-gray-500">
                                    · non fatturabile</span
                                >
                            </td>
                            <td v-if="canManage" class="py-2 text-right">
                                <button
                                    type="button"
                                    class="text-xs text-red-600 hover:underline"
                                    @click="destroy(entry.id)"
                                >
                                    Elimina
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
</template>
