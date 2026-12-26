<script setup>
// Un campo letto dai documenti: a sinistra il valore, a destra da dove viene.
import AtecoNames from '@/Components/AtecoNames.vue';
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
// Dire che serve una perizia non basta: va scritto per che cosa.
const purpose = ref('');

const reset = () => {
    const usable = shown.value.filter((c) => c.usable && !c.new_term && !c.issue);
    picked.value = props.field.rows
        ? // Di due versioni della stessa voce la prima è la più autorevole.
          usable.filter((c, i) => usable.findIndex((other) => other.name === c.name) === i).map((c) => c.index)
        : props.field.combines
          ? // Le voci dello stesso documento valgono insieme, i testi di un allegato completano l'avviso.
            shown.value
                .filter((c) => !c.issue && (props.field.type === 'text' ? !props.field.conflict : c.document_id === shown.value[0].document_id))
                .map((c) => c.index)
        : shown.value.length === 1 || props.field.varies
          ? shown.value.map((c) => c.index)
          : [];
    editing.value = false;
    error.value = '';
    purpose.value = props.field.purpose ?? '';
};
watch(() => [props.field.status, props.field.candidates, props.field.new_candidates], reset, { immediate: true });

const choose = (index) => {
    picked.value = props.field.rows || props.field.combines
        ? picked.value.includes(index)
            ? picked.value.filter((i) => i !== index)
            : [...picked.value, index]
        : [index];
};

const asksPurpose = computed(() => {
    if (props.field.key !== 'sworn_appraisal') return false;
    const value = editing.value ? draft.value : shown.value.find((c) => picked.value.includes(c.index))?.value;
    return ['required', 'conditional'].includes(value) ? value : false;
});
const missingPurpose = computed(() => asksPurpose.value === 'conditional' && !purpose.value.trim());
const addPurpose = (text) => (purpose.value = [purpose.value.trim(), text].filter(Boolean).join('\n'));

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

const confirm = (approval = {}) => send('grant-programs.reading.confirm', { picked: picked.value, new: hasNew.value, purpose: asksPurpose.value ? purpose.value : null, ...approval });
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
const startFromText = () => {
    draft.value = props.field.text_list.codes.join(', ');
    error.value = '';
    editing.value = true;
};
const correct = () => send('grant-programs.reading.correct', { value: draft.value, purpose: asksPurpose.value ? purpose.value : null });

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
                {{ field.same_document ? 'Più valori nello stesso documento' : 'I documenti non concordano' }}
            </span>
            <span v-if="field.varies" class="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-800 ring-1 ring-indigo-200">
                Cambia con il tipo d'impresa
            </span>
            <span v-if="hasNew" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">
                L'ultima lettura dice altro
            </span>
        </div>

        <p v-if="field.current_text && (field.overwrites || hasNew || !open)" class="mt-1 whitespace-pre-line text-sm text-gray-600">
            <span class="text-gray-500">Nel bando ora:</span> {{ field.current_text }}
        </p>
        <p v-if="!open && field.reviewer" class="mt-1 text-xs text-gray-500">Controllato da {{ field.reviewer }}</p>
        <AtecoNames v-if="field.current_text && (field.overwrites || hasNew || !open)" :codes="field.current_names" />
        <p v-if="field.issue" class="mt-1 text-sm text-amber-800">
            {{ field.issue }}
            <a v-if="field.issue_source" :href="sourceUrl(field.issue_source)" target="_blank" rel="noopener" class="font-medium underline">Apri la pagina {{ field.issue_source.page }}</a>
        </p>
        <p v-if="field.type === 'ateco' && open && shown.length" class="mt-1 text-sm text-gray-700">
            <template v-if="field.ateco_version">I codici sono della classificazione ATECO {{ field.ateco_version }}. </template>
            <a :href="route('ateco.index')" target="_blank" class="font-medium text-indigo-600 hover:underline">Cerca un codice ATECO</a>
        </p>

        <p v-if="field.combines" class="mt-1 text-sm text-gray-700">Puoi sceglierne più di una: sul bando finiscono tutte quelle spuntate.</p>
        <p v-if="field.varies" class="mt-1 text-sm text-gray-700">
            Confermando, sul bando resta {{ field.key.startsWith('min_') ? "l'importo più basso" : "l'importo più alto" }} e accanto si scrive a chi vale ognuno.
        </p>
        <div v-if="field.mention" class="mt-1 text-sm text-amber-900">
            {{ field.denied ? `Sul bando c'è «${field.current_text}», ma il testo ne parla` : "La lettura non l'ha trovato, ma il testo ne parla" }}: «{{ field.mention.passage }}»
            <a :href="sourceUrl(field.mention)" target="_blank" rel="noopener" class="font-medium underline">{{ field.mention.document }}, pagina {{ field.mention.page }}</a>.
            Controlla se è un obbligo.
        </div>
        <div v-if="field.text_list" class="mt-2 space-y-1 rounded-md bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
            <p class="font-semibold">L'elenco non coincide con il testo</p>
            <p>
                Nel documento ci sono {{ field.text_list.codes.length }} codici:
                <a :href="sourceUrl({ ...field.text_list, page: field.text_list.from })" target="_blank" rel="noopener" class="font-medium underline">{{ field.text_list.document }}, {{ field.text_list.from === field.text_list.to ? `pagina ${field.text_list.from}` : `pagine da ${field.text_list.from} a ${field.text_list.to}` }}</a>.
            </p>
            <p v-if="field.text_list.missing.length" class="break-words">Mancano nella lettura: {{ field.text_list.missing.join(', ') }}.</p>
            <p v-if="field.text_list.broad.length" class="break-words">Proposti interi, ma nel testo ci sono solo alcuni codici: {{ field.text_list.broad.join(', ') }}.</p>
            <p v-if="field.text_list.unseen.length" class="break-words">Letti ma non ritrovati in queste pagine: {{ field.text_list.unseen.join(', ') }}.</p>
            <AtecoNames :codes="field.text_list.names" summary="Vedi i nomi dei codici nel testo" />
            <p v-if="field.text_list.titles.length" class="break-words">
                Nel testo c'è solo il titolo, senza codici sotto: {{ field.text_list.titles.join(', ') }}. Può valere per intero oppure no: controlla la pagina e, se vale, aggiungilo tu.
            </p>
            <details v-if="field.text_list.limits.length">
                <summary class="cursor-pointer font-medium">Codici con limiti o esclusioni ({{ field.text_list.limits.length }})</summary>
                <ul class="mt-1 list-disc space-y-1 pl-5">
                    <li v-for="(limit, i) in field.text_list.limits" :key="i" class="break-words">
                        {{ limit.text }}
                        <a :href="sourceUrl({ ...field.text_list, page: limit.page })" target="_blank" rel="noopener" class="font-medium underline">pagina {{ limit.page }}</a>
                    </li>
                </ul>
            </details>
            <p v-else-if="field.text_list.exceptions">In queste pagine ci sono anche esclusioni o eccezioni: controllale una per una.</p>
            <PrimaryButton v-if="canUpdate && !editing" type="button" class="mt-1" @click="startFromText">Parti dall'elenco del testo</PrimaryButton>
        </div>

        <ul v-if="shown.length" class="mt-2 space-y-2">
            <li v-for="c in shown" :key="c.index" class="grid gap-2 rounded-md bg-gray-50 p-3 text-sm md:grid-cols-2">
                <label class="flex items-start gap-2" :class="canUpdate && c.usable ? 'cursor-pointer' : ''">
                    <input
                        v-if="canUpdate && (field.rows || (shown.length > 1 && !field.varies))"
                        :type="field.rows || field.combines ? 'checkbox' : 'radio'"
                        :name="`scelta-${field.key}`"
                        :checked="picked.includes(c.index)"
                        :disabled="!c.usable"
                        class="mt-0.5 border-gray-300 text-indigo-600 disabled:opacity-40"
                        :class="field.rows || field.combines ? 'rounded' : ''"
                        @change="choose(c.index)"
                    />
                    <span class="min-w-0">
                        <span class="whitespace-pre-line break-words font-medium text-gray-900">{{ c.text }}</span>
                        <AtecoNames v-if="c.names" :codes="c.names" />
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
            <textarea v-else-if="field.type === 'text' || field.type === 'ateco'" :id="`valore-${field.key}`" v-model="draft" rows="4" :class="box" />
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
                <PrimaryButton :disabled="sending || draft === '' || draft.length === 0 || missingPurpose">Salva la correzione</PrimaryButton>
                <SecondaryButton @click="editing = false">Annulla</SecondaryButton>
            </div>
        </form>

        <div v-if="field.appraisals.length && (open || editing)" class="mt-3 text-sm text-gray-700">
            <p class="font-medium text-gray-900">Dove i documenti parlano di perizie</p>
            <ul class="mt-1 space-y-2">
                <li v-for="(m, i) in field.appraisals" :key="i" class="rounded-md bg-gray-50 p-3">
                    <p class="break-words italic">«{{ m.passage }}»</p>
                    <p class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
                        <a :href="sourceUrl(m)" target="_blank" rel="noopener" class="text-xs font-medium text-indigo-600 hover:underline">{{ m.document }}, pagina {{ m.page }}</a>
                        <button v-if="canUpdate && asksPurpose && !purpose.includes(m.passage)" type="button" class="text-xs font-semibold text-indigo-700 underline" @click="addPurpose(m.passage)">
                            Aggiungi ai casi
                        </button>
                    </p>
                </li>
            </ul>
        </div>
        <div v-if="canUpdate && asksPurpose" class="mt-3 max-w-3xl">
            <label :for="`motivo-${field.key}`" class="block text-sm font-medium text-gray-900">Per che cosa serve la perizia</label>
            <textarea :id="`motivo-${field.key}`" v-model="purpose" rows="4" maxlength="2000" :class="box" class="mt-1" placeholder="Per esempio: acquisto di suolo e immobili, beni usati" />
            <p v-if="missingPurpose" class="mt-1 text-sm text-amber-800">Scrivi per quali spese o casi serve: senza, chi segue la pratica non sa quando chiederla.</p>
        </div>

        <InputError class="mt-2" :message="error" />
        <DocumentChangesModal v-if="field.key === 'document_requirements'" :preview="preview" :busy="sending" @confirm="confirm" @close="closePreview" />

        <div v-if="canUpdate && !editing" class="mt-3 flex flex-wrap items-center gap-2">
            <component :is="field.text_list ? SecondaryButton : PrimaryButton" v-if="shown.length" type="button" :disabled="sending || picked.length === 0 || missingPurpose" @click="confirm()">
                {{ hasNew ? (field.rows ? 'Aggiungi al bando' : 'Usa il valore nuovo') : field.varies ? 'Conferma tutti gli importi' : field.text_list ? 'Conferma lo stesso' : 'Conferma' }}
            </component>
            <SecondaryButton v-if="hasNew" :disabled="sending" @click="keep">Tieni quello che c'è</SecondaryButton>
            <SecondaryButton v-if="!field.rows" @click="startEditing">
                {{ field.status === 'non_trovato' && !field.current_text ? 'Scrivi tu il valore' : 'Correggi' }}
            </SecondaryButton>
            <Link v-else :href="route('grant-programs.edit', programId)">
                <SecondaryButton tabindex="-1">Modifica nel modulo del bando</SecondaryButton>
            </Link>
        </div>
    </article>
</template>
