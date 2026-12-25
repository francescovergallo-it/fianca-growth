<script setup>
/*
 * «Questa spesa è ammissibile?», lato studio: dati, fonti e bozza.
 *
 * Il cliente non vede niente di questo riquadro.
 */
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    threadId: { type: Number, required: true },
    opinion: { type: Object, required: true },
    canReply: { type: Boolean, default: false },
});
const emit = defineEmits(['use']);

const money = (value) => new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(value ?? 0);
const date = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : null);

const preparing = ref(false);
const prepare = (how) =>
    router.post(
        route('threads.opinion.draft', props.threadId),
        { with: how },
        { preserveScroll: true, onStart: () => (preparing.value = true), onFinish: () => (preparing.value = false) },
    );

const noteForm = useForm({ note: props.opinion.note?.text ?? '' });
const writingNote = ref(false);
const openNote = () => {
    noteForm.note = props.opinion.note?.text ?? '';
    writingNote.value = true;
};
const submitNote = () =>
    noteForm.post(route('threads.opinion.note', props.threadId), {
        preserveScroll: true,
        onSuccess: () => (writingNote.value = false),
    });
</script>

<template>
    <section class="space-y-4 rounded-lg border border-growth-700/30 bg-white p-4 text-sm shadow-sm">
        <div>
            <h3 class="text-base font-semibold text-gray-900">Parere su una spesa</h3>
            <p class="text-gray-600">Lo vede solo lo studio.</p>
        </div>

        <dl class="grid gap-3 sm:grid-cols-2">
            <div>
                <dt class="text-gray-600">Pratica</dt>
                <dd>
                    <Link :href="route('grant-applications.show', opinion.application_id)" class="font-medium text-growth-700 underline">
                        {{ opinion.application_code }}
                    </Link>
                </dd>
                <dd v-if="opinion.program_id">
                    <Link :href="route('grant-programs.show', opinion.program_id)" class="text-growth-700 underline">{{ opinion.program_name }}</Link>
                </dd>
            </div>
            <template v-if="opinion.expense">
                <div>
                    <dt class="text-gray-600">Capitolo</dt>
                    <dd class="font-medium text-gray-900">
                        {{ opinion.expense.chapter ?? 'Da scegliere' }}
                        <span v-if="opinion.expense.chapter && !opinion.expense.chapter_confirmed" class="font-normal text-amber-800">(da confermare)</span>
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-600">Fattura</dt>
                    <dd class="font-medium text-gray-900">
                        {{
                            [
                                opinion.expense.invoice_number && `n. ${opinion.expense.invoice_number}`,
                                date(opinion.expense.invoice_date),
                                opinion.expense.supplier_name,
                                opinion.expense.taxable_amount > 0 && money(opinion.expense.taxable_amount),
                            ]
                                .filter(Boolean)
                                .join(', ') || opinion.expense.filename
                        }}
                    </dd>
                    <dd v-for="line in opinion.expense.lines" :key="line" class="text-gray-700">{{ line }}</dd>
                </div>
                <div v-if="opinion.expense.has_file">
                    <dt class="text-gray-600">Allegato</dt>
                    <dd>
                        <a
                            :href="route('grant-applications.expenses.download', [opinion.application_id, opinion.expense.id])"
                            class="break-all font-medium text-growth-700 underline"
                        >
                            {{ opinion.expense.filename || 'Apri la fattura' }}
                        </a>
                    </dd>
                </div>
            </template>
            <p v-else class="text-gray-700">La fattura non c'è più.</p>
        </dl>

        <template v-if="!opinion.answered_at">
            <div v-if="opinion.draft" class="rounded-md bg-gray-50 p-3">
                <p class="font-medium text-gray-900">
                    Bozza di risposta
                    <span class="font-normal text-gray-600">
                        ({{ opinion.drafted_with === 'regole' ? 'dalle regole e dai PDF del bando' : `scritta con ${opinion.drafted_with}` }})
                    </span>
                </p>
                <p class="mt-2 whitespace-pre-line text-gray-800">{{ opinion.draft }}</p>
            </div>
            <p v-else class="text-gray-700">La bozza si sta preparando: ricarica la pagina fra poco, oppure preparala adesso.</p>

            <div v-if="canReply" class="flex flex-wrap items-center gap-2">
                <PrimaryButton v-if="opinion.draft" type="button" @click="emit('use', opinion.draft)">Usa questa bozza</PrimaryButton>
                <SecondaryButton type="button" :disabled="preparing" @click="prepare('regole')">
                    {{ opinion.draft ? 'Rifai la bozza' : 'Prepara la bozza' }}
                </SecondaryButton>
                <SecondaryButton v-if="opinion.ai_consent" type="button" :disabled="preparing" @click="prepare('ai')">
                    {{ preparing ? 'Un momento…' : 'Scrivi con l\'AI' }}
                </SecondaryButton>
                <p v-else class="text-xs text-gray-600">L'azienda non ha dato il consenso all'AI: la bozza si fa solo con le regole.</p>
            </div>
        </template>

        <details v-if="opinion.sources.length" :open="!opinion.answered_at">
            <summary class="cursor-pointer font-medium text-gray-900">Fonti ({{ opinion.sources.length }})</summary>
            <ul class="mt-2 divide-y divide-gray-100">
                <li v-for="(source, index) in opinion.sources" :key="index" class="py-2">
                    <p class="font-medium text-gray-900">
                        <a
                            v-if="source.document_id && opinion.program_id"
                            :href="`${route('grant-programs.documents.show', [opinion.program_id, source.document_id])}#page=${source.page}`"
                            target="_blank"
                            rel="noopener"
                            class="text-growth-700 underline"
                        >{{ source.label }}, pagina {{ source.page }}</a>
                        <template v-else>{{ source.label }}</template>
                    </p>
                    <p class="whitespace-pre-line text-gray-700">{{ source.text }}</p>
                </li>
            </ul>
        </details>
        <p v-else-if="opinion.draft" class="text-amber-800">
            Nelle regole e nei PDF di questo bando non ho trovato niente su questa spesa: va verificata a mano.
        </p>

        <!-- La nota per tutti, dopo la risposta -->
        <div v-if="opinion.note" class="border-t border-gray-200 pt-3">
            <p v-if="opinion.note.status === 'aggiunta'" class="text-gray-700">La nota di questa risposta è sul bando.</p>
            <p v-else-if="opinion.note.status === 'proposta'" class="text-gray-700">Nota proposta: aspetta un amministratore, sulla pagina del bando.</p>
            <template v-else-if="canReply">
                <template v-if="!writingNote">
                    <p class="text-gray-700">Vale anche per altri clienti? Puoi metterla nelle note del bando, senza i dati di questa azienda.</p>
                    <SecondaryButton class="mt-2" type="button" @click="openNote">Proponi una nota per il bando</SecondaryButton>
                </template>
                <form v-else class="space-y-2" @submit.prevent="submitNote">
                    <label for="program_note" class="block font-medium text-gray-900">Nota per il bando</label>
                    <textarea id="program_note" v-model="noteForm.note" rows="5" maxlength="2000" class="block w-full rounded-md border-gray-300 text-sm shadow-sm"></textarea>
                    <InputError :message="noteForm.errors.note" />
                    <p class="text-gray-600">Rileggila: non devono restare nomi, importi o dettagli che fanno riconoscere il cliente.</p>
                    <div class="flex gap-2">
                        <PrimaryButton :disabled="noteForm.processing">{{ opinion.note.adds_directly ? 'Aggiungi al bando' : 'Proponi la nota' }}</PrimaryButton>
                        <SecondaryButton type="button" @click="writingNote = false">Annulla</SecondaryButton>
                    </div>
                </form>
            </template>
        </div>
    </section>
</template>
