<script setup>
import InputError from '@/Components/InputError.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    actions: { type: Array, required: true },
    kpi: { type: Object, required: true },
    boardFilters: { type: Object, required: true },
    operators: { type: Array, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const canManage = computed(() => page.props.auth.can.manage);
const operatorNames = computed(() => (props.operators || []).filter((item) => item.is_active).map((item) => item.full_name));
const operatorRoles = computed(() => {
    const unique = new Set((props.operators || []).map((item) => item.role).filter((value) => typeof value === 'string' && value.trim() !== ''));
    return Array.from(unique);
});

const newActionForm = useForm({
    title: '',
    description: '',
    responsible: '',
    role: '',
    priority: 'medium',
    status: 'planned',
    progress_percentage: 0,
    due_date: '',
});

const selectedActionId = ref(null);
const editActionForm = useForm({
    title: '',
    description: '',
    responsible: '',
    role: '',
    priority: 'medium',
    status: 'planned',
    progress_percentage: 0,
    due_date: '',
    completed_date: '',
});

const filters = reactive({
    responsible: props.boardFilters.responsible || '',
    role: props.boardFilters.role || '',
    priority: props.boardFilters.priority || '',
    due_from: props.boardFilters.due_from || '',
    due_to: props.boardFilters.due_to || '',
    process_prefix: props.boardFilters.process_prefix || '',
    process_code: props.boardFilters.process_code || '',
    horizon: props.boardFilters.horizon || '',
});

const horizonOptions = [
    { value: '', label: 'Tutti gli orizzonti' },
    { value: 'immediate', label: 'Immediato (15 giorni)' },
    { value: 'short', label: 'Breve termine (30 giorni)' },
    { value: 'medium', label: 'Medio termine (90 giorni)' },
    { value: 'structural', label: 'Strutturale (6 mesi)' },
];

const horizonLabelByKey = {
    immediate: 'Immediato',
    short: 'Breve termine',
    medium: 'Medio termine',
    structural: 'Strutturale',
};

const processPrefixOptions = ['CGE', 'CCA', 'GOC', 'UGA', 'TEC', 'SIC', 'RES'];

const extractProcessCode = (action) => {
    const scope = String(action.contractual_scope || '').trim().toUpperCase();
    if (scope) {
        return scope;
    }
    const match = String(action.title || '').match(/\[([A-Z]{3}\.P(?:R)?\d{2})\]/i);
    return match ? match[1].toUpperCase() : '';
};

const matchesProcessFilters = (action) => {
    const code = extractProcessCode(action);
    if (filters.process_prefix) {
        const prefix = filters.process_prefix.toUpperCase();
        if (!code.startsWith(`${prefix}.`)) {
            return false;
        }
    }
    if (filters.process_code) {
        const needle = filters.process_code.toUpperCase();
        if (!code.includes(needle)) {
            return false;
        }
    }
    return true;
};

const matchesHorizonFilter = (action) => {
    if (!filters.horizon) {
        return true;
    }
    const label = horizonLabelByKey[filters.horizon] || '';
    const bucket = String(action.contractual_quote_item || '');
    return bucket.toLowerCase().includes(label.toLowerCase());
};

const selectedActionIds = ref([]);
const dragOverColumn = ref('');
const draggedActionId = ref(null);

const bulkForm = useForm({
    action_ids: [],
    status: '',
    priority: '',
    responsible: '',
    role: '',
    due_date: '',
});

const columns = computed(() => ([
    { key: 'planned', label: 'Da Fare' },
    { key: 'in_progress', label: 'In Corso' },
    { key: 'completed', label: 'Completate' },
    { key: 'cancelled', label: 'Bloccate' },
]));

const phaseLabelMap = {
    ascolto: 'Ascolto',
    analisi: 'Analisi',
    azioni: 'Azioni',
    assistenza: 'Assistenza',
};

const projectPhaseLabel = computed(() => phaseLabelMap[props.project.current_phase] || props.project.current_phase || '-');

const filteredActions = computed(() => {
    return props.actions.filter((item) => {
        if (filters.responsible && !String(item.responsible || '').toLowerCase().includes(filters.responsible.toLowerCase())) {
            return false;
        }
        if (filters.role && !String(item.role || '').toLowerCase().includes(filters.role.toLowerCase())) {
            return false;
        }
        if (filters.priority && item.priority !== filters.priority) {
            return false;
        }
        if (filters.due_from && (!item.due_date || item.due_date < filters.due_from)) {
            return false;
        }
        if (filters.due_to && (!item.due_date || item.due_date > filters.due_to)) {
            return false;
        }
        if (!matchesProcessFilters(item)) {
            return false;
        }
        if (!matchesHorizonFilter(item)) {
            return false;
        }
        return true;
    });
});

const filteredKpi = computed(() => {
    const today = new Date().toISOString().slice(0, 10);
    const list = filteredActions.value;
    return {
        total: list.length,
        todo: list.filter((item) => item.status === 'planned').length,
        in_progress: list.filter((item) => item.status === 'in_progress').length,
        completed: list.filter((item) => item.status === 'completed').length,
        critical: list.filter((item) => item.priority === 'critical').length,
        overdue: list.filter((item) => (
            ['planned', 'in_progress'].includes(item.status)
            && item.due_date
            && item.due_date < today
        )).length,
    };
});

const hasActiveFilters = computed(() => Object.values(filters).some((value) => String(value || '').trim() !== ''));

const resetFilters = () => {
    filters.responsible = '';
    filters.role = '';
    filters.priority = '';
    filters.due_from = '';
    filters.due_to = '';
    filters.process_prefix = '';
    filters.process_code = '';
    filters.horizon = '';
};

const actionsByStatus = computed(() => {
    const buckets = {
        planned: [],
        in_progress: [],
        completed: [],
        cancelled: [],
    };

    filteredActions.value.forEach((item) => {
        const key = buckets[item.status] ? item.status : 'planned';
        buckets[key].push(item);
    });

    return buckets;
});

const calendarActions = computed(() => {
    return filteredActions.value
        .filter((item) => item.due_date)
        .sort((a, b) => a.due_date.localeCompare(b.due_date));
});

const createAction = () => {
    if (!canManage.value) {
        return;
    }
    newActionForm.post(route('projects.actions-board.actions.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => newActionForm.reset(),
    });
};

const updateField = (action, field, value) => {
    if (!canManage.value) {
        return;
    }
    router.patch(route('projects.actions-board.actions.update', [props.project.id, action.id]), {
        ...action,
        [field]: value,
    }, { preserveScroll: true });
};

const removeAction = (actionId) => {
    if (!canManage.value) {
        return;
    }
    if (!confirm('Confermi eliminazione azione?')) {
        return;
    }

    router.delete(route('projects.actions-board.actions.destroy', [props.project.id, actionId]), {
        preserveScroll: true,
    });
};

const toggleSelected = (actionId) => {
    if (selectedActionIds.value.includes(actionId)) {
        selectedActionIds.value = selectedActionIds.value.filter((id) => id !== actionId);
        return;
    }
    selectedActionIds.value = [...selectedActionIds.value, actionId];
};

const applyBulkUpdate = () => {
    if (!canManage.value) {
        return;
    }
    if (selectedActionIds.value.length === 0) {
        return;
    }

    bulkForm.action_ids = selectedActionIds.value;
    bulkForm.post(route('projects.actions-board.actions.bulk-update', props.project.id), {
        preserveScroll: true,
        onSuccess: () => {
            selectedActionIds.value = [];
            bulkForm.reset();
        },
    });
};

const savePreset = () => {
    router.post(route('projects.actions-board.preset.save', props.project.id), filters, { preserveScroll: true });
};

const loadPreset = () => {
    router.get(route('projects.actions-board.preset.apply', props.project.id));
};

const openEditAction = (action) => {
    if (!canManage.value) {
        return;
    }
    selectedActionId.value = action.id;
    editActionForm.reset();
    editActionForm.title = action.title || '';
    editActionForm.description = action.description || '';
    editActionForm.responsible = action.responsible || '';
    editActionForm.role = action.role || '';
    editActionForm.priority = action.priority || 'medium';
    editActionForm.status = action.status || 'planned';
    editActionForm.progress_percentage = Number(action.progress_percentage || 0);
    editActionForm.due_date = action.due_date || '';
    editActionForm.completed_date = action.completed_date || '';
};

const closeEditAction = () => {
    selectedActionId.value = null;
    editActionForm.clearErrors();
};

const submitEditAction = () => {
    if (!canManage.value) {
        return;
    }
    if (!selectedActionId.value) {
        return;
    }

    editActionForm.patch(route('projects.actions-board.actions.update', [props.project.id, selectedActionId.value]), {
        preserveScroll: true,
        onSuccess: () => closeEditAction(),
    });
};

const onDragStart = (actionId) => {
    if (!canManage.value) {
        return;
    }
    window.__pan4aDraggedActionId = actionId;
    draggedActionId.value = actionId;
};

const onDropColumn = (targetStatus) => {
    if (!canManage.value) {
        return;
    }
    const actionId = window.__pan4aDraggedActionId;
    if (!actionId) {
        return;
    }
    const action = props.actions.find((item) => item.id === actionId);
    if (!action || action.status === targetStatus) {
        return;
    }
    updateField(action, 'status', targetStatus);
    window.__pan4aDraggedActionId = null;
    dragOverColumn.value = '';
    draggedActionId.value = null;
};

const onDragOverColumn = (columnKey) => {
    dragOverColumn.value = columnKey;
};

const onDragLeaveColumn = (columnKey) => {
    if (dragOverColumn.value === columnKey) {
        dragOverColumn.value = '';
    }
};

const priorityClass = (priority) => {
    return {
        low: 'bg-gray-100 text-gray-700',
        medium: 'bg-blue-100 text-blue-700',
        high: 'bg-orange-100 text-orange-700',
        critical: 'bg-red-100 text-red-700',
    }[priority] || 'bg-gray-100 text-gray-700';
};
</script>

<template>
    <Head :title="`Board Azioni - ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Board Azioni - {{ project.name }}
                </h2>
                <Link :href="route('projects.show', project.id)" class="text-sm text-indigo-600 hover:underline">
                    Torna alla commessa
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-5 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ flashSuccess }}</div>
                <div v-if="flashError" class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ flashError }}</div>

                <div class="grid grid-cols-2 gap-3 md:grid-cols-6">
                    <div class="rounded bg-white p-3 shadow"><p class="text-xs text-gray-500">Totali{{ hasActiveFilters ? ' (filtrate)' : '' }}</p><p class="text-lg font-semibold">{{ filteredKpi.total }}</p></div>
                    <div class="rounded bg-white p-3 shadow"><p class="text-xs text-gray-500">Da Fare</p><p class="text-lg font-semibold">{{ filteredKpi.todo }}</p></div>
                    <div class="rounded bg-white p-3 shadow"><p class="text-xs text-gray-500">In Corso</p><p class="text-lg font-semibold">{{ filteredKpi.in_progress }}</p></div>
                    <div class="rounded bg-white p-3 shadow"><p class="text-xs text-gray-500">Completate</p><p class="text-lg font-semibold">{{ filteredKpi.completed }}</p></div>
                    <div class="rounded bg-white p-3 shadow"><p class="text-xs text-gray-500">Critiche</p><p class="text-lg font-semibold text-red-700">{{ filteredKpi.critical }}</p></div>
                    <div class="rounded bg-white p-3 shadow"><p class="text-xs text-gray-500">Scadute</p><p class="text-lg font-semibold text-orange-700">{{ filteredKpi.overdue }}</p></div>
                </div>

                <div class="rounded border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                    <p class="font-semibold mb-1">Interventi da implementare (TO-BE)</p>
                    <p class="font-semibold">
                        Fase progetto attuale: {{ projectPhaseLabel }} | Stato progetto: {{ project.status || '-' }}
                    </p>
                    <p class="mt-1">
                        Significato campi rapidi nella card azione:
                        Stato = presa in carico/avanzamento del task;
                        Priorita = urgenza;
                        % = avanzamento operativo (0-100);
                        Data = scadenza prevista.
                    </p>
                </div>

                <form v-if="canManage" class="rounded bg-white p-4 shadow" @submit.prevent="createAction">
                    <p class="text-sm font-semibold text-gray-900">Nuova azione in programma</p>
                    <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-3">
                        <input v-model="newActionForm.title" type="text" placeholder="Titolo azione" class="rounded-md border-gray-300 text-sm" />
                        <input v-model="newActionForm.responsible" list="project-operators-list" type="text" placeholder="Chi deve fare cosa (assegnatario)" class="rounded-md border-gray-300 text-sm" />
                        <input v-model="newActionForm.role" list="project-roles-list" type="text" placeholder="Ruolo (es. PM, Tecnico, Compliance)" class="rounded-md border-gray-300 text-sm" />
                        <select v-model="newActionForm.priority" class="rounded-md border-gray-300 text-sm">
                            <option value="low">Bassa</option>
                            <option value="medium">Media</option>
                            <option value="high">Alta</option>
                            <option value="critical">Critica</option>
                        </select>
                        <select v-model="newActionForm.status" class="rounded-md border-gray-300 text-sm">
                            <option value="planned">Da fare</option>
                            <option value="in_progress">In corso</option>
                            <option value="completed">Completata</option>
                            <option value="cancelled">Bloccata</option>
                        </select>
                        <input v-model="newActionForm.due_date" type="date" min="1900-01-01" max="9999-12-31" class="rounded-md border-gray-300 text-sm" />
                        <textarea v-model="newActionForm.description" rows="2" class="md:col-span-3 rounded-md border-gray-300 text-sm" placeholder="Descrizione/step operativo" />
                    </div>
                    <InputError class="mt-2" :message="newActionForm.errors.title" />
                    <InputError class="mt-2" :message="newActionForm.errors.due_date" />
                    <button type="submit" class="mt-3 rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white" :disabled="newActionForm.processing">
                        Aggiungi azione
                    </button>
                </form>

                <div class="rounded bg-white p-4 shadow">
                    <p class="text-sm font-semibold text-gray-900">Filtri board</p>
                    <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-4 lg:grid-cols-8">
                        <select v-model="filters.process_prefix" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti i reparti</option>
                            <option v-for="prefix in processPrefixOptions" :key="prefix" :value="prefix">{{ prefix }}</option>
                        </select>
                        <input
                            v-model="filters.process_code"
                            type="text"
                            placeholder="Codice (es. UGA.PR08)"
                            class="rounded-md border-gray-300 text-sm uppercase"
                        />
                        <select v-model="filters.horizon" class="rounded-md border-gray-300 text-sm">
                            <option v-for="option in horizonOptions" :key="option.value" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                        <input v-model="filters.responsible" list="project-operators-list" type="text" placeholder="Assegnatario" class="rounded-md border-gray-300 text-sm" />
                        <input v-model="filters.role" list="project-roles-list" type="text" placeholder="Ruolo" class="rounded-md border-gray-300 text-sm" />
                        <select v-model="filters.priority" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutte le priorita</option>
                            <option value="low">Bassa</option>
                            <option value="medium">Media</option>
                            <option value="high">Alta</option>
                            <option value="critical">Critica</option>
                        </select>
                        <input v-model="filters.due_from" type="date" min="1900-01-01" max="9999-12-31" class="rounded-md border-gray-300 text-sm" />
                        <input v-model="filters.due_to" type="date" min="1900-01-01" max="9999-12-31" class="rounded-md border-gray-300 text-sm" />
                    </div>
                    <p v-if="hasActiveFilters" class="mt-2 text-xs text-indigo-700">
                        Visualizzate {{ filteredKpi.total }} azioni su {{ actions.length }} totali.
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-4">
                        <button type="button" class="text-sm text-slate-700 hover:underline" @click="resetFilters">
                            Azzera filtri
                        </button>
                        <template v-if="canManage">
                            <button type="button" class="text-sm text-indigo-700 hover:underline" @click="savePreset">Salva preset filtri</button>
                            <button type="button" class="text-sm text-indigo-700 hover:underline" @click="loadPreset">Carica preset filtri</button>
                        </template>
                    </div>
                </div>

                <div v-if="canManage" class="rounded bg-white p-4 shadow">
                    <p class="text-sm font-semibold text-gray-900">Aggiornamento massivo azioni selezionate</p>
                    <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-5">
                        <select v-model="bulkForm.status" class="rounded-md border-gray-300 text-sm">
                            <option value="">Stato (nessuna modifica)</option>
                            <option value="planned">Da fare</option>
                            <option value="in_progress">In corso</option>
                            <option value="completed">Completata</option>
                            <option value="cancelled">Bloccata</option>
                        </select>
                        <select v-model="bulkForm.priority" class="rounded-md border-gray-300 text-sm">
                            <option value="">Priorita (nessuna modifica)</option>
                            <option value="low">Bassa</option>
                            <option value="medium">Media</option>
                            <option value="high">Alta</option>
                            <option value="critical">Critica</option>
                        </select>
                        <input v-model="bulkForm.responsible" list="project-operators-list" type="text" placeholder="Assegnatario" class="rounded-md border-gray-300 text-sm" />
                        <input v-model="bulkForm.role" list="project-roles-list" type="text" placeholder="Ruolo" class="rounded-md border-gray-300 text-sm" />
                        <input v-model="bulkForm.due_date" type="date" min="1900-01-01" max="9999-12-31" class="rounded-md border-gray-300 text-sm" />
                    </div>
                    <InputError class="mt-2" :message="bulkForm.errors.due_date" />
                    <button type="button" class="mt-3 rounded bg-indigo-600 px-4 py-2 text-sm text-white" :disabled="bulkForm.processing || selectedActionIds.length === 0" @click="applyBulkUpdate">
                        Applica a {{ selectedActionIds.length }} azione/i
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-4">
                    <div
                        v-for="column in columns"
                        :key="column.key"
                        class="rounded bg-gray-50 p-3 transition"
                        :class="dragOverColumn === column.key ? 'ring-2 ring-indigo-400 bg-indigo-50' : ''"
                        @dragover.prevent
                        @dragover="onDragOverColumn(column.key)"
                        @dragleave="onDragLeaveColumn(column.key)"
                        @drop="onDropColumn(column.key)"
                    >
                        <p class="mb-3 text-sm font-semibold text-gray-800">{{ column.label }}</p>
                        <div class="space-y-3">
                            <div
                                v-for="action in actionsByStatus[column.key]"
                                :key="action.id"
                                class="rounded bg-white p-3 shadow transition"
                                :class="draggedActionId === action.id ? 'opacity-50' : ''"
                                :draggable="canManage"
                                @dragstart="onDragStart(action.id)"
                            >
                                <label v-if="canManage" class="mb-2 flex items-center gap-2 text-xs text-gray-600">
                                    <input type="checkbox" :checked="selectedActionIds.includes(action.id)" @change="toggleSelected(action.id)">
                                    Seleziona
                                </label>
                                <div class="flex items-start justify-between gap-2">
                                    <p class="text-sm font-semibold text-gray-900">{{ action.title }}</p>
                                    <span class="rounded px-2 py-0.5 text-xs font-medium" :class="priorityClass(action.priority)">
                                        {{ action.priority }}
                                    </span>
                                </div>
                                <p class="mt-1 text-xs text-gray-500">{{ action.description || '-' }}</p>
                                <p class="mt-1 text-xs text-gray-600">Giorni previsti: {{ action.planned_days ?? '-' }}</p>
                                <p class="text-xs text-gray-600">Codice processo: {{ action.contractual_scope || '-' }}</p>
                                <p class="text-xs text-gray-600">Orizzonte: {{ action.contractual_quote_item || '-' }}</p>
                                <p class="text-xs text-gray-600">Impatto: {{ action.expected_output || '-' }}</p>
                                <p class="mt-2 text-xs text-gray-600">Assegnato a: {{ action.responsible || '-' }} | Ruolo: {{ action.role || '-' }}</p>
                                <p class="text-xs text-gray-600">Scadenza: {{ action.due_date || '-' }}</p>

                                <div v-if="canManage" class="mt-2 grid grid-cols-2 gap-2">
                                    <div class="text-[10px] text-gray-500">Stato lavorazione</div>
                                    <div class="text-[10px] text-gray-500">Priorita` task</div>
                                    <select
                                        class="rounded-md border-gray-300 text-xs"
                                        :value="action.status"
                                        title="Stato del task: da fare, in corso, completata o bloccata"
                                        @change="updateField(action, 'status', $event.target.value)"
                                    >
                                        <option value="planned">Da fare</option>
                                        <option value="in_progress">In corso</option>
                                        <option value="completed">Completata</option>
                                        <option value="cancelled">Bloccata</option>
                                    </select>
                                    <select
                                        class="rounded-md border-gray-300 text-xs"
                                        :value="action.priority"
                                        title="Priorita del task: bassa, media, alta, critica"
                                        @change="updateField(action, 'priority', $event.target.value)"
                                    >
                                        <option value="low">Bassa</option>
                                        <option value="medium">Media</option>
                                        <option value="high">Alta</option>
                                        <option value="critical">Critica</option>
                                    </select>
                                    <div class="text-[10px] text-gray-500">Avanzamento %</div>
                                    <div class="text-[10px] text-gray-500">Data scadenza</div>
                                    <input
                                        class="rounded-md border-gray-300 text-xs"
                                        type="number"
                                        min="0"
                                        max="100"
                                        title="Avanzamento percentuale del task (0-100)"
                                        :value="action.progress_percentage"
                                        @change="updateField(action, 'progress_percentage', Number($event.target.value))"
                                    />
                                    <input
                                        class="rounded-md border-gray-300 text-xs"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        title="Scadenza prevista del task"
                                        :value="action.due_date || ''"
                                        @change="updateField(action, 'due_date', $event.target.value || null)"
                                    />
                                </div>
                                <div v-if="canManage" class="mt-2 grid grid-cols-2 gap-x-2 gap-y-1 text-[10px] text-gray-500">
                                    <p>Stato: indica se il task e` da fare, in corso o completato.</p>
                                    <p>Priorita`: definisce urgenza e ordine di lavorazione.</p>
                                    <p>%: avanzamento reale del task (0-100).</p>
                                    <p>Data: scadenza prevista per chiudere il task.</p>
                                </div>

                                <button v-if="canManage" type="button" class="mt-2 text-xs text-red-700 hover:underline" @click="removeAction(action.id)">
                                    Elimina
                                </button>
                                <button v-if="canManage" type="button" class="mt-2 ml-3 text-xs text-indigo-700 hover:underline" @click="openEditAction(action)">
                                    Modifica completa
                                </button>
                            </div>
                            <p v-if="actionsByStatus[column.key].length === 0" class="text-xs text-gray-500">Nessuna azione.</p>
                        </div>
                    </div>
                </div>

                <div class="rounded bg-white p-4 shadow">
                    <p class="text-sm font-semibold text-gray-900">Calendario scadenze</p>
                    <div class="mt-3 space-y-2">
                        <div v-for="item in calendarActions" :key="`calendar-${item.id}`" class="rounded border border-gray-200 p-2 text-sm">
                            <span class="font-medium">{{ item.due_date }}</span> - {{ item.title }} ({{ item.responsible || 'non assegnato' }})
                        </div>
                        <p v-if="calendarActions.length === 0" class="text-sm text-gray-500">Nessuna scadenza pianificata.</p>
                    </div>
                </div>

                <div v-if="selectedActionId" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <div class="w-full max-w-2xl rounded bg-white p-5 shadow-xl">
                        <div class="flex items-center justify-between">
                            <h3 class="text-base font-semibold text-gray-900">Modifica azione</h3>
                            <button type="button" class="text-sm text-gray-500 hover:text-gray-700" @click="closeEditAction">Chiudi</button>
                        </div>
                        <form class="mt-4 space-y-3" @submit.prevent="submitEditAction">
                            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                <input v-model="editActionForm.title" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Titolo" />
                                <input v-model="editActionForm.responsible" list="project-operators-list" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Assegnatario" />
                                <input v-model="editActionForm.role" list="project-roles-list" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Ruolo" />
                                <select v-model="editActionForm.priority" class="rounded-md border-gray-300 text-sm">
                                    <option value="low">Bassa</option>
                                    <option value="medium">Media</option>
                                    <option value="high">Alta</option>
                                    <option value="critical">Critica</option>
                                </select>
                                <select v-model="editActionForm.status" class="rounded-md border-gray-300 text-sm">
                                    <option value="planned">Da fare</option>
                                    <option value="in_progress">In corso</option>
                                    <option value="completed">Completata</option>
                                    <option value="cancelled">Bloccata</option>
                                </select>
                                <input v-model="editActionForm.progress_percentage" type="number" min="0" max="100" class="rounded-md border-gray-300 text-sm" placeholder="Avanzamento %" />
                                <input v-model="editActionForm.due_date" type="date" min="1900-01-01" max="9999-12-31" class="rounded-md border-gray-300 text-sm" />
                                <input v-model="editActionForm.completed_date" type="date" min="1900-01-01" max="9999-12-31" class="rounded-md border-gray-300 text-sm" />
                                <textarea v-model="editActionForm.description" rows="3" class="md:col-span-2 rounded-md border-gray-300 text-sm" placeholder="Descrizione" />
                            </div>
                            <InputError :message="editActionForm.errors.title" />
                            <InputError :message="editActionForm.errors.due_date" />
                            <InputError :message="editActionForm.errors.completed_date" />
                            <div class="flex justify-end gap-2">
                                <button type="button" class="rounded border border-gray-300 px-3 py-2 text-sm" @click="closeEditAction">Annulla</button>
                                <button type="submit" class="rounded bg-indigo-600 px-3 py-2 text-sm text-white" :disabled="editActionForm.processing">Salva</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <datalist id="project-operators-list">
            <option v-for="name in operatorNames" :key="`operator-name-${name}`" :value="name" />
        </datalist>
        <datalist id="project-roles-list">
            <option v-for="role in operatorRoles" :key="`operator-role-${role}`" :value="role" />
        </datalist>
    </AuthenticatedLayout>
</template>
