<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    processCount: { type: Number, required: true },
    lastAiGeneratedAt: { type: String, default: null },
    interventions: { type: Array, required: true },
    kpi: { type: Object, required: true },
    areaOptions: { type: Array, required: true },
    processCodes: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
});

const page = usePage();
const canManage = computed(() => page.props.auth.user.role !== 'client');
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const localFilters = reactive({
    area_code: props.filters.area_code || '',
    priority_level: props.filters.priority_level || '',
    status: props.filters.status || '',
    operator_name: props.filters.operator_name || '',
});

const priorityMeta = {
    1: { label: 'Immediato', classes: 'bg-red-700 text-white', sub: '15 giorni' },
    2: { label: 'Breve termine', classes: 'bg-orange-600 text-white', sub: '30 giorni' },
    3: { label: 'Medio termine', classes: 'bg-yellow-700 text-white', sub: '90 giorni' },
    4: { label: 'Strutturale', classes: 'bg-green-800 text-white', sub: '6 mesi' },
};

const statusLabels = {
    proposed: 'Proposto',
    confirmed: 'Confermato',
    in_progress: 'In corso',
    done: 'Fatto',
    skipped: 'Saltato',
};

const operatorOptions = computed(() => {
    const names = new Set(props.interventions.map((i) => i.operator_name).filter(Boolean));
    return Array.from(names).sort();
});

const orderedItems = ref([...props.interventions].sort((a, b) => a.sequence_number - b.sequence_number));

watch(
    () => props.interventions,
    (items) => {
        orderedItems.value = [...items].sort((a, b) => a.sequence_number - b.sequence_number);
    },
    { deep: true }
);

const hasActiveFilters = computed(() =>
    Boolean(localFilters.area_code || localFilters.priority_level || localFilters.status || localFilters.operator_name)
);

const filteredInterventions = computed(() => {
    return orderedItems.value.filter((item) => {
        if (localFilters.area_code && item.area_code !== localFilters.area_code) return false;
        if (localFilters.priority_level && String(item.priority_level) !== String(localFilters.priority_level)) return false;
        if (localFilters.status && item.status !== localFilters.status) return false;
        if (localFilters.operator_name && item.operator_name !== localFilters.operator_name) return false;
        return true;
    });
});

const draggedId = ref(null);
const dragOverId = ref(null);

const onDragStart = (id) => {
    if (!canManage.value || hasActiveFilters.value) return;
    draggedId.value = id;
};

const onDragOver = (event, id) => {
    if (!canManage.value || hasActiveFilters.value) return;
    event.preventDefault();
    dragOverId.value = id;
};

const onDragLeave = () => {
    dragOverId.value = null;
};

const onDrop = (targetId) => {
    if (!canManage.value || hasActiveFilters.value || !draggedId.value || draggedId.value === targetId) {
        draggedId.value = null;
        dragOverId.value = null;
        return;
    }

    const list = [...orderedItems.value];
    const fromIndex = list.findIndex((item) => item.id === draggedId.value);
    const toIndex = list.findIndex((item) => item.id === targetId);
    if (fromIndex < 0 || toIndex < 0) {
        draggedId.value = null;
        dragOverId.value = null;
        return;
    }

    const [moved] = list.splice(fromIndex, 1);
    list.splice(toIndex, 0, moved);
    orderedItems.value = list;
    draggedId.value = null;
    dragOverId.value = null;

    router.post(route('projects.interventions.reorder', props.project.id), {
        order: list.map((item) => item.id),
    }, { preserveScroll: true });
};

const importMasterForm = useForm({});
const runImportMaster = () => {
    if (!confirm('Importare le 49 priorità MASTER? Gli interventi già importati verranno saltati.')) return;
    importMasterForm.post(route('projects.interventions.import-master', props.project.id), { preserveScroll: true });
};

const expandedId = ref(null);
const showManualModal = ref(false);
const showExportModal = ref(false);
const showGenerateConfirm = ref(false);

const generateForm = useForm({});
const manualForm = useForm({
    area_code: 'CGE',
    functional_area: 'Contabilità e Amministrazione Generale',
    process_codes: '',
    priority_level: 2,
    operator_name: '',
    title: '',
    body: '',
    rationale: '',
    deadline_date: '',
    status: 'proposed',
});

const exportForm = useForm({
    report_name: `Report ${new Date().toLocaleDateString('it-IT')} — Priorità intervento`,
    client_name: props.project.client_name || props.project.name,
    report_period: new Date().toLocaleDateString('it-IT', { month: 'long', year: 'numeric' }),
    consultant_note: '',
    filter_areas: props.areaOptions.map((a) => a.code),
    filter_levels: [1, 2, 3, 4],
    filter_status: [],
    confirmed_only: false,
});

const editForm = useForm({
    id: null,
    area_code: '',
    functional_area: '',
    process_codes: '',
    priority_level: 2,
    operator_name: '',
    title: '',
    body: '',
    rationale: '',
    deadline_date: '',
    status: 'proposed',
});

const applyFilters = () => {
    router.get(route('projects.interventions.index', props.project.id), { ...localFilters }, { preserveState: true, preserveScroll: true });
};

const filterByPriority = (level) => {
    localFilters.priority_level = localFilters.priority_level === String(level) ? '' : String(level);
    applyFilters();
};

const runGenerate = () => {
    generateForm.post(route('projects.interventions.generate', props.project.id), {
        preserveScroll: true,
        onFinish: () => { showGenerateConfirm.value = false; },
    });
};

const submitManual = () => {
    manualForm.post(route('projects.interventions.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => {
            showManualModal.value = false;
            manualForm.reset();
        },
    });
};

const openEdit = (item) => {
    editForm.id = item.id;
    editForm.area_code = item.area_code;
    editForm.functional_area = item.functional_area;
    editForm.process_codes = item.process_codes || '';
    editForm.priority_level = item.priority_level;
    editForm.operator_name = item.operator_name || '';
    editForm.title = item.title;
    editForm.body = item.body;
    editForm.rationale = item.rationale || '';
    editForm.deadline_date = item.deadline_date || '';
    editForm.status = item.status;
};

const submitEdit = () => {
    if (!editForm.id) return;
    editForm.patch(route('projects.interventions.update', [props.project.id, editForm.id]), {
        preserveScroll: true,
        onSuccess: () => editForm.reset(),
    });
};

const quickPatch = (item, field, value) => {
    router.patch(route('projects.interventions.update', [props.project.id, item.id]), {
        process_codes: item.process_codes || '',
        priority_level: field === 'priority_level' ? value : item.priority_level,
        functional_area: item.functional_area,
        area_code: item.area_code,
        operator_name: item.operator_name || '',
        title: item.title,
        body: item.body,
        rationale: item.rationale || '',
        deadline_date: item.deadline_date || '',
        status: field === 'status' ? value : item.status,
    }, { preserveScroll: true });
};

const removeItem = (item) => {
    if (!confirm(`Eliminare l'intervento "${item.title}"?`)) return;
    router.delete(route('projects.interventions.destroy', [props.project.id, item.id]), { preserveScroll: true });
};

const onAreaChange = (form) => {
    const found = props.areaOptions.find((a) => a.code === form.area_code);
    if (found) form.functional_area = found.label.replace(/^[A-Z]{2,3}\s—\s/, '');
};

const estimatedPdfPages = computed(() => {
    const count = filteredInterventions.value.length || props.interventions.length;
    return Math.max(2, Math.ceil(count / 3) + 2);
});

const submitExport = () => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = route('projects.interventions.export-pdf', props.project.id);
    form.target = '_blank';
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    if (token) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = '_token';
        input.value = token;
        form.appendChild(input);
    }
    Object.entries(exportForm.data()).forEach(([key, value]) => {
        if (Array.isArray(value)) {
            value.forEach((v) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = `${key}[]`;
                input.value = v;
                form.appendChild(input);
            });
        } else if (value !== null && value !== '') {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = key;
            input.value = value === true ? '1' : value === false ? '0' : value;
            form.appendChild(input);
        }
    });
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
    showExportModal.value = false;
};

const bulletsPreview = (body) => (body || '').split('\n').filter(Boolean);
</script>

<template>
    <Head :title="`Priorità di Intervento — ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">🎯 Priorità di Intervento</h2>
                    <p class="text-sm text-gray-500">{{ project.name }} · Fonte: mappatura processi ({{ processCount }} schede)</p>
                    <p v-if="lastAiGeneratedAt" class="text-xs text-gray-400">Ultima generazione AI: {{ lastAiGeneratedAt }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('projects.processes.index', project.id)" class="text-sm text-indigo-600 hover:underline">Mappatura Processi</Link>
                    <Link :href="route('projects.show', project.id)" class="text-sm text-indigo-600 hover:underline">Progetto</Link>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ flashSuccess }}</div>
                <div v-if="flashError" class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ flashError }}</div>

                <div v-if="canManage" class="flex flex-wrap gap-2">
                    <button type="button" class="rounded bg-indigo-700 px-4 py-2 text-sm font-medium text-white" @click="showGenerateConfirm = true">🤖 Genera con AI</button>
                    <button type="button" class="rounded border border-amber-600 bg-amber-50 px-4 py-2 text-sm font-medium text-amber-900 disabled:opacity-50" :disabled="importMasterForm.processing" @click="runImportMaster">📥 Importa 49 priorità MASTER</button>
                    <button type="button" class="rounded border border-gray-300 bg-white px-4 py-2 text-sm" @click="showManualModal = true">➕ Aggiungi manuale</button>
                    <button type="button" class="rounded border border-gray-300 bg-white px-4 py-2 text-sm" @click="showExportModal = true">📄 Esporta PDF</button>
                </div>
                <p v-if="canManage && hasActiveFilters" class="text-xs text-amber-700">Per riordinare con drag-and-drop, azzera i filtri.</p>

                <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                    <button
                        v-for="level in [1, 2, 3, 4]"
                        :key="level"
                        type="button"
                        class="rounded-lg p-4 text-center shadow-sm transition ring-2"
                        :class="[priorityMeta[level].classes, localFilters.priority_level === String(level) ? 'ring-white' : 'ring-transparent opacity-90 hover:opacity-100']"
                        @click="filterByPriority(level)"
                    >
                        <div class="text-3xl font-bold">{{ kpi[level] || 0 }}</div>
                        <div class="text-xs font-semibold uppercase">{{ priorityMeta[level].label }}</div>
                        <div class="text-[10px] opacity-80">{{ priorityMeta[level].sub }}</div>
                    </button>
                </div>

                <div class="flex flex-wrap gap-2 rounded border bg-white p-3 text-sm">
                    <select v-model="localFilters.area_code" class="rounded border-gray-300" @change="applyFilters">
                        <option value="">Tutti i reparti</option>
                        <option v-for="area in areaOptions" :key="area.code" :value="area.code">{{ area.label }}</option>
                    </select>
                    <select v-model="localFilters.status" class="rounded border-gray-300" @change="applyFilters">
                        <option value="">Tutti gli stati</option>
                        <option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <select v-model="localFilters.operator_name" class="rounded border-gray-300" @change="applyFilters">
                        <option value="">Tutti gli operatori</option>
                        <option v-for="name in operatorOptions" :key="name" :value="name">{{ name }}</option>
                    </select>
                    <span class="self-center text-gray-500">{{ filteredInterventions.length }} risultati</span>
                </div>

                <div class="overflow-hidden rounded border bg-white shadow-sm">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-3 py-2">#</th>
                                <th class="px-3 py-2">Codice</th>
                                <th class="px-3 py-2">Reparto</th>
                                <th class="px-3 py-2">Titolo</th>
                                <th class="px-3 py-2">Priorità</th>
                                <th class="px-3 py-2">Stato</th>
                                <th class="px-3 py-2">Azioni</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="item in filteredInterventions" :key="item.id">
                                <tr
                                    class="border-t hover:bg-gray-50"
                                    :class="{
                                        'opacity-50': draggedId === item.id,
                                        'bg-indigo-50 ring-1 ring-inset ring-indigo-300': dragOverId === item.id,
                                    }"
                                    :draggable="canManage && !hasActiveFilters"
                                    @dragstart="onDragStart(item.id)"
                                    @dragover="onDragOver($event, item.id)"
                                    @dragleave="onDragLeave"
                                    @drop="onDrop(item.id)"
                                    @dragend="draggedId = null; dragOverId = null"
                                >
                                    <td class="cursor-grab px-3 py-2 font-mono active:cursor-grabbing" title="Trascina per riordinare">
                                        <span v-if="canManage && !hasActiveFilters" class="mr-1 text-gray-400">⋮⋮</span>
                                        {{ String(item.sequence_number).padStart(2, '0') }}
                                    </td>
                                    <td class="px-3 py-2 text-indigo-700">{{ item.process_codes || '—' }}</td>
                                    <td class="px-3 py-2">{{ item.area_code }}</td>
                                    <td class="px-3 py-2">
                                        <button type="button" class="text-left font-medium hover:underline" @click="expandedId = expandedId === item.id ? null : item.id">{{ item.title }}</button>
                                    </td>
                                    <td class="px-3 py-2">
                                        <select
                                            v-if="canManage"
                                            class="rounded px-2 py-1 text-xs text-white"
                                            :class="priorityMeta[item.priority_level]?.classes"
                                            :value="item.priority_level"
                                            @change="quickPatch(item, 'priority_level', Number($event.target.value))"
                                        >
                                            <option v-for="lvl in [1,2,3,4]" :key="lvl" :value="lvl">{{ priorityMeta[lvl].label }}</option>
                                        </select>
                                    </td>
                                    <td class="px-3 py-2">
                                        <select
                                            v-if="canManage"
                                            class="rounded border-gray-300 text-xs"
                                            :value="item.status"
                                            @change="quickPatch(item, 'status', $event.target.value)"
                                        >
                                            <option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }}</option>
                                        </select>
                                    </td>
                                    <td class="px-3 py-2">
                                        <button v-if="canManage" type="button" class="text-indigo-600 hover:underline" @click="openEdit(item)">Modifica</button>
                                        <button v-if="canManage" type="button" class="ml-2 text-red-600 hover:underline" @click="removeItem(item)">Elimina</button>
                                    </td>
                                </tr>
                                <tr v-if="expandedId === item.id" class="bg-slate-50">
                                    <td colspan="7" class="px-6 py-3 text-xs text-gray-700">
                                        <p v-if="item.rationale" class="mb-2 italic">{{ item.rationale }}</p>
                                        <ul class="list-inside list-disc space-y-1">
                                            <li v-for="(line, idx) in bulletsPreview(item.body)" :key="idx">{{ line }}</li>
                                        </ul>
                                    </td>
                                </tr>
                            </template>
                            <tr v-if="filteredInterventions.length === 0">
                                <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                    Nessun intervento. Carica le schede processo e clicca «Genera con AI».
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="editForm.id" class="rounded border border-indigo-200 bg-indigo-50 p-4">
                    <p class="mb-2 font-semibold text-indigo-900">Modifica intervento #{{ editForm.id }}</p>
                    <div class="grid gap-2 md:grid-cols-2">
                        <input v-model="editForm.title" class="rounded border-gray-300" placeholder="Titolo" />
                        <select v-model="editForm.area_code" class="rounded border-gray-300" @change="onAreaChange(editForm)">
                            <option v-for="area in areaOptions" :key="area.code" :value="area.code">{{ area.label }}</option>
                        </select>
                        <textarea v-model="editForm.body" rows="4" class="md:col-span-2 rounded border-gray-300" placeholder="Bullet (uno per riga)" />
                        <input v-model="editForm.rationale" class="md:col-span-2 rounded border-gray-300" placeholder="Motivazione" />
                    </div>
                    <PrimaryButton class="mt-2" :disabled="editForm.processing" @click="submitEdit">Salva modifiche</PrimaryButton>
                </div>
            </div>
        </div>

        <div v-if="showGenerateConfirm" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="max-w-md rounded-lg bg-white p-6 shadow-xl">
                <h3 class="text-lg font-semibold">Genera con AI</h3>
                <p class="mt-2 text-sm text-gray-600">Verranno analizzate {{ processCount }} schede. Gli interventi «Proposto» generati dall'AI saranno sostituiti; quelli confermati o manuali saranno preservati.</p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="rounded border px-3 py-2 text-sm" @click="showGenerateConfirm = false">Annulla</button>
                    <button type="button" class="rounded bg-indigo-700 px-3 py-2 text-sm text-white disabled:opacity-50" :disabled="generateForm.processing" @click="runGenerate">Avvia generazione</button>
                </div>
            </div>
        </div>

        <div v-if="showManualModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-lg bg-white p-6 shadow-xl">
                <h3 class="text-lg font-semibold">Aggiungi intervento manuale</h3>
                <div class="mt-3 space-y-2">
                    <select v-model="manualForm.area_code" class="w-full rounded border-gray-300" @change="onAreaChange(manualForm)">
                        <option v-for="area in areaOptions" :key="area.code" :value="area.code">{{ area.label }}</option>
                    </select>
                    <input v-model="manualForm.process_codes" class="w-full rounded border-gray-300" placeholder="Codice processo (opz.)" />
                    <select v-model="manualForm.priority_level" class="w-full rounded border-gray-300">
                        <option v-for="lvl in [1,2,3,4]" :key="lvl" :value="lvl">{{ priorityMeta[lvl].label }}</option>
                    </select>
                    <input v-model="manualForm.title" class="w-full rounded border-gray-300" placeholder="Titolo" />
                    <textarea v-model="manualForm.body" rows="4" class="w-full rounded border-gray-300" placeholder="Bullet points (uno per riga, max 4)" />
                    <input v-model="manualForm.rationale" class="w-full rounded border-gray-300" placeholder="Motivazione (opz.)" />
                    <InputError :message="manualForm.errors.title" />
                </div>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="rounded border px-3 py-2 text-sm" @click="showManualModal = false">Annulla</button>
                    <PrimaryButton :disabled="manualForm.processing" @click="submitManual">Salva</PrimaryButton>
                </div>
            </div>
        </div>

        <div v-if="showExportModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-lg bg-white p-6 shadow-xl">
                <h3 class="text-lg font-semibold">Esporta PDF</h3>
                <div class="mt-3 space-y-2 text-sm">
                    <input v-model="exportForm.report_name" class="w-full rounded border-gray-300" placeholder="Nome report" />
                    <input v-model="exportForm.client_name" class="w-full rounded border-gray-300" placeholder="Cliente" />
                    <input v-model="exportForm.report_period" class="w-full rounded border-gray-300" placeholder="Periodo" />
                    <textarea v-model="exportForm.consultant_note" rows="3" class="w-full rounded border-gray-300" placeholder="Nota consulente (opz.)" />
                    <p class="text-xs text-gray-500">Preview: ~{{ estimatedPdfPages }} pagine</p>
                </div>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="rounded border px-3 py-2 text-sm" @click="showExportModal = false">Annulla</button>
                    <PrimaryButton @click="submitExport">Genera e scarica</PrimaryButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
