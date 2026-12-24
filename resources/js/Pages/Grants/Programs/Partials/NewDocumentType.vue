<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { ref } from 'vue';

const props = defineProps({
    // Quello che si stava cercando: di solito è già il nome.
    name: { type: String, default: '' },
});
const emit = defineEmits(['created', 'close']);

const data = ref({ name: props.name, is_base_document: false, default_validity_days: '' });
const errors = ref({});
const failure = ref('');
const busy = ref(false);

const save = async () => {
    busy.value = true;
    errors.value = {};
    failure.value = '';

    try {
        const response = await window.axios.post(route('document-types.store'), {
            ...data.value,
            default_validity_days: data.value.default_validity_days || null,
        });
        emit('created', response.data);
    } catch (error) {
        if (error.response?.status === 422) errors.value = error.response.data.errors;
        else failure.value = 'Il documento non è stato aggiunto. Riprova.';
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <!-- Un form dentro il form del bando non è valido: si salva con il pulsante. -->
    <div class="space-y-3 rounded-md border border-gray-300 bg-gray-50 p-4" @keydown.enter.prevent="save">
        <p class="text-sm font-medium text-gray-900">Nuovo documento nell'elenco</p>
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <InputLabel for="new_type_name" value="Nome" />
                <TextInput id="new_type_name" v-model="data.name" class="mt-1 block w-full" maxlength="150" />
                <InputError class="mt-1" :message="errors.name?.[0]" />
            </div>
            <div>
                <InputLabel for="new_type_days" value="Vale per quanti giorni (vuoto = non scade)" />
                <TextInput
                    id="new_type_days"
                    v-model="data.default_validity_days"
                    type="number"
                    min="1"
                    class="mt-1 block w-full"
                />
                <InputError class="mt-1" :message="errors.default_validity_days?.[0]" />
            </div>
        </div>
        <fieldset class="space-y-1 text-sm text-gray-800">
            <legend class="font-medium text-gray-700">Che documento è?</legend>
            <label class="flex items-start gap-2">
                <input v-model="data.is_base_document" type="radio" :value="true" class="mt-1 border-gray-300 text-growth-700" />
                Aziendale: vale per tutte le pratiche del cliente, che lo carica una volta sola
            </label>
            <label class="flex items-start gap-2">
                <input v-model="data.is_base_document" type="radio" :value="false" class="mt-1 border-gray-300 text-growth-700" />
                Specifico della pratica: va caricato per ogni pratica
            </label>
        </fieldset>
        <p v-if="failure" class="text-sm text-rose-700" role="alert">{{ failure }}</p>
        <div class="flex gap-2">
            <SecondaryButton type="button" :disabled="busy || data.name.trim().length < 3" @click="save">
                Aggiungi all'elenco
            </SecondaryButton>
            <button type="button" class="text-sm text-gray-700 underline" @click="$emit('close')">Annulla</button>
        </div>
    </div>
</template>
