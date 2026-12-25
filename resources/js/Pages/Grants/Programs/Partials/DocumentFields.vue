<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { addTypes, PHASES } from '@/utils/documentRows';
import { computed, ref } from 'vue';
import DocumentPicker from './DocumentPicker.vue';

const props = defineProps({
    form: { type: Object, required: true },
    options: { type: Object, required: true },
    suggested: { type: Array, default: () => [] },
});

const types = ref([...props.options.document_types]);
const phase = ref('application');
const opened = ref(new Set());

// La lettura dei PDF cerca i documenti da allegare alla domanda, non gli altri.
const suggestedHere = computed(() => (phase.value === 'application' ? props.suggested : []));

const typeOf = (row) => types.value.find((type) => type.id === row.document_type_id);

const phases = computed(() =>
    PHASES.filter((key) => key !== 'interim_report' || props.form.has_interim_reports).map((key) => ({
        key,
        label: props.options.phases[key],
        count: props.form.document_rows.filter((row) => row.is_active && row.phases.includes(key)).length,
        without: props.form.phases_without_documents.includes(key),
    })),
);

const rows = computed(() =>
    [...props.form.document_rows].sort((a, b) =>
        (typeOf(a)?.name ?? '').localeCompare(typeOf(b)?.name ?? '', 'it'),
    ),
);

const interimRows = computed(() => props.form.document_rows.filter((row) => row.phases.includes('interim_report')).length);

// L'errore del server ha l'indice della riga per fase: qui basta dirlo una volta.
const errors = computed(() => [
    ...new Set(
        Object.entries(props.form.errors)
            .filter(([key]) => key.startsWith('document_requirements'))
            .map(([, message]) => message),
    ),
]);

const add = (ids) => {
    addTypes(props.form.document_rows, ids, phase.value, suggestedHere.value);
    props.form.phases_without_documents = props.form.phases_without_documents.filter((key) => key !== phase.value);
};

const remove = (row) => {
    props.form.document_rows = props.form.document_rows.filter((other) => other !== row);
};

// Una riga ha sempre almeno una fase, e una fase non sta su due righe uguali.
const isLocked = (row, key) =>
    (row.phases.length === 1 && row.phases[0] === key) ||
    props.form.document_rows.some(
        (other) => other !== row && other.document_type_id === row.document_type_id && other.phases.includes(key),
    );

const togglePhase = (row, key) => {
    row.phases = row.phases.includes(key) ? row.phases.filter((p) => p !== key) : [...row.phases, key];
};

const hasNotes = (row) => Boolean(row.internal_notes) || row.min_investment_amount !== '' || Boolean(row.max_age_days) || Boolean(row.template_url);

const toggle = (row) => {
    const next = new Set(opened.value);
    if (!next.delete(row)) next.add(row);
    opened.value = next;
};
</script>

<template>
    <div class="space-y-5 rounded-lg bg-white p-6 shadow-sm">
        <div>
            <h3 class="text-base font-semibold text-gray-800">Documenti richiesti</h3>
            <p class="mt-1 max-w-3xl text-sm text-gray-600">
                Per iniziare basta la fase «Domanda»: le altre si configurano dopo, una volta sola per tutte le pratiche
                del bando.
            </p>
        </div>

        <ul class="divide-y divide-gray-200 border-y border-gray-200 text-sm">
            <li v-for="item in phases" :key="item.key" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2">
                <span class="w-48 font-medium text-gray-900">{{ item.label }}</span>
                <span v-if="item.count" class="text-gray-700">
                    {{ item.count === 1 ? '1 documento' : `${item.count} documenti` }}
                </span>
                <template v-else>
                    <span :class="item.without ? 'text-gray-700' : 'font-medium text-amber-800'">
                        {{ item.without ? 'Nessun documento' : 'Da configurare' }}
                    </span>
                    <label class="flex items-center gap-2 text-gray-700">
                        <input
                            v-model="form.phases_without_documents"
                            type="checkbox"
                            :value="item.key"
                            class="rounded border-gray-300 text-growth-700"
                        />
                        In questa fase non servono documenti
                    </label>
                </template>
            </li>
        </ul>

        <div class="text-sm text-gray-800">
            <label class="flex items-center gap-2">
                <Checkbox v-model:checked="form.has_interim_reports" :disabled="interimRows > 0" />
                Questo bando prevede i SAL
            </label>
            <p v-if="interimRows" class="mt-1 text-gray-600">
                Per togliere i SAL, prima togli la fase SAL dai documenti qui sotto.
            </p>
            <p v-else-if="form.has_interim_reports" class="mt-1 text-gray-600">
                L'elenco è uno solo e si ripete a ogni SAL della pratica, con file separati.
            </p>
        </div>

        <DocumentPicker
            v-model:phase="phase"
            :types="types"
            :phases="phases"
            :rows="form.document_rows"
            :suggested="suggestedHere.map((item) => item.id)"
            @add="add"
            @type-created="types.push($event)"
        />

        <InputError v-for="message in errors" :key="message" :message="message" />

        <p v-if="!rows.length" class="text-sm text-gray-600">Nessun documento scelto.</p>

        <ul v-else class="divide-y divide-gray-200 border-t border-gray-200">
            <li v-for="(row, index) in rows" :key="`${row.document_type_id}-${form.document_rows.indexOf(row)}`" class="py-3">
                <div class="grid items-start gap-x-4 gap-y-2 lg:grid-cols-[minmax(0,1fr)_13rem_9.5rem_minmax(0,1.3fr)_10rem]">
                    <div class="text-sm">
                        <p class="font-medium text-gray-900">{{ typeOf(row)?.name ?? 'Documento non più in elenco' }}</p>
                        <p class="text-xs text-gray-600">
                            {{ typeOf(row)?.is_base_document ? 'Aziendale' : 'Specifico della pratica' }}
                        </p>
                        <p v-if="!row.is_active" class="text-xs text-amber-800">
                            Spento, non si chiede.
                            <button type="button" class="underline" @click="row.is_active = true">Riattiva</button>
                        </p>
                    </div>

                    <fieldset class="flex flex-wrap gap-x-3 gap-y-1 text-sm lg:pt-0.5">
                        <legend class="sr-only">Fasi di {{ typeOf(row)?.name }}</legend>
                        <label v-for="item in phases" :key="item.key" class="flex items-center gap-1.5">
                            <input
                                type="checkbox"
                                :checked="row.phases.includes(item.key)"
                                :disabled="isLocked(row, item.key)"
                                class="rounded border-gray-300 text-growth-700 disabled:opacity-50"
                                @change="togglePhase(row, item.key)"
                            />
                            {{ item.label }}
                        </label>
                    </fieldset>

                    <select
                        v-model="row.is_mandatory"
                        :aria-label="`Obbligatorio o facoltativo: ${typeOf(row)?.name}`"
                        class="rounded-md border-gray-300 py-1.5 text-sm shadow-sm"
                    >
                        <option :value="true">Obbligatorio</option>
                        <option :value="false">Facoltativo</option>
                    </select>

                    <textarea
                        v-model="row.client_instructions"
                        rows="1"
                        maxlength="2000"
                        :aria-label="`Istruzioni per il cliente: ${typeOf(row)?.name}`"
                        placeholder="Istruzioni al cliente"
                        class="block w-full rounded-md border-gray-300 py-1.5 text-sm shadow-sm"
                    ></textarea>

                    <div class="flex items-center gap-3 text-sm lg:justify-end lg:pt-1.5">
                        <button
                            type="button"
                            class="whitespace-nowrap text-growth-700 underline"
                            :aria-expanded="opened.has(row)"
                            @click="toggle(row)"
                        >
                            {{ opened.has(row) ? 'Chiudi note' : hasNotes(row) ? 'Note (compilate)' : '+ Note' }}
                        </button>
                        <button type="button" class="text-rose-700 underline" @click="remove(row)">Togli</button>
                    </div>
                </div>

                <label v-if="row.needs_review" class="mt-2 flex items-center gap-2 text-sm text-amber-900">
                    <input
                        type="checkbox"
                        class="rounded border-amber-400 text-growth-700"
                        @change="row.needs_review = false"
                    />
                    Da rivedere: la fase non era certa. Spunta se ora è giusta.
                </label>

                <div v-if="opened.has(row)" class="mt-3 grid gap-4 rounded-md bg-gray-50 p-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <InputLabel :for="`note_${index}`" value="Note interne (il cliente non le vede)" />
                        <textarea
                            :id="`note_${index}`"
                            v-model="row.internal_notes"
                            rows="2"
                            maxlength="5000"
                            placeholder="Per esempio: chiarimento da una FAQ dell'ente"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        ></textarea>
                    </div>
                    <div>
                        <InputLabel :for="`threshold_${index}`" value="Richiesto solo sopra un investimento di (€)" />
                        <MoneyInput :id="`threshold_${index}`" v-model="row.min_investment_amount" />
                        <p class="mt-1 text-xs text-gray-600">Vuoto = sempre richiesto.</p>
                    </div>
                    <div>
                        <InputLabel :for="`age_${index}`" value="Il documento può avere al massimo (giorni)" />
                        <TextInput :id="`age_${index}`" v-model="row.max_age_days" type="number" min="1" max="3650" class="mt-1 block w-full" />
                        <p class="mt-1 text-xs text-gray-600">Vuoto = vale quanto di solito.</p>
                    </div>
                    <div>
                        <InputLabel :for="`template_${index}`" value="Link al modello da compilare (lo vede il cliente)" />
                        <TextInput
                            :id="`template_${index}`"
                            v-model="row.template_url"
                            type="url"
                            class="mt-1 block w-full"
                            placeholder="https://"
                        />
                    </div>
                </div>
            </li>
        </ul>
    </div>
</template>
