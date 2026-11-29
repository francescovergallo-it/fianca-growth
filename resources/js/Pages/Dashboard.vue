<script setup>
import FirstSteps from '@/Components/FirstSteps.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    projectRows: { type: Object, required: true },
    kpi: { type: Object, required: true },
    progressPolicy: { type: Object, required: true },
    filters: { type: Object, required: true },
    firstSteps: { type: Array, default: () => [] },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const showSuccess = ref(false);
const showError = ref(false);

watch(flashSuccess, (value) => {
    showSuccess.value = Boolean(value);
}, { immediate: true });

watch(flashError, (value) => {
    showError.value = Boolean(value);
}, { immediate: true });

const localFilters = reactive({
    status: props.filters.status || '',
    phase: props.filters.phase || '',
    worker: props.filters.worker || '',
    sort: props.filters.sort || 'newest',
    page: Number(props.filters.page || 1),
    per_page: Number(props.filters.per_page || 10),
});

const applyFilters = (overrides = {}) => {
    Object.assign(localFilters, overrides);
    router.get(route('dashboard'), localFilters, { preserveState: true, preserveScroll: true });
};

const resetFilters = () => {
    localFilters.status = '';
    localFilters.phase = '';
    localFilters.worker = '';
    localFilters.sort = 'newest';
    localFilters.page = 1;
    localFilters.per_page = 10;
    applyFilters();
};

const changePage = (page) => {
    applyFilters({ page });
};

const savePreset = () => {
    router.post(route('dashboard.preset.save'), {
        status: localFilters.status,
        phase: localFilters.phase,
        worker: localFilters.worker,
        sort: localFilters.sort,
        per_page: localFilters.per_page,
    }, { preserveScroll: true });
};

const loadPreset = () => {
    router.get(route('dashboard.preset.apply'));
};
</script>

<template>
    <Head title="Panoramica" />

    <AuthenticatedLayout>
        <template #header>
            <h2
                class="text-xl font-semibold leading-tight text-gray-800"
            >
                Panoramica progetti 4A
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-6 lg:px-8">
                <div v-if="showSuccess && flashSuccess" class="flex items-start justify-between gap-3 rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                    <span>{{ flashSuccess }}</span>
                    <button type="button" class="font-semibold text-green-800 hover:text-green-900" @click="showSuccess = false">
                        X
                    </button>
                </div>
                <div v-if="showError && flashError" class="flex items-start justify-between gap-3 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <span>{{ flashError }}</span>
                    <button type="button" class="font-semibold text-red-800 hover:text-red-900" @click="showError = false">
                        X
                    </button>
                </div>

                <FirstSteps v-if="firstSteps.length" :steps="firstSteps" />

                <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
                    <div class="rounded bg-white p-4 shadow">
                        <p class="text-xs uppercase text-gray-500">Progetti Totali</p>
                        <p class="text-2xl font-semibold text-gray-800">{{ kpi.projects_total }}</p>
                    </div>
                    <div class="rounded bg-white p-4 shadow">
                        <p class="text-xs uppercase text-gray-500">Monte Ore Totale</p>
                        <p class="text-2xl font-semibold text-gray-800">{{ kpi.hours_total }}</p>
                    </div>
                    <div class="rounded bg-white p-4 shadow">
                        <p class="text-xs uppercase text-gray-500">Sync in Corso</p>
                        <p class="text-2xl font-semibold text-blue-700">{{ kpi.sync_processing }}</p>
                    </div>
                    <div class="rounded bg-white p-4 shadow">
                        <p class="text-xs uppercase text-gray-500">Sync con Errori</p>
                        <p class="text-2xl font-semibold text-red-700">{{ kpi.sync_error }}</p>
                    </div>
                </div>

                <div class="rounded bg-white p-4 shadow">
                    <p class="text-sm font-semibold text-gray-800">Politica Avanzamento (%)</p>
                    <p class="text-sm text-gray-600">{{ progressPolicy.phase_weight }}</p>
                    <p class="text-sm text-gray-600">{{ progressPolicy.coverage_weight }}</p>
                    <p class="text-sm text-gray-600">{{ progressPolicy.actions_weight }}</p>
                </div>

                <div class="rounded bg-white p-4 shadow">
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-5">
                        <select v-model="localFilters.status" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti gli stati</option>
                            <option value="draft">Draft</option>
                            <option value="active">Active</option>
                            <option value="paused">Paused</option>
                            <option value="completed">Completed</option>
                            <option value="archived">Archived</option>
                        </select>
                        <select v-model="localFilters.phase" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutte le fasi</option>
                            <option value="ascolto">Ascolto</option>
                            <option value="analisi">Analisi</option>
                            <option value="azioni">Azioni</option>
                            <option value="assistenza">Assistenza</option>
                        </select>
                        <input v-model="localFilters.worker" type="text" placeholder="Consulente" class="rounded-md border-gray-300 text-sm" />
                        <select v-model="localFilters.sort" class="rounded-md border-gray-300 text-sm">
                            <option value="newest">Più recenti</option>
                            <option value="hours_desc">Ore decrescenti</option>
                            <option value="hours_asc">Ore crescenti</option>
                            <option value="progress_desc">Avanzamento decrescente</option>
                            <option value="progress_asc">Avanzamento crescente</option>
                        </select>
                        <div class="flex gap-2">
                            <button type="button" class="rounded bg-indigo-600 px-3 py-2 text-sm text-white" @click="applyFilters({ page: 1 })">Applica</button>
                            <button type="button" class="rounded border border-gray-300 px-3 py-2 text-sm text-gray-700" @click="resetFilters">Reset</button>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center gap-4">
                        <select v-model="localFilters.per_page" class="rounded-md border-gray-300 text-sm" @change="applyFilters({ page: 1 })">
                            <option :value="10">10 per pagina</option>
                            <option :value="25">25 per pagina</option>
                            <option :value="50">50 per pagina</option>
                        </select>
                        <button type="button" class="text-sm text-indigo-700 hover:underline" @click="savePreset">
                            Salva preset filtri
                        </button>
                        <button type="button" class="text-sm text-indigo-700 hover:underline" @click="loadPreset">
                            Carica preset filtri
                        </button>
                        <Link
                            :href="route('dashboard.export-csv', localFilters)"
                            class="text-sm text-blue-600 hover:underline"
                        >
                            Esporta CSV
                        </Link>
                        <Link
                            :href="route('dashboard.export-xlsx', localFilters)"
                            class="text-sm text-blue-600 hover:underline"
                        >
                            Esporta XLSX
                        </Link>
                    </div>
                </div>

                <div class="overflow-hidden rounded bg-white shadow">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Progetto</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Monte Ore</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Chi Sta Lavorando</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Avanzamento</th>
                                <th class="px-4 py-3 text-right text-xs uppercase text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="row in projectRows.data" :key="row.id">
                                <td class="px-4 py-3 text-sm text-gray-900">
                                    <p class="font-medium">{{ row.name }}</p>
                                    <p class="text-xs text-gray-500">{{ row.client_name }} - {{ row.current_phase }}</p>
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ row.total_hours }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    <span v-if="row.workers.length">{{ row.workers.join(', ') }}</span>
                                    <span v-else>-</span>
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    <div class="mb-1 h-2 w-full rounded bg-gray-100">
                                        <div class="h-2 rounded bg-indigo-600" :style="{ width: `${row.progress_percentage}%` }"></div>
                                    </div>
                                    <span class="text-xs text-gray-600">{{ row.progress_percentage }}%</span>
                                </td>
                                <td class="px-4 py-3 text-right text-sm">
                                    <Link :href="route('projects.show', row.id)" class="text-blue-600 hover:underline">
                                        Apri
                                    </Link>
                                </td>
                            </tr>
                            <tr v-if="projectRows.data.length === 0">
                                <td colspan="5" class="px-4 py-8 text-center text-sm text-gray-500">
                                    Nessun progetto del Metodo 4A. Si apre dalla scheda di un cliente.
                                    Per la finanza agevolata guarda il
                                    <Link :href="route('grants.dashboard')" class="font-semibold text-growth-700 underline">cruscotto delle pratiche</Link>.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="flex items-center justify-between rounded bg-white px-4 py-3 shadow">
                    <p class="text-sm text-gray-600">
                        Totale risultati: {{ projectRows.meta.total }} - Pagina {{ projectRows.meta.current_page }} di {{ projectRows.meta.last_page }}
                    </p>
                    <div class="flex gap-2">
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-3 py-1 text-sm text-gray-700 disabled:opacity-50"
                            :disabled="projectRows.meta.current_page <= 1"
                            @click="changePage(projectRows.meta.current_page - 1)"
                        >
                            Precedente
                        </button>
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-3 py-1 text-sm text-gray-700 disabled:opacity-50"
                            :disabled="projectRows.meta.current_page >= projectRows.meta.last_page"
                            @click="changePage(projectRows.meta.current_page + 1)"
                        >
                            Successiva
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
