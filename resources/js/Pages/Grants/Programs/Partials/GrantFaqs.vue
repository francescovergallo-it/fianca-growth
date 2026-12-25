<script setup>
// Le risposte controllate da una persona: sono del bando, le vede tutto lo studio.
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AnswerText from './AnswerText.vue';
import CitationList from './CitationList.vue';
import FaqForm from './FaqForm.vue';

const props = defineProps({
    programId: { type: Number, required: true },
    faqs: { type: Array, required: true },
    canWrite: { type: Boolean, default: false },
});

// Una cosa aperta per volta: «edit-3», «remove-3».
const open = ref(null);
const remove = (id) => router.delete(route('grant-programs.faqs.destroy', [props.programId, id]), { preserveScroll: true, onFinish: () => (open.value = null) });
const day = (date) => new Date(date).toLocaleDateString('it-IT');
</script>

<template>
    <section class="rounded-lg bg-white p-6 shadow-sm" aria-labelledby="faq-bando">
        <h3 id="faq-bando" class="text-base font-semibold text-gray-800">Domande frequenti</h3>
        <p v-if="!faqs.length" class="mt-1 text-sm text-gray-700">
            Ancora nessuna. Nello Spazio AI, sopra una risposta giusta, premi «Metti nelle FAQ»: resta a disposizione di tutto lo studio, senza altro costo.
        </p>
        <div v-else class="mt-2 divide-y divide-gray-200">
            <details v-for="faq in faqs" :key="faq.id" class="py-3">
                <summary class="cursor-pointer break-words font-medium text-gray-900">
                    {{ faq.question }}
                    <span v-if="faq.stale" class="ml-1 whitespace-nowrap rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900">Da ricontrollare</span>
                </summary>
                <p v-if="faq.stale" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">{{ faq.why }} Non usarla finché qualcuno non la ricontrolla.</p>
                <template v-if="canWrite">
                    <FaqForm
                        v-if="open === `edit-${faq.id}`"
                        method="put"
                        :url="route('grant-programs.faqs.update', [programId, faq.id])"
                        :question="faq.question"
                        :answer="faq.answer"
                        save="Salva come controllata"
                        @close="open = null"
                    />
                    <div v-else class="mt-3 flex flex-wrap items-center gap-4 text-sm">
                        <component :is="faq.stale ? PrimaryButton : SecondaryButton" type="button" @click="open = `edit-${faq.id}`">{{ faq.stale ? 'Ricontrolla' : 'Correggi' }}</component>
                        <button v-if="open !== `remove-${faq.id}`" type="button" class="text-gray-700 underline" @click="open = `remove-${faq.id}`">Togli</button>
                        <span v-else class="flex flex-wrap items-center gap-2">
                            Toglierla per tutto lo studio?
                            <DangerButton type="button" @click="remove(faq.id)">Togli</DangerButton>
                            <SecondaryButton type="button" @click="open = null">Annulla</SecondaryButton>
                        </span>
                    </div>
                </template>
                <AnswerText class="mt-3" :text="faq.answer" />
                <p class="mt-3 text-sm font-medium text-gray-800">Fonti</p>
                <CitationList :program-id="programId" :citations="faq.citations" />
                <p class="mt-3 text-xs text-gray-600">
                    Controllata da {{ faq.by }} il {{ day(faq.at) }}.<template v-if="faq.edited"> Il testo dell'AI è stato corretto a mano.</template>
                </p>
            </details>
        </div>
    </section>
</template>
