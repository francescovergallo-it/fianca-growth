<script setup>
/*
 * Richiesta di approfondimento.
 *
 * Chiuso per default: aperto sempre, su una pagina che deve rispondere a
 * «cosa serve da me», sposterebbe l'attenzione su un campo di testo. Chi ha
 * una domanda cerca il bottone; chi non l'ha non deve vedere un form vuoto.
 *
 * `applicationId` lega la richiesta a una pratica quando il form sta sulla
 * sua pagina: senza, l'operatore deve indovinare di quale pratica si parla.
 */
import { useForm } from '@inertiajs/vue3';

const props = defineProps({
    applicationId: { type: Number, default: null },
    // Il contesto cambia solo la frase d'invito: dalla home la domanda è
    // generica, dalla pratica riguarda quella pratica.
    label: {
        type: String,
        default: 'Avete una domanda su una pratica o su un documento?',
    },
});

const form = useForm({ message: '', application_id: props.applicationId });

const open = defineModel('open', { type: Boolean, default: false });

const submit = () =>
    form.post(route('client-area.requests.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('message');
            open.value = false;
        },
    });
</script>

<template>
    <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
        <h2 class="text-base font-semibold text-gray-900">Chiedete a noi</h2>
        <p class="mt-1 text-sm text-gray-600">{{ label }}</p>

        <button
            v-if="!open"
            type="button"
            class="mt-3 w-full rounded-lg border border-indigo-300 px-4 py-3 font-medium text-indigo-700 transition hover:bg-indigo-50 sm:w-auto"
            @click="open = true"
        >
            Scrivici
        </button>

        <form v-else class="mt-3 space-y-3" @submit.prevent="submit">
            <textarea
                v-model="form.message"
                rows="5"
                class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                placeholder="Scrivete qui la vostra domanda. Più contesto ci date, più precisa è la risposta."
                required
            />
            <p v-if="form.errors.message" class="text-sm text-red-600">
                {{ form.errors.message }}
            </p>

            <div class="flex flex-col gap-2 sm:flex-row">
                <button
                    type="submit"
                    :disabled="form.processing || form.message.length < 10"
                    class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50"
                >
                    {{ form.processing ? 'Invio…' : 'Invia la richiesta' }}
                </button>
                <button
                    type="button"
                    class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700"
                    @click="open = false"
                >
                    Annulla
                </button>
            </div>

            <!--
                Si dice cosa succede dopo. «Richiesta inviata» senza altro
                lascia il cliente a chiedersi se qualcuno la leggerà.
            -->
            <p class="text-xs text-gray-500">
                La richiesta arriva direttamente allo studio e resta aperta finché non vi
                rispondiamo. Non è una chat: la risposta arriva per email o per telefono.
            </p>
        </form>
    </section>
</template>
