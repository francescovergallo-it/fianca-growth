<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { useId } from 'vue';

const props = defineProps({
    method: { type: String, required: true },
    url: { type: String, required: true },
    question: { type: String, required: true },
    answer: { type: String, required: true },
    save: { type: String, required: true },
});
const emit = defineEmits(['close']);

const id = useId();
const page = usePage();
const form = useForm({ question: props.question, answer: props.answer, checked: false, no_client_data: false });
const send = () => form.submit(props.method, props.url, { preserveScroll: true, onSuccess: () => !page.props.flash?.error && emit('close') });
</script>

<template>
    <form class="mt-4 space-y-3 rounded-md bg-gray-50 p-4 text-sm" @submit.prevent="send">
        <div>
            <label :for="`${id}-q`" class="font-medium text-gray-800">Domanda</label>
            <textarea :id="`${id}-q`" v-model="form.question" rows="2" maxlength="2000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" />
            <InputError class="mt-1" :message="form.errors.question" />
        </div>
        <div>
            <label :for="`${id}-a`" class="font-medium text-gray-800">Risposta</label>
            <textarea :id="`${id}-a`" v-model="form.answer" rows="8" maxlength="20000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" />
            <InputError class="mt-1" :message="form.errors.answer" />
        </div>
        <label class="flex items-start gap-2 text-gray-800">
            <input v-model="form.checked" type="checkbox" class="mt-0.5 rounded border-gray-300 text-growth-700" />
            Ho controllato sui documenti del bando che la risposta è giusta e non manca nessun caso.
        </label>
        <InputError :message="form.errors.checked" />
        <label class="flex items-start gap-2 text-gray-800">
            <input v-model="form.no_client_data" type="checkbox" class="mt-0.5 rounded border-gray-300 text-growth-700" />
            Non ci sono nomi o dati di aziende o di persone.
        </label>
        <InputError :message="form.errors.no_client_data" />
        <div class="flex flex-wrap gap-2">
            <PrimaryButton :disabled="form.processing || !form.checked || !form.no_client_data" :class="{ 'opacity-50': !form.checked || !form.no_client_data }">{{ save }}</PrimaryButton>
            <SecondaryButton type="button" @click="emit('close')">Annulla</SecondaryButton>
        </div>
    </form>
</template>
