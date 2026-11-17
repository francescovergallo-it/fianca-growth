<script setup>
/*
 * Il codice al login.
 *
 * Pagina minima, su GuestLayout e non su AuthenticatedLayout: l'utente è
 * autenticato ma non ha ancora completato l'accesso, e mostrargli il menu
 * della piattaforma suggerirebbe che può navigare — mentre ogni link lo
 * riporterebbe qui.
 *
 * Un solo campo che accetta sia il codice a sei cifre sia un codice di
 * recupero: chi ha perso il telefono è già in difficoltà, e costringerlo a
 * trovare prima il link giusto aggiunge un passaggio nel momento sbagliato.
 */
import { Link, useForm } from '@inertiajs/vue3';
import { Head } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';

defineProps({
    remainingRecoveryCodes: { type: Number, default: 0 },
});

const form = useForm({ code: '' });
const logout = useForm({});
</script>

<template>
    <Head title="Codice di verifica" />

    <GuestLayout>
        <h1 class="text-lg font-semibold text-gray-900">Codice di verifica</h1>

        <p class="mt-2 text-sm text-gray-600">
            Apri l'app di autenticazione e scrivi il codice a sei cifre. Se non hai il
            telefono, puoi usare uno dei codici di recupero che hai salvato.
        </p>

        <form class="mt-6 space-y-4" @submit.prevent="form.post(route('two-factor.verify'))">
            <div>
                <label for="code" class="block text-sm font-medium text-gray-700">
                    Codice
                </label>
                <input
                    id="code"
                    v-model="form.code"
                    type="text"
                    inputmode="text"
                    autocomplete="one-time-code"
                    maxlength="20"
                    class="mt-1 block w-full rounded-md border-gray-300 text-center font-mono text-lg tracking-widest shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="000000"
                    required
                    autofocus
                />
                <p v-if="form.errors.code" class="mt-2 text-sm text-red-600">
                    {{ form.errors.code }}
                </p>
            </div>

            <button
                type="submit"
                :disabled="form.processing || form.code.length < 6"
                class="w-full rounded-md bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
            >
                {{ form.processing ? 'Verifico…' : 'Entra' }}
            </button>
        </form>

        <p
            v-if="remainingRecoveryCodes === 0"
            class="mt-4 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"
        >
            Non hai più codici di recupero. Se hai perso il telefono, chiedi a un
            amministratore di sbloccarti.
        </p>

        <!--
            Si può sempre uscire. Restare chiusi in una pagina senza via
            d'uscita non è accettabile, nemmeno su una schermata di sicurezza.
        -->
        <div class="mt-6 border-t border-gray-100 pt-4 text-sm">
            <Link
                :href="route('logout')"
                method="post"
                as="button"
                class="text-gray-500 hover:underline"
            >
                Esci e accedi con un altro account
            </Link>
        </div>
    </GuestLayout>
</template>
