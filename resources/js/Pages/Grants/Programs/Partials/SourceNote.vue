<script setup>
// Dove lo dice il bando, e una nota. Chiuso finché è vuoto: la maggior parte
// delle regole si legge senza aprirlo.
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';

defineProps({
    id: { type: String, required: true },
    errors: { type: Object, default: () => ({}) },
    errorKey: { type: String, required: true },
});

const source = defineModel('source', { type: String, default: '' });
const note = defineModel('note', { type: String, default: '' });
</script>

<template>
    <details class="mt-2 text-sm" :open="Boolean(source || note)">
        <summary class="cursor-pointer text-xs font-medium text-indigo-700">
            Fonte nel bando e nota
        </summary>
        <div class="mt-2 grid gap-3 sm:grid-cols-2">
            <div>
                <InputLabel :for="`${id}_source`" value="Fonte (articolo, pagina)" />
                <TextInput :id="`${id}_source`" v-model="source" class="mt-1 block w-full" maxlength="500" />
                <InputError class="mt-1" :message="errors[`${errorKey}.source`]" />
            </div>
            <div>
                <InputLabel :for="`${id}_note`" value="Nota" />
                <TextInput :id="`${id}_note`" v-model="note" class="mt-1 block w-full" maxlength="2000" />
                <InputError class="mt-1" :message="errors[`${errorKey}.note`]" />
            </div>
        </div>
    </details>
</template>
