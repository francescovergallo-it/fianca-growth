<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';

const props = defineProps({
    project: {
        type: Object,
        required: true,
    },
    norms: {
        type: Array,
        required: true,
    },
    operators: {
        type: Array,
        required: true,
    },
});
const activeOperators = computed(() => (props.operators || []).filter((item) => item.is_active));

const form = useForm({
    normative_id: '',
    custom_norm_code: '',
    custom_norm_name: '',
    custom_norm_category: 'altro',
    status: 'to_verify',
    coverage_type: 'integration_needed',
    evidence_status: 'missing',
    evidence: '',
    document_links: '',
    gap_description: '',
    recommended_action: '',
    priority: 'medium',
    phase_detected: 'ascolto',
    owner: '',
    due_date: '',
});
const coverageFilter = ref('all');

const mandatoryNorms = computed(() => (props.norms || []).filter((norm) => norm.is_mandatory));
const voluntaryNorms = computed(() => (props.norms || []).filter((norm) => !norm.is_mandatory));
const selectedNorm = computed(() => (props.norms || []).find((norm) => norm.id === form.normative_id) || null);
const statusLabels = {
    to_verify: 'Da verificare',
    compliant: 'Conforme',
    partial: 'Parziale',
    non_compliant: 'Non conforme',
    not_applicable: 'Non applicabile',
};
const coverageLabels = {
    existing: 'Già presente',
    upload_needed: 'Da caricare',
    integration_needed: 'Da integrare',
    new_implementation: 'Nuova implementazione',
};
const evidenceLabels = { missing: 'Mancanti', partial: 'Parziali', complete: 'Complete' };
const normKind = (norm) => {
    if (norm.is_custom) {
        return 'Aggiunta dallo studio';
    }

    return norm.is_mandatory ? 'Obbligatoria' : 'Volontaria';
};

const save = () => {
    form.post(route('projects.compliance.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(
            'custom_norm_code',
            'custom_norm_name',
            'evidence',
            'document_links',
            'gap_description',
            'recommended_action',
            'owner',
            'due_date',
        ),
    });
};

const runAutoIngest = () => {
    form.post(route('projects.compliance.auto-ingest-visura', props.project.id), {
        preserveScroll: true,
        onSuccess: () => {},
    });
};

const visuraHint = computed(() => {
    const status = props.project.visura_sync_status || 'idle';
    const hasFolderId = String(props.project.client?.google_drive_folder_id || '').trim() !== '';
    const hasLastFile = String(props.project.last_visura_drive_file_id || '').trim() !== '';

    if (!hasFolderId) {
        return {
            tone: 'error',
            text: 'Cartella Google Drive non configurata sul cliente: imposta la cartella prima di avviare ingest.',
        };
    }

    if (status === 'queued') {
        return {
            tone: 'info',
            text: 'Ingest visura accodato. Se resta in queued, avvia il worker con: php artisan queue:work',
        };
    }

    if (status === 'processing') {
        return {
            tone: 'info',
            text: 'Lettura visura in corso da Google Drive...',
        };
    }

    if (status === 'error') {
        return {
            tone: 'error',
            text: hasLastFile
                ? "Ingest non riuscito. Controlla i log applicativi per il dettaglio tecnico dell'ultimo tentativo."
                : "Nessun PDF visura valido trovato oppure cartella non accessibile all'utente Google configurato.",
        };
    }

    if (status === 'synced') {
        return {
            tone: 'success',
            text: 'Visura acquisita correttamente e dati cliente aggiornati.',
        };
    }

    return {
        tone: 'info',
        text: 'Premi "Avvia ingest automatico visura" per cercare la visura PDF nella cartella Drive del cliente.',
    };
});

const visuraDiagnostic = computed(() => {
    const raw = String(props.project.last_visura_ingest_message || '').trim();
    if (raw === '') {
        return '';
    }

    const compact = raw.replace(/\s+/g, ' ').trim();
    return compact.length > 300 ? `${compact.slice(0, 300)}...` : compact;
});

const coverageCounters = computed(() => {
    const list = props.norms || [];
    return {
        all: list.length,
        existing: list.filter((n) => n.coverage_type === 'existing').length,
        upload_needed: list.filter((n) => n.coverage_type === 'upload_needed').length,
        integration_needed: list.filter((n) => n.coverage_type === 'integration_needed').length,
        new_implementation: list.filter((n) => n.coverage_type === 'new_implementation').length,
    };
});

const filteredNorms = computed(() => {
    if (coverageFilter.value === 'all') {
        return props.norms || [];
    }

    return (props.norms || []).filter((norm) => norm.coverage_type === coverageFilter.value);
});

let refreshTimer = null;

const triggerStatusRefresh = () => {
    router.reload({
        only: ['project'],
        preserveScroll: true,
        preserveState: true,
    });
};

onMounted(() => {
    const status = props.project.visura_sync_status || 'idle';
    if (status !== 'queued' && status !== 'processing') {
        return;
    }

    refreshTimer = setInterval(triggerStatusRefresh, 5000);
});

onUnmounted(() => {
    if (refreshTimer) {
        clearInterval(refreshTimer);
        refreshTimer = null;
    }
});
</script>

<template>
    <Head :title="`Compliance - ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Compliance Normativa - {{ project.name }}</h2>
                <div class="text-right">
                    <p class="text-xs text-gray-500">
                        Sync visura: {{ project.visura_sync_status || 'idle' }}
                        <span v-if="project.last_visura_synced_at"> - {{ project.last_visura_synced_at }}</span>
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Cartella cliente: {{ project.client?.google_drive_folder_id || 'non configurata' }}
                    </p>
                    <Link :href="route('projects.show', project.id)" class="text-sm text-blue-600 hover:underline">Torna al progetto</Link>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto grid max-w-7xl grid-cols-1 gap-6 sm:px-6 lg:grid-cols-2 lg:px-8">
                <div class="space-y-4 rounded bg-white p-6 shadow">
                    <h3 class="text-lg font-semibold text-gray-800">Aggiorna stato conformita</h3>

                    <div>
                        <InputLabel for="normative_id" value="Norma" />
                        <select id="normative_id" v-model="form.normative_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona norma</option>
                            <optgroup v-if="mandatoryNorms.length" label="Obbligatorie, se la condizione è soddisfatta">
                                <option v-for="norm in mandatoryNorms" :key="norm.id" :value="norm.id">{{ norm.name }}</option>
                            </optgroup>
                            <optgroup v-if="voluntaryNorms.length" label="Volontarie e aggiunte dallo studio">
                                <option v-for="norm in voluntaryNorms" :key="norm.id" :value="norm.id">{{ norm.name }}</option>
                            </optgroup>
                        </select>
                        <div v-if="selectedNorm" class="mt-2 text-sm text-gray-600">
                            <p>
                                <span class="font-medium text-gray-800">{{ normKind(selectedNorm) }}</span>
                                <template v-if="selectedNorm.applies_to">. {{ selectedNorm.applies_to }}</template>
                            </p>
                            <p v-if="selectedNorm.description" class="mt-1">{{ selectedNorm.description }}</p>
                        </div>
                        <InputError class="mt-2" :message="form.errors.normative_id" />
                    </div>

                    <div>
                        <InputLabel for="status" value="Stato" />
                        <select id="status" v-model="form.status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="to_verify">Da verificare</option>
                            <option value="compliant">Conforme</option>
                            <option value="partial">Parziale</option>
                            <option value="non_compliant">Non conforme</option>
                            <option value="not_applicable">Non applicabile</option>
                        </select>
                    </div>

                    <div>
                        <InputLabel for="coverage_type" value="Classificazione copertura" />
                        <select id="coverage_type" v-model="form.coverage_type" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="existing">Gia presente</option>
                            <option value="upload_needed">Da caricare</option>
                            <option value="integration_needed">Da integrare</option>
                            <option value="new_implementation">Nuova implementazione</option>
                        </select>
                    </div>

                    <div>
                        <InputLabel for="evidence_status" value="Stato evidenze" />
                        <select id="evidence_status" v-model="form.evidence_status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="missing">Mancanti</option>
                            <option value="partial">Parziali</option>
                            <option value="complete">Complete</option>
                        </select>
                    </div>

                    <div>
                        <InputLabel for="document_links" value="File/link documenti (Drive o URL)" />
                        <textarea id="document_links" v-model="form.document_links" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                    </div>

                    <div>
                        <InputLabel for="owner" value="Owner adeguamento" />
                        <select id="owner" v-model="form.owner" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona operatore</option>
                            <option v-for="operator in activeOperators" :key="`compliance-op-${operator.id}`" :value="operator.full_name">
                                {{ operator.full_name }}{{ operator.role ? ` (${operator.role})` : '' }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <InputLabel for="due_date" value="Scadenza adeguamento" />
                        <input id="due_date" v-model="form.due_date" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                        <InputError class="mt-2" :message="form.errors.due_date" />
                    </div>

                    <div class="rounded border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
                        <p class="font-semibold">Norma non in elenco</p>
                        <p class="mt-1">Se non trovi la norma applicabile, puoi inserirla manualmente e salvarla sul progetto. La vedrà solo il tuo studio.</p>
                        <div class="mt-2 grid grid-cols-1 gap-2 md:grid-cols-2">
                            <input v-model="form.custom_norm_code" type="text" placeholder="Codice (opzionale)" class="rounded-md border-gray-300 shadow-sm" />
                            <input v-model="form.custom_norm_name" type="text" placeholder="Nome norma (obbligatorio se non selezioni norma)" class="rounded-md border-gray-300 shadow-sm" />
                            <select v-model="form.custom_norm_category" class="rounded-md border-gray-300 shadow-sm md:col-span-2">
                                <option value="legge_italiana">Legge italiana</option>
                                <option value="standard_iso">Standard ISO</option>
                                <option value="standard_uni">Standard UNI</option>
                                <option value="direttiva_eu">Direttiva EU</option>
                                <option value="altro">Altro</option>
                            </select>
                        </div>
                    </div>

                    <PrimaryButton @click="save" :disabled="form.processing">Salva stato</PrimaryButton>

                    <div class="border-t pt-4">
                        <h4 class="mb-2 text-sm font-semibold uppercase text-gray-500">Automazione visura</h4>
                        <p class="mb-3 text-sm text-gray-600">
                            Avvia lettura automatica della visura camerale da Google Drive con Gemini per precompilare il censimento.
                        </p>
                        <div
                            class="mb-3 rounded border px-3 py-2 text-xs"
                            :class="{
                                'border-red-200 bg-red-50 text-red-700': visuraHint.tone === 'error',
                                'border-green-200 bg-green-50 text-green-700': visuraHint.tone === 'success',
                                'border-blue-200 bg-blue-50 text-blue-700': visuraHint.tone === 'info',
                            }"
                        >
                            {{ visuraHint.text }}
                        </div>
                        <div
                            v-if="visuraDiagnostic"
                            class="mb-3 rounded border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700"
                        >
                            Ultimo dettaglio tecnico:
                            <span class="font-medium">{{ visuraDiagnostic }}</span>
                            <span v-if="project.last_visura_ingest_at" class="text-slate-500">
                                ({{ project.last_visura_ingest_at }})
                            </span>
                        </div>
                        <PrimaryButton @click="runAutoIngest" :disabled="form.processing">
                            Avvia ingest automatico visura
                        </PrimaryButton>
                    </div>
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <h3 class="text-lg font-semibold text-gray-800">Norme da valutare</h3>
                    <p class="mb-4 mt-1 text-sm text-gray-600">Una norma obbligatoria vale solo se l'azienda rientra nella condizione indicata.</p>
                    <div class="mb-3 flex flex-wrap gap-2 text-xs">
                        <button type="button" class="rounded border px-2 py-1" :class="coverageFilter === 'all' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-300 text-gray-700'" @click="coverageFilter = 'all'">
                            Tutte ({{ coverageCounters.all }})
                        </button>
                        <button type="button" class="rounded border px-2 py-1" :class="coverageFilter === 'existing' ? 'border-green-500 bg-green-50 text-green-700' : 'border-gray-300 text-gray-700'" @click="coverageFilter = 'existing'">
                            Gia presenti ({{ coverageCounters.existing }})
                        </button>
                        <button type="button" class="rounded border px-2 py-1" :class="coverageFilter === 'upload_needed' ? 'border-amber-500 bg-amber-50 text-amber-700' : 'border-gray-300 text-gray-700'" @click="coverageFilter = 'upload_needed'">
                            Da caricare ({{ coverageCounters.upload_needed }})
                        </button>
                        <button type="button" class="rounded border px-2 py-1" :class="coverageFilter === 'integration_needed' ? 'border-blue-500 bg-blue-50 text-blue-700' : 'border-gray-300 text-gray-700'" @click="coverageFilter = 'integration_needed'">
                            Da integrare ({{ coverageCounters.integration_needed }})
                        </button>
                        <button type="button" class="rounded border px-2 py-1" :class="coverageFilter === 'new_implementation' ? 'border-purple-500 bg-purple-50 text-purple-700' : 'border-gray-300 text-gray-700'" @click="coverageFilter = 'new_implementation'">
                            Nuove ({{ coverageCounters.new_implementation }})
                        </button>
                    </div>
                    <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Norma</th>
                                <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Stato</th>
                                <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Copertura</th>
                                <th class="px-3 py-2 text-left text-xs uppercase text-gray-500">Evidenze</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="norm in filteredNorms" :key="norm.id">
                                <td class="px-3 py-2 text-sm text-gray-700">
                                    {{ norm.name }}
                                    <p class="mt-0.5 text-xs text-gray-500">
                                        <span :class="norm.is_mandatory ? 'font-semibold text-gray-800' : ''">{{ normKind(norm) }}</span><template v-if="norm.applies_to">. {{ norm.applies_to }}</template>
                                    </p>
                                </td>
                                <td class="px-3 py-2 text-sm text-gray-700">{{ statusLabels[norm.status] || norm.status }}</td>
                                <td class="px-3 py-2 text-sm text-gray-700">{{ coverageLabels[norm.coverage_type] || '-' }}</td>
                                <td class="px-3 py-2 text-sm text-gray-700">{{ evidenceLabels[norm.evidence_status] || '-' }}</td>
                            </tr>
                            <tr v-if="filteredNorms.length === 0">
                                <td colspan="4" class="px-3 py-4 text-center text-sm text-gray-500">Nessuna norma trovata per il filtro selezionato.</td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
