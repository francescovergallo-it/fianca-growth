<script setup>
// Un campo importo in euro: si scrive all'italiana («180.000,50») e sotto
// compare l'importo formattato, così si vede subito come è stato letto.
// Un posto solo per tutti gli importi: la stessa lettura ovunque.
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import { formatEuro } from '@/utils/number';
import { computed, ref, watch } from 'vue';

defineProps({
    id: { type: String, default: undefined },
    placeholder: { type: String, default: '180.000,50' },
    error: { type: String, default: undefined },
});

const model = defineModel({ type: [String, Number], default: '' });

// Un numero che arriva dal server («180000.5») va mostrato all'italiana nel
// campo, non grezzo: altrimenti riaprendo la scheda si leggerebbe «180000.5»
// dove si era scritto «180.000,50».
function toInputText(value) {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    if (typeof value === 'number') {
        return formatForInput(value);
    }

    const raw = String(value);

    // Una stringa «da macchina» (punto decimale, nessuna separazione delle
    // migliaia) è un valore salvato: si formatta. Una già all'italiana la
    // lascio com'è.
    if (/^-?\d+(\.\d+)?$/.test(raw)) {
        return formatForInput(Number(raw));
    }

    return raw;
}

function formatForInput(n) {
    if (!Number.isFinite(n)) {
        return '';
    }

    return new Intl.NumberFormat('it-IT', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(n);
}

const display = ref(toInputText(model.value));
let lastTyped = model.value;

// Il valore cambia da fuori (apertura della scheda, reset del form):
// riformatto e aggiorno il riferimento. Se non aggiornassi lastTyped, dopo un
// reset il campo e il modello resterebbero disallineati (campo vuoto, modello
// col valore vecchio). Mentre si scrive, value === lastTyped e non tocco
// nulla — non si combatte con chi digita.
watch(model, (value) => {
    if (value === lastTyped) {
        return;
    }

    display.value = toInputText(value);
    lastTyped = value;
});

function onInput(value) {
    display.value = value;
    lastTyped = value;
    model.value = value;
}

const preview = computed(() => formatEuro(model.value));
</script>

<template>
    <div>
        <TextInput
            :id="id"
            :model-value="display"
            type="text"
            inputmode="decimal"
            :placeholder="placeholder"
            class="mt-1 block w-full"
            @update:model-value="onInput"
        />
        <p v-if="preview" class="mt-1 text-xs text-gray-500">{{ preview }}</p>
        <InputError v-if="error" class="mt-2" :message="error" />
    </div>
</template>
