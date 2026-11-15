<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps({
    project: {
        type: Object,
        required: true,
    },
    areas: {
        type: Array,
        required: true,
    },
    latestAnalysis: {
        type: Object,
        default: null,
    },
    latestAssistantReview: {
        type: Object,
        default: null,
    },
});

const currentStep = ref(0);
const syncStatus = ref('In sync');
const localKey = `pan4a_survey_draft_${props.project.id}`;

const initialResponses = () => {
    const map = {};
    props.areas.forEach((area) => {
        area.questions.forEach((question) => {
            map[question.id] = {
                question_id: question.id,
                response_value: question.existing_response ?? '',
                consultant_notes: question.existing_notes ?? '',
            };
        });
    });
    return map;
};

const responsesMap = ref(initialResponses());

onMounted(() => {
    const draft = localStorage.getItem(localKey);
    if (draft) {
        try {
            const parsed = JSON.parse(draft);
            if (parsed && typeof parsed === 'object') {
                responsesMap.value = parsed;
                syncStatus.value = 'Bozza locale';
            }
        } catch {
            syncStatus.value = 'Errore bozza';
        }
    }
});

watch(
    responsesMap,
    (value) => {
        localStorage.setItem(localKey, JSON.stringify(value));
        syncStatus.value = 'Bozza locale';
    },
    { deep: true },
);

const currentArea = computed(() => props.areas[currentStep.value] ?? null);

const form = useForm({
    responses: [],
});
const finalizeForm = useForm({});
const assistForm = useForm({
    focus: '',
    responses: [],
});

const persist = () => {
    form.responses = Object.values(responsesMap.value);
    form.post(route('projects.survey.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => {
            localStorage.removeItem(localKey);
            syncStatus.value = 'In sync';
        },
    });
};

const nextStep = () => {
    if (currentStep.value < props.areas.length - 1) {
        currentStep.value += 1;
    }
};

const prevStep = () => {
    if (currentStep.value > 0) {
        currentStep.value -= 1;
    }
};

const allQuestions = computed(() => props.areas.flatMap((area) => area.questions));
const answeredCount = computed(() => allQuestions.value.filter((question) => {
    const value = responsesMap.value?.[question.id]?.response_value ?? '';
    return String(value).trim() !== '';
}).length);

const summaryByArea = computed(() => {
    return props.areas.map((area) => ({
        id: area.id,
        name: area.name,
        questions: area.questions.map((question) => ({
            ...question,
            response_value: responsesMap.value?.[question.id]?.response_value ?? '',
            consultant_notes: responsesMap.value?.[question.id]?.consultant_notes ?? '',
        })),
    }));
});

const finalizeWizard = () => {
    finalizeForm.post(route('projects.survey.finalize', props.project.id), {
        preserveScroll: true,
    });
};

const askGeminiSupport = () => {
    assistForm.responses = Object.values(responsesMap.value);
    assistForm.post(route('projects.survey.assist', props.project.id), {
        preserveScroll: true,
    });
};

const parsedLatestAnalysis = computed(() => {
    const raw = props.latestAnalysis?.response_received;
    if (!raw || typeof raw !== 'string') {
        return null;
    }

    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
});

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

const applySuggestedCorrections = () => {
    const improvedTexts = parsedAssistantReview.value?.improved_texts;
    if (!improvedTexts || typeof improvedTexts !== 'object') {
        return;
    }

    for (const [key, value] of Object.entries(improvedTexts)) {
        const questionKeyMatch = key.match(/^question_(\d+)$/);
        const responseMatch = key.match(/^question_(\d+)_response_value$/);
        const notesMatch = key.match(/^question_(\d+)_consultant_notes$/);

        if (questionKeyMatch && value && typeof value === 'object') {
            const questionId = Number.parseInt(questionKeyMatch[1], 10);
            if (responsesMap.value[questionId]) {
                if (typeof value.response_value === 'string') {
                    responsesMap.value[questionId].response_value = value.response_value;
                }
                if (typeof value.consultant_notes === 'string') {
                    responsesMap.value[questionId].consultant_notes = value.consultant_notes;
                }
            }
            continue;
        }

        if (responseMatch && typeof value === 'string') {
            const questionId = Number.parseInt(responseMatch[1], 10);
            if (responsesMap.value[questionId]) {
                responsesMap.value[questionId].response_value = value;
            }
            continue;
        }

        if (notesMatch && typeof value === 'string') {
            const questionId = Number.parseInt(notesMatch[1], 10);
            if (responsesMap.value[questionId]) {
                responsesMap.value[questionId].consultant_notes = value;
            }
        }
    }
};
</script>

<template>
    <Head :title="`Ascolto - ${project.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Wizard Ascolto - {{ project.name }}</h2>
                <span class="text-sm text-gray-600">{{ syncStatus }}</span>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-4 sm:px-6 lg:px-8">
                <div class="rounded bg-white p-4 shadow">
                    <p class="text-sm text-gray-600">
                        Step {{ currentStep + 1 }} / {{ areas.length }} - {{ currentArea?.name }}
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Domande essenziali compilate: {{ answeredCount }} / {{ allQuestions.length }}
                    </p>
                </div>

                <div v-if="currentArea" class="space-y-4 rounded bg-white p-6 shadow">
                    <div v-for="question in currentArea.questions" :key="question.id" class="space-y-2 border-b border-gray-100 pb-4">
                        <InputLabel :for="`q_${question.id}`" :value="question.question_text" />
                        <p v-if="question.normative_ref" class="text-[11px] text-indigo-700">
                            Riferimento: {{ question.normative_ref }}
                        </p>

                        <select
                            v-if="question.question_type === 'yes_no_partial' || question.question_type === 'scale_1_5'"
                            :id="`q_${question.id}`"
                            v-model="responsesMap[question.id].response_value"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                        >
                            <option value="">Seleziona risposta</option>
                            <template v-if="question.question_type === 'yes_no_partial'">
                                <option value="si">Si</option>
                                <option value="parziale">Parziale</option>
                                <option value="no">No</option>
                            </template>
                            <template v-else>
                                <option value="1">1</option>
                                <option value="2">2</option>
                                <option value="3">3</option>
                                <option value="4">4</option>
                                <option value="5">5</option>
                            </template>
                        </select>

                        <TextInput
                            v-else
                            :id="`q_${question.id}`"
                            v-model="responsesMap[question.id].response_value"
                            class="mt-1 block w-full"
                        />

                        <TextInput
                            :id="`n_${question.id}`"
                            v-model="responsesMap[question.id].consultant_notes"
                            class="mt-1 block w-full"
                            placeholder="Note consulente (opzionale)"
                        />
                    </div>

                    <InputError :message="form.errors.responses" />

                    <div class="flex items-center justify-between">
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-3 py-2 text-sm text-gray-700"
                            @click="prevStep"
                            :disabled="currentStep === 0"
                        >
                            Indietro
                        </button>
                        <div class="flex items-center gap-3">
                            <PrimaryButton type="button" @click="persist" :disabled="form.processing">
                                Salva
                            </PrimaryButton>
                            <button
                                type="button"
                                class="rounded bg-blue-600 px-3 py-2 text-sm font-medium text-white"
                                @click="nextStep"
                                :disabled="currentStep >= areas.length - 1"
                            >
                                Avanti
                            </button>
                        </div>
                    </div>
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Supporto compilazione con Gemini</h3>
                    <p class="mt-1 text-xs text-gray-600">
                        Se hai dubbi in compilazione, chiedi una revisione dei contenuti inseriti: Gemini propone correzioni e migliorie.
                    </p>
                    <textarea
                        v-model="assistForm.focus"
                        rows="2"
                        class="mt-3 block w-full rounded-md border-gray-300 text-sm"
                        placeholder="Es. verifica coerenza con norme ISO e migliora chiarezza delle note consulente"
                    />
                    <button
                        type="button"
                        class="mt-2 rounded bg-slate-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                        :disabled="assistForm.processing"
                        @click="askGeminiSupport"
                    >
                        Chiedi supporto Gemini su questa bozza
                    </button>

                    <div v-if="latestAssistantReview?.response_received" class="mt-3 rounded border border-slate-200 bg-slate-50 p-3 text-xs text-slate-900">
                        <p class="font-semibold">
                            Ultima revisione Gemini
                            <span v-if="latestAssistantReview.created_at">({{ latestAssistantReview.created_at }})</span>
                        </p>
                        <button
                            type="button"
                            class="mt-2 rounded bg-slate-700 px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
                            :disabled="!hasImprovedTexts"
                            @click="applySuggestedCorrections"
                        >
                            Applica correzioni proposte
                        </button>
                        <pre class="mt-2 whitespace-pre-wrap break-words text-[11px]">{{ latestAssistantReview.response_received }}</pre>
                    </div>
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <div class="flex items-center justify-between">
                        <h3 class="text-base font-semibold text-gray-900">Riepilogo risposte Wizard Ascolto</h3>
                        <PrimaryButton type="button" @click="persist" :disabled="form.processing">
                            Salva risposte
                        </PrimaryButton>
                    </div>
                    <div class="mt-4 space-y-4">
                        <div
                            v-for="area in summaryByArea"
                            :key="`summary-${area.id}`"
                            class="rounded border border-gray-200 p-3"
                        >
                            <p class="text-sm font-semibold text-gray-900">{{ area.name }}</p>
                            <div
                                v-for="question in area.questions"
                                :key="`summary-q-${question.id}`"
                                class="mt-2 border-t border-gray-100 pt-2 text-xs text-gray-700"
                            >
                                <p class="font-medium text-gray-900">{{ question.question_text }}</p>
                                <p v-if="question.normative_ref" class="text-indigo-700">Riferimento: {{ question.normative_ref }}</p>
                                <p>Risposta: {{ question.response_value || '-' }}</p>
                                <p v-if="question.consultant_notes">Note: {{ question.consultant_notes }}</p>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 rounded border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                        Al termine il sistema genera il PDF base del wizard, lo salva su Drive (se cartella configurata)
                        e avvia Gemini per la prima relazione con criticita` e miglioramenti.
                    </div>

                    <button
                        type="button"
                        class="mt-3 rounded bg-indigo-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                        :disabled="finalizeForm.processing"
                        @click="finalizeWizard"
                    >
                        Genera PDF e prima relazione Gemini
                    </button>
                </div>

                <div v-if="latestAnalysis?.response_received" class="rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Prima relazione Gemini</h3>
                    <p class="mt-1 text-xs text-gray-500">
                        Generata il {{ latestAnalysis.created_at || '-' }}
                    </p>

                    <div v-if="parsedLatestAnalysis" class="mt-3 space-y-3 text-sm text-gray-800">
                        <div class="rounded border border-gray-200 bg-gray-50 p-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Executive summary</p>
                            <p class="mt-1 text-sm">{{ parsedLatestAnalysis.executive_summary || '-' }}</p>
                        </div>

                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <div class="rounded border border-gray-200 p-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Focus per fase 4A</p>
                                <ul class="mt-2 list-disc space-y-1 pl-5 text-xs">
                                    <li><strong>Ascolto:</strong> {{ parsedLatestAnalysis.phase_focus?.ascolto || '-' }}</li>
                                    <li><strong>Analisi:</strong> {{ parsedLatestAnalysis.phase_focus?.analisi || '-' }}</li>
                                    <li><strong>Azioni:</strong> {{ parsedLatestAnalysis.phase_focus?.azioni || '-' }}</li>
                                    <li><strong>Assistenza:</strong> {{ parsedLatestAnalysis.phase_focus?.assistenza || '-' }}</li>
                                </ul>
                            </div>
                            <div class="rounded border border-gray-200 p-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Priorita` 30/60/90</p>
                                <div class="mt-2 space-y-2 text-xs">
                                    <p><strong>30 giorni:</strong> {{ (parsedLatestAnalysis.top_priorities_30_60_90?.next_30_days || []).join(' | ') || '-' }}</p>
                                    <p><strong>60 giorni:</strong> {{ (parsedLatestAnalysis.top_priorities_30_60_90?.next_60_days || []).join(' | ') || '-' }}</p>
                                    <p><strong>90 giorni:</strong> {{ (parsedLatestAnalysis.top_priorities_30_60_90?.next_90_days || []).join(' | ') || '-' }}</p>
                                </div>
                            </div>
                        </div>

                        <div class="rounded border border-red-200 bg-red-50 p-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-red-700">Punti di criticita`</p>
                            <ul class="mt-2 list-disc space-y-2 pl-5 text-xs text-red-900">
                                <li
                                    v-for="(item, idx) in (parsedLatestAnalysis.critical_points || [])"
                                    :key="`critical-${idx}`"
                                >
                                    <strong>{{ item.title || '-' }}</strong>
                                    (severita`: {{ item.severity || '-' }}, norma: {{ item.normative_ref || '-' }}) -
                                    {{ item.why_it_matters || '-' }}
                                </li>
                                <li v-if="(parsedLatestAnalysis.critical_points || []).length === 0">Nessuna criticita` indicata.</li>
                            </ul>
                        </div>

                        <div class="rounded border border-green-200 bg-green-50 p-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-green-700">Punti di miglioramento</p>
                            <ul class="mt-2 list-disc space-y-2 pl-5 text-xs text-green-900">
                                <li
                                    v-for="(item, idx) in (parsedLatestAnalysis.improvement_points || [])"
                                    :key="`improve-${idx}`"
                                >
                                    <strong>{{ item.title || '-' }}</strong>
                                    (priorita`: {{ item.priority || '-' }}) -
                                    {{ item.recommended_action || '-' }}.
                                    Beneficio atteso: {{ item.expected_benefit || '-' }}
                                </li>
                                <li v-if="(parsedLatestAnalysis.improvement_points || []).length === 0">Nessun miglioramento indicato.</li>
                            </ul>
                        </div>
                    </div>

                    <pre v-else class="mt-3 whitespace-pre-wrap rounded border border-gray-200 bg-gray-50 p-3 text-xs text-gray-800">{{ latestAnalysis.response_received }}</pre>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
