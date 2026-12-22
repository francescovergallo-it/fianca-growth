<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    techCensusEntries: { type: Array, required: true },
    digitalChannels: { type: Array, required: true },
    processes: { type: Array, default: () => [] },
});

const makeTechForm = (planningStage) => useForm({
    planning_stage: planningStage,
    tool_category: 'crm',
    asset_domain: 'software',
    tool_name: '',
    service_type: '',
    startup_cost: '',
    maintenance_cost: '',
    commercial_contact: '',
    vendor_company: '',
    existing_software: '',
    existing_hardware: '',
    backup_systems: '',
    cloud_external_services: '',
    quote_file: null,
    is_present: planningStage === 'as_is',
    is_configured: planningStage === 'as_is',
    is_actively_used: planningStage === 'as_is',
    integration_with: '',
    criticality_reference: '',
    gap_notes: '',
    recommendation: '',
});

const asIsForm = makeTechForm('as_is');
const innovationForm = makeTechForm('innovation');
const communicationToolForm = makeTechForm('communication');
communicationToolForm.tool_category = 'marketing_automation';
const editingAsIsId = ref(null);
const editingInnovationId = ref(null);
const editingCommunicationToolId = ref(null);
const editingChannelId = ref(null);

const channelForm = useForm({
    channel_stage: 'to_adopt',
    channel_type: 'website',
    is_active: false,
    has_analytics: false,
    has_strategy: false,
    monthly_budget: '',
    performance_notes: '',
    gap_notes: '',
});

const saveTech = (projectId, form) => {
    const editingId = form === asIsForm
        ? editingAsIsId
        : form === innovationForm
            ? editingInnovationId
            : editingCommunicationToolId;
    const targetRoute = editingId.value
        ? route('projects.tech-census.update', [projectId, editingId.value])
        : route('projects.tech-census.store', projectId);

    form.post(targetRoute, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            const stage = form.planning_stage;
            form.reset(
                'tool_name',
                'service_type',
                'startup_cost',
                'maintenance_cost',
                'commercial_contact',
                'vendor_company',
                'existing_software',
                'existing_hardware',
                'backup_systems',
                'cloud_external_services',
                'quote_file',
                'integration_with',
                'criticality_reference',
                'gap_notes',
                'recommendation',
            );
            form.planning_stage = stage;
            form.is_present = stage === 'as_is';
            form.is_configured = stage === 'as_is';
            form.is_actively_used = stage === 'as_is';
            if (form === innovationForm) {
                innovationCriticalitySearch.value = '';
                showInnovationSuggestions.value = false;
            }
            editingId.value = null;
        },
    });
};

const saveChannel = (projectId) => {
    const targetRoute = editingChannelId.value
        ? route('projects.digital-channels.update', [projectId, editingChannelId.value])
        : route('projects.digital-channels.store', projectId);

    channelForm.post(targetRoute, {
        preserveScroll: true,
        onSuccess: () => {
            const stage = channelForm.channel_stage;
            const type = channelForm.channel_type;
            channelForm.reset('monthly_budget', 'performance_notes', 'gap_notes');
            channelForm.channel_stage = stage;
            channelForm.channel_type = type;
            channelForm.is_active = stage === 'current';
            editingChannelId.value = null;
        },
    });
};

const startEditTech = (form, item) => {
    form.tool_category = item.tool_category || 'other';
    form.asset_domain = item.asset_domain || 'software';
    form.tool_name = item.tool_name || '';
    form.service_type = item.service_type || '';
    form.startup_cost = item.startup_cost ?? '';
    form.maintenance_cost = item.maintenance_cost ?? '';
    form.commercial_contact = item.commercial_contact || '';
    form.vendor_company = item.vendor_company || '';
    form.existing_software = item.existing_software || '';
    form.existing_hardware = item.existing_hardware || '';
    form.backup_systems = item.backup_systems || '';
    form.cloud_external_services = item.cloud_external_services || '';
    form.quote_file = null;
    form.is_present = !!item.is_present;
    form.is_configured = !!item.is_configured;
    form.is_actively_used = !!item.is_actively_used;
    form.integration_with = item.integration_with || '';
    form.criticality_reference = item.criticality_reference || '';
    form.gap_notes = item.gap_notes || '';
    form.recommendation = item.recommendation || '';
};

const editAsIs = (item) => {
    editingAsIsId.value = item.id;
    startEditTech(asIsForm, item);
};

const editInnovation = (item) => {
    editingInnovationId.value = item.id;
    startEditTech(innovationForm, item);
    innovationCriticalitySearch.value = item.criticality_reference || '';
};

const editCommunicationTool = (item) => {
    editingCommunicationToolId.value = item.id;
    startEditTech(communicationToolForm, item);
};

const editChannel = (item) => {
    editingChannelId.value = item.id;
    channelForm.channel_stage = item.channel_stage || 'current';
    channelForm.channel_type = item.channel_type || 'website';
    channelForm.is_active = !!item.is_active;
    channelForm.has_analytics = !!item.has_analytics;
    channelForm.has_strategy = !!item.has_strategy;
    channelForm.monthly_budget = item.monthly_budget ?? '';
    channelForm.performance_notes = item.performance_notes || '';
    channelForm.gap_notes = item.gap_notes || '';
};

const innovationCriticalitySearch = ref('');
const normalizeSearch = (value) => (value || '').toString().toLowerCase().trim();
const showInnovationSuggestions = ref(false);
const innovationSuggestionLimit = 12;
const buildCriticalityValue = (process) => `${process.code || '-'} | ${process.name || '-'}`;
const buildCriticalityLabel = (process) => {
    const criticality = (process.criticalities || '').toString().trim();
    return criticality
        ? `${buildCriticalityValue(process)} | Criticita: ${criticality}`
        : buildCriticalityValue(process);
};
const filteredProcessOptions = computed(() => {
    const query = normalizeSearch(innovationCriticalitySearch.value);
    if (!query) return props.processes.slice(0, innovationSuggestionLimit);

    return props.processes.filter((process) => {
        const haystack = normalizeSearch([
            process.code,
            process.name,
            process.criticalities,
        ].join(' '));
        return haystack.includes(query);
    }).slice(0, innovationSuggestionLimit);
});
const selectInnovationCriticality = (process) => {
    innovationForm.criticality_reference = buildCriticalityValue(process);
    innovationCriticalitySearch.value = buildCriticalityLabel(process);
    showInnovationSuggestions.value = false;
};
const clearInnovationCriticality = () => {
    innovationForm.criticality_reference = '';
    innovationCriticalitySearch.value = '';
    showInnovationSuggestions.value = true;
};
const hideInnovationSuggestions = () => {
    setTimeout(() => {
        showInnovationSuggestions.value = false;
    }, 120);
};

const resetTechForm = (form) => {
    const stage = form.planning_stage;
    form.reset();
    form.planning_stage = stage;
    form.tool_category = stage === 'communication' ? 'marketing_automation' : 'crm';
    form.asset_domain = 'software';
    form.is_present = stage === 'as_is';
    form.is_configured = stage === 'as_is';
    form.is_actively_used = stage === 'as_is';
    form.quote_file = null;
    form.clearErrors();
};

const cancelAsIsEdit = () => {
    editingAsIsId.value = null;
    resetTechForm(asIsForm);
};

const cancelInnovationEdit = () => {
    editingInnovationId.value = null;
    resetTechForm(innovationForm);
    innovationCriticalitySearch.value = '';
    showInnovationSuggestions.value = false;
};

const cancelCommunicationToolEdit = () => {
    editingCommunicationToolId.value = null;
    resetTechForm(communicationToolForm);
};

const cancelChannelEdit = () => {
    editingChannelId.value = null;
    channelForm.reset();
    channelForm.channel_stage = 'to_adopt';
    channelForm.channel_type = 'website';
    channelForm.is_active = false;
    channelForm.has_analytics = false;
    channelForm.has_strategy = false;
    channelForm.clearErrors();
};

const asIsTools = computed(() => props.techCensusEntries.filter((item) => item.planning_stage === 'as_is'));
const innovationTools = computed(() => props.techCensusEntries.filter((item) => item.planning_stage === 'innovation'));
const communicationTools = computed(() => props.techCensusEntries.filter((item) => item.planning_stage === 'communication'));
const currentChannels = computed(() => props.digitalChannels.filter((item) => item.channel_stage === 'current'));
const toAdoptChannels = computed(() => props.digitalChannels.filter((item) => item.channel_stage === 'to_adopt'));

const isPreviewableQuote = (fileName) => {
    if (!fileName) return false;
    const extension = fileName.split('.').pop()?.toLowerCase() ?? '';
    return ['pdf', 'png', 'jpg', 'jpeg'].includes(extension);
};
</script>

<template>
    <Head :title="`Tecnologie - ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Tecnologie e Canali - {{ project.name }}
                </h2>
                <div class="flex items-center gap-4">
                    <a :href="route('projects.tech-census.export-pdf', { project: project.id, mode: 'compact' })" class="text-sm text-indigo-600 hover:underline">Esporta PDF sintetico</a>
                    <a :href="route('projects.tech-census.export-pdf', { project: project.id, mode: 'full' })" class="text-sm text-indigo-600 hover:underline">Esporta PDF completo</a>
                    <Link :href="route('projects.show', project.id)" class="text-sm text-blue-600 hover:underline">Torna al progetto</Link>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-6 lg:px-8">
                <div class="rounded border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900">
                    <p class="font-semibold">Scheda operativa in 3 blocchi</p>
                    <p class="mt-1">1) Stack attuale HW/SW, 2) Interventi innovazione legati alle criticita di processo, 3) Piano comunicazione (strumenti + canali).</p>
                </div>

                <div class="rounded bg-white p-6 shadow space-y-4">
                    <h3 class="text-lg font-semibold text-gray-800">1) Stack attuale strumenti HW/SW (AS-IS)</h3>
                    <div>
                        <InputLabel value="Categoria" />
                        <select v-model="asIsForm.tool_category" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="crm">CRM</option>
                            <option value="erp">ERP</option>
                            <option value="marketing_automation">Marketing Automation</option>
                            <option value="analytics">Analytics</option>
                            <option value="ai_tools">AI Tools</option>
                            <option value="ads_platform">ADS Platform</option>
                            <option value="other">Altro</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Dominio strumento" />
                        <select v-model="asIsForm.asset_domain" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="software">Software</option>
                            <option value="hardware">Hardware</option>
                            <option value="hybrid">HW + SW</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Nome strumento" />
                        <TextInput v-model="asIsForm.tool_name" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="asIsForm.errors.tool_name" />
                    </div>
                    <div>
                        <InputLabel value="Tipo di servizio/licenza" />
                        <TextInput v-model="asIsForm.service_type" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <InputLabel value="Software presente (dettaglio)" />
                        <textarea v-model="asIsForm.existing_software" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                    </div>
                    <div>
                        <InputLabel value="Hardware presente (dettaglio)" />
                        <textarea v-model="asIsForm.existing_hardware" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                    </div>
                    <div>
                        <InputLabel value="Stato attuale strumento" />
                        <div class="mt-2 space-y-2 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
                            <label class="flex items-center gap-2"><input v-model="asIsForm.is_present" type="checkbox"> Presente</label>
                            <label class="flex items-center gap-2"><input v-model="asIsForm.is_configured" type="checkbox"> Configurato</label>
                            <label class="flex items-center gap-2"><input v-model="asIsForm.is_actively_used" type="checkbox"> In uso</label>
                        </div>
                    </div>
                    <div>
                        <InputLabel value="Preventivo/allegato (opzionale)" />
                        <input
                            type="file"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            @change="asIsForm.quote_file = $event.target.files[0] ?? null"
                        />
                        <InputError class="mt-2" :message="asIsForm.errors.quote_file" />
                    </div>
                    <PrimaryButton @click="saveTech(project.id, asIsForm)" :disabled="asIsForm.processing">
                        {{ editingAsIsId ? 'Aggiorna voce stack attuale' : 'Salva nello stack attuale' }}
                    </PrimaryButton>
                    <button v-if="editingAsIsId" type="button" class="text-xs text-slate-700 hover:underline" @click="cancelAsIsEdit">
                        Annulla modifica
                    </button>

                    <div class="border-t pt-4">
                        <h4 class="mb-2 text-sm font-semibold uppercase text-gray-500">Stack attuale registrato</h4>
                        <ul class="space-y-3 text-sm text-gray-700">
                            <li v-for="item in asIsTools" :key="item.id">
                                <div class="rounded-md border border-gray-200 bg-gray-50 p-3">
                                    <p class="font-semibold text-gray-800">{{ item.tool_name || '-' }} <span class="font-normal text-gray-500">({{ item.tool_category }})</span></p>
                                    <p><span class="font-medium">Dominio:</span> {{ item.asset_domain || '-' }}</p>
                                    <p><span class="font-medium">Presente:</span> {{ item.is_present ? 'si' : 'no' }}</p>
                                    <p><span class="font-medium">Configurato:</span> {{ item.is_configured ? 'si' : 'no' }}</p>
                                    <p><span class="font-medium">In uso:</span> {{ item.is_actively_used ? 'si' : 'no' }}</p>
                                    <button type="button" class="mt-1 text-xs text-indigo-700 hover:underline" @click="editAsIs(item)">Modifica</button>
                                    <div class="mt-2 flex items-center gap-3">
                                        <span class="font-medium">Preventivo:</span>
                                        <template v-if="item.quote_file_name">
                                            <a
                                                :href="route('projects.tech-census.quote.download', [project.id, item.id])"
                                                class="text-blue-600 hover:underline"
                                            >
                                                Scarica
                                            </a>
                                            <a
                                                v-if="isPreviewableQuote(item.quote_file_name)"
                                                :href="route('projects.tech-census.quote.preview', [project.id, item.id])"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-indigo-600 hover:underline"
                                            >
                                                Anteprima
                                            </a>
                                            <span class="text-xs text-gray-500">{{ item.quote_file_name }}</span>
                                        </template>
                                        <template v-else>
                                            <span>-</span>
                                        </template>
                                    </div>
                                </div>
                            </li>
                            <li v-if="asIsTools.length === 0" class="text-gray-500">Nessuno strumento AS-IS registrato.</li>
                        </ul>
                    </div>
                </div>

                <div class="rounded bg-white p-6 shadow space-y-4">
                    <h3 class="text-lg font-semibold text-gray-800">2) Interventi innovazione HW/SW (su criticita di processo)</h3>
                    <div class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        Inserisci qui gli strumenti futuri da adottare e collega la proposta alla criticita di processo che risolve.
                    </div>
                    <div>
                        <InputLabel value="Categoria" />
                        <select v-model="innovationForm.tool_category" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="crm">CRM</option>
                            <option value="erp">ERP</option>
                            <option value="marketing_automation">Marketing Automation</option>
                            <option value="analytics">Analytics</option>
                            <option value="ai_tools">AI Tools</option>
                            <option value="project_management">Project Management</option>
                            <option value="other">Altro</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Dominio" />
                        <select v-model="innovationForm.asset_domain" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="software">Software</option>
                            <option value="hardware">Hardware</option>
                            <option value="hybrid">HW + SW</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Intervento / strumento proposto" />
                        <TextInput v-model="innovationForm.tool_name" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <InputLabel value="Criticita di processo da risolvere" />
                        <div class="relative mt-1">
                            <TextInput
                                v-model="innovationCriticalitySearch"
                                class="block w-full"
                                placeholder="Digita lettere per cercare processo o criticita..."
                                @focus="showInnovationSuggestions = true"
                                @blur="hideInnovationSuggestions"
                            />
                            <div
                                v-if="showInnovationSuggestions"
                                class="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-md border border-gray-200 bg-white shadow-lg"
                            >
                                <button
                                    v-for="process in filteredProcessOptions"
                                    :key="`proc-${process.id}`"
                                    type="button"
                                    class="block w-full border-b border-gray-100 px-3 py-2 text-left text-sm text-gray-700 hover:bg-indigo-50"
                                    @mousedown.prevent="selectInnovationCriticality(process)"
                                >
                                    {{ buildCriticalityLabel(process) }}
                                </button>
                                <div
                                    v-if="filteredProcessOptions.length === 0"
                                    class="px-3 py-2 text-sm text-gray-500"
                                >
                                    Nessun risultato per "{{ innovationCriticalitySearch }}"
                                </div>
                            </div>
                        </div>
                        <div class="mt-2 flex items-center gap-3 text-xs text-gray-600">
                            <span><strong>Selezionato:</strong> {{ innovationForm.criticality_reference || 'nessuno' }}</span>
                            <button
                                v-if="innovationForm.criticality_reference"
                                type="button"
                                class="text-indigo-700 hover:underline"
                                @click="clearInnovationCriticality"
                            >
                                Rimuovi selezione
                            </button>
                        </div>
                    </div>
                    <div>
                        <InputLabel value="Gap / criticita attuale" />
                        <textarea v-model="innovationForm.gap_notes" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                    </div>
                    <div>
                        <InputLabel value="Proposta di innovazione" />
                        <textarea v-model="innovationForm.recommendation" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                    </div>
                    <div>
                        <InputLabel value="Allegato intervento (opzionale)" />
                        <input
                            type="file"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            @change="innovationForm.quote_file = $event.target.files[0] ?? null"
                        />
                        <InputError class="mt-2" :message="innovationForm.errors.quote_file" />
                    </div>
                    <PrimaryButton @click="saveTech(project.id, innovationForm)" :disabled="innovationForm.processing">
                        {{ editingInnovationId ? 'Aggiorna intervento innovazione' : 'Salva intervento innovazione' }}
                    </PrimaryButton>
                    <button v-if="editingInnovationId" type="button" class="text-xs text-slate-700 hover:underline" @click="cancelInnovationEdit">
                        Annulla modifica
                    </button>

                    <div class="border-t pt-4">
                        <h4 class="mb-2 text-sm font-semibold uppercase text-gray-500">Interventi innovazione registrati</h4>
                        <ul class="space-y-2 text-sm text-gray-700">
                            <li v-for="item in innovationTools" :key="item.id" class="rounded-md border border-gray-200 bg-gray-50 p-3">
                                <p class="font-semibold">{{ item.tool_name || '-' }} <span class="font-normal text-gray-500">({{ item.tool_category }})</span></p>
                                <p><span class="font-medium">Dominio:</span> {{ item.asset_domain || '-' }}</p>
                                <p><span class="font-medium">Criticita:</span> {{ item.gap_notes || '-' }}</p>
                                <p><span class="font-medium">Raccomandazione:</span> {{ item.recommendation || '-' }}</p>
                                <button type="button" class="mt-1 text-xs text-indigo-700 hover:underline" @click="editInnovation(item)">Modifica</button>
                                <div class="mt-2 flex items-center gap-3">
                                    <span class="font-medium">Allegato:</span>
                                    <template v-if="item.quote_file_name">
                                        <a
                                            :href="route('projects.tech-census.quote.download', [project.id, item.id])"
                                            class="text-blue-600 hover:underline"
                                        >
                                            Scarica
                                        </a>
                                        <a
                                            v-if="isPreviewableQuote(item.quote_file_name)"
                                            :href="route('projects.tech-census.quote.preview', [project.id, item.id])"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-indigo-600 hover:underline"
                                        >
                                            Anteprima
                                        </a>
                                        <span class="text-xs text-gray-500">{{ item.quote_file_name }}</span>
                                    </template>
                                    <template v-else>
                                        <span>-</span>
                                    </template>
                                </div>
                            </li>
                            <li v-if="innovationTools.length === 0" class="text-gray-500">Nessuno strumento innovazione registrato.</li>
                        </ul>
                    </div>
                </div>

                <div class="rounded bg-white p-6 shadow space-y-4">
                    <h3 class="text-lg font-semibold text-gray-800">3) Piano comunicazione (strumenti e canali)</h3>

                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        <div class="space-y-3 rounded border border-gray-200 p-4">
                            <p class="font-semibold text-gray-800">Strumento comunicazione (es. CRM, newsletter, automation)</p>
                            <div>
                                <InputLabel value="Categoria strumento" />
                                <select v-model="communicationToolForm.tool_category" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                    <option value="crm">CRM</option>
                                    <option value="marketing_automation">Marketing Automation</option>
                                    <option value="email_marketing">Email Marketing / Newsletter</option>
                                    <option value="analytics">Analytics</option>
                                    <option value="other">Altro</option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Nome strumento" />
                                <TextInput v-model="communicationToolForm.tool_name" class="mt-1 block w-full" />
                            </div>
                            <div>
                                <InputLabel value="Obiettivo nel piano comunicazione" />
                                <textarea v-model="communicationToolForm.recommendation" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                            </div>
                            <PrimaryButton @click="saveTech(project.id, communicationToolForm)" :disabled="communicationToolForm.processing">
                                {{ editingCommunicationToolId ? 'Aggiorna strumento piano comunicazione' : 'Salva strumento piano comunicazione' }}
                            </PrimaryButton>
                            <button v-if="editingCommunicationToolId" type="button" class="text-xs text-slate-700 hover:underline" @click="cancelCommunicationToolEdit">
                                Annulla modifica
                            </button>
                        </div>

                        <div class="space-y-3 rounded border border-gray-200 p-4">
                            <p class="font-semibold text-gray-800">Canale comunicazione</p>
                            <div>
                                <InputLabel value="Scenario canale" />
                                <select v-model="channelForm.channel_stage" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                    <option value="current">Canale attuale</option>
                                    <option value="to_adopt">Canale da adottare</option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Canale" />
                                <select v-model="channelForm.channel_type" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                    <option value="website">Website</option>
                                    <option value="seo">SEO</option>
                                    <option value="social_facebook">Social Facebook</option>
                                    <option value="social_instagram">Social Instagram</option>
                                    <option value="social_linkedin">Social LinkedIn</option>
                                    <option value="social_tiktok">Social TikTok</option>
                                    <option value="email_newsletter">Newsletter</option>
                                    <option value="google_ads">Google Ads</option>
                                    <option value="meta_ads">Meta Ads</option>
                                    <option value="linkedin_ads">LinkedIn Ads</option>
                                    <option value="blog">Blog</option>
                                    <option value="youtube">YouTube</option>
                                    <option value="other">Altro</option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Budget mensile" />
                                <MoneyInput
                                    v-model="channelForm.monthly_budget"
                                    :error="channelForm.errors.monthly_budget"
                                />
                            </div>
                            <div class="grid grid-cols-1 gap-2 text-sm text-gray-700">
                                <label class="flex items-center gap-2"><input v-model="channelForm.is_active" type="checkbox"> Attivo</label>
                                <label class="flex items-center gap-2"><input v-model="channelForm.has_analytics" type="checkbox"> Ha analytics</label>
                                <label class="flex items-center gap-2"><input v-model="channelForm.has_strategy" type="checkbox"> Ha strategia</label>
                            </div>
                            <PrimaryButton @click="saveChannel(project.id)" :disabled="channelForm.processing">
                                {{ editingChannelId ? 'Aggiorna canale nel piano comunicazione' : 'Salva canale nel piano comunicazione' }}
                            </PrimaryButton>
                            <button v-if="editingChannelId" type="button" class="text-xs text-slate-700 hover:underline" @click="cancelChannelEdit">
                                Annulla modifica
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 border-t pt-4">
                        <div>
                            <h4 class="mb-2 text-sm font-semibold uppercase text-gray-500">Strumenti comunicazione</h4>
                            <ul class="space-y-2 text-sm text-gray-700">
                                <li v-for="item in communicationTools" :key="item.id" class="rounded-md border border-gray-200 bg-gray-50 p-3">
                                    <p class="font-semibold">{{ item.tool_name || '-' }} <span class="font-normal text-gray-500">({{ item.tool_category }})</span></p>
                                    <p><span class="font-medium">Obiettivo:</span> {{ item.recommendation || '-' }}</p>
                                    <button type="button" class="mt-1 text-xs text-indigo-700 hover:underline" @click="editCommunicationTool(item)">Modifica</button>
                                </li>
                                <li v-if="communicationTools.length === 0" class="text-gray-500">Nessuno strumento comunicazione registrato.</li>
                            </ul>
                        </div>
                        <div>
                            <h4 class="mb-2 text-sm font-semibold uppercase text-gray-500">Canali comunicazione</h4>
                            <div class="space-y-2 text-sm text-gray-700">
                                <div class="rounded-md border border-gray-200 bg-gray-50 p-3">
                                    <p class="font-semibold text-gray-800">Canali attuali</p>
                                    <ul class="mt-1 space-y-1">
                                        <li v-for="item in currentChannels" :key="`cur-${item.id}`">
                                            {{ item.channel_type }} - budget {{ item.monthly_budget ?? '-' }}
                                            <button type="button" class="ml-2 text-xs text-indigo-700 hover:underline" @click="editChannel(item)">Modifica</button>
                                        </li>
                                        <li v-if="currentChannels.length === 0" class="text-gray-500">Nessun canale attuale.</li>
                                    </ul>
                                </div>
                                <div class="rounded-md border border-gray-200 bg-gray-50 p-3">
                                    <p class="font-semibold text-gray-800">Canali da adottare</p>
                                    <ul class="mt-1 space-y-1">
                                        <li v-for="item in toAdoptChannels" :key="`new-${item.id}`">
                                            {{ item.channel_type }} - budget {{ item.monthly_budget ?? '-' }}
                                            <button type="button" class="ml-2 text-xs text-indigo-700 hover:underline" @click="editChannel(item)">Modifica</button>
                                        </li>
                                        <li v-if="toAdoptChannels.length === 0" class="text-gray-500">Nessun canale da adottare.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
