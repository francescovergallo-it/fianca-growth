<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import TimeEntriesPanel from '@/Components/Projects/TimeEntriesPanel.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps({
    project: {
        type: Object,
        required: true,
    },
    // Ore lavorate e confronto con le giornate previste. I numeri arrivano
    // calcolati da PlanVarianceService: la pagina non li ricalcola, perche'
    // la stessa domanda la fa anche l'assistente AI e le due risposte devono
    // coincidere.
    timeEntries: { type: Array, default: () => [] },
    hoursByAction: { type: Array, default: () => [] },
    actionsVariance: { type: Object, default: null },
    actionOptions: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ manage: false }) },
    /** Il bando su cui si scrivono i documenti di progetto, se c'è. */
    draftsProgramId: { type: Number, default: null },
});

const remove = () => {
    if (confirm('Confermi l\'eliminazione del progetto?')) {
        router.delete(route('projects.destroy', props.project.id));
    }
};

const retryVisuraSync = () => {
    router.post(route('projects.compliance.auto-ingest-visura', props.project.id));
};

const isEditingOverview = ref(false);
const overviewForm = useForm({
    client_id: props.project.client?.id || '',
    name: props.project.name || '',
    current_phase: props.project.current_phase || '',
    status: props.project.status || '',
    start_date: props.project.start_date || '',
    cig_code: props.project.cig_code || '',
    total_investment_amount: props.project.total_investment_amount || '',
    intervention_amount: props.project.intervention_amount || '',
    final_reporting_due_date: props.project.final_reporting_due_date || '',
});

const resetOverviewForm = () => {
    overviewForm.client_id = props.project.client?.id || '';
    overviewForm.name = props.project.name || '';
    overviewForm.current_phase = props.project.current_phase || '';
    overviewForm.status = props.project.status || '';
    overviewForm.start_date = props.project.start_date || '';
    overviewForm.cig_code = props.project.cig_code || '';
    overviewForm.total_investment_amount = props.project.total_investment_amount || '';
    overviewForm.intervention_amount = props.project.intervention_amount || '';
    overviewForm.final_reporting_due_date = props.project.final_reporting_due_date || '';
};

const startOverviewEdit = () => {
    resetOverviewForm();
    isEditingOverview.value = true;
};

const cancelOverviewEdit = () => {
    isEditingOverview.value = false;
    overviewForm.clearErrors();
    resetOverviewForm();
};

const saveOverviewEdit = () => {
    overviewForm.patch(route('projects.update', props.project.id), {
        preserveScroll: true,
        onSuccess: () => {
            isEditingOverview.value = false;
        },
    });
};

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const canManage = computed(() => page.props.auth.can.manage);
// Nome dello studio che eroga il servizio: l'importo dell'intervento è la
// sua quota, e l'etichetta cambia da studio a studio.
const studioName = computed(() => page.props.ownerCompany?.display_name || 'studio');
const contractFocusFilter = ref('all');
const currencyFormatter = new Intl.NumberFormat('it-IT', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const formatEuro = (value) => {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const numeric = Number.parseFloat(String(value));
    if (!Number.isFinite(numeric)) {
        return '-';
    }

    return `€ ${currencyFormatter.format(numeric)}`;
};

const filteredContractActions = computed(() => {
    const actions = props.project.generated_contract_actions || [];
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    const sevenDays = new Date(today);
    sevenDays.setDate(today.getDate() + 7);

    return actions.filter((action) => {
        if (!action?.due_date) {
            return contractFocusFilter.value === 'all';
        }

        const dueDate = new Date(`${action.due_date}T00:00:00`);
        const isOpen = ['planned', 'in_progress'].includes(action.status);
        const isOverdue = isOpen && dueDate < today;
        const isNext7Days = isOpen && dueDate >= today && dueDate <= sevenDays;

        if (contractFocusFilter.value === 'overdue') {
            return isOverdue;
        }

        if (contractFocusFilter.value === 'next_7_days') {
            return isNext7Days;
        }

        return true;
    });
});

const contractActionCounters = computed(() => {
    const actions = props.project.generated_contract_actions || [];
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    const sevenDays = new Date(today);
    sevenDays.setDate(today.getDate() + 7);

    const isOpen = (action) => ['planned', 'in_progress'].includes(action?.status);
    const parseDueDate = (action) => {
        if (!action?.due_date) {
            return null;
        }

        return new Date(`${action.due_date}T00:00:00`);
    };

    const overdue = actions.filter((action) => {
        const dueDate = parseDueDate(action);
        return isOpen(action) && dueDate && dueDate < today;
    }).length;

    const next7Days = actions.filter((action) => {
        const dueDate = parseDueDate(action);
        return isOpen(action) && dueDate && dueDate >= today && dueDate <= sevenDays;
    }).length;

    return {
        all: actions.length,
        overdue,
        next7Days,
    };
});

const emailForm = useForm({
    recipient_email: props.project.email_recipient_default || '',
    cc_emails: '',
    report_scope: 'general',
    subject: '',
    message: '',
    attach_csv: true,
    attach_xlsx: true,
});

const sendProjectEmail = () => {
    if (!canManage.value) {
        return;
    }
    emailForm.post(route('projects.send-update-email', props.project.id), {
        preserveScroll: true,
    });
};

const checklistForm = useForm({
    document_name: '',
    description: '',
    status: 'todo',
    due_date: '',
    delivered_at: '',
    google_drive_file_id: '',
    google_drive_file_url: '',
    notes: '',
});

const uploadDriveForm = useForm({
    checklist_id: '',
    document: null,
});

const contractUploadForm = useForm({
    document: null,
    context_notes: '',
});

const contractSuggestionForms = useForm({
    contract_upload_id: '',
    context_notes: '',
});
const closedPracticeAnalysisForm = useForm({
    context_notes: '',
});

let geminiRefreshTimer = null;
const lastGeminiRefreshAt = ref(null);

const addChecklistItem = () => {
    if (!canManage.value) {
        return;
    }
    checklistForm.post(route('projects.grant-checklists.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => checklistForm.reset(),
    });
};

const updateChecklistStatus = (item, status) => {
    if (!canManage.value) {
        return;
    }
    router.patch(route('projects.grant-checklists.update', [props.project.id, item.id]), {
        ...item,
        status,
    }, { preserveScroll: true });
};

const removeChecklistItem = (itemId) => {
    if (!canManage.value) {
        return;
    }
    if (!confirm('Confermi eliminazione documento checklist?')) {
        return;
    }

    router.delete(route('projects.grant-checklists.destroy', [props.project.id, itemId]), {
        preserveScroll: true,
    });
};

const uploadChecklistDocument = () => {
    if (!canManage.value) {
        return;
    }
    if (!uploadDriveForm.checklist_id || !uploadDriveForm.document) {
        return;
    }

    uploadDriveForm.post(
        route('projects.grant-checklists.upload-drive', [props.project.id, uploadDriveForm.checklist_id]),
        {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => uploadDriveForm.reset(),
        },
    );
};

const uploadContractPlan = () => {
    if (!canManage.value || !contractUploadForm.document) {
        return;
    }

    contractUploadForm.post(route('projects.contract-plan.upload', props.project.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => contractUploadForm.reset(),
    });
};

const generateContractSuggestions = () => {
    if (!canManage.value || !contractSuggestionForms.contract_upload_id || !contractSuggestionForms.context_notes) {
        return;
    }

    contractSuggestionForms.post(
        route('projects.contract-plan.suggestions', [props.project.id, contractSuggestionForms.contract_upload_id]),
        { preserveScroll: true },
    );
};

const deleteContractUpload = (upload) => {
    if (!canManage.value) {
        return;
    }

    const confirmed = confirm(`Confermi eliminazione file "${upload.original_filename}"?`);
    if (!confirmed) {
        return;
    }

    router.delete(route('projects.contract-plan.destroy', [props.project.id, upload.id]), {
        preserveScroll: true,
    });
};

const analyzeClosedPractice = () => {
    if (!canManage.value) {
        return;
    }

    closedPracticeAnalysisForm.post(route('projects.grant-practice.analyze', props.project.id), {
        preserveScroll: true,
    });
};

const pendingContractUploads = computed(() => (
    props.project.contract_uploads || []
).filter((upload) => ['queued', 'processing'].includes(upload.processing_status)));

const completedContractUploads = computed(() => (
    props.project.contract_uploads || []
).filter((upload) => upload.processing_status === 'completed'));

const errorContractUploads = computed(() => (
    props.project.contract_uploads || []
).filter((upload) => upload.processing_status === 'error'));

const hasGeminiProcessing = computed(() => pendingContractUploads.value.length > 0);
const hasGrantPracticeAnalysisProcessing = computed(() => ['queued', 'processing'].includes(props.project.grant_practice_analysis_status || 'idle'));
const latestCompletedUpload = computed(() => completedContractUploads.value[0] || null);

const triggerGeminiRefresh = () => {
    lastGeminiRefreshAt.value = new Date();
    router.reload({
        only: ['project', 'flash'],
        preserveScroll: true,
        preserveState: true,
    });
};

onMounted(() => {
    if (!hasGeminiProcessing.value && !hasGrantPracticeAnalysisProcessing.value) {
        return;
    }

    geminiRefreshTimer = setInterval(triggerGeminiRefresh, 5000);
});

watch([hasGeminiProcessing, hasGrantPracticeAnalysisProcessing], ([isProcessingContracts, isProcessingGrant]) => {
    if ((isProcessingContracts || isProcessingGrant) && !geminiRefreshTimer) {
        geminiRefreshTimer = setInterval(triggerGeminiRefresh, 5000);
        return;
    }

    if (!isProcessingContracts && !isProcessingGrant && geminiRefreshTimer) {
        clearInterval(geminiRefreshTimer);
        geminiRefreshTimer = null;
    }
});

watch(
    () => props.project,
    () => {
        if (!isEditingOverview.value) {
            resetOverviewForm();
        }
    },
    { deep: true },
);

onUnmounted(() => {
    if (geminiRefreshTimer) {
        clearInterval(geminiRefreshTimer);
        geminiRefreshTimer = null;
    }
});
</script>

<template>
    <Head :title="`Progetto ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ project.name }}</h2>
                <div class="flex items-center gap-3">
                    <Link :href="route('projects.ascolto', project.id)" class="text-sm text-indigo-600 hover:underline">Wizard Ascolto</Link>
                    <Link :href="route('projects.tech-census.index', project.id)" class="text-sm text-indigo-600 hover:underline">Tecnologie e Canali</Link>
                    <Link :href="route('projects.processes.index', project.id)" class="text-sm text-indigo-600 hover:underline">Mappatura Processi</Link>
                    <Link :href="route('projects.interventions.index', project.id)" class="text-sm font-semibold text-amber-700 hover:underline">Priorità di Intervento</Link>
                    <Link :href="route('projects.compliance.index', project.id)" class="text-sm text-indigo-600 hover:underline">Compliance</Link>
                    <Link :href="route('projects.actions-board', project.id)" class="text-sm text-indigo-600 hover:underline">Board Azioni</Link>
                    <Link v-if="draftsProgramId" :href="route('grant-programs.drafts', { grantProgram: draftsProgramId, commessa: project.id })" class="text-sm text-indigo-600 hover:underline">Documenti di progetto</Link>
                    <Link v-if="canManage" :href="route('projects.edit', project.id)" class="text-sm text-blue-600 hover:underline">Modifica</Link>
                    <DangerButton v-if="canManage" @click="remove">Elimina</DangerButton>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="mb-4 rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashError"
                    class="mb-4 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                >
                    {{ flashError }}
                </div>
                <div
                    v-if="project.visura_sync_status === 'synced'"
                    class="mb-4 rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
                >
                    Visura sincronizzata con successo
                    <span v-if="project.last_visura_synced_at">
                        (ultimo aggiornamento: {{ project.last_visura_synced_at }})
                    </span>.
                </div>
                <div
                    v-else-if="project.visura_sync_status === 'error'"
                    class="mb-4 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                >
                    Ultima sincronizzazione visura fallita. Puoi rilanciare il processo.
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <dl class="grid grid-cols-1 gap-3 md:grid-cols-2">
                        <div><dt class="text-sm text-gray-500">Cliente</dt><dd class="text-sm text-gray-900">{{ project.client?.company_name || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">CIG progetto</dt><dd class="text-sm text-gray-900">{{ project.cig_code || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Fase corrente</dt><dd class="text-sm text-gray-900">{{ project.current_phase }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Stato</dt><dd class="text-sm text-gray-900">{{ project.status }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Inizio</dt><dd class="text-sm text-gray-900">{{ project.start_date || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Investimento complessivo</dt><dd class="text-sm text-gray-900">{{ formatEuro(project.total_investment_amount) }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Importo intervento {{ studioName }}</dt><dd class="text-sm text-gray-900">{{ formatEuro(project.intervention_amount) }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Scadenza rendicontazione finale</dt><dd class="text-sm text-gray-900">{{ project.final_reporting_due_date || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Sync visura</dt><dd class="text-sm text-gray-900">{{ project.visura_sync_status || 'idle' }}</dd></div>
                    </dl>
                    <div v-if="canManage" class="mt-4 flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white"
                            @click="retryVisuraSync"
                        >
                            Riprova sync visura
                        </button>
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                            @click="startOverviewEdit"
                        >
                            Modifica dati progetto
                        </button>
                    </div>
                    <div v-if="canManage && isEditingOverview" class="mt-4 rounded border border-slate-200 bg-slate-50 p-4">
                        <p class="text-sm font-semibold text-slate-900">Modifica dati riepilogo progetto</p>
                        <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                            <input v-model="overviewForm.client_id" type="hidden">
                            <input v-model="overviewForm.name" type="hidden">
                            <div>
                                <label class="text-xs font-medium text-gray-700">Fase corrente</label>
                                <input v-model="overviewForm.current_phase" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="overviewForm.errors.current_phase" />
                            </div>
                            <div>
                                <label class="text-xs font-medium text-gray-700">Stato</label>
                                <input v-model="overviewForm.status" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="overviewForm.errors.status" />
                            </div>
                            <div>
                                <label class="text-xs font-medium text-gray-700">Inizio</label>
                                <input v-model="overviewForm.start_date" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="overviewForm.errors.start_date" />
                            </div>
                            <div>
                                <label class="text-xs font-medium text-gray-700">CIG progetto</label>
                                <input v-model="overviewForm.cig_code" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="overviewForm.errors.cig_code" />
                            </div>
                            <div>
                                <label class="text-xs font-medium text-gray-700">Investimento complessivo (EUR)</label>
                                <MoneyInput
                                    v-model="overviewForm.total_investment_amount"
                                    :error="overviewForm.errors.total_investment_amount"
                                />
                            </div>
                            <div>
                                <label class="text-xs font-medium text-gray-700">Importo intervento {{ studioName }} (EUR)</label>
                                <MoneyInput
                                    v-model="overviewForm.intervention_amount"
                                    :error="overviewForm.errors.intervention_amount"
                                />
                            </div>
                            <div class="md:col-span-2">
                                <label class="text-xs font-medium text-gray-700">Scadenza rendicontazione finale</label>
                                <input v-model="overviewForm.final_reporting_due_date" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="overviewForm.errors.final_reporting_due_date" />
                            </div>
                        </div>
                        <div class="mt-4 flex items-center gap-3">
                            <button
                                type="button"
                                class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                                :disabled="overviewForm.processing"
                                @click="saveOverviewEdit"
                            >
                                Salva modifiche
                            </button>
                            <button
                                type="button"
                                class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-white"
                                @click="cancelOverviewEdit"
                            >
                                Annulla
                            </button>
                        </div>
                    </div>
                </div>

                <div class="mt-6 rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Bando associato alla commessa</h3>
                    <div v-if="project.grant_reference" class="mt-3 space-y-2 text-sm text-gray-700">
                        <p><strong>Nome:</strong> {{ project.grant_reference.name }}</p>
                        <p><strong>Ente:</strong> {{ project.grant_reference.funding_entity || '-' }}</p>
                        <p><strong>Descrizione:</strong> {{ project.grant_reference.description || '-' }}</p>
                        <p><strong>Drive folder ID:</strong> {{ project.grant_reference.google_drive_folder_id || '-' }}</p>
                        <p><strong>Business plan (file ID):</strong> {{ project.grant_reference.awarded_practice_drive_file_id || '-' }}</p>
                        <p><strong>Pratica evasa (file ID):</strong> {{ project.grant_reference.closed_practice_drive_file_id || '-' }}</p>
                    </div>
                    <div v-if="canManage && project.grant_reference?.closed_practice_drive_file_id" class="mt-4 space-y-3 border-t border-gray-200 pt-4">
                        <div
                            class="rounded border px-3 py-2 text-xs"
                            :class="{
                                'border-blue-200 bg-blue-50 text-blue-700': ['queued', 'processing'].includes(project.grant_practice_analysis_status || 'idle'),
                                'border-green-200 bg-green-50 text-green-700': project.grant_practice_analysis_status === 'completed',
                                'border-red-200 bg-red-50 text-red-700': project.grant_practice_analysis_status === 'error',
                                'border-slate-200 bg-slate-50 text-slate-700': !project.grant_practice_analysis_status || project.grant_practice_analysis_status === 'idle',
                            }"
                        >
                            <span v-if="project.grant_practice_analysis_status === 'queued'">
                                Analisi pratica evasa in coda (queued). Avvio automatico in corso...
                            </span>
                            <span v-else-if="project.grant_practice_analysis_status === 'processing'">
                                Gemini sta elaborando la pratica evasa (processing). Refresh automatico ogni 5 secondi.
                            </span>
                            <span v-else-if="project.grant_practice_analysis_status === 'completed'">
                                Analisi completata con successo
                                <span v-if="project.grant_practice_analysis_completed_at">
                                    ({{ project.grant_practice_analysis_completed_at }})
                                </span>.
                            </span>
                            <span v-else-if="project.grant_practice_analysis_status === 'error'">
                                Analisi terminata con errore: {{ project.grant_practice_analysis_error || 'dettaglio non disponibile' }}
                            </span>
                            <span v-else>
                                Nessuna analisi pratica evasa in esecuzione.
                            </span>
                        </div>
                        <p class="text-xs text-gray-600">
                            Gemini legge la pratica evasa (documento finanziato) e produce un riepilogo tecnico con confronto rispetto ai task/contratto presenti.
                        </p>
                        <textarea
                            v-model="closedPracticeAnalysisForm.context_notes"
                            rows="2"
                            class="w-full rounded-md border-gray-300 text-sm"
                            placeholder="Note opzionali: punti contrattuali su cui concentrare il confronto"
                        />
                        <button
                            type="button"
                            class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                            :disabled="closedPracticeAnalysisForm.processing || hasGrantPracticeAnalysisProcessing"
                            @click="analyzeClosedPractice"
                        >
                            Genera riassunto tecnico pratica evasa
                        </button>
                    </div>
                    <div v-if="project.grant_outcome_analysis?.response_received" class="mt-4 rounded border border-indigo-100 bg-indigo-50 p-3 text-xs text-indigo-900">
                        <p class="font-semibold">
                            Ultimo riepilogo tecnico Gemini
                            <span v-if="project.grant_outcome_analysis?.created_at">({{ project.grant_outcome_analysis.created_at }})</span>
                        </p>
                        <pre class="mt-2 whitespace-pre-wrap break-words text-[11px]">{{ project.grant_outcome_analysis.response_received }}</pre>
                    </div>
                    <p v-if="!project.grant_reference" class="mt-3 text-sm text-gray-500">Nessun bando associato. Puoi associarlo/modificarlo dalla scheda di modifica progetto.</p>
                </div>

                <div class="mt-6 rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Checklist documenti bando</h3>
                    <p class="mt-1 text-sm text-gray-600">Spazio operativo per i documenti da produrre/consegnare per i requisiti del bando.</p>

                    <form v-if="canManage" class="mt-4 space-y-4 border-b border-gray-200 pb-5" @submit.prevent="addChecklistItem">
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="text-sm text-gray-700">Documento</label>
                                <input v-model="checklistForm.document_name" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="checklistForm.errors.document_name" />
                            </div>
                            <div>
                                <label class="text-sm text-gray-700">Stato</label>
                                <select v-model="checklistForm.status" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                    <option value="todo">Da fare</option>
                                    <option value="in_progress">In lavorazione</option>
                                    <option value="done">Consegnato</option>
                                </select>
                            </div>
                            <div>
                                <label class="text-sm text-gray-700">Scadenza</label>
                                <input v-model="checklistForm.due_date" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-2" :message="checklistForm.errors.due_date" />
                            </div>
                            <div>
                                <label class="text-sm text-gray-700">Data consegna</label>
                                <input v-model="checklistForm.delivered_at" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-2" :message="checklistForm.errors.delivered_at" />
                            </div>
                            <div>
                                <label class="text-sm text-gray-700">Google Drive file ID</label>
                                <input v-model="checklistForm.google_drive_file_id" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </div>
                            <div>
                                <label class="text-sm text-gray-700">Google Drive URL</label>
                                <input v-model="checklistForm.google_drive_file_url" type="url" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </div>
                            <div class="md:col-span-2">
                                <label class="text-sm text-gray-700">Descrizione/Requisito</label>
                                <textarea v-model="checklistForm.description" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </div>
                            <div class="md:col-span-2">
                                <label class="text-sm text-gray-700">Note</label>
                                <textarea v-model="checklistForm.notes" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </div>
                        </div>
                        <button type="submit" class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white" :disabled="checklistForm.processing">
                            Aggiungi documento checklist
                        </button>
                    </form>

                    <form v-if="canManage" class="mt-4 space-y-3 border-b border-gray-200 pb-5" @submit.prevent="uploadChecklistDocument">
                        <p class="text-sm font-semibold text-gray-900">Carica file checklist su Google Drive</p>
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <select v-model="uploadDriveForm.checklist_id" class="rounded-md border-gray-300 text-sm">
                                <option value="">Seleziona documento checklist</option>
                                <option v-for="item in project.grant_checklists || []" :key="item.id" :value="item.id">
                                    {{ item.document_name }}
                                </option>
                            </select>
                            <input type="file" class="rounded-md border-gray-300 text-sm" @change="uploadDriveForm.document = $event.target.files[0]" />
                        </div>
                        <InputError class="mt-1" :message="uploadDriveForm.errors.document" />
                        <button type="submit" class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white" :disabled="uploadDriveForm.processing">
                            Carica su Drive
                        </button>
                    </form>

                    <div class="mt-4 space-y-3">
                        <div v-for="item in project.grant_checklists || []" :key="item.id" class="rounded border border-gray-200 p-3">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-sm font-semibold text-gray-900">{{ item.document_name }}</p>
                                    <p class="text-xs text-gray-500">{{ item.description || '-' }}</p>
                                    <p class="mt-1 text-xs text-gray-500">Scadenza: {{ item.due_date || '-' }} | Consegna: {{ item.delivered_at || '-' }}</p>
                                    <p class="mt-1 text-xs text-gray-500">Drive: {{ item.google_drive_file_id || '-' }}</p>
                                    <p class="mt-1 text-xs text-gray-500" v-if="item.google_drive_file_url">
                                        <a :href="item.google_drive_file_url" target="_blank" class="text-indigo-600 hover:underline">Apri file su Drive</a>
                                    </p>
                                </div>
                                <div v-if="canManage" class="flex items-center gap-2">
                                    <button type="button" class="rounded border border-gray-300 px-2 py-1 text-xs" @click="updateChecklistStatus(item, 'todo')">Da fare</button>
                                    <button type="button" class="rounded border border-gray-300 px-2 py-1 text-xs" @click="updateChecklistStatus(item, 'in_progress')">In corso</button>
                                    <button type="button" class="rounded border border-gray-300 px-2 py-1 text-xs" @click="updateChecklistStatus(item, 'done')">Fatto</button>
                                    <button type="button" class="rounded border border-red-300 px-2 py-1 text-xs text-red-700" @click="removeChecklistItem(item.id)">Elimina</button>
                                </div>
                            </div>
                        </div>
                        <p v-if="(project.grant_checklists || []).length === 0" class="text-sm text-gray-500">Nessun documento in checklist.</p>
                    </div>
                </div>

                <div class="mt-6 rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Preventivo/Contratto AI</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Carica il documento: Gemini genera automaticamente task, sotto-task, output attesi e giorni previsti.
                        Le scadenze e le fasi operative le imposti poi in board.
                    </p>
                    <div
                        v-if="hasGeminiProcessing"
                        class="mt-3 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"
                    >
                        Gemini sta elaborando {{ pendingContractUploads.length }}
                        {{ pendingContractUploads.length === 1 ? 'preventivo/contratto' : 'preventivi/contratti' }}.
                        Refresh automatico ogni 5 secondi attivo.
                        <span v-if="lastGeminiRefreshAt">
                            Ultimo controllo: {{ lastGeminiRefreshAt.toLocaleTimeString('it-IT') }}.
                        </span>
                    </div>
                    <div
                        v-else-if="latestCompletedUpload"
                        class="mt-3 rounded border border-green-200 bg-green-50 px-3 py-2 text-xs text-green-800"
                    >
                        Gemini ha concluso l'elaborazione.
                        Ultimo completamento: {{ latestCompletedUpload.processed_at || '-' }}.
                    </div>
                    <div
                        v-if="!hasGeminiProcessing && errorContractUploads.length > 0"
                        class="mt-2 rounded border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800"
                    >
                        Attenzione: {{ errorContractUploads.length }}
                        {{ errorContractUploads.length === 1 ? 'file risulta in errore' : 'file risultano in errore' }}.
                        Puoi ricaricare il documento per rilanciare Gemini.
                    </div>

                    <form v-if="canManage" class="mt-4 space-y-3 border-b border-gray-200 pb-5" @submit.prevent="uploadContractPlan">
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <input type="file" class="rounded-md border-gray-300 text-sm" @change="contractUploadForm.document = $event.target.files[0]" />
                            <textarea
                                v-model="contractUploadForm.context_notes"
                                rows="2"
                                class="rounded-md border-gray-300 text-sm"
                                placeholder="Contesto iniziale opzionale (vincoli, obiettivi, note cliente)"
                            />
                        </div>
                        <InputError class="mt-1" :message="contractUploadForm.errors.document" />
                        <button type="submit" class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white" :disabled="contractUploadForm.processing">
                            Carica e genera task automatici
                        </button>
                    </form>

                    <form v-if="canManage && (project.contract_uploads || []).length > 0" class="mt-4 space-y-3 border-b border-gray-200 pb-5" @submit.prevent="generateContractSuggestions">
                        <p class="text-sm font-semibold text-gray-900">Suggerimenti automatici di modifica azioni</p>
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <select v-model="contractSuggestionForms.contract_upload_id" class="rounded-md border-gray-300 text-sm">
                                <option value="">Seleziona preventivo/contratto</option>
                                <option v-for="upload in project.contract_uploads || []" :key="upload.id" :value="upload.id">
                                    {{ upload.original_filename }} ({{ upload.processing_status }})
                                </option>
                            </select>
                            <textarea
                                v-model="contractSuggestionForms.context_notes"
                                rows="2"
                                class="rounded-md border-gray-300 text-sm"
                                placeholder="Es. Dopo fase 2 il cliente usa ERP: suggerisci sostituzione attività CRM mantenendo tempi/ambito/quotazione"
                            />
                        </div>
                        <button type="submit" class="rounded bg-slate-700 px-4 py-2 text-sm font-medium text-white" :disabled="contractSuggestionForms.processing">
                            Genera suggerimenti AI per la progettista
                        </button>
                    </form>

                    <div class="mt-4 space-y-3">
                        <div v-for="upload in project.contract_uploads || []" :key="upload.id" class="rounded border border-gray-200 p-3 text-sm">
                            <div class="flex items-start justify-between gap-3">
                                <p class="font-semibold text-gray-900">{{ upload.original_filename }}</p>
                                <button
                                    v-if="canManage"
                                    type="button"
                                    class="rounded border border-red-300 px-2 py-1 text-xs text-red-700 hover:bg-red-50"
                                    @click="deleteContractUpload(upload)"
                                >
                                    Elimina
                                </button>
                            </div>
                            <p class="text-xs text-gray-500">Stato: {{ upload.processing_status }} | Caricato: {{ upload.created_at || '-' }} | Processato: {{ upload.processed_at || '-' }}</p>
                            <p
                                v-if="upload.processing_message"
                                class="mt-1 rounded border border-red-200 bg-red-50 px-2 py-1 text-xs text-red-800"
                            >
                                Motivo tecnico: {{ upload.processing_message }}
                            </p>
                            <p v-if="upload.context_notes" class="mt-1 text-xs text-gray-600">Contesto: {{ upload.context_notes }}</p>
                            <div v-if="(upload.suggested_changes || []).length > 0" class="mt-2 space-y-2">
                                <p class="text-xs font-semibold text-gray-700">Suggerimenti AI:</p>
                                <div v-for="(suggestion, index) in upload.suggested_changes" :key="`${upload.id}-${index}`" class="rounded bg-gray-50 p-2 text-xs">
                                    <p><strong>Task:</strong> {{ suggestion.task_title || '-' }}</p>
                                    <p><strong>Proposta:</strong> {{ suggestion.suggested_title || '-' }} - {{ suggestion.suggested_description || '-' }}</p>
                                    <p><strong>Motivo:</strong> {{ suggestion.reason || '-' }}</p>
                                </div>
                            </div>
                        </div>
                        <p v-if="(project.contract_uploads || []).length === 0" class="text-sm text-gray-500">Nessun preventivo/contratto caricato.</p>
                    </div>

                    <div class="mt-4">
                        <h4 class="text-sm font-semibold text-gray-900">Vista operativa semplice: previsto da preventivo</h4>
                        <div class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-6">
                            <div class="rounded bg-gray-50 p-2 text-xs"><strong>Totali:</strong> {{ project.contract_execution_overview?.total || 0 }}</div>
                            <div class="rounded bg-gray-50 p-2 text-xs"><strong>Pianificate:</strong> {{ project.contract_execution_overview?.planned || 0 }}</div>
                            <div class="rounded bg-gray-50 p-2 text-xs"><strong>In corso:</strong> {{ project.contract_execution_overview?.in_progress || 0 }}</div>
                            <div class="rounded bg-gray-50 p-2 text-xs"><strong>Completate:</strong> {{ project.contract_execution_overview?.completed || 0 }}</div>
                            <div class="rounded bg-gray-50 p-2 text-xs"><strong>In ritardo:</strong> {{ project.contract_execution_overview?.overdue || 0 }}</div>
                            <div class="rounded bg-gray-50 p-2 text-xs"><strong>Avanzamento medio:</strong> {{ project.contract_execution_overview?.avg_progress || 0 }}%</div>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="rounded border px-3 py-1 text-xs"
                                :class="contractFocusFilter === 'all' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-300 text-gray-700'"
                                @click="contractFocusFilter = 'all'"
                            >
                                Tutte ({{ contractActionCounters.all }})
                            </button>
                            <button
                                type="button"
                                class="rounded border px-3 py-1 text-xs"
                                :class="contractFocusFilter === 'overdue' ? 'border-red-500 bg-red-50 text-red-700' : 'border-gray-300 text-gray-700'"
                                @click="contractFocusFilter = 'overdue'"
                            >
                                Solo in ritardo ({{ contractActionCounters.overdue }})
                            </button>
                            <button
                                type="button"
                                class="rounded border px-3 py-1 text-xs"
                                :class="contractFocusFilter === 'next_7_days' ? 'border-amber-500 bg-amber-50 text-amber-700' : 'border-gray-300 text-gray-700'"
                                @click="contractFocusFilter = 'next_7_days'"
                            >
                                Prossimi 7 giorni ({{ contractActionCounters.next7Days }})
                            </button>
                        </div>
                        <div class="mt-2 space-y-2">
                            <div v-for="action in filteredContractActions" :key="action.id" class="rounded border border-gray-200 p-3 text-xs text-gray-700">
                                <p><strong>{{ action.title }}</strong> ({{ action.planned_days || 0 }} gg)</p>
                                <p>{{ action.description || '-' }}</p>
                                <p>Output atteso: {{ action.expected_output || '-' }}</p>
                                <p>Ambito: {{ action.contractual_scope || '-' }} | Quotazione: {{ action.contractual_quote_item || '-' }}</p>
                                <p>Stato: {{ action.status || '-' }} | Avanzamento: {{ action.progress_percentage || 0 }}% | Scadenza: {{ action.due_date || 'da definire' }}</p>
                                <p
                                    v-if="action.suggested_change"
                                    class="mt-1 rounded bg-amber-50 p-2 text-[11px] text-amber-900"
                                >
                                    <strong>Modifica suggerita:</strong>
                                    {{ action.suggested_change.suggested_title || action.title }} -
                                    {{ action.suggested_change.suggested_description || '-' }}
                                    <span v-if="action.suggested_change.reason"> (Motivo: {{ action.suggested_change.reason }})</span>
                                </p>
                            </div>
                            <p v-if="(project.generated_contract_actions || []).length === 0" class="text-xs text-gray-500">Nessun task ancora generato.</p>
                            <p v-else-if="filteredContractActions.length === 0" class="text-xs text-gray-500">Nessuna azione trovata per il filtro selezionato.</p>
                        </div>
                    </div>
                </div>

                <div class="mt-6 rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Invio aggiornamenti e report via email</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Invia una comunicazione generale o un report di dettaglio al cliente.
                    </p>

                    <form v-if="canManage" class="mt-4 space-y-4" @submit.prevent="sendProjectEmail">
                        <div>
                            <label class="text-sm text-gray-700">Destinatario</label>
                            <input v-model="emailForm.recipient_email" type="email" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            <InputError class="mt-1" :message="emailForm.errors.recipient_email" />
                        </div>
                        <div>
                            <label class="text-sm text-gray-700">CC multipli (separati da virgola)</label>
                            <input v-model="emailForm.cc_emails" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" placeholder="mail1@dominio.it, mail2@dominio.it" />
                            <InputError class="mt-1" :message="emailForm.errors.cc_emails" />
                        </div>

                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="text-sm text-gray-700">Tipo comunicazione</label>
                                <select v-model="emailForm.report_scope" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                    <option value="general">Aggiornamento generale</option>
                                    <option value="detail">Report di dettaglio</option>
                                </select>
                                <InputError class="mt-1" :message="emailForm.errors.report_scope" />
                            </div>
                            <div>
                                <label class="text-sm text-gray-700">Oggetto personalizzato (opzionale)</label>
                                <input v-model="emailForm.subject" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                                <InputError class="mt-1" :message="emailForm.errors.subject" />
                            </div>
                        </div>

                        <div>
                            <label class="text-sm text-gray-700">Messaggio aggiuntivo (opzionale)</label>
                            <textarea v-model="emailForm.message" rows="4" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            <InputError class="mt-1" :message="emailForm.errors.message" />
                        </div>

                        <div class="flex flex-wrap items-center gap-4">
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input v-model="emailForm.attach_csv" type="checkbox">
                                Allega CSV
                            </label>
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input v-model="emailForm.attach_xlsx" type="checkbox">
                                Allega XLSX
                            </label>
                        </div>

                        <button
                            type="submit"
                            class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                            :disabled="emailForm.processing"
                        >
                            Invia email al cliente
                        </button>
                    </form>

                    <div class="mt-6">
                        <h4 class="text-sm font-semibold text-gray-900">Storico email inviate (audit)</h4>
                        <div class="mt-2 space-y-2">
                            <div v-for="log in project.email_logs || []" :key="log.id" class="rounded border border-gray-200 p-2 text-xs text-gray-700">
                                <p><strong>{{ log.sent_at }}</strong> - {{ log.subject }}</p>
                                <p>To: {{ log.recipient_email }} <span v-if="log.cc_emails">| CC: {{ log.cc_emails }}</span></p>
                                <p>Scope: {{ log.report_scope }} | CSV: {{ log.has_csv_attachment ? 'si' : 'no' }} | XLSX: {{ log.has_xlsx_attachment ? 'si' : 'no' }}</p>
                            </div>
                            <p v-if="(project.email_logs || []).length === 0" class="text-xs text-gray-500">Nessuna email inviata.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!--
                Ore lavorate.

                In fondo e non in cima: la pagina risponde prima a «come va la
                commessa», e il consuntivo ore e' il dettaglio che si guarda
                dopo. Chi registra le ore ci arriva dal pulsante, non
                scorrendo.
            -->
            <div class="mt-6">
                <TimeEntriesPanel
                    :project-id="project.id"
                    :entries="timeEntries"
                    :hours-by-action="hoursByAction"
                    :variance="actionsVariance"
                    :action-options="actionOptions"
                    :can-manage="can.manage"
                />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
