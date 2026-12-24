<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { computed, ref, watch } from 'vue';
import NewDocumentType from './NewDocumentType.vue';

const props = defineProps({
    types: { type: Array, required: true },
    phases: { type: Array, required: true },
    phase: { type: String, required: true },
    rows: { type: Array, required: true },
    // Proposti dalla lettura dei PDF: si evidenziano, non si aggiungono da soli.
    suggested: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:phase', 'add', 'type-created']);

const search = ref('');
const selected = ref([]);
const adding = ref(false);

watch(
    () => props.phase,
    () => (selected.value = []),
);

const normalize = (text) =>
    text
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');

const isPresent = (typeId) =>
    props.rows.some((row) => row.document_type_id === typeId && row.phases.includes(props.phase));

const groups = computed(() => {
    const words = normalize(search.value).split(/\s+/).filter(Boolean);
    const found = props.types
        .filter((type) => words.every((word) => normalize(type.name).includes(word)))
        .sort((a, b) => a.name.localeCompare(b.name, 'it'));

    return [
        { label: 'Documenti aziendali', types: found.filter((type) => type.is_base_document) },
        { label: 'Documenti specifici della pratica', types: found.filter((type) => !type.is_base_document) },
    ].filter((group) => group.types.length);
});

const suggestedHere = computed(() => props.suggested.filter((id) => !isPresent(id) && !selected.value.includes(id)));

const addLabel = computed(() => {
    if (!selected.value.length) return 'Aggiungi i documenti scelti';

    return selected.value.length === 1 ? 'Aggiungi 1 documento' : `Aggiungi ${selected.value.length} documenti`;
});

const add = () => {
    emit('add', [...selected.value]);
    selected.value = [];
};

const created = (type) => {
    emit('type-created', type);
    selected.value.push(type.id);
    adding.value = false;
    search.value = '';
};
</script>

<template>
    <div class="space-y-3 rounded-md border border-gray-200 p-4">
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-[14rem] flex-1">
                <label for="document_search" class="block text-sm font-medium text-gray-700">Cerca un documento</label>
                <TextInput
                    id="document_search"
                    v-model="search"
                    type="search"
                    class="mt-1 block w-full"
                    placeholder="Per esempio: visura"
                    @keydown.enter.prevent
                />
            </div>
            <div>
                <label for="document_phase" class="block text-sm font-medium text-gray-700">Aggiungi alla fase</label>
                <select
                    id="document_phase"
                    :value="phase"
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    @change="$emit('update:phase', $event.target.value)"
                >
                    <option v-for="item in phases" :key="item.key" :value="item.key">{{ item.label }}</option>
                </select>
            </div>
        </div>

        <p v-if="suggestedHere.length" class="text-sm text-gray-700">
            La lettura dei PDF suggerisce
            {{ suggestedHere.length === 1 ? '1 documento' : `${suggestedHere.length} documenti` }}.
            <button type="button" class="font-medium text-growth-700 underline" @click="selected.push(...suggestedHere)">
                Seleziona i suggeriti
            </button>
        </p>

        <div class="max-h-80 space-y-4 overflow-y-auto pr-1">
            <fieldset v-for="group in groups" :key="group.label">
                <legend class="text-sm font-semibold text-gray-700">{{ group.label }}</legend>
                <div class="mt-1 grid gap-x-6 sm:grid-cols-2">
                    <label
                        v-for="type in group.types"
                        :key="type.id"
                        class="flex items-start gap-2 py-1.5 text-sm"
                        :class="isPresent(type.id) ? 'text-gray-500' : 'text-gray-900'"
                    >
                        <input
                            v-if="isPresent(type.id)"
                            type="checkbox"
                            checked
                            disabled
                            class="mt-0.5 rounded border-gray-300 text-gray-400"
                        />
                        <input
                            v-else
                            v-model="selected"
                            type="checkbox"
                            :value="type.id"
                            class="mt-0.5 rounded border-gray-300 text-growth-700 focus:ring-fianca-ottone"
                        />
                        <span>
                            {{ type.name }}
                            <span v-if="isPresent(type.id)" class="text-xs">(già in questa fase)</span>
                            <span v-else-if="suggested.includes(type.id)" class="text-xs font-medium text-amber-800">
                                suggerito
                            </span>
                        </span>
                    </label>
                </div>
            </fieldset>
            <p v-if="!groups.length" class="text-sm text-gray-600">Nessun documento con questo nome.</p>
        </div>

        <NewDocumentType v-if="adding" :name="search" @created="created" @close="adding = false" />

        <div class="flex flex-wrap items-center gap-4">
            <PrimaryButton type="button" :disabled="!selected.length" class="disabled:opacity-50" @click="add">
                {{ addLabel }}
            </PrimaryButton>
            <button v-if="!adding" type="button" class="text-sm text-growth-700 underline" @click="adding = true">
                Il documento non è nell'elenco
            </button>
        </div>
    </div>
</template>
