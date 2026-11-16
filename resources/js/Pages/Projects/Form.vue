<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref } from 'vue';

// Nome dello studio che eroga il servizio: l'importo dell'intervento è la
// sua quota, e l'etichetta cambia da studio a studio.
const studioName = computed(
    () => usePage().props.ownerCompany?.display_name || 'studio',
);

const props = defineProps({
    project: {
        type: Object,
        default: null,
    },
    mode: {
        type: String,
        required: true,
    },
    preselectedClientId: {
        type: Number,
        default: null,
    },
    clients: {
        type: Array,
        required: true,
    },
    parentProjects: {
        type: Array,
        required: true,
    },
    grantReferences: {
        type: Array,
        required: true,
    },
});

const form = useForm({
    client_id: props.project?.client_id ?? props.preselectedClientId ?? '',
    parent_project_id: props.project?.parent_project_id ?? '',
    grant_reference_id: props.project?.grant_reference_id ?? '',
    name: props.project?.name ?? '',
    cig_code: props.project?.cig_code ?? '',
    description: props.project?.description ?? '',
    total_investment_amount: props.project?.total_investment_amount ?? '',
    intervention_amount: props.project?.intervention_amount ?? '',
    final_reporting_due_date: props.project?.final_reporting_due_date ?? '',
    current_phase: props.project?.current_phase ?? 'ascolto',
    status: props.project?.status ?? 'draft',
    start_date: props.project?.start_date ?? '',
    expected_end_date: props.project?.expected_end_date ?? '',
    actual_end_date: props.project?.actual_end_date ?? '',
    new_grant_reference_name: '',
    new_grant_funding_entity: props.project?.new_grant_funding_entity ?? '',
    new_grant_description: props.project?.new_grant_description ?? '',
    new_grant_drive_folder_id: props.project?.new_grant_drive_folder_id ?? '',
    new_grant_awarded_file_id: props.project?.new_grant_awarded_file_id ?? '',
    new_grant_closed_file_id: props.project?.new_grant_closed_file_id ?? '',
    contract_document: null,
    contract_context_notes: '',
});

const amountFormatter = new Intl.NumberFormat('it-IT', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const totalInvestmentDisplay = ref('');
const interventionAmountDisplay = ref('');

const parseItalianAmount = (value) => {
    const raw = String(value ?? '').trim();
    if (raw === '') {
        return '';
    }

    let normalized = raw
        .replace(/[€\s]/g, '')
        .replace(/[^0-9,.-]/g, '');

    const hasComma = normalized.includes(',');
    const dotCount = (normalized.match(/\./g) || []).length;

    if (hasComma) {
        // Formato italiano: 1.850.500,25 -> 1850500.25
        normalized = normalized.replace(/\./g, '').replace(',', '.');
    } else if (dotCount > 1) {
        // Punti multipli senza virgola: trattali come separatori migliaia.
        normalized = normalized.replace(/\./g, '');
    } else if (dotCount === 1) {
        const [left, right] = normalized.split('.');
        // 37.000 -> 37000 (separatore migliaia)
        if ((right || '').length === 3 && (left || '').length <= 3) {
            normalized = `${left}${right}`;
        }
    }

    const numeric = Number.parseFloat(normalized);
    return Number.isFinite(numeric) ? numeric.toFixed(2) : '';
};

const formatItalianCurrency = (value) => {
    const numeric = Number.parseFloat(parseItalianAmount(value));
    if (!Number.isFinite(numeric)) {
        return '';
    }

    return `€ ${amountFormatter.format(numeric)}`;
};

const syncAmountDisplaysFromForm = () => {
    totalInvestmentDisplay.value = formatItalianCurrency(form.total_investment_amount);
    interventionAmountDisplay.value = formatItalianCurrency(form.intervention_amount);
};

syncAmountDisplaysFromForm();

const onAmountInput = (field, displayValue) => {
    if (field === 'total_investment_amount') {
        totalInvestmentDisplay.value = displayValue;
    } else {
        interventionAmountDisplay.value = displayValue;
    }
};

const onAmountBlur = (field) => {
    if (field === 'total_investment_amount') {
        form.total_investment_amount = parseItalianAmount(totalInvestmentDisplay.value);
        totalInvestmentDisplay.value = formatItalianCurrency(form.total_investment_amount);
        return;
    }

    form.intervention_amount = parseItalianAmount(interventionAmountDisplay.value);
    interventionAmountDisplay.value = formatItalianCurrency(form.intervention_amount);
};

const submit = () => {
    form.total_investment_amount = parseItalianAmount(totalInvestmentDisplay.value);
    form.intervention_amount = parseItalianAmount(interventionAmountDisplay.value);

    if (props.mode === 'edit') {
        form
            .transform((data) => ({
                ...data,
                _method: 'patch',
            }))
            .post(route('projects.update', props.project.id), {
                forceFormData: true,
            });
        return;
    }

    form.post(route('projects.store'), {
        forceFormData: true,
    });
};

const driveFolderUrl = computed(() => {
    const folderId = String(form.new_grant_drive_folder_id || '').trim();
    return folderId !== '' ? `https://drive.google.com/drive/folders/${folderId}` : '';
});

const driveAwardedFileUrl = computed(() => {
    const fileId = String(form.new_grant_awarded_file_id || '').trim();
    return fileId !== '' ? `https://drive.google.com/file/d/${fileId}/view` : '';
});

const driveClosedFileUrl = computed(() => {
    const fileId = String(form.new_grant_closed_file_id || '').trim();
    return fileId !== '' ? `https://drive.google.com/file/d/${fileId}/view` : '';
});

const latestContractUpload = computed(() => props.project?.latest_contract_upload ?? null);

const picker = ref({
    open: false,
    type: 'folder',
    source: 'my_drive',
    targetField: '',
    currentParentId: 'root',
    breadcrumb: [{ id: 'root', name: 'Drive' }],
    loading: false,
    items: [],
});
const pickerSources = [
    { id: 'my_drive', label: 'Il mio Drive' },
    { id: 'shared_drives', label: 'Drive condivisi' },
    { id: 'computers', label: 'Computer' },
    { id: 'shared_with_me', label: 'Condivisi con me' },
];
const manualDriveParentId = ref('');

const openDrivePicker = async (targetField, type) => {
    picker.value.open = true;
    picker.value.type = type;
    picker.value.source = 'my_drive';
    picker.value.targetField = targetField;
    picker.value.currentParentId = 'root';
    picker.value.breadcrumb = [{ id: 'root', name: 'Drive' }];
    await loadDriveItems('root');
};

const selectPickerSource = async (sourceId) => {
    picker.value.source = sourceId;
    picker.value.currentParentId = 'root';
    const label = pickerSources.find((source) => source.id === sourceId)?.label || 'Drive';
    picker.value.breadcrumb = [{ id: 'root', name: label }];
    await loadDriveItems('root');
};

const closeDrivePicker = () => {
    picker.value.open = false;
    manualDriveParentId.value = '';
};

const loadDriveItems = async (parentId) => {
    picker.value.loading = true;
    try {
        const response = await axios.get(route('drive.browse'), {
            params: {
                type: picker.value.type,
                parent_id: parentId === 'root' ? '' : parentId,
                source: picker.value.source,
            },
        });
        picker.value.currentParentId = parentId;
        picker.value.items = response.data.items || [];
    } finally {
        picker.value.loading = false;
    }
};

const navigateFolder = async (item) => {
    const folderId = item?.target_id || item?.id;
    if (!folderId) {
        return;
    }

    picker.value.breadcrumb.push({ id: folderId, name: item.name });
    await loadDriveItems(folderId);
};

const goToCrumb = async (index) => {
    const crumb = picker.value.breadcrumb[index];
    if (!crumb) {
        return;
    }

    picker.value.breadcrumb = picker.value.breadcrumb.slice(0, index + 1);
    await loadDriveItems(crumb.id);
};

const openManualFolderId = async () => {
    const folderId = String(manualDriveParentId.value || '').trim();
    if (folderId === '') {
        return;
    }

    picker.value.breadcrumb = [{ id: 'root', name: 'Drive' }, { id: folderId, name: folderId }];
    await loadDriveItems(folderId);
};

const selectDriveItem = (item) => {
    if (!item?.id || !picker.value.targetField) {
        return;
    }

    if (item?.can_select === false || String(item.id).startsWith('__')) {
        return;
    }

    if (picker.value.type === 'file' && item.is_folder) {
        return;
    }

    form[picker.value.targetField] = item.target_id || item.id;
    closeDrivePicker();
};
</script>

<template>
    <Head :title="mode === 'edit' ? 'Modifica Progetto' : 'Nuovo Progetto'" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ mode === 'edit' ? 'Modifica Progetto' : 'Nuovo Progetto' }}
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
                <form @submit.prevent="submit" class="space-y-4 rounded bg-white p-6 shadow">
                    <div>
                        <InputLabel for="client_id" value="Cliente" />
                        <select id="client_id" v-model="form.client_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona cliente</option>
                            <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.client_id" />
                    </div>

                    <div>
                        <InputLabel for="name" value="Nome progetto" />
                        <TextInput id="name" v-model="form.name" class="mt-1 block w-full" required />
                        <InputError class="mt-2" :message="form.errors.name" />
                    </div>

                    <div>
                        <InputLabel for="cig_code" value="CIG progetto" />
                        <TextInput
                            id="cig_code"
                            v-model="form.cig_code"
                            class="mt-1 block w-full"
                            maxlength="20"
                            placeholder="Inserisci CIG"
                        />
                        <InputError class="mt-2" :message="form.errors.cig_code" />
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <InputLabel for="total_investment_amount" value="Investimento complessivo progetto (EUR)" />
                            <TextInput
                                id="total_investment_amount"
                                :model-value="totalInvestmentDisplay"
                                type="text"
                                inputmode="decimal"
                                class="mt-1 block w-full"
                                placeholder="es. € 1.850.500,25"
                                @update:model-value="(value) => onAmountInput('total_investment_amount', value)"
                                @blur="onAmountBlur('total_investment_amount')"
                            />
                            <InputError class="mt-2" :message="form.errors.total_investment_amount" />
                        </div>
                        <div>
                            <InputLabel for="intervention_amount" :value="`Importo intervento ${studioName} (EUR)`" />
                            <TextInput
                                id="intervention_amount"
                                :model-value="interventionAmountDisplay"
                                type="text"
                                inputmode="decimal"
                                class="mt-1 block w-full"
                                placeholder="es. € 37.000,00"
                                @update:model-value="(value) => onAmountInput('intervention_amount', value)"
                                @blur="onAmountBlur('intervention_amount')"
                            />
                            <InputError class="mt-2" :message="form.errors.intervention_amount" />
                        </div>
                    </div>

                    <div>
                        <InputLabel for="final_reporting_due_date" value="Scadenza rendicontazione finale" />
                        <TextInput
                            id="final_reporting_due_date"
                            v-model="form.final_reporting_due_date"
                            type="date"
                            class="mt-1 block w-full"
                        />
                        <InputError class="mt-2" :message="form.errors.final_reporting_due_date" />
                    </div>

                    <div class="rounded-md border border-gray-200 p-4">
                        <p class="text-sm font-semibold text-gray-900">Riferimento bando</p>
                        <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                            <template v-if="$page.props.auth.user.google_workspace_connected_at">
                                <span class="rounded border border-green-200 bg-green-50 px-3 py-1 text-xs text-green-800">
                                    Google Workspace collegato
                                    <span v-if="$page.props.auth.user.google_workspace_email">
                                        ({{ $page.props.auth.user.google_workspace_email }})
                                    </span>
                                </span>
                                <Link
                                    :href="route('google-workspace.disconnect')"
                                    method="post"
                                    as="button"
                                    class="rounded border border-red-200 px-3 py-1 text-xs text-red-700 hover:bg-red-50"
                                >
                                    Disconnetti Google
                                </Link>
                            </template>
                            <a
                                v-else
                                :href="route('google-workspace.connect')"
                                class="rounded border border-green-300 px-3 py-1 text-xs text-green-700 hover:bg-green-50"
                            >
                                Connetti Google Workspace
                            </a>
                            <a
                                href="https://drive.google.com/"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="rounded border border-indigo-300 px-3 py-1 text-indigo-700 hover:bg-indigo-50"
                            >
                                Apri Google Drive
                            </a>
                            <a
                                v-if="driveFolderUrl"
                                :href="driveFolderUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="rounded border border-slate-300 px-3 py-1 text-slate-700 hover:bg-slate-50"
                            >
                                Apri cartella pratica
                            </a>
                        </div>
                        <div class="mt-3">
                            <InputLabel for="grant_reference_id" value="Bando esistente" />
                            <select id="grant_reference_id" v-model="form.grant_reference_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                <option value="">Nessun bando selezionato</option>
                                <option v-for="grant in grantReferences" :key="grant.id" :value="grant.id">{{ grant.name }}</option>
                            </select>
                            <InputError class="mt-2" :message="form.errors.grant_reference_id" />
                        </div>

                        <p class="mt-4 text-xs text-gray-500">Oppure crea un nuovo riferimento bando (es. Mini Pia Taranto, Bando Transizioni).</p>
                        <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <InputLabel for="new_grant_reference_name" value="Nome nuovo bando" />
                                <TextInput id="new_grant_reference_name" v-model="form.new_grant_reference_name" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.new_grant_reference_name" />
                            </div>
                            <div>
                                <InputLabel for="new_grant_funding_entity" value="Ente finanziatore" />
                                <TextInput id="new_grant_funding_entity" v-model="form.new_grant_funding_entity" class="mt-1 block w-full" />
                            </div>
                            <div class="md:col-span-2">
                                <InputLabel for="new_grant_description" value="Descrizione bando" />
                                <textarea id="new_grant_description" v-model="form.new_grant_description" rows="3" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                            </div>
                            <div>
                                <InputLabel for="new_grant_drive_folder_id" value="Google Drive folder ID pratica" />
                                <TextInput id="new_grant_drive_folder_id" v-model="form.new_grant_drive_folder_id" class="mt-1 block w-full" />
                                <button
                                    type="button"
                                    class="mt-1 text-xs text-indigo-600 hover:underline"
                                    @click="openDrivePicker('new_grant_drive_folder_id', 'folder')"
                                >
                                    Sfoglia Drive e seleziona cartella
                                </button>
                            </div>
                            <div>
                                <InputLabel for="new_grant_awarded_file_id" value="File ID Business plan" />
                                <TextInput id="new_grant_awarded_file_id" v-model="form.new_grant_awarded_file_id" class="mt-1 block w-full" />
                                <button
                                    type="button"
                                    class="mt-1 text-xs text-indigo-600 hover:underline"
                                    @click="openDrivePicker('new_grant_awarded_file_id', 'file')"
                                >
                                    Sfoglia Drive e seleziona file
                                </button>
                                <a
                                    v-if="driveAwardedFileUrl"
                                    :href="driveAwardedFileUrl"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="mt-1 inline-block text-xs text-indigo-600 hover:underline"
                                >
                                    Apri file Business plan su Drive
                                </a>
                            </div>
                            <div>
                                <InputLabel for="new_grant_closed_file_id" value="File ID pratica evasa" />
                                <TextInput id="new_grant_closed_file_id" v-model="form.new_grant_closed_file_id" class="mt-1 block w-full" />
                                <button
                                    type="button"
                                    class="mt-1 text-xs text-indigo-600 hover:underline"
                                    @click="openDrivePicker('new_grant_closed_file_id', 'file')"
                                >
                                    Sfoglia Drive e seleziona file
                                </button>
                                <a
                                    v-if="driveClosedFileUrl"
                                    :href="driveClosedFileUrl"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="mt-1 inline-block text-xs text-indigo-600 hover:underline"
                                >
                                    Apri file pratica evasa su Drive
                                </a>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <InputLabel for="current_phase" value="Fase corrente" />
                            <select id="current_phase" v-model="form.current_phase" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                <option value="ascolto">Ascolto</option>
                                <option value="analisi">Analisi</option>
                                <option value="azioni">Azioni</option>
                                <option value="assistenza">Assistenza</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="status" value="Stato" />
                            <select id="status" v-model="form.status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                <option value="draft">Draft</option>
                                <option value="active">Active</option>
                                <option value="paused">Paused</option>
                                <option value="completed">Completed</option>
                                <option value="archived">Archived</option>
                            </select>
                        </div>
                    </div>

                    <div class="rounded-md border border-indigo-200 bg-indigo-50/40 p-4">
                        <p class="text-sm font-semibold text-indigo-900">Preventivo/Contratto (opzionale)</p>
                        <p class="mt-1 text-xs text-indigo-800">
                            {{
                                mode === 'edit'
                                    ? 'Se carichi un nuovo file, verra` mantenuto anche lo storico e verra` avviata una nuova elaborazione Gemini.'
                                    : 'Carica ora il documento: dopo la creazione progetto parte in automatico la generazione task con Gemini AI.'
                            }}
                        </p>
                        <div class="mt-3 grid grid-cols-1 gap-4">
                            <div
                                v-if="latestContractUpload"
                                class="rounded border border-indigo-200 bg-white px-3 py-2 text-xs text-indigo-900"
                            >
                                Ultimo file caricato:
                                <span class="font-semibold">{{ latestContractUpload.original_filename }}</span>
                                <span class="text-indigo-700">
                                    (stato: {{ latestContractUpload.processing_status }}{{ latestContractUpload.created_at ? `, ${latestContractUpload.created_at}` : '' }})
                                </span>
                            </div>
                            <div>
                                <InputLabel for="contract_document" value="File preventivo/contratto" />
                                <input
                                    id="contract_document"
                                    type="file"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                    @change="form.contract_document = $event.target.files[0]"
                                >
                                <InputError class="mt-2" :message="form.errors.contract_document" />
                            </div>
                            <div>
                                <InputLabel for="contract_context_notes" value="Note contesto per Gemini (opzionale)" />
                                <textarea
                                    id="contract_context_notes"
                                    v-model="form.contract_context_notes"
                                    rows="2"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                    placeholder="Es. priorita cliente, ERP gia attivo, vincoli specifici"
                                />
                                <InputError class="mt-2" :message="form.errors.contract_context_notes" />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center gap-3">
                        <PrimaryButton :disabled="form.processing">
                            {{ mode === 'edit' ? 'Salva modifiche' : 'Crea progetto' }}
                        </PrimaryButton>
                        <Link :href="route('projects.index')" class="text-sm text-gray-600 hover:underline">Annulla</Link>
                    </div>
                </form>
            </div>
        </div>

        <div v-if="picker.open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4">
            <div class="w-full max-w-4xl rounded bg-white p-4 shadow-xl">
                <div class="flex items-center justify-between border-b border-gray-200 pb-2">
                    <h3 class="text-sm font-semibold text-gray-900">
                        Seleziona {{ picker.type === 'folder' ? 'cartella' : 'file' }} da Google Drive
                    </h3>
                    <button type="button" class="text-sm text-gray-600 hover:text-gray-900" @click="closeDrivePicker">Chiudi</button>
                </div>

                <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-[220px_1fr]">
                    <aside class="rounded border border-gray-200 bg-gray-50 p-2">
                        <button
                            v-for="source in pickerSources"
                            :key="source.id"
                            type="button"
                            class="mb-1 block w-full rounded px-3 py-2 text-left text-sm"
                            :class="picker.source === source.id ? 'bg-indigo-100 text-indigo-700' : 'text-gray-700 hover:bg-gray-100'"
                            @click="selectPickerSource(source.id)"
                        >
                            {{ source.label }}
                        </button>
                    </aside>

                    <div>
                        <div class="flex flex-wrap items-center gap-1 text-xs text-gray-600">
                            <button
                                v-for="(crumb, index) in picker.breadcrumb"
                                :key="`${crumb.id}-${index}`"
                                type="button"
                                class="rounded bg-gray-100 px-2 py-1 hover:bg-gray-200"
                                @click="goToCrumb(index)"
                            >
                                {{ crumb.name }}
                            </button>
                        </div>

                        <div class="mt-3 rounded border border-amber-200 bg-amber-50 p-2 text-xs text-amber-900">
                            Se non vedi cartelle, incolla un ID cartella Drive per aprirla direttamente.
                            Verifica anche che la cartella sia condivisa con l'utente/servizio configurato.
                        </div>
                        <div class="mt-2 flex items-center gap-2">
                            <input
                                v-model="manualDriveParentId"
                                type="text"
                                class="block w-full rounded-md border-gray-300 text-sm"
                                placeholder="Inserisci ID cartella Drive"
                            >
                            <button
                                type="button"
                                class="rounded border border-gray-300 px-3 py-2 text-xs text-gray-700 hover:bg-gray-50"
                                @click="openManualFolderId"
                            >
                                Apri ID
                            </button>
                        </div>

                        <div class="mt-3 max-h-80 overflow-auto rounded border border-gray-200">
                            <div v-if="picker.loading" class="p-3 text-sm text-gray-500">Caricamento...</div>
                            <div v-else-if="picker.items.length === 0" class="p-3 text-sm text-gray-500">Nessun elemento trovato.</div>
                            <div v-else>
                                <div
                                    v-for="item in picker.items"
                                    :key="item.id"
                                    class="flex items-center justify-between border-b border-gray-100 px-3 py-2 text-sm last:border-b-0"
                                    :class="item.is_folder ? 'cursor-pointer hover:bg-gray-50' : ''"
                                    @click="item.is_folder ? navigateFolder(item) : null"
                                >
                                    <div>
                                        <p class="font-medium text-gray-900">{{ item.name }}</p>
                                        <p class="text-xs text-gray-500">{{ item.id }}</p>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <button
                                            v-if="item.is_folder"
                                            type="button"
                                            class="rounded border border-gray-300 px-2 py-1 text-xs text-gray-700 hover:bg-gray-50"
                                            @click.stop="navigateFolder(item)"
                                        >
                                            Apri
                                        </button>
                                        <button
                                            v-if="(picker.type === 'folder' || (picker.type === 'file' && !item.is_folder)) && item.can_select !== false"
                                            type="button"
                                            class="rounded bg-indigo-600 px-2 py-1 text-xs text-white hover:bg-indigo-700"
                                            @click.stop="selectDriveItem(item)"
                                        >
                                            Seleziona
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
