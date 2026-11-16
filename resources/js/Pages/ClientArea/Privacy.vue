<script setup>
/*
 * Informativa privacy e consenso al trattamento tramite AI.
 *
 * Due atti distinti sulla stessa pagina, e la differenza è visibile:
 *
 * - l'informativa ha un bottone che dice «Ho letto l'informativa», non
 *   «Acconsento»: non c'è niente a cui acconsentire, è un'informazione che
 *   il titolare deve dare;
 * - il consenso AI ha due risposte, si può dire no, e si può cambiare idea.
 *   Un consenso necessario per usare il servizio non sarebbe liberamente
 *   prestato e quindi non sarebbe valido.
 *
 * Quando l'informativa è ancora da prendere in atto (`isBlocking`) la pagina
 * non mostra la navigazione: il cliente è qui perché deve leggere, e
 * offrirgli delle scorciatoie sarebbe offrirgli di non leggere.
 */
import { Head, Link, useForm } from '@inertiajs/vue3';
import ClientLayout from '@/Layouts/ClientLayout.vue';

const props = defineProps({
    companyName: { type: String, default: null },
    privacy: { type: Object, default: null },
    aiConsent: { type: Object, default: null },
    aiProcessingActive: { type: Boolean, default: false },
    isBlocking: { type: Boolean, default: false },
    ownerCompany: { type: Object, default: () => ({}) },
});

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const ackForm = useForm({});
const consentForm = useForm({ consent: false });

const acknowledge = () => ackForm.post(route('client-area.privacy.acknowledge'));

const decideConsent = (value) => {
    consentForm.consent = value;
    consentForm.post(route('client-area.privacy.ai-consent'), { preserveScroll: true });
};
</script>

<template>
    <Head title="Privacy e trattamento dei dati" />

    <ClientLayout title="Privacy e trattamento dei dati" :company-name="companyName">
        <div class="space-y-6">
            <!-- Informativa -->
            <section
                v-if="privacy"
                class="rounded-xl border bg-white p-4 sm:p-5"
                :class="isBlocking ? 'border-2 border-indigo-400' : 'border-gray-200'"
            >
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    {{ privacy.title }}
                </h2>
                <p class="text-xs text-gray-500">
                    Versione {{ privacy.version }} · pubblicata il
                    {{ formatDate(privacy.published_at) }}
                </p>

                <div
                    class="mt-3 max-h-96 overflow-y-auto whitespace-pre-line rounded-lg bg-gray-50 p-3 text-sm leading-relaxed text-gray-800"
                >
                    {{ privacy.body }}
                </div>

                <div v-if="privacy.decision" class="mt-3 rounded-lg bg-green-50 p-3 text-sm text-green-900">
                    Ne avete preso atto il {{ formatDate(privacy.decided_at) }}
                    (versione {{ privacy.version }}).
                </div>

                <button
                    v-else
                    type="button"
                    :disabled="ackForm.processing"
                    class="mt-4 w-full rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50 sm:w-auto"
                    @click="acknowledge"
                >
                    Ho letto l'informativa
                </button>
            </section>

            <!--
                Nessuna informativa pubblicata.

                Non si mostra un testo segnaposto: un'informativa finta è
                peggio di un'informativa assente, perché fa credere che ci sia.
            -->
            <section v-else class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Informativa privacy</h2>
                <p class="mt-1 text-sm text-gray-700">
                    L'informativa non è ancora pubblicata in quest'area. Potete chiederla
                    direttamente a
                    <span v-if="ownerCompany.display_name" class="font-medium">{{
                        ownerCompany.display_name
                    }}</span
                    ><span v-if="ownerCompany.email">
                        —
                        <a
                            :href="`mailto:${ownerCompany.email}`"
                            class="text-indigo-600 hover:underline"
                            >{{ ownerCompany.email }}</a
                        ></span
                    >.
                </p>
            </section>

            <!-- Consenso al trattamento tramite AI -->
            <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Intelligenza artificiale sui vostri documenti
                </h2>

                <template v-if="aiConsent">
                    <p class="text-xs text-gray-500">
                        Versione {{ aiConsent.version }} · pubblicata il
                        {{ formatDate(aiConsent.published_at) }}
                    </p>

                    <div
                        class="mt-3 whitespace-pre-line rounded-lg bg-gray-50 p-3 text-sm leading-relaxed text-gray-800"
                    >
                        {{ aiConsent.body }}
                    </div>

                    <p class="mt-3 text-sm font-medium text-gray-900">
                        Stato attuale:
                        <span :class="aiProcessingActive ? 'text-green-700' : 'text-gray-700'">{{
                            aiProcessingActive ? 'consenso prestato' : 'nessun consenso'
                        }}</span>
                        <span v-if="aiConsent.decided_at" class="font-normal text-gray-500">
                            — decisione del {{ formatDate(aiConsent.decided_at) }}
                        </span>
                    </p>

                    <!-- Si può dire no, e si può cambiare idea. -->
                    <div class="mt-4 flex flex-col gap-2 sm:flex-row">
                        <button
                            v-if="!aiProcessingActive"
                            type="button"
                            :disabled="consentForm.processing"
                            class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50"
                            @click="decideConsent(true)"
                        >
                            Acconsento
                        </button>
                        <button
                            v-else
                            type="button"
                            :disabled="consentForm.processing"
                            class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-50"
                            @click="decideConsent(false)"
                        >
                            Revoco il consenso
                        </button>
                    </div>

                    <p class="mt-3 text-sm text-gray-600">
                        Dire no non limita in nessun modo l'uso di quest'area né il lavoro sulle
                        vostre pratiche.
                    </p>
                </template>

                <p v-else class="mt-1 text-sm text-gray-700">
                    Al momento non trattiamo i vostri documenti con strumenti di intelligenza
                    artificiale senza un vostro consenso esplicito, e il testo del consenso non è
                    ancora pubblicato qui.
                </p>
            </section>

            <Link
                v-if="!isBlocking"
                :href="route('client-area.index')"
                class="inline-block text-sm text-indigo-600 hover:underline"
            >
                &larr; Torna alla home
            </Link>
        </div>
    </ClientLayout>
</template>
