<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps({
    project: {
        type: Object,
        required: true,
    },
    sites: {
        type: Array,
        required: true,
    },
    processes: {
        type: Array,
        required: true,
    },
    orgCharts: {
        type: Array,
        required: true,
    },
    operators: {
        type: Array,
        required: true,
    },
    latestAssistantReview: {
        type: Object,
        default: null,
    },
    latestOrgRoleSuggestion: {
        type: Object,
        default: null,
    },
    latestGeneratedOrgChart: {
        type: Object,
        default: null,
    },
    latestHoldingOrgChart: {
        type: Object,
        default: null,
    },
    quickDashboard: {
        type: Object,
        required: true,
    },
});
const page = usePage();
const canManage = computed(() => page.props.auth.user.role !== 'client');
const flashError = computed(() => page.props.flash?.error || '');
const flashSuccess = computed(() => page.props.flash?.success || '');

const form = useForm({
    org_chart_id: '',
    operator_id: '',
    kind: 'process',
    code: '',
    parent_process_id: '',
    area: 'operativo',
    name: '',
    operator_name: '',
    functional_area: '',
    geographic_area: '',
    target_customers: '',
    requests_summary: '',
    recurring_tasks: '',
    trigger_event: '',
    participants_by_step: '',
    documents_modules: '',
    improvement_opportunities: '',
    description: '',
    owner_role: '',
    has_written_procedure: 'no',
    input_description: '',
    output_description: '',
    tools_used: '',
    criticalities: '',
    site_id: '',
    is_centralized: true,
    consultant_observations: '',
});
const assistForm = useForm({
    focus: '',
    draft: {},
});
const orgChartForm = useForm({
    document: null,
    notes: '',
});
const generateOrgChartForm = useForm({
    focus: '',
});
const generateHoldingOrgChartForm = useForm({
    focus: '',
});
const codingConventionForm = useForm({
    process_coding_convention: props.project.process_coding_convention || '',
});
const ownerSuggestionForm = useForm({
    org_chart_id: '',
    process_name: '',
    process_area: '',
    focus: '',
});
const operatorForm = useForm({
    full_name: '',
    role: '',
    department: '',
    is_active: true,
    notes: '',
});
const operatorEditForm = useForm({
    full_name: '',
    role: '',
    department: '',
    is_active: true,
    notes: '',
});
const editingProcessId = ref(null);
const editingOperatorId = ref(null);
const redrawnEditForm = useForm({
    svg: '',
});
const showFullIndexCard = ref(false);
const editingRedrawnChartId = ref(null);
const previewRedrawnUrl = ref('');
const showRedrawReadyToast = ref(false);
let redrawRefreshTimer = null;
const hasOrgChart = computed(() => (props.orgCharts || []).length > 0);
const activeOperators = computed(() => (props.operators || []).filter((item) => item.is_active));
const availableParentProcesses = computed(() => (props.processes || []).filter((item) => item.kind === 'process'));
const selectedOperator = computed(() => activeOperators.value.find((item) => String(item.id) === String(form.operator_id)) || null);
const hasPendingRedraw = computed(() => (props.orgCharts || []).some((item) => item.redraw_status === 'pending'));
const bestOrgChartId = computed(() => {
    const readyChart = (props.orgCharts || []).find((item) => item.has_redrawn);
    return readyChart ? readyChart.id : '';
});
const processFilters = ref({
    area: '',
    department: '',
    figure: '',
    operator: '',
    procedure: '',
});
const processSort = ref({
    field: 'process_number',
    direction: 'asc',
});
const processPage = ref(1);
const processPerPage = ref(10);
const exportFilters = ref({
    area: '',
    department: '',
    figure: '',
    operator: '',
    procedure: '',
});
const validationExportOperatorId = ref('');
const validationExportOperators = computed(() => {
    const mappedOperatorIds = new Set(
        (props.processes || [])
            .map((item) => item.operator_id)
            .filter((value) => value !== null && value !== undefined && value !== ''),
    );

    return (props.operators || []).filter((operator) => operator.is_active || mappedOperatorIds.has(operator.id));
});
const validationExportPdfHref = computed(() => {
    if (!validationExportOperatorId.value) {
        return '#';
    }

    return route('projects.processes.validation-export.pdf', {
        project: props.project.id,
        operator: validationExportOperatorId.value,
    });
});
const validationExportWordHref = computed(() => {
    if (!validationExportOperatorId.value) {
        return '#';
    }

    return route('projects.processes.validation-export.word', {
        project: props.project.id,
        operator: validationExportOperatorId.value,
    });
});
const validationExportBundleHref = computed(() => route('projects.processes.validation-export.bundle', {
    project: props.project.id,
    format: 'both',
}));
const processFilterOptions = computed(() => {
    const areas = Array.from(new Set((props.processes || []).map((item) => item.area).filter((value) => typeof value === 'string' && value.trim() !== '')));
    const departments = Array.from(new Set((props.processes || []).map((item) => item.department).filter((value) => typeof value === 'string' && value.trim() !== '')));
    const figures = Array.from(new Set((props.processes || []).map((item) => item.owner_role).filter((value) => typeof value === 'string' && value.trim() !== '')));
    const operators = Array.from(new Set((props.processes || []).map((item) => item.operator_name).filter((value) => typeof value === 'string' && value.trim() !== '')));
    return { areas, departments, figures, operators };
});
const indexRows = computed(() => [...(props.processes || [])].sort((a, b) => Number(a.process_number || 0) - Number(b.process_number || 0)));
const filteredProcesses = computed(() => {
    return (props.processes || []).filter((item) => {
        if (processFilters.value.area && item.area !== processFilters.value.area) {
            return false;
        }
        if (processFilters.value.department && item.department !== processFilters.value.department) {
            return false;
        }
        if (processFilters.value.figure && item.owner_role !== processFilters.value.figure) {
            return false;
        }
        if (processFilters.value.operator && item.operator_name !== processFilters.value.operator) {
            return false;
        }
        if (processFilters.value.procedure && item.has_written_procedure !== processFilters.value.procedure) {
            return false;
        }
        return true;
    });
});
const sortedProcesses = computed(() => {
    const list = [...filteredProcesses.value];
    const field = processSort.value.field;
    const direction = processSort.value.direction === 'desc' ? -1 : 1;

    list.sort((a, b) => {
        if (field === 'process_number') {
            const aValue = Number.parseInt(String(a.process_number ?? 0), 10);
            const bValue = Number.parseInt(String(b.process_number ?? 0), 10);
            return (aValue - bValue) * direction;
        }

        const aValue = String(a.name || '').toLowerCase();
        const bValue = String(b.name || '').toLowerCase();
        if (aValue < bValue) {
            return -1 * direction;
        }
        if (aValue > bValue) {
            return 1 * direction;
        }
        return 0;
    });

    return list;
});
const totalProcessPages = computed(() => {
    const total = sortedProcesses.value.length;
    return total > 0 ? Math.ceil(total / processPerPage.value) : 1;
});
const paginatedProcesses = computed(() => {
    const start = (processPage.value - 1) * processPerPage.value;
    const end = start + processPerPage.value;
    return sortedProcesses.value.slice(start, end);
});
const processPageStart = computed(() => {
    if (sortedProcesses.value.length === 0) {
        return 0;
    }
    return (processPage.value - 1) * processPerPage.value + 1;
});
const processPageEnd = computed(() => {
    if (sortedProcesses.value.length === 0) {
        return 0;
    }
    return Math.min(processPage.value * processPerPage.value, sortedProcesses.value.length);
});
const visibleProcessPageNumbers = computed(() => {
    const total = totalProcessPages.value;
    const current = processPage.value;
    const start = Math.max(1, current - 2);
    const end = Math.min(total, start + 4);
    const adjustedStart = Math.max(1, end - 4);
    const pages = [];
    for (let pageNumber = adjustedStart; pageNumber <= end; pageNumber += 1) {
        pages.push(pageNumber);
    }
    return pages;
});
const procedureStatusMeta = computed(() => {
    const value = form.has_written_procedure;
    if (value === 'yes') {
        return { label: 'Procedura presente', classes: 'border-green-200 bg-green-50 text-green-700' };
    }
    if (value === 'partial') {
        return { label: 'Procedura parziale', classes: 'border-amber-200 bg-amber-50 text-amber-700' };
    }
    return { label: 'Procedura non formalizzata', classes: 'border-red-200 bg-red-50 text-red-700' };
});
const resetProcessFilters = () => {
    processFilters.value = {
        area: '',
        department: '',
        figure: '',
        operator: '',
        procedure: '',
    };
};
const goToProcessPage = (pageNumber) => {
    const safePage = Math.min(Math.max(1, pageNumber), totalProcessPages.value);
    processPage.value = safePage;
};
const exportPdfHref = computed(() => {
    const params = {
        project: props.project.id,
        area: exportFilters.value.area || undefined,
        department: exportFilters.value.department || undefined,
        figure: exportFilters.value.figure || undefined,
        operator: exportFilters.value.operator || undefined,
        procedure: exportFilters.value.procedure || undefined,
        mode: 'full',
    };
    return route('projects.processes.export-pdf', params);
});
const exportPdfCompactHref = computed(() => {
    const params = {
        project: props.project.id,
        area: exportFilters.value.area || undefined,
        department: exportFilters.value.department || undefined,
        figure: exportFilters.value.figure || undefined,
        operator: exportFilters.value.operator || undefined,
        procedure: exportFilters.value.procedure || undefined,
        mode: 'compact',
    };
    return route('projects.processes.export-pdf', params);
});
const resetExportFilters = () => {
    exportFilters.value = {
        area: '',
        department: '',
        figure: '',
        operator: '',
        procedure: '',
    };
};
const saveCodingConvention = (projectId) => {
    if (!canManage.value) {
        return;
    }

    codingConventionForm.post(route('projects.processes.coding-convention.update', { project: projectId }), {
        preserveScroll: true,
    });
};
const toggleProcessSort = (field) => {
    if (processSort.value.field === field) {
        processSort.value.direction = processSort.value.direction === 'asc' ? 'desc' : 'asc';
        return;
    }

    processSort.value.field = field;
    processSort.value.direction = 'asc';
};
const processSortIndicator = (field) => {
    if (processSort.value.field !== field) {
        return '';
    }
    return processSort.value.direction === 'asc' ? '▲' : '▼';
};

const submit = (projectId) => {
    const onSuccess = () => {
        form.reset(
            'kind',
            'code',
            'parent_process_id',
            'name',
            'operator_name',
            'functional_area',
            'geographic_area',
            'target_customers',
            'requests_summary',
            'recurring_tasks',
            'trigger_event',
            'participants_by_step',
            'documents_modules',
            'improvement_opportunities',
            'description',
            'owner_role',
            'input_description',
            'output_description',
            'tools_used',
            'criticalities',
            'consultant_observations',
        );
        editingProcessId.value = null;
        form.kind = 'process';
        form.code = '';
        form.parent_process_id = '';
    };

    if (editingProcessId.value) {
        form.patch(route('projects.processes.update', [projectId, editingProcessId.value]), {
            preserveScroll: true,
            onSuccess,
        });
        return;
    }

    form.post(route('projects.processes.store', projectId), {
        preserveScroll: true,
        onSuccess,
    });
};

const startEditProcess = (process) => {
    editingProcessId.value = process.id;
    form.org_chart_id = process.org_chart_id ? String(process.org_chart_id) : '';
    form.operator_id = process.operator_id ? String(process.operator_id) : '';
    form.kind = process.kind || 'process';
    form.code = process.code || '';
    form.parent_process_id = process.parent_process_id ? String(process.parent_process_id) : '';
    form.area = process.area || 'operativo';
    form.name = process.name || '';
    form.operator_name = process.operator_name || '';
    form.functional_area = process.functional_area || '';
    form.geographic_area = process.geographic_area || '';
    form.target_customers = process.target_customers || '';
    form.requests_summary = process.requests_summary || '';
    form.recurring_tasks = process.recurring_tasks || '';
    form.trigger_event = process.trigger_event || '';
    form.participants_by_step = process.participants_by_step || '';
    form.documents_modules = process.documents_modules || '';
    form.improvement_opportunities = process.improvement_opportunities || '';
    form.description = process.description || '';
    form.owner_role = process.owner_role || '';
    form.has_written_procedure = process.has_written_procedure || 'no';
    form.input_description = process.input_description || '';
    form.output_description = process.output_description || '';
    form.tools_used = process.tools_used || '';
    form.criticalities = process.criticalities || '';
    form.site_id = process.site_id ? String(process.site_id) : '';
    form.is_centralized = process.is_centralized !== false;
    form.consultant_observations = process.consultant_observations || '';
};

const cancelEditProcess = () => {
    editingProcessId.value = null;
    form.reset(
        'kind',
        'code',
        'parent_process_id',
        'name',
        'operator_name',
        'functional_area',
        'geographic_area',
        'target_customers',
        'requests_summary',
        'recurring_tasks',
        'trigger_event',
        'participants_by_step',
        'documents_modules',
        'improvement_opportunities',
        'description',
        'owner_role',
        'input_description',
        'output_description',
        'tools_used',
        'criticalities',
        'consultant_observations',
    );
    form.operator_id = '';
    form.kind = 'process';
    form.code = '';
    form.parent_process_id = '';
    form.site_id = '';
    form.is_centralized = true;
    form.has_written_procedure = 'no';
};

const askGeminiProcessSupport = (projectId) => {
    assistForm.draft = {
        org_chart_id: form.org_chart_id,
        area: form.area,
        name: form.name,
        operator_name: form.operator_name,
        owner_role: form.owner_role,
        functional_area: form.functional_area,
        geographic_area: form.geographic_area,
        target_customers: form.target_customers,
        requests_summary: form.requests_summary,
        recurring_tasks: form.recurring_tasks,
        trigger_event: form.trigger_event,
        participants_by_step: form.participants_by_step,
        has_written_procedure: form.has_written_procedure,
        description: form.description,
        input_description: form.input_description,
        output_description: form.output_description,
        tools_used: form.tools_used,
        documents_modules: form.documents_modules,
        criticalities: form.criticalities,
        consultant_observations: form.consultant_observations,
        improvement_opportunities: form.improvement_opportunities,
    };

    assistForm.post(route('projects.processes.assist', projectId), {
        preserveScroll: true,
    });
};

const uploadOrgChart = (projectId) => {
    if (!canManage.value || !orgChartForm.document) {
        return;
    }

    orgChartForm.post(route('projects.processes.org-chart.upload', projectId), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => orgChartForm.reset(),
    });
};

const generateNewOrgChart = (projectId) => {
    if (!canManage.value) {
        return;
    }

    generateOrgChartForm.post(route('projects.processes.org-chart.generate', projectId), {
        preserveScroll: true,
        onSuccess: () => generateOrgChartForm.reset('focus'),
    });
};

const generateHoldingOrgChart = (projectId) => {
    if (!canManage.value) {
        return;
    }

    generateHoldingOrgChartForm.post(route('projects.processes.org-chart.generate-holding', projectId), {
        preserveScroll: true,
        onSuccess: () => generateHoldingOrgChartForm.reset('focus'),
    });
};

const deleteOrgChart = (projectId, chart) => {
    if (!canManage.value) {
        return;
    }

    if (!confirm(`Confermi eliminazione organigramma "${chart.original_filename}"?`)) {
        return;
    }

    router.delete(route('projects.processes.org-chart.delete', [projectId, chart.id]), {
        preserveScroll: true,
    });
};

const suggestOwnerFromOrgChart = (projectId) => {
    if (!canManage.value || !ownerSuggestionForm.org_chart_id || !ownerSuggestionForm.process_name) {
        return;
    }

    ownerSuggestionForm.post(route('projects.processes.org-chart.suggest-owner', projectId), {
        preserveScroll: true,
    });
};

const createOperator = (projectId) => {
    operatorForm.post(route('projects.processes.operators.store', projectId), {
        preserveScroll: true,
        onSuccess: () => operatorForm.reset(),
    });
};

const startEditOperator = (operator) => {
    operatorEditForm.reset();
    editingOperatorId.value = operator.id;
    operatorEditForm.full_name = operator.full_name || '';
    operatorEditForm.role = operator.role || '';
    operatorEditForm.department = operator.department || '';
    operatorEditForm.is_active = operator.is_active !== false;
    operatorEditForm.notes = operator.notes || '';
};

const saveEditOperator = (projectId) => {
    if (!editingOperatorId.value) {
        return;
    }

    operatorEditForm.patch(route('projects.processes.operators.update', [projectId, editingOperatorId.value]), {
        preserveScroll: true,
        onSuccess: () => {
            operatorEditForm.reset();
            editingOperatorId.value = null;
        },
    });
};

const cancelEditOperator = () => {
    operatorEditForm.reset();
    editingOperatorId.value = null;
};

const deleteOperator = (projectId, operator) => {
    if (!confirm(`Confermi eliminazione operatore "${operator.full_name}"?`)) {
        return;
    }

    router.delete(route('projects.processes.operators.delete', [projectId, operator.id]), {
        preserveScroll: true,
    });
};
const retryRedrawn = (projectId, chartId) => {
    router.post(route('projects.processes.org-chart.retry-redrawn', [projectId, chartId]), {}, {
        preserveScroll: true,
    });
};
const refreshOrgCharts = () => {
    router.reload({
        only: ['orgCharts'],
        preserveScroll: true,
        preserveState: true,
    });
};

const parsedAssistantReview = computed(() => {
    const raw = props.latestAssistantReview?.response_received;
    if (!raw || typeof raw !== 'string') {
        return null;
    }

    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
});

const hasImprovedTexts = computed(() => {
    const texts = parsedAssistantReview.value?.improved_texts;
    return !!texts && typeof texts === 'object' && Object.keys(texts).length > 0;
});

const parsedOrgRoleSuggestion = computed(() => {
    const raw = props.latestOrgRoleSuggestion?.response_received;
    if (!raw || typeof raw !== 'string') {
        return null;
    }

    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
});

const parsedGeneratedOrgChart = computed(() => {
    const raw = props.latestGeneratedOrgChart?.response_received;
    if (!raw || typeof raw !== 'string') {
        return null;
    }

    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
});

const parsedHoldingOrgChart = computed(() => {
    const raw = props.latestHoldingOrgChart?.response_received;
    if (!raw || typeof raw !== 'string') {
        return null;
    }

    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
});

const confidenceMeta = computed(() => {
    const raw = parsedOrgRoleSuggestion.value?.confidence;
    const value = Number.parseInt(String(raw ?? ''), 10);
    if (!Number.isFinite(value)) {
        return null;
    }

    if (value >= 80) {
        return {
            value,
            label: 'Alta confidenza',
            classes: 'border-green-200 bg-green-50 text-green-700',
        };
    }

    if (value >= 55) {
        return {
            value,
            label: 'Media confidenza',
            classes: 'border-amber-200 bg-amber-50 text-amber-700',
        };
    }

    return {
        value,
        label: 'Bassa confidenza',
        classes: 'border-red-200 bg-red-50 text-red-700',
    };
});

const applyOwnerSuggestion = () => {
    const confidence = confidenceMeta.value?.value ?? null;
    if (Number.isFinite(confidence) && confidence < 40) {
        return;
    }

    if (Number.isFinite(confidence) && confidence < 55) {
        const confirmed = confirm('Confidenza bassa. Confermi comunque l\'applicazione del suggerimento?');
        if (!confirmed) {
            return;
        }
    }

    const suggestedOperator = parsedOrgRoleSuggestion.value?.suggested_operator_name;

    if (typeof suggestedOperator === 'string' && suggestedOperator.trim() !== '') {
        const match = activeOperators.value.find((item) => item.full_name.toLowerCase() === suggestedOperator.trim().toLowerCase());
        if (match) {
            form.operator_id = String(match.id);
        }
    }
};

const applySuggestedCorrections = () => {
    const improvedTexts = parsedAssistantReview.value?.improved_texts;
    if (!improvedTexts || typeof improvedTexts !== 'object') {
        return;
    }

    const formKeys = Object.keys(form.data());
    for (const [key, value] of Object.entries(improvedTexts)) {
        if (!formKeys.includes(key)) {
            continue;
        }

        if (typeof value === 'string') {
            form[key] = value;
        } else if (typeof value === 'number' || typeof value === 'boolean') {
            form[key] = value;
        }
    }
};

const startRedrawnEdit = (chart) => {
    editingRedrawnChartId.value = chart.id;
    redrawnEditForm.svg = chart.redrawn_svg || '';
    redrawnEditForm.clearErrors();
};

const cancelRedrawnEdit = () => {
    editingRedrawnChartId.value = null;
    redrawnEditForm.reset();
};
const openRedrawnPreview = (url) => {
    previewRedrawnUrl.value = typeof url === 'string' ? url : '';
};
const closeRedrawnPreview = () => {
    previewRedrawnUrl.value = '';
};

const saveRedrawnEdit = (projectId, chartId) => {
    redrawnEditForm.patch(route('projects.processes.org-chart.redrawn.update', [projectId, chartId]), {
        preserveScroll: true,
        onSuccess: () => {
            showRedrawReadyToast.value = true;
            cancelRedrawnEdit();
        },
    });
};

const refreshRedrawStatus = () => {
    router.reload({
        only: ['orgCharts'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            if (!hasPendingRedraw.value) {
                showRedrawReadyToast.value = true;
            }
        },
    });
};

onMounted(() => {
    if (!hasPendingRedraw.value) {
        return;
    }

    redrawRefreshTimer = setInterval(refreshRedrawStatus, 5000);
});

watch(hasPendingRedraw, (value) => {
    if (value && !redrawRefreshTimer) {
        redrawRefreshTimer = setInterval(refreshRedrawStatus, 5000);
        return;
    }

    if (!value && redrawRefreshTimer) {
        clearInterval(redrawRefreshTimer);
        redrawRefreshTimer = null;
    }
});

watch(selectedOperator, (operator) => {
    if (!operator) {
        return;
    }

    form.owner_role = operator.role || '';
    form.functional_area = operator.department || '';
});
watch([processFilters, processSort, processPerPage], () => {
    processPage.value = 1;
}, { deep: true });
watch(totalProcessPages, (value) => {
    if (processPage.value > value) {
        processPage.value = value;
    }
});

onUnmounted(() => {
    if (redrawRefreshTimer) {
        clearInterval(redrawRefreshTimer);
        redrawRefreshTimer = null;
    }
});

watch(() => props.orgCharts, (charts) => {
    if (!Array.isArray(charts) || charts.length === 0) {
        return;
    }

    if (!form.org_chart_id && bestOrgChartId.value) {
        form.org_chart_id = bestOrgChartId.value;
    }
    if (!ownerSuggestionForm.org_chart_id && bestOrgChartId.value) {
        ownerSuggestionForm.org_chart_id = bestOrgChartId.value;
    }
}, { immediate: true });
watch(validationExportOperators, (operators) => {
    if (!validationExportOperatorId.value && operators.length > 0) {
        validationExportOperatorId.value = String(operators[0].id);
    }
}, { immediate: true });
</script>

<template>
    <Head :title="`Processi - ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Mappatura Processi - {{ project.name }}</h2>
                <div class="flex items-center gap-4">
                    <Link :href="route('projects.interventions.index', project.id)" class="text-sm font-semibold text-amber-700 hover:underline">🎯 Priorità di Intervento</Link>
                    <a :href="route('projects.processes.export-word', project.id)" class="text-sm text-indigo-600 hover:underline">Esporta Word</a>
                    <a :href="exportPdfHref" class="text-sm text-indigo-600 hover:underline">Esporta PDF</a>
                    <Link :href="route('projects.show', project.id)" class="text-sm text-blue-600 hover:underline">Torna al progetto</Link>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                    {{ flashSuccess }}
                </div>
                <div v-if="flashError" class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ flashError }}
                </div>
                <div v-if="showRedrawReadyToast && !hasPendingRedraw" class="rounded border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
                    Ridisegno Gemini completato. Puoi visualizzarlo e modificarlo direttamente qui.
                </div>
                <div class="rounded border border-indigo-200 bg-indigo-50 p-4">
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-sm font-semibold text-indigo-900">Filtri export PDF processi</p>
                        <div class="flex items-center gap-2">
                            <a :href="exportPdfCompactHref" class="rounded bg-indigo-700 px-3 py-2 text-xs font-medium text-white hover:bg-indigo-800">
                                Esporta PDF sintetico
                            </a>
                            <a :href="exportPdfHref" class="rounded border border-indigo-700 px-3 py-2 text-xs font-medium text-indigo-800 hover:bg-indigo-100">
                                Esporta PDF completo
                            </a>
                        </div>
                    </div>
                    <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-5">
                        <select v-model="exportFilters.area" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutte le aree</option>
                            <option v-for="area in processFilterOptions.areas" :key="`exp-area-${area}`" :value="area">{{ area }}</option>
                        </select>
                        <select v-model="exportFilters.department" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti i reparti</option>
                            <option v-for="department in processFilterOptions.departments" :key="`exp-department-${department}`" :value="department">{{ department }}</option>
                        </select>
                        <select v-model="exportFilters.figure" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutte le figure</option>
                            <option v-for="figure in processFilterOptions.figures" :key="`exp-figure-${figure}`" :value="figure">{{ figure }}</option>
                        </select>
                        <select v-model="exportFilters.operator" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti gli operatori</option>
                            <option v-for="operator in processFilterOptions.operators" :key="`exp-operator-${operator}`" :value="operator">{{ operator }}</option>
                        </select>
                        <select v-model="exportFilters.procedure" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti gli stati procedura</option>
                            <option value="yes">Procedura presente</option>
                            <option value="partial">Procedura parziale</option>
                            <option value="no">Procedura non formalizzata</option>
                        </select>
                    </div>
                    <button type="button" class="mt-3 text-xs text-indigo-700 hover:underline" @click="resetExportFilters">
                        Reset filtri export
                    </button>
                </div>

                <div class="rounded border border-emerald-200 bg-emerald-50 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-emerald-900">Export validazione per risorsa (PDF + Word)</p>
                            <p class="mt-1 text-xs text-emerald-800">
                                Un documento per ogni operatore con processi, procedure per reparto e integrazioni cross-reparto
                                (es. procedure di Gaia che coinvolgono Fabio e viceversa).
                            </p>
                        </div>
                        <a
                            :href="validationExportBundleHref"
                            class="rounded bg-emerald-700 px-3 py-2 text-xs font-medium text-white hover:bg-emerald-800"
                        >
                            Scarica tutte le risorse (ZIP)
                        </a>
                    </div>
                    <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-4">
                        <select v-model="validationExportOperatorId" class="rounded-md border-gray-300 text-sm md:col-span-2">
                            <option value="">Seleziona risorsa</option>
                            <option
                                v-for="operator in validationExportOperators"
                                :key="`validation-operator-${operator.id}`"
                                :value="String(operator.id)"
                            >
                                {{ operator.full_name }} — {{ operator.department || 'reparto non indicato' }}
                            </option>
                        </select>
                        <a
                            :href="validationExportPdfHref"
                            class="rounded border border-emerald-700 px-3 py-2 text-center text-xs font-medium text-emerald-900 hover:bg-emerald-100"
                            :class="{ 'pointer-events-none opacity-50': !validationExportOperatorId }"
                        >
                            PDF validazione risorsa
                        </a>
                        <a
                            :href="validationExportWordHref"
                            class="rounded border border-emerald-700 px-3 py-2 text-center text-xs font-medium text-emerald-900 hover:bg-emerald-100"
                            :class="{ 'pointer-events-none opacity-50': !validationExportOperatorId }"
                        >
                            Word validazione risorsa
                        </a>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    <div class="rounded border border-slate-200 bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase text-slate-500">Processi</p>
                        <p class="mt-1 text-2xl font-semibold text-slate-900">{{ quickDashboard.process_count }}</p>
                    </div>
                    <div class="rounded border border-slate-200 bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase text-slate-500">Procedure</p>
                        <p class="mt-1 text-2xl font-semibold text-slate-900">{{ quickDashboard.procedure_count }}</p>
                    </div>
                    <div class="rounded border border-slate-200 bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase text-slate-500">Operatori ascoltati e mappati</p>
                        <p class="mt-1 text-2xl font-semibold text-slate-900">{{ quickDashboard.operators_listened_mapped_count }}</p>
                    </div>
                </div>
                <div class="rounded border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-700">
                    <strong>Processo:</strong> flusso macro end-to-end (obiettivo, input/output, responsabilita'). 
                    <strong class="ml-2">Procedura:</strong> istruzione operativa dettagliata di un singolo passaggio, collegata a un processo padre.
                </div>
                <div v-if="canManage" class="rounded border border-blue-200 bg-blue-50 p-4">
                    <p class="text-sm font-semibold text-blue-900">SISTEMA DI CODIFICA — CONVENZIONE ADOTTATA</p>
                    <p class="mt-1 text-xs text-blue-800">Puoi modificarla in qualsiasi momento per nuove integrazioni.</p>
                    <textarea
                        v-model="codingConventionForm.process_coding_convention"
                        rows="7"
                        class="mt-2 block w-full rounded-md border-gray-300 text-sm"
                    />
                    <InputError class="mt-2" :message="codingConventionForm.errors.process_coding_convention" />
                    <button
                        type="button"
                        class="mt-2 rounded bg-blue-700 px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
                        :disabled="codingConventionForm.processing"
                        @click="saveCodingConvention(project.id)"
                    >
                        Salva convenzione
                    </button>
                </div>
                <div class="rounded border border-emerald-200 bg-emerald-50 p-4">
                    <div
                        class="mb-2 flex cursor-pointer items-center justify-between select-none"
                        role="button"
                        tabindex="0"
                        @click="showFullIndexCard = !showFullIndexCard"
                        @keydown.enter.prevent="showFullIndexCard = !showFullIndexCard"
                        @keydown.space.prevent="showFullIndexCard = !showFullIndexCard"
                    >
                        <p class="text-sm font-semibold text-emerald-900">INDICE COMPLETO (aggiornamento automatico)</p>
                        <div class="flex items-center gap-2">
                            <span class="rounded bg-white px-2 py-1 text-xs text-emerald-800">Totale schede: {{ indexRows.length }}</span>
                            <span class="rounded border border-emerald-300 bg-white px-2 py-1 text-xs text-emerald-800">
                                {{ showFullIndexCard ? 'Chiudi' : 'Apri' }}
                            </span>
                        </div>
                    </div>
                    <div v-if="showFullIndexCard" class="overflow-x-auto rounded border border-emerald-100 bg-white">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Codice</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Tipo</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Nome</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Operatore</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Stato procedura</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-white">
                                <tr v-for="item in indexRows" :key="`idx-${item.id}`">
                                    <td class="px-3 py-2 text-xs text-gray-700">{{ item.code || '-' }}</td>
                                    <td class="px-3 py-2 text-xs text-gray-700">{{ item.kind === 'procedure' ? 'Procedura' : 'Processo' }}</td>
                                    <td class="px-3 py-2 text-xs text-gray-900">{{ item.name }}</td>
                                    <td class="px-3 py-2 text-xs text-gray-700">{{ item.operator_name || '-' }}</td>
                                    <td class="px-3 py-2 text-xs text-gray-700">{{ item.has_written_procedure || '-' }}</td>
                                </tr>
                                <tr v-if="indexRows.length === 0">
                                    <td colspan="5" class="px-3 py-3 text-center text-xs text-gray-500">Nessuna scheda disponibile.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="space-y-4 rounded bg-white p-6 shadow">
                    <div class="rounded border border-slate-200 bg-slate-50 p-3">
                        <p class="text-sm font-semibold text-slate-900">Flusso consigliato</p>
                        <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs text-slate-700">
                            <li>Carica l'organigramma e verifica il ridisegno Gemini.</li>
                            <li>Controlla/aggiorna l'elenco operatori e reparti estratti.</li>
                            <li>Compila i processi associando operatore, reparto e stato procedura.</li>
                        </ol>
                    </div>
                    <h3 class="text-lg font-semibold text-gray-800">Organigramma aziendale (obbligatorio)</h3>
                    <p class="text-xs text-gray-500">
                        Prima di mappare i processi devi caricare almeno un organigramma. Ogni processo verra` collegato al file di riferimento.
                    </p>
                    <p class="text-[11px] text-gray-500">
                        Il ridisegno Gemini viene salvato come file SVG in <code>storage/app/org-charts/redrawn/</code> e collegato allo stesso organigramma selezionabile.
                    </p>
                    <div v-if="canManage" class="rounded border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                        <p class="font-semibold">Genera nuovo organigramma (Gemini)</p>
                        <p class="mt-1">
                            Genera il nuovo organigramma partendo dall'elenco operatori aziendali qui sotto (non dall'immagine caricata).
                            Processi e strumenti vengono usati solo come contesto di supporto.
                        </p>
                        <textarea
                            v-model="generateOrgChartForm.focus"
                            rows="2"
                            class="mt-2 block w-full rounded-md border-gray-300 text-sm"
                            placeholder="Focus opzionale per Gemini (es. evidenzia direzione tecnica e area cantieri)"
                        />
                        <InputError class="mt-2" :message="generateOrgChartForm.errors.focus" />
                        <button
                            type="button"
                            class="mt-2 rounded bg-indigo-700 px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
                            :disabled="generateOrgChartForm.processing"
                            @click="generateNewOrgChart(project.id)"
                        >
                            Genera nuovo organigramma
                        </button>
                        <div v-if="latestGeneratedOrgChart?.created_at" class="mt-2 rounded border border-indigo-300 bg-white p-2 text-[11px]">
                            Ultima generazione: {{ latestGeneratedOrgChart.created_at }}
                            <span v-if="parsedGeneratedOrgChart?.operators_count">
                                - operatori elaborati: {{ parsedGeneratedOrgChart.operators_count }}
                            </span>
                        </div>
                    </div>
                    <div v-if="canManage" class="mt-3 rounded border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950">
                        <p class="font-semibold">Genera organigramma Holding Gruppo DBR</p>
                        <p class="mt-1">
                            Holding in cima, poi <strong>3 colonne affiancate</strong> (DBR APPALTI, FBI/FBA COSTRUZIONI, 2F/DUEFFE), ciascuna con
                            reparti (CGE, CCA, UGA, GOC, TEC, SIC, RES) e personale ricavato dalla mappatura processi. Le figure multi-società
                            compaiono in ogni colonna di competenza (nessuna colonna “trasversale” separata).
                        </p>
                        <textarea
                            v-model="generateHoldingOrgChartForm.focus"
                            rows="2"
                            class="mt-2 block w-full rounded-md border-gray-300 text-sm"
                            placeholder="Focus opzionale (es. evidenziare figure trasversali CGE/CCA e collegamenti multi-società)"
                        />
                        <InputError class="mt-2" :message="generateHoldingOrgChartForm.errors.focus" />
                        <button
                            type="button"
                            class="mt-2 rounded bg-amber-700 px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
                            :disabled="generateHoldingOrgChartForm.processing"
                            @click="generateHoldingOrgChart(project.id)"
                        >
                            Genera organigramma Holding (3 società)
                        </button>
                        <div v-if="latestHoldingOrgChart?.created_at" class="mt-2 rounded border border-amber-300 bg-white p-2 text-[11px]">
                            Ultima generazione holding: {{ latestHoldingOrgChart.created_at }}
                            <span v-if="parsedHoldingOrgChart?.operators_count">
                                - operatori elaborati: {{ parsedHoldingOrgChart.operators_count }}
                            </span>
                            <span v-if="parsedHoldingOrgChart?.source === 'holding-mapping'" class="ml-1 text-amber-800">
                                (allineato mappatura)
                            </span>
                        </div>
                    </div>
                    <form v-if="canManage" class="space-y-3 rounded border border-gray-200 p-3" @submit.prevent="uploadOrgChart(project.id)">
                        <input
                            type="file"
                            class="block w-full rounded-md border-gray-300 text-sm"
                            @change="orgChartForm.document = $event.target.files[0]"
                        />
                        <textarea
                            v-model="orgChartForm.notes"
                            rows="2"
                            class="block w-full rounded-md border-gray-300 text-sm"
                            placeholder="Note organigramma (opzionale)"
                        />
                        <InputError :message="orgChartForm.errors.document" />
                        <PrimaryButton :disabled="orgChartForm.processing">Carica organigramma</PrimaryButton>
                    </form>
                    <div class="space-y-2">
                        <div v-for="chart in orgCharts" :key="chart.id" class="rounded border border-gray-200 p-2 text-xs text-gray-700">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-gray-900">{{ chart.original_filename }}</p>
                                    <p>Caricato: {{ chart.created_at || '-' }}</p>
                                    <p v-if="chart.notes">Note: {{ chart.notes }}</p>
                                    <p class="mt-1">
                                        <a
                                            :href="route('projects.processes.org-chart.preview', [project.id, chart.id])"
                                            target="_blank"
                                            class="text-indigo-600 hover:underline"
                                        >
                                            Anteprima
                                        </a>
                                        |
                                        <a
                                            :href="`${route('projects.processes.org-chart.preview', [project.id, chart.id])}?mode=download`"
                                            class="text-indigo-600 hover:underline"
                                        >
                                            Scarica
                                        </a>
                                    </p>
                                    <p class="mt-1">
                                        <a
                                            v-if="chart.has_redrawn"
                                            :href="route('projects.processes.org-chart.preview-redrawn', [project.id, chart.id])"
                                            target="_blank"
                                            class="text-emerald-700 hover:underline"
                                        >
                                            Anteprima ridisegno Gemini
                                        </a>
                                        <span
                                            v-else-if="chart.redraw_status === 'failed'"
                                            class="text-red-700"
                                        >
                                            Ridisegno Gemini non riuscito: {{ chart.redraw_error || 'errore non disponibile' }}
                                        </span>
                                        <span v-else class="text-amber-700">
                                            Ridisegno Gemini in elaborazione... aggiornamento automatico ogni 5 secondi
                                        </span>
                                    </p>
                                    <p v-if="chart.has_redrawn" class="mt-1">
                                        <a
                                            :href="route('projects.processes.org-chart.export-pdf', [project.id, chart.id])"
                                            class="text-indigo-700 hover:underline"
                                        >
                                            Esporta PDF
                                        </a>
                                        |
                                        <a
                                            :href="route('projects.processes.org-chart.export-xlsx', [project.id, chart.id])"
                                            class="text-indigo-700 hover:underline"
                                        >
                                            Esporta Excel
                                        </a>
                                    </p>
                                    <div class="mt-1 text-[11px] text-gray-600">
                                        Stato: {{ chart.redraw_status }}<span v-if="chart.redrawn_generated_at"> - aggiornato {{ chart.redrawn_generated_at }}</span>
                                    </div>
                                    <div v-if="canManage && chart.redraw_status !== 'ready'" class="mt-1">
                                        <button
                                            type="button"
                                            class="text-[11px] text-indigo-700 hover:underline"
                                            @click="retryRedrawn(project.id, chart.id)"
                                        >
                                            Riprova ridisegno Gemini
                                        </button>
                                        <span class="mx-1 text-[11px] text-gray-400">|</span>
                                        <button
                                            type="button"
                                            class="text-[11px] text-indigo-700 hover:underline"
                                            @click="refreshOrgCharts"
                                        >
                                            Aggiorna stato ora
                                        </button>
                                    </div>
                                    <div v-if="chart.has_redrawn" class="mt-2 rounded border border-emerald-200 bg-emerald-50 p-2">
                                        <div class="mb-2 flex items-center justify-between">
                                            <p class="text-[11px] font-semibold text-emerald-800">
                                                Anteprima ridisegno Gemini
                                                <span v-if="chart.redrawn_generated_at">({{ chart.redrawn_generated_at }})</span>
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            class="block w-full cursor-zoom-in text-left"
                                            title="Clicca per vedere l'anteprima grande"
                                            @click="openRedrawnPreview(chart.redrawn_preview_url || '')"
                                        >
                                            <div class="max-h-80 overflow-auto rounded border border-emerald-100 bg-white p-2">
                                                <iframe
                                                    v-if="chart.redrawn_preview_url"
                                                    :src="chart.redrawn_preview_url"
                                                    class="pointer-events-none h-[320px] w-full rounded border border-gray-100"
                                                    title="Anteprima organigramma ridisegnato"
                                                />
                                                <div v-else class="p-3 text-xs text-gray-500">
                                                    Anteprima non disponibile.
                                                </div>
                                            </div>
                                        </button>
                                        <div v-if="canManage" class="mt-2 flex items-center gap-3">
                                            <button
                                                type="button"
                                                class="rounded bg-emerald-700 px-3 py-2 text-xs font-medium text-white hover:bg-emerald-800"
                                                @click="startRedrawnEdit(chart)"
                                            >
                                                Apri editor disegno
                                            </button>
                                            <span class="text-[11px] text-emerald-800">
                                                Modifica manualmente testi/blocchi e salva.
                                            </span>
                                            <a
                                                v-if="chart.redrawn_preview_url"
                                                :href="chart.redrawn_preview_url"
                                                target="_blank"
                                                class="text-[11px] text-emerald-800 hover:underline"
                                            >
                                                Apri in nuova scheda
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <button
                                    v-if="canManage"
                                    type="button"
                                    class="rounded border border-red-300 px-2 py-1 text-xs text-red-700"
                                    @click="deleteOrgChart(project.id, chart)"
                                >
                                    Elimina
                                </button>
                            </div>
                        </div>
                        <p v-if="orgCharts.length === 0" class="text-xs text-red-700">
                            Nessun organigramma caricato: la mappatura processi resta bloccata.
                        </p>
                    </div>

                    <div v-if="editingRedrawnChartId" class="rounded border border-indigo-200 bg-indigo-50 p-3">
                        <p class="text-sm font-semibold text-indigo-900">Modifica manuale ridisegno (SVG)</p>
                        <p class="mt-1 text-xs text-indigo-800">
                            Correggi blocchi, testi o collegamenti; poi salva per aggiornare l'anteprima.
                        </p>
                        <textarea
                            v-model="redrawnEditForm.svg"
                            rows="12"
                            class="mt-2 block w-full rounded-md border-gray-300 text-xs font-mono"
                            placeholder="Incolla o modifica qui il contenuto SVG..."
                        />
                        <InputError class="mt-2" :message="redrawnEditForm.errors.svg" />
                        <div class="mt-2 flex items-center gap-3">
                            <button
                                type="button"
                                class="rounded bg-indigo-700 px-3 py-2 text-xs font-medium text-white"
                                :disabled="redrawnEditForm.processing"
                                @click="saveRedrawnEdit(project.id, editingRedrawnChartId)"
                            >
                                Salva disegno modificato
                            </button>
                            <button type="button" class="text-xs text-indigo-700 hover:underline" @click="cancelRedrawnEdit">
                                Annulla
                            </button>
                        </div>
                    </div>

                    <div
                        class="rounded border px-3 py-2 text-xs"
                        :class="hasOrgChart ? 'border-green-200 bg-green-50 text-green-700' : 'border-red-200 bg-red-50 text-red-700'"
                    >
                        <span v-if="hasOrgChart">Organigramma presente: puoi procedere con la mappatura processi.</span>
                        <span v-else>Carica prima un organigramma aziendale per abilitare la mappatura.</span>
                    </div>

                    <div
                        v-if="flashError && !hasOrgChart"
                        class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                    >
                        <p class="font-semibold">Mappatura bloccata: manca l'organigramma.</p>
                        <p class="mt-1">Per continuare, carica un file nella sezione "Organigramma aziendale (obbligatorio)".</p>
                    </div>

                    <div class="rounded border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                        <p class="font-semibold">Suggerimento owner + operatore da organigramma (Gemini)</p>
                        <div class="mt-2 grid grid-cols-1 gap-2">
                            <select v-model="ownerSuggestionForm.org_chart_id" class="rounded-md border-gray-300 text-sm">
                                <option value="">Seleziona organigramma</option>
                                <option v-for="chart in orgCharts" :key="`s-org-${chart.id}`" :value="chart.id">
                                    {{ chart.original_filename }}{{ chart.has_redrawn ? ' - ridisegno Gemini disponibile' : '' }}
                                </option>
                            </select>
                            <input v-model="ownerSuggestionForm.process_name" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Nome processo da valutare" />
                            <input v-model="ownerSuggestionForm.process_area" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Area processo (opzionale)" />
                            <textarea v-model="ownerSuggestionForm.focus" rows="2" class="rounded-md border-gray-300 text-sm" placeholder="Focus opzionale per Gemini" />
                            <button
                                type="button"
                                class="rounded bg-indigo-700 px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
                                :disabled="ownerSuggestionForm.processing || !hasOrgChart"
                                @click="suggestOwnerFromOrgChart(project.id)"
                            >
                                Suggerisci owner dal file organigramma
                            </button>
                        </div>

                        <div v-if="latestOrgRoleSuggestion?.response_received" class="mt-3 rounded border border-indigo-300 bg-white p-2 text-[11px]">
                            <p class="font-semibold">
                                Ultimo suggerimento owner
                                <span v-if="latestOrgRoleSuggestion.created_at">({{ latestOrgRoleSuggestion.created_at }})</span>
                            </p>
                            <div
                                v-if="confidenceMeta"
                                class="mt-2 inline-flex items-center rounded border px-2 py-1 text-[10px] font-semibold"
                                :class="confidenceMeta.classes"
                            >
                                {{ confidenceMeta.label }} ({{ confidenceMeta.value }}%)
                            </div>
                            <div
                                v-if="confidenceMeta && confidenceMeta.value < 55"
                                class="mt-2 rounded border border-red-200 bg-red-50 px-2 py-1 text-[10px] text-red-700"
                            >
                                Confidenza bassa: verifica manualmente organigramma e perimetro processo prima di applicare il suggerimento.
                            </div>
                            <p v-if="parsedOrgRoleSuggestion?.suggested_owner_role" class="mt-1">
                                <strong>Owner consigliato:</strong> {{ parsedOrgRoleSuggestion.suggested_owner_role }}
                            </p>
                            <p v-if="parsedOrgRoleSuggestion?.suggested_operator_name" class="mt-1">
                                <strong>Operatore consigliato:</strong> {{ parsedOrgRoleSuggestion.suggested_operator_name }}
                            </p>
                            <p v-if="parsedOrgRoleSuggestion?.reason" class="mt-1">
                                <strong>Motivo:</strong> {{ parsedOrgRoleSuggestion.reason }}
                            </p>
                            <button
                                v-if="parsedOrgRoleSuggestion?.suggested_owner_role"
                                type="button"
                                class="mt-2 rounded bg-indigo-700 px-3 py-1 text-xs font-medium text-white"
                                :disabled="confidenceMeta && confidenceMeta.value < 40"
                                @click="applyOwnerSuggestion"
                            >
                                Applica suggerimento nel form (owner + operatore)
                            </button>
                            <p
                                v-if="confidenceMeta && confidenceMeta.value < 40"
                                class="mt-1 text-[10px] text-red-700"
                            >
                                Applicazione automatica bloccata: confidenza inferiore a 40%.
                            </p>
                        </div>
                    </div>

                    <div class="rounded border border-slate-200 bg-slate-50 p-3">
                        <p class="text-sm font-semibold text-slate-900">Operatori aziendali (estratti da organigramma + gestione manuale)</p>
                        <form v-if="canManage" class="mt-2 grid grid-cols-1 gap-2 md:grid-cols-2" @submit.prevent="createOperator(project.id)">
                            <input v-model="operatorForm.full_name" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Nome e cognome operatore" />
                            <input v-model="operatorForm.role" type="text" class="rounded-md border-gray-300 text-sm" placeholder="Ruolo (opzionale)" />
                            <input v-model="operatorForm.department" type="text" class="rounded-md border-gray-300 text-sm md:col-span-2" placeholder="Reparto/Funzione (opzionale)" />
                            <textarea v-model="operatorForm.notes" rows="2" class="md:col-span-2 rounded-md border-gray-300 text-sm" placeholder="Note (opzionale)" />
                            <label class="flex items-center gap-2 text-xs text-slate-700">
                                <input v-model="operatorForm.is_active" type="checkbox">
                                Operatore attivo
                            </label>
                            <button type="submit" class="rounded bg-slate-700 px-3 py-2 text-sm font-medium text-white" :disabled="operatorForm.processing">
                                Aggiungi operatore
                            </button>
                        </form>

                        <div class="mt-3 space-y-2">
                            <div v-for="operator in operators" :key="`op-${operator.id}`" class="rounded border border-gray-200 bg-white p-2">
                                <div v-if="editingOperatorId === operator.id" class="grid grid-cols-1 gap-2 md:grid-cols-2">
                                    <div>
                                        <label class="text-xs font-medium text-gray-700">Nome e cognome operatore</label>
                                        <input v-model="operatorEditForm.full_name" type="text" class="mt-1 w-full rounded-md border-gray-300 text-sm" placeholder="Es. Mario Rossi" />
                                    </div>
                                    <div>
                                        <label class="text-xs font-medium text-gray-700">Figura / Ruolo</label>
                                        <input v-model="operatorEditForm.role" type="text" class="mt-1 w-full rounded-md border-gray-300 text-sm" placeholder="Es. Direttore tecnico" />
                                    </div>
                                    <div class="md:col-span-2">
                                        <label class="text-xs font-medium text-gray-700">Reparto / Funzione</label>
                                        <input v-model="operatorEditForm.department" type="text" class="mt-1 w-full rounded-md border-gray-300 text-sm" placeholder="Es. Ufficio gare, Cantiere, Amministrazione" />
                                    </div>
                                    <div class="md:col-span-2">
                                        <label class="text-xs font-medium text-gray-700">Note operative (opzionale)</label>
                                        <textarea v-model="operatorEditForm.notes" rows="2" class="mt-1 w-full rounded-md border-gray-300 text-sm" placeholder="Info utili: responsabilita, area coperta, vincoli..." />
                                    </div>
                                    <label class="flex items-center gap-2 text-xs text-slate-700">
                                        <input v-model="operatorEditForm.is_active" type="checkbox">
                                        Operatore attivo
                                    </label>
                                    <div class="flex items-center gap-3 text-xs">
                                        <button type="button" class="text-indigo-700 hover:underline" @click="saveEditOperator(project.id)">Salva</button>
                                        <button type="button" class="text-slate-700 hover:underline" @click="cancelEditOperator">Annulla</button>
                                    </div>
                                </div>
                                <div v-else class="flex items-start justify-between gap-3">
                                    <div class="text-xs text-gray-700">
                                        <p class="font-semibold text-gray-900">{{ operator.full_name }}</p>
                                        <p>Ruolo: {{ operator.role || '-' }}</p>
                                        <p>Reparto: {{ operator.department || '-' }}</p>
                                        <p v-if="operator.notes">Note: {{ operator.notes }}</p>
                                        <p>Stato: {{ operator.is_active ? 'attivo' : 'non attivo' }}</p>
                                        <div class="mt-2 flex flex-wrap gap-3">
                                            <a
                                                :href="route('projects.processes.validation-export.pdf', { project: project.id, operator: operator.id })"
                                                class="text-emerald-700 hover:underline"
                                            >
                                                PDF validazione
                                            </a>
                                            <a
                                                :href="route('projects.processes.validation-export.word', { project: project.id, operator: operator.id })"
                                                class="text-emerald-700 hover:underline"
                                            >
                                                Word validazione
                                            </a>
                                        </div>
                                    </div>
                                    <div v-if="canManage" class="flex items-center gap-3 text-xs">
                                        <button type="button" class="text-indigo-700 hover:underline" @click="startEditOperator(operator)">Modifica</button>
                                        <button type="button" class="text-red-700 hover:underline" @click="deleteOperator(project.id, operator)">Elimina</button>
                                    </div>
                                </div>
                            </div>
                            <p v-if="operators.length === 0" class="text-xs text-slate-700">Nessun operatore disponibile.</p>
                        </div>
                    </div>

                    <div class="border-t border-gray-200 pt-4">
                    <h3 class="text-lg font-semibold text-gray-800">Nuovo processo</h3>
                    <p class="text-xs text-gray-500">
                        Compila la scheda seguendo il tracciato standard di mappatura processi/procedure:
                        anagrafica, input/output, strumenti, criticita` e osservazioni.
                    </p>
                    <div v-if="!hasOrgChart" class="mt-3 rounded border border-dashed border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
                        Prima di compilare il processo devi caricare almeno un organigramma.
                    </div>
                    <div class="mt-3 rounded border px-3 py-2 text-xs" :class="procedureStatusMeta.classes">
                        Stato procedura corrente: <span class="font-semibold">{{ procedureStatusMeta.label }}</span>
                    </div>
                    <div class="rounded border border-slate-200 bg-slate-50 p-3">
                        <p class="text-xs text-slate-700">
                            Se hai difficolta` in compilazione puoi chiedere a Gemini una revisione con correzioni suggerite.
                        </p>
                        <textarea
                            v-model="assistForm.focus"
                            rows="2"
                            class="mt-2 block w-full rounded-md border-gray-300 text-sm"
                            placeholder="Es. migliora chiarezza, evidenzia lacune e proponi testi corretti"
                        />
                        <button
                            type="button"
                            class="mt-2 rounded bg-slate-700 px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
                            :disabled="assistForm.processing || !hasOrgChart"
                            @click="askGeminiProcessSupport(project.id)"
                        >
                            Chiedi supporto Gemini
                        </button>
                    </div>

                    <div v-if="latestAssistantReview?.response_received" class="rounded border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                        <p class="font-semibold">
                            Ultima revisione Gemini
                            <span v-if="latestAssistantReview.created_at">({{ latestAssistantReview.created_at }})</span>
                        </p>
                        <button
                            type="button"
                            class="mt-2 rounded bg-indigo-700 px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
                            :disabled="!hasImprovedTexts"
                            @click="applySuggestedCorrections"
                        >
                            Applica correzioni proposte
                        </button>
                        <pre class="mt-2 whitespace-pre-wrap break-words text-[11px]">{{ latestAssistantReview.response_received }}</pre>
                    </div>

                    <div>
                        <InputLabel for="org_chart_id" value="Organigramma di riferimento" />
                        <select id="org_chart_id" v-model="form.org_chart_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona organigramma</option>
                            <option v-for="chart in orgCharts" :key="`org-${chart.id}`" :value="chart.id">
                                {{ chart.original_filename }}{{ chart.has_redrawn ? ' - ridisegno Gemini disponibile' : '' }}
                            </option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.org_chart_id" />
                    </div>

                    <div>
                        <InputLabel for="area" value="Area" />
                        <select id="area" v-model="form.area" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="direzione">Direzione</option>
                            <option value="commerciale">Commerciale</option>
                            <option value="marketing">Marketing</option>
                            <option value="operativo">Operativo</option>
                            <option value="amministrazione">Amministrazione</option>
                            <option value="hr">HR</option>
                            <option value="qualita">Qualita</option>
                            <option value="it_sicurezza">IT Sicurezza</option>
                            <option value="logistica">Logistica</option>
                            <option value="other">Altro</option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.area" />
                    </div>

                    <div>
                        <InputLabel for="kind" value="Tipo scheda" />
                        <select id="kind" v-model="form.kind" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="process">Processo</option>
                            <option value="procedure">Procedura</option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.kind" />
                    </div>

                    <div>
                        <InputLabel for="code" value="Codice (es. CGE.P01 / CGE.PR03)" />
                        <TextInput id="code" v-model="form.code" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="form.errors.code" />
                    </div>

                    <div v-if="form.kind === 'procedure'">
                        <InputLabel for="parent_process_id" value="Processo padre" />
                        <select id="parent_process_id" v-model="form.parent_process_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona processo padre</option>
                            <option v-for="parentProcess in availableParentProcesses" :key="`parent-process-${parentProcess.id}`" :value="String(parentProcess.id)">
                                {{ parentProcess.code || '-' }} - {{ parentProcess.name }}
                            </option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.parent_process_id" />
                    </div>

                    <div>
                        <InputLabel for="name" value="Nome processo" />
                        <TextInput id="name" v-model="form.name" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="form.errors.name" />
                    </div>

                    <div>
                        <InputLabel for="operator_id" value="Operatore (obbligatorio)" />
                        <select id="operator_id" v-model="form.operator_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona operatore</option>
                            <option v-for="operator in activeOperators" :key="`active-op-${operator.id}`" :value="String(operator.id)">
                                {{ operator.full_name }}{{ operator.role ? ` (${operator.role})` : '' }}
                            </option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.operator_id" />
                    </div>

                    <div>
                        <InputLabel for="owner_role" value="Figura di riferimento (da organigramma)" />
                        <TextInput id="owner_role" v-model="form.owner_role" class="mt-1 block w-full" />
                        <p class="mt-1 text-xs text-gray-500">Precompilata da operatore, ma sempre modificabile/integrabile.</p>
                    </div>

                    <div>
                        <InputLabel for="functional_area" value="Reparto di riferimento (da organigramma)" />
                        <TextInput id="functional_area" v-model="form.functional_area" class="mt-1 block w-full" />
                        <p class="mt-1 text-xs text-gray-500">Precompilato da operatore, ma puoi aggiungere o correggere.</p>
                    </div>

                    <div>
                        <InputLabel for="geographic_area" value="Area geografica" />
                        <TextInput id="geographic_area" v-model="form.geographic_area" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="form.errors.geographic_area" />
                    </div>

                    <div>
                        <InputLabel for="target_customers" value="Target clienti" />
                        <textarea
                            id="target_customers"
                            v-model="form.target_customers"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Tipologia di clienti serviti dal processo"
                        />
                        <InputError class="mt-2" :message="form.errors.target_customers" />
                    </div>

                    <div>
                        <InputLabel for="requests_summary" value="Richieste" />
                        <textarea
                            id="requests_summary"
                            v-model="form.requests_summary"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Richieste tipiche gestite nel processo"
                        />
                        <InputError class="mt-2" :message="form.errors.requests_summary" />
                    </div>

                    <div>
                        <InputLabel for="recurring_tasks" value="Compiti piu` ricorrenti" />
                        <textarea
                            id="recurring_tasks"
                            v-model="form.recurring_tasks"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Attivita` ricorrenti del processo"
                        />
                        <InputError class="mt-2" :message="form.errors.recurring_tasks" />
                    </div>

                    <div>
                        <InputLabel for="trigger_event" value="Cosa attiva il processo?" />
                        <textarea
                            id="trigger_event"
                            v-model="form.trigger_event"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Evento/input che fa partire il processo"
                        />
                        <InputError class="mt-2" :message="form.errors.trigger_event" />
                    </div>

                    <div>
                        <InputLabel for="participants_by_step" value="Chi e` coinvolto in ciascuno step?" />
                        <textarea
                            id="participants_by_step"
                            v-model="form.participants_by_step"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Ruoli/funzioni coinvolti passo-passo"
                        />
                        <InputError class="mt-2" :message="form.errors.participants_by_step" />
                    </div>

                    <div>
                        <InputLabel for="has_written_procedure" value="Procedura scritta" />
                        <select id="has_written_procedure" v-model="form.has_written_procedure" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="yes">Si</option>
                            <option value="partial">Parziale</option>
                            <option value="no">No</option>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">
                            Seleziona "Parziale" quando esiste una bozza o una prassi non ancora formalizzata.
                        </p>
                    </div>

                    <div>
                        <InputLabel for="site_id" value="Sede (opzionale)" />
                        <select id="site_id" v-model="form.site_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Nessuna sede specifica</option>
                            <option v-for="site in sites" :key="site.id" :value="site.id">{{ site.name || `Sede ${site.id}` }}</option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.site_id" />
                    </div>

                    <div>
                        <InputLabel for="is_centralized" value="Processo centralizzato su piu` sedi" />
                        <select id="is_centralized" v-model="form.is_centralized" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option :value="true">Si, centralizzato</option>
                            <option :value="false">No, gestito localmente</option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.is_centralized" />
                    </div>

                    <div>
                        <InputLabel for="description" value="Descrizione processo / obiettivo" />
                        <textarea
                            id="description"
                            v-model="form.description"
                            rows="3"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Scopo del processo, perimetro e principali attivita`"
                        />
                        <InputError class="mt-2" :message="form.errors.description" />
                    </div>

                    <div>
                        <InputLabel for="input_description" value="Input del processo" />
                        <textarea
                            id="input_description"
                            v-model="form.input_description"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Dati/documenti/eventi in ingresso"
                        />
                        <InputError class="mt-2" :message="form.errors.input_description" />
                    </div>

                    <div>
                        <InputLabel for="output_description" value="Output del processo" />
                        <textarea
                            id="output_description"
                            v-model="form.output_description"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Deliverable, documenti o risultati attesi"
                        />
                        <InputError class="mt-2" :message="form.errors.output_description" />
                    </div>

                    <div>
                        <InputLabel for="tools_used" value="Strumenti / sistemi utilizzati" />
                        <textarea
                            id="tools_used"
                            v-model="form.tools_used"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Software, ERP/CRM, fogli, piattaforme, canali"
                        />
                        <InputError class="mt-2" :message="form.errors.tools_used" />
                    </div>

                    <div>
                        <InputLabel for="documents_modules" value="Quali documenti/moduli si compilano?" />
                        <textarea
                            id="documents_modules"
                            v-model="form.documents_modules"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Elenco documenti, moduli o registrazioni"
                        />
                        <InputError class="mt-2" :message="form.errors.documents_modules" />
                    </div>

                    <div>
                        <InputLabel for="criticalities" value="Criticita` e rischi rilevati" />
                        <textarea
                            id="criticalities"
                            v-model="form.criticalities"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Colli di bottiglia, errori frequenti, dipendenze critiche"
                        />
                        <InputError class="mt-2" :message="form.errors.criticalities" />
                    </div>

                    <div>
                        <InputLabel for="consultant_observations" value="Osservazioni consulente / prossimi passi" />
                        <textarea
                            id="consultant_observations"
                            v-model="form.consultant_observations"
                            rows="3"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Valutazione maturita`, priorita` e suggerimenti operativi"
                        />
                        <InputError class="mt-2" :message="form.errors.consultant_observations" />
                    </div>

                    <div>
                        <InputLabel for="improvement_opportunities" value="Cosa puo` essere migliorato nel processo?" />
                        <textarea
                            id="improvement_opportunities"
                            v-model="form.improvement_opportunities"
                            rows="3"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            placeholder="Proposte di miglioramento concrete"
                        />
                        <InputError class="mt-2" :message="form.errors.improvement_opportunities" />
                    </div>

                    <div class="flex items-center justify-between gap-3">
                        <p class="text-xs text-gray-500">Al salvataggio il processo viene numerato automaticamente in ordine progressivo.</p>
                        <div class="flex items-center gap-3">
                            <button
                                v-if="editingProcessId"
                                type="button"
                                class="text-xs text-slate-700 hover:underline"
                                @click="cancelEditProcess"
                            >
                                Annulla modifica
                            </button>
                            <PrimaryButton @click="submit(project.id)" :disabled="form.processing || !hasOrgChart">
                                {{ editingProcessId ? 'Aggiorna processo' : 'Salva processo' }}
                            </PrimaryButton>
                        </div>
                    </div>
                    </div>
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Processi registrati</h3>
                        <span class="rounded bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">
                            Totale: {{ filteredProcesses.length }} / {{ processes.length }}
                        </span>
                    </div>
                    <div class="mb-4 grid grid-cols-1 gap-3 rounded border border-slate-200 bg-slate-50 p-3 md:grid-cols-6">
                        <select v-model="processFilters.area" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutte le aree</option>
                            <option v-for="area in processFilterOptions.areas" :key="`area-filter-${area}`" :value="area">
                                {{ area }}
                            </option>
                        </select>
                        <select v-model="processFilters.department" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti i reparti</option>
                            <option v-for="department in processFilterOptions.departments" :key="`department-filter-${department}`" :value="department">
                                {{ department }}
                            </option>
                        </select>
                        <select v-model="processFilters.figure" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutte le figure</option>
                            <option v-for="figure in processFilterOptions.figures" :key="`figure-filter-${figure}`" :value="figure">
                                {{ figure }}
                            </option>
                        </select>
                        <select v-model="processFilters.operator" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti gli operatori</option>
                            <option v-for="operator in processFilterOptions.operators" :key="`operator-filter-${operator}`" :value="operator">
                                {{ operator }}
                            </option>
                        </select>
                        <select v-model="processFilters.procedure" class="rounded-md border-gray-300 text-sm">
                            <option value="">Tutti gli stati procedura</option>
                            <option value="yes">Procedura presente</option>
                            <option value="partial">Procedura parziale</option>
                            <option value="no">Procedura non formalizzata</option>
                        </select>
                        <button type="button" class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-white" @click="resetProcessFilters">
                            Reset filtri
                        </button>
                    </div>
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                        <div class="text-slate-700">
                            Mostrando {{ processPageStart }}-{{ processPageEnd }} di {{ sortedProcesses.length }} righe
                        </div>
                        <div class="flex items-center gap-2">
                            <label for="process_per_page" class="text-xs text-slate-600">Righe per pagina</label>
                            <select id="process_per_page" v-model.number="processPerPage" class="rounded-md border-gray-300 text-sm">
                                <option :value="10">10</option>
                                <option :value="20">20</option>
                                <option :value="50">50</option>
                                <option :value="100">100</option>
                            </select>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">
                                        <button type="button" class="inline-flex items-center gap-1 hover:text-gray-800" @click="toggleProcessSort('process_number')">
                                            N.
                                            <span class="text-[10px]">{{ processSortIndicator('process_number') }}</span>
                                        </button>
                                    </th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">
                                        <button type="button" class="inline-flex items-center gap-1 hover:text-gray-800" @click="toggleProcessSort('name')">
                                            Nome
                                            <span class="text-[10px]">{{ processSortIndicator('name') }}</span>
                                        </button>
                                    </th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Codice</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Tipo</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Processo padre</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Area</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Reparto di riferimento</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Org.</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Figura di riferimento</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Operatore</th>
                                    <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Procedura</th>
                                    <th v-if="canManage" class="px-3 py-2 text-left text-xs uppercase text-gray-500">Azioni</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-white">
                                <tr v-for="process in paginatedProcesses" :key="process.id">
                                    <td class="px-3 py-2 text-sm font-semibold text-gray-900">{{ process.process_number || '-' }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-900">{{ process.name }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.code || '-' }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.kind === 'procedure' ? 'Procedura' : 'Processo' }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">
                                        <span v-if="process.kind === 'procedure'">{{ process.parent_process_code || '-' }} {{ process.parent_process_name ? `- ${process.parent_process_name}` : '' }}</span>
                                        <span v-else>-</span>
                                    </td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.area }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.department || '-' }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.org_chart_filename || process.org_chart_id || '-' }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.owner_role || '-' }}</td>
                                    <td class="px-3 py-2 text-sm text-gray-700">{{ process.operator_name || '-' }}</td>
                                    <td class="px-3 py-2 text-sm">
                                        <span
                                            class="rounded px-2 py-1 text-xs font-medium"
                                            :class="{
                                                'bg-green-100 text-green-700': process.has_written_procedure === 'yes',
                                                'bg-amber-100 text-amber-700': process.has_written_procedure === 'partial',
                                                'bg-red-100 text-red-700': process.has_written_procedure === 'no',
                                            }"
                                        >
                                            {{ process.has_written_procedure }}
                                        </span>
                                    </td>
                                    <td v-if="canManage" class="px-3 py-2 text-sm">
                                        <button type="button" class="text-indigo-700 hover:underline" @click="startEditProcess(process)">
                                            Modifica
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="paginatedProcesses.length === 0">
                                    <td :colspan="canManage ? 12 : 11" class="px-3 py-4 text-center text-sm text-gray-500">Nessun processo registrato.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-3 py-1 text-xs text-gray-700 disabled:opacity-50"
                            :disabled="processPage <= 1"
                            @click="goToProcessPage(processPage - 1)"
                        >
                            Precedente
                        </button>
                        <button
                            v-for="pageNumber in visibleProcessPageNumbers"
                            :key="`proc-page-${pageNumber}`"
                            type="button"
                            class="rounded border px-3 py-1 text-xs"
                            :class="pageNumber === processPage ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 text-gray-700'"
                            @click="goToProcessPage(pageNumber)"
                        >
                            {{ pageNumber }}
                        </button>
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-3 py-1 text-xs text-gray-700 disabled:opacity-50"
                            :disabled="processPage >= totalProcessPages"
                            @click="goToProcessPage(processPage + 1)"
                        >
                            Successiva
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="previewRedrawnUrl" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" @click.self="closeRedrawnPreview">
            <div class="w-full max-w-6xl rounded bg-white p-4 shadow-xl">
                <div class="mb-2 flex items-center justify-between">
                    <p class="text-sm font-semibold text-gray-900">Anteprima organigramma ridisegnato</p>
                    <button type="button" class="text-sm text-gray-600 hover:underline" @click="closeRedrawnPreview">Chiudi</button>
                </div>
                <div class="max-h-[80vh] overflow-auto rounded border border-gray-200 p-3">
                    <iframe
                        :src="previewRedrawnUrl"
                        class="h-[80vh] w-full rounded border border-gray-100"
                        title="Anteprima organigramma ridisegnato"
                    />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
