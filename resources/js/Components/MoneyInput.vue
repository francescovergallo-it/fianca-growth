<script setup>
// Un campo importo in euro: si scrive all'italiana («180.000,50») e sotto
// compare l'importo formattato, così si vede subito come è stato letto.
// Un posto solo per tutti gli importi: la stessa lettura ovunque.
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import { formatEuro } from '@/utils/number';
import { computed } from 'vue';

defineProps({
    id: { type: String, default: undefined },
    placeholder: { type: String, default: '180.000,50' },
    error: { type: String, default: undefined },
});

const model = defineModel({ type: [String, Number], default: '' });

// TextInput vuole una stringa; il form può arrivare con un numero.
const text = computed({
    get: () =>
        model.value === null || model.value === undefined
            ? ''
            : String(model.value),
    set: (value) => {
        model.value = value;
    },
});

const preview = computed(() => formatEuro(model.value));
</script>

<template>
    <div>
        <TextInput
            :id="id"
            v-model="text"
            type="text"
            inputmode="decimal"
            :placeholder="placeholder"
            class="mt-1 block w-full"
        />
        <p v-if="preview" class="mt-1 text-xs text-gray-500">{{ preview }}</p>
        <InputError v-if="error" class="mt-2" :message="error" />
    </div>
</template>
