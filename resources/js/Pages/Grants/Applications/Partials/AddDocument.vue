<script setup>
import DocumentChangesModal from '@/Components/DocumentChangesModal.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { useDocumentChanges } from '@/Components/useDocumentChanges';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    applicationId: { type: Number, required: true },
    phases: { type: Array, required: true },
    types: { type: Array, required: true },
    // Solo chi può modificare il bando può aggiungere a tutte le pratiche.
    canAddToProgram: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);

const form = useForm({
    document_type_id: '',
    // L'ultima fase aperta: di solito è quella su cui si lavora.
    phase: props.phases.filter((phase) => phase.open).at(-1)?.key ?? props.phases[0]?.key ?? '',
    is_mandatory: true,
    client_instructions: '',
    applies_to: 'application',
});

const groups = computed(() =>
    [
        { label: 'Documenti aziendali', types: props.types.filter((type) => type.is_base_document) },
        { label: 'Documenti specifici della pratica', types: props.types.filter((type) => !type.is_base_document) },
    ].filter((group) => group.types.length),
);

const { preview, catchPreview, close } = useDocumentChanges();

const submit = (approval = {}) =>
    form
        .transform((data) => ({ ...data, ...approval }))
        .post(route('grant-applications.documents.store', props.applicationId), {
            preserveScroll: true,
            onError: catchPreview,
            onSuccess: () => {
                close();
                emit('close');
            },
        });

const box = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm';
</script>

<template>
    <form class="space-y-4 rounded-md border border-gray-300 bg-gray-50 p-4" @submit.prevent="submit()">
        <h4 class="text-sm font-semibold text-gray-900">Aggiungi un documento</h4>
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="min-w-0">
                <label for="add_document_type" class="block text-sm font-medium text-gray-700">Documento</label>
                <select id="add_document_type" v-model="form.document_type_id" required :class="box">
                    <option value="" disabled>Scegli</option>
                    <optgroup v-for="group in groups" :key="group.label" :label="group.label">
                        <option v-for="type in group.types" :key="type.id" :value="type.id">{{ type.name }}</option>
                    </optgroup>
                </select>
                <InputError class="mt-1" :message="form.errors.document_type_id" />
            </div>
            <div class="min-w-0">
                <label for="add_document_phase" class="block text-sm font-medium text-gray-700">Fase</label>
                <select id="add_document_phase" v-model="form.phase" required :class="box">
                    <option v-for="phase in phases" :key="phase.key" :value="phase.key">
                        {{ phase.label }}{{ phase.open ? '' : ' (non ancora aperta)' }}
                    </option>
                </select>
                <InputError class="mt-1" :message="form.errors.phase" />
            </div>
        </div>
        <label class="flex items-center gap-2 text-sm text-gray-800">
            <input v-model="form.is_mandatory" type="checkbox" class="rounded border-gray-300 text-growth-700" />
            Obbligatorio
        </label>
        <div>
            <label for="add_document_instructions" class="block text-sm font-medium text-gray-700">Istruzioni per il cliente (facoltative)</label>
            <textarea id="add_document_instructions" v-model="form.client_instructions" rows="2" maxlength="2000" :class="box" />
            <InputError class="mt-1" :message="form.errors.client_instructions" />
        </div>
        <fieldset class="space-y-1 text-sm text-gray-800">
            <legend class="font-medium text-gray-700">Per chi vale questo documento?</legend>
            <label class="flex items-start gap-2">
                <input v-model="form.applies_to" type="radio" name="applies_to" value="application" class="mt-1 border-gray-300 text-growth-700" />
                Solo per questa pratica
            </label>
            <label v-if="canAddToProgram" class="flex items-start gap-2">
                <input v-model="form.applies_to" type="radio" name="applies_to" value="program" class="mt-1 border-gray-300 text-growth-700" />
                <span>Per tutte le pratiche di questo bando<span class="block text-xs text-gray-600">Prima di salvare vedi quali pratiche cambiano.</span></span>
            </label>
        </fieldset>
        <div class="flex flex-wrap gap-2">
            <PrimaryButton :disabled="form.processing || !form.document_type_id">
                {{ form.applies_to === 'program' ? 'Vedi l\'anteprima' : 'Aggiungi' }}
            </PrimaryButton>
            <SecondaryButton type="button" @click="$emit('close')">Annulla</SecondaryButton>
        </div>
    </form>
    <DocumentChangesModal :preview="preview" :busy="form.processing" @confirm="submit" @close="close" />
</template>
