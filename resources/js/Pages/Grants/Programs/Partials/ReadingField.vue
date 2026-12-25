<script setup>
// Un campo letto dai documenti: a sinistra il valore, a destra da dove viene.
import DocumentChangesModal from '@/Components/DocumentChangesModal.vue';
import InputError from '@/Components/InputError.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { useDocumentChanges } from '@/Components/useDocumentChanges';
import { Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    programId: { type: Number, required: true },
    field: { type: Object, required: true },
    canUpdate: { type: Boolean, default: false },
});

const TONES = {
    proposto: 'bg-indigo-50 text-indigo-800 ring-indigo-200',
    confermato: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    corretto: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    non_trovato: 'bg-gray-100 text-gray-700 ring-gray-200',
};

const hasNew = computed(() => props.field.new_candidates.length > 0);
const open = computed(() => props.field.status === 'proposto' || hasNew.value);
// Un campo deciso mostra solo ciò che la lettura nuova ha di diverso.
const shown = computed(() => (hasNew.value ? props.field.new_candidates : open.value ? props.field.candidates : []));

const picked = ref([]);
const sending = ref(false);
const error = ref('');
const editing = ref(false);
const draft = ref('');

const reset = () => {
    const usable = shown.value.filter((c) => c.usable && !c.new_term);
    picked.value = props.field.rows
        ? // Di due versioni della stessa voce la prima è la più autorevole.
          usable.filter((c, i) => usable.findIndex((other) => other.name === c.name) === i).map((c) => c.index)
        : shown.value.length === 1
          ? [shown.value[0].index]
          : [];
    editing.value = false;
    error.value = '';
};
watch(() => [props.field.status, props.field.candidates, props.field.new_candidates], reset, { immediate: true });

const choose = (index) => {
    picked.value = props.field.rows
        ? picked.value.includes(index)
            ? picked.value.filter((i) => i !== index)
            : [...picked.value, index]
        : [index];
};

const { preview, catchPreview, close: closePreview } = useDocumentChanges();

const send = (name, data) => {
    sending.value = true;
    error.value = '';
    router.post(route(name, props.programId), { field: props.field.key, ...data }, {
        preserveScroll: true,
        onSuccess: closePreview,
        onError: (errors) => {
            if (!catchPreview(errors)) error.value = Object.values(errors)[0];
        },
        onFinish: () => (sending.value = false),
    });
};

const confirm = (approval = {}) => send('grant-programs.reading.confirm', { picked: picked.value, new: hasNew.value, ...approval });
const keep = () => send('grant-programs.reading.keep', {});

const startEditing = () => {
    const value = props.field.current_value ?? props.field.candidates[0]?.value ?? null;
    draft.value =
        props.field.type === 'choices' ? [...(value ?? [])]
        : props.field.type === 'ateco' ? (value ?? []).join(', ')
        : props.field.type === 'bool' ? (value === null ? '' : value ? '1' : '0')
        : (value ?? '');
    error.value = '';
    editing.value = true;
};
const correct = () => send('grant-programs.reading.correct', { value: draft.value });

const sourceUrl = (c) =>
    `${route('grant-programs.documents.show', [props.programId, c.document_id])}#page=${c.page}`;
const inputType = computed(() => ({ date: 'date', time: 'time' })[props.field.type] ?? 'text');
const box = 'block w-full rounded-md border-gray-300 text-sm shadow-sm';
</script>

<template>
    <article class="border-t border-gray-100 py-4 first:border-t-0" :aria-labelledby="`campo-${field.key}`">
        <div class="flex flex-wrap items-center gap-2">
            <h4 :id="`campo-${field.key}`" class="font-semibold text-gray-800">{{ field.label }}</h4>
            <span class="rounded-full px-2 py-0.5 text-xs font-medium ring-1" :class="TONES[field.status]">{{ field.status_label }}</span>
            <span v-if="field.conflict" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">
                I documenti non concordano
            </span>
            <span v-if="hasNew" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">
                L'ultima lettura dice altro
            </span>
        </div>

        <p v-if="field.current_text && (field.overwrites || hasNew || !open)" class="mt-1 whitespace-pre-line text-sm text-gray-600">
            <span class="text-gray-500">Nel bando ora:</span> {{ field.current_text }}
        </p>
        <p v-if="!open && field.reviewer" class="mt-1 text-xs text-gray-500">Controllato da {{ field.reviewer }}</p>
        <p v-if="field.issue" class="mt-1 text-sm text-amber-800">{{ field.issue }}</p>

        <ul v-if="shown.length" class="mt-2 space-y-2">
            <li v-for="c in shown" :key="c.index" class="grid gap-2 rounded-md bg-gray-50 p-3 text-sm md:grid-cols-2">
                <label class="flex items-start gap-2" :class="canUpdate && c.usable ? 'cursor-pointer' : ''">
                    <input
                        v-if="canUpdate && (field.rows || shown.length > 1)"
                        :type="field.rows ? 'checkbox' : 'radio'"
                        :name="`scelta-${field.key}`"
                        :checked="picked.includes(c.index)"
                        :disabled="!c.usable"
                        class="mt-0.5 border-gray-300 text-indigo-600 disabled:opacity-40"
                        :class="field.rows ? 'rounded' : ''"
                        @change="choose(c.index)"
                    />
                    <span class="min-w-0">
                        <span class="whitespace-pre-line break-words font-medium text-gray-900">{{ c.text }}</span>
                        <span v-if="c.preferred" class="mt-1 block text-xs font-medium text-indigo-700">Dalla rettifica più recente</span>
                        <span v-if="c.new_term" class="mt-1 block text-xs text-amber-800">Termine nuovo: spuntalo per approvarlo</span>
                        <span v-if="!c.usable" class="mt-1 block text-xs text-amber-800">
                            Growth non ha questo tipo di documento: se serve, aggiungi «Altro» dal modulo del bando.
                        </span>
                        <span v-if="c.issue" class="mt-1 block text-xs text-amber-800">{{ c.issue }}</span>
                    </span>
                </label>
                <div class="min-w-0 text-gray-600">
                    <p class="break-words italic">«{{ c.passage }}»</p>
                    <p class="mt-1 text-xs">
                        <a v-if="c.available" :href="sourceUrl(c)" target="_blank" rel="noopener" class="font-medium text-indigo-600 hover:underline">
                            {{ c.document }}, pagina {{ c.page }}
                        </a>
                        <template v-else>{{ c.document }}, pagina {{ c.page }}</template>
                        <span v-if="c.outdated"> · versione superata</span>
                    </p>
                    <p v-if="c.found === false" class="mt-1 text-xs text-amber-800">
                        Non ritrovo queste parole nel testo del PDF: apri la pagina e controlla.
                    </p>
                    <p v-else-if="c.found === null" class="mt-1 text-xs text-gray-500">Non verificabile in automatico: apri la pagina.</p>
                </div>
            </li>
        </ul>

        <form v-if="editing" class="mt-3 max-w-xl space-y-2" @submit.prevent="correct">
            <label :for="`valore-${field.key}`" class="sr-only">{{ field.label }}</label>
            <MoneyInput v-if="field.type === 'money'" :id="`valore-${field.key}`" v-model="draft" />
            <textarea v-else-if="field.type === 'text'" :id="`valore-${field.key}`" v-model="draft" rows="4" :class="box" />
            <select v-else-if="field.type === 'choice' || field.type === 'bool'" :id="`valore-${field.key}`" v-model="draft" :class="box">
                <option value="" disabled>Scegli</option>
                <option v-for="(label, value) in field.type === 'bool' ? { 1: 'Sì', 0: 'No' } : field.options" :key="value" :value="value">
                    {{ label }}
                </option>
            </select>
            <div v-else-if="field.type === 'choices'" class="flex flex-wrap gap-3">
                <label v-for="(label, value) in field.options" :key="value" class="flex items-center gap-2 text-sm">
                    <input v-model="draft" type="checkbox" :value="value" class="rounded border-gray-300 text-indigo-600" />
                    {{ label }}
                </label>
            </div>
            <input v-else :id="`valore-${field.key}`" v-model="draft" :type="inputType" :class="box" />
            <div class="flex flex-wrap gap-2">
                <PrimaryButton :disabled="sending || draft === '' || draft.length === 0">Salva la correzione</PrimaryButton>
                <SecondaryButton @click="editing = false">Annulla</SecondaryButton>
            </div>
        </form>

        <InputError class="mt-2" :message="error" />
        <DocumentChangesModal v-if="field.key === 'document_requirements'" :preview="preview" :busy="sending" @confirm="confirm" @close="closePreview" />

        <div v-if="canUpdate && !editing" class="mt-3 flex flex-wrap items-center gap-2">
            <PrimaryButton v-if="shown.length" type="button" :disabled="sending || picked.length === 0" @click="confirm()">
                {{ hasNew ? (field.rows ? 'Aggiungi al bando' : 'Usa il valore nuovo') : 'Conferma' }}
            </PrimaryButton>
            <SecondaryButton v-if="hasNew" :disabled="sending" @click="keep">Tieni quello che c'è</SecondaryButton>
            <SecondaryButton v-if="!field.rows" @click="startEditing">
                {{ field.status === 'non_trovato' && !field.current_text ? 'Scrivi tu il valore' : 'Correggi' }}
            </SecondaryButton>
            <Link v-else :href="route('grant-programs.edit', programId)" class="text-sm font-medium text-indigo-600 hover:underline">
                Modifica nel modulo del bando
            </Link>
        </div>
    </article>
</template>
