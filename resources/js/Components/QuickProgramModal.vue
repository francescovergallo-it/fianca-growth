<script setup>
import DuplicatePrograms from '@/Components/DuplicatePrograms.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { ref } from 'vue';

defineProps({
    show: { type: Boolean, default: false },
    statuses: { type: Object, required: true },
    deadlineTypes: { type: Object, required: true },
});
const emit = defineEmits(['close', 'ready']);

const blank = () => ({
    name: '',
    edition: '',
    code: '',
    funding_entity: '',
    territory: '',
    official_url: '',
    status: 'open',
    window_closes_at: '',
    deadline_type: '',
});

const data = ref(blank());
const errors = ref({});
const duplicates = ref([]);
const failure = ref('');
const busy = ref(false);

const fields = [
    ['name', 'Nome del bando', 'text'],
    ['edition', 'Edizione o anno', 'text'],
    ['funding_entity', 'Ente erogatore', 'text'],
    ['territory', 'Territorio', 'text'],
    ['code', 'Codice del bando', 'text'],
    ['official_url', 'Link ufficiale', 'url'],
    ['window_closes_at', 'Chiusura sportello', 'date'],
];

const save = async (confirmDuplicate = false) => {
    busy.value = true;
    errors.value = {};
    duplicates.value = [];
    failure.value = '';

    try {
        const response = await window.axios.post(route('grant-programs.draft'), {
            ...data.value,
            confirm_duplicate: confirmDuplicate,
        });
        data.value = blank();
        emit('ready', response.data.program);
    } catch (error) {
        const status = error.response?.status;

        if (status === 409) duplicates.value = error.response.data.duplicates;
        else if (status === 422) errors.value = error.response.data.errors;
        else failure.value = 'Il bando non è stato salvato. Riprova.';
    } finally {
        busy.value = false;
    }
};

const useExisting = async (duplicate) => {
    try {
        const response = await window.axios.get(route('grant-programs.option', duplicate.id));
        duplicates.value = [];
        emit('ready', response.data.program);
    } catch {
        failure.value = 'Non riesco a usare quel bando. Riprova.';
    }
};
</script>

<template>
    <Modal :show="show" @close="$emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="save(false)">
            <div>
                <h3 class="text-lg font-semibold text-gray-900">Aggiungi bando al catalogo</h3>
                <p class="mt-1 text-sm text-gray-600">
                    Basta il nome: il bando resta «da validare» finché non lo controlla chi ha il permesso «Valida bandi». Intanto puoi
                    continuare la pratica.
                </p>
            </div>

            <DuplicatePrograms
                v-if="duplicates.length"
                :duplicates="duplicates"
                selectable
                @pick="useExisting"
                @confirm="save(true)"
            />
            <p v-if="failure" class="text-sm text-rose-700" role="alert">{{ failure }}</p>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div v-for="[key, label, type] in fields" :key="key" :class="key === 'name' ? 'sm:col-span-2' : ''">
                    <InputLabel :for="`quick_${key}`" :value="label" />
                    <TextInput
                        :id="`quick_${key}`"
                        v-model="data[key]"
                        :type="type"
                        :required="key === 'name'"
                        :min="type === 'date' ? '1900-01-01' : undefined"
                        :max="type === 'date' ? '9999-12-31' : undefined"
                        class="mt-1 block w-full"
                    />
                    <InputError class="mt-1" :message="errors[key]?.[0]" />
                </div>
                <div>
                    <InputLabel for="quick_deadline_type" value="Tipo di scadenza" />
                    <select id="quick_deadline_type" v-model="data.deadline_type" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                        <option value="">Come dalla data</option>
                        <option v-for="(label, value) in deadlineTypes" :key="value" :value="value">{{ label }}</option>
                    </select>
                    <InputError class="mt-1" :message="errors.deadline_type?.[0]" />
                </div>
                <div>
                    <InputLabel for="quick_status" value="Stato dello sportello" />
                    <select id="quick_status" v-model="data.status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                        <option v-for="(label, value) in statuses" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <SecondaryButton type="button" @click="$emit('close')">Annulla</SecondaryButton>
                <PrimaryButton :disabled="busy">Aggiungi e usa nella pratica</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
