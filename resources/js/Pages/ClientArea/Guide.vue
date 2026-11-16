<script setup>
/*
 * «Come funziona».
 *
 * Le sezioni le scrive l'amministratore, perché le domande che i clienti
 * fanno davvero si scoprono dopo un mese di telefonate e cambiare una
 * spiegazione non deve richiedere un rilascio.
 *
 * Quando non c'è ancora nessuna sezione pubblicata la pagina non resta muta:
 * mostra le poche cose che valgono comunque e chi contattare. Una pagina
 * «Come funziona» vuota è peggio di nessuna pagina.
 */
import { Head, Link } from '@inertiajs/vue3';
import ClientLayout from '@/Layouts/ClientLayout.vue';

defineProps({
    companyName: { type: String, default: null },
    sections: { type: Array, default: () => [] },
    contacts: { type: Object, default: () => ({}) },
});
</script>

<template>
    <Head title="Come funziona" />

    <ClientLayout title="Come funziona" :company-name="companyName">
        <div class="space-y-5">
            <article
                v-for="section in sections"
                :key="section.id"
                class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5"
            >
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    {{ section.title }}
                </h2>
                <div class="mt-2 whitespace-pre-line text-sm leading-relaxed text-gray-700">
                    {{ section.body }}
                </div>
            </article>

            <!-- L'essenziale, che vale anche senza sezioni pubblicate. -->
            <section
                v-if="sections.length === 0"
                class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 sm:p-5"
            >
                <div>
                    <h2 class="text-base font-semibold text-gray-900">In due righe</h2>
                    <p class="mt-1 text-sm text-gray-700">
                        In quest'area trovate le pratiche aperte sulla vostra azienda, i documenti
                        che ci servono e lo stato di quelli che ci avete già mandato. Quando serve
                        qualcosa da voi lo scrivete in cima alla home, e vi arriva un riepilogo per
                        email.
                    </p>
                </div>

                <div>
                    <h2 class="text-base font-semibold text-gray-900">
                        Carico un documento: e poi?
                    </h2>
                    <p class="mt-1 text-sm text-gray-700">
                        Lo controlliamo noi. Finché non l'abbiamo guardato resta «in verifica»: non
                        serve richiamarci. Se non va bene ve lo diciamo scrivendo il motivo, così
                        sapete cosa cambiare.
                    </p>
                </div>

                <div>
                    <h2 class="text-base font-semibold text-gray-900">
                        I documenti si caricano una volta sola
                    </h2>
                    <p class="mt-1 text-sm text-gray-700">
                        Visura, bilanci e statuto restano in archivio e li riusiamo su tutte le
                        pratiche, finché sono validi. Quando uno scade ve lo chiediamo di nuovo.
                    </p>
                </div>
            </section>

            <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Se qualcosa non è chiaro</h2>
                <p class="mt-1 text-sm text-gray-700">
                    Scrivete o chiamate: questa pagina non sostituisce una telefonata.
                </p>
                <ul class="mt-2 space-y-1 text-sm">
                    <li v-if="contacts.company" class="font-medium text-gray-900">
                        {{ contacts.company }}
                    </li>
                    <li v-if="contacts.email">
                        <a
                            :href="`mailto:${contacts.email}`"
                            class="text-indigo-600 hover:underline"
                            >{{ contacts.email }}</a
                        >
                    </li>
                </ul>

                <Link
                    :href="route('client-area.privacy.show')"
                    class="mt-3 inline-block text-sm text-indigo-600 hover:underline"
                >
                    Informativa privacy e trattamento dei dati
                </Link>
            </section>
        </div>
    </ClientLayout>
</template>
