<script setup>
/*
 * Configurazione del secondo fattore.
 *
 * I codici di recupero compaiono UNA VOLTA SOLA, subito dopo la conferma.
 * A database sono hashati e non si possono ri-mostrare: è voluto — un codice
 * di recupero vale una password, e una password rileggibile dal pannello in
 * qualsiasi momento non è un secondo fattore.
 *
 * Per questo la schermata dei codici è bloccante: niente link di uscita
 * finché non si spunta «li ho salvati». Chi li perde li rigenera, ma scoprire
 * di averli persi quando non si ha il telefono è il momento peggiore.
 */
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    alreadyEnabled: { type: Boolean, default: false },
    isRequired: { type: Boolean, default: false },
    qrCode: { type: String, default: '' },
    secret: { type: String, default: '' },
    recoveryCodes: { type: Array, default: null },
    remainingRecoveryCodes: { type: Number, default: 0 },
});

const page = usePage();
const flashError = computed(() => page.props.flash?.error || '');
const flashSuccess = computed(() => page.props.flash?.success || '');

const confirmForm = useForm({ code: '' });
const regenerateForm = useForm({});
const disableForm = useForm({ password: '' });
const restartForm = useForm({});

const saved = ref(false);
const copied = ref(false);

const copyCodes = async () => {
    try {
        await navigator.clipboard.writeText((props.recoveryCodes || []).join('\n'));
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        copied.value = false;
    }
};

const showDisable = ref(false);
</script>

<template>
    <Head title="Secondo fattore" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Secondo fattore di autenticazione
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-2xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashError"
                    class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                >
                    {{ flashError }}
                </div>

                <!--
                    I codici di recupero. Bloccanti: finché non si spunta
                    «li ho salvati» non c'è via d'uscita dalla schermata.
                -->
                <section
                    v-if="recoveryCodes && recoveryCodes.length"
                    class="rounded-lg border-2 border-amber-400 bg-amber-50 p-5"
                >
                    <h3 class="font-semibold text-amber-900">
                        Salva questi codici di recupero adesso
                    </h3>
                    <p class="mt-2 text-sm text-amber-900">
                        Servono a entrare se perdi il telefono. <strong>Non li potrai più
                        rivedere</strong>: a database sono conservati in forma non
                        reversibile, come una password. Ognuno si usa una volta sola.
                    </p>

                    <ul
                        class="mt-4 grid grid-cols-2 gap-2 rounded bg-white p-4 font-mono text-sm sm:grid-cols-4"
                    >
                        <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                    </ul>

                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            class="rounded border border-amber-600 px-3 py-1.5 text-sm font-medium text-amber-900"
                            @click="copyCodes"
                        >
                            {{ copied ? 'Copiati' : 'Copia' }}
                        </button>
                        <label class="flex items-center gap-2 text-sm text-amber-900">
                            <input v-model="saved" type="checkbox" class="rounded border-amber-400" />
                            Li ho salvati in un posto sicuro
                        </label>
                    </div>

                    <Link
                        v-if="saved"
                        :href="route('dashboard')"
                        class="mt-4 inline-block rounded bg-amber-700 px-4 py-2 text-sm font-semibold text-white"
                    >
                        Vai alla dashboard
                    </Link>
                </section>

                <!-- Già attivo -->
                <section v-if="alreadyEnabled" class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">Il secondo fattore è attivo</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Al prossimo accesso ti verrà chiesto il codice dell'app di
                        autenticazione.
                    </p>

                    <p
                        class="mt-3 text-sm"
                        :class="remainingRecoveryCodes <= 2 ? 'text-amber-700' : 'text-gray-600'"
                    >
                        Codici di recupero rimasti: <strong>{{ remainingRecoveryCodes }}</strong>.
                        <span v-if="remainingRecoveryCodes <= 2">
                            Conviene rigenerarli: se finiscono e perdi il telefono, serve un
                            amministratore per sbloccarti.
                        </span>
                    </p>

                    <div class="mt-4 flex flex-wrap gap-3">
                        <button
                            type="button"
                            :disabled="regenerateForm.processing"
                            class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                            @click="regenerateForm.post(route('two-factor.recovery-codes'))"
                        >
                            Rigenera i codici di recupero
                        </button>

                        <!--
                            Riconfigurare su un altro telefono: è la via
                            prevista per chi cambia dispositivo, e vale anche
                            per chi ha il 2FA obbligatorio.
                        -->
                        <button
                            type="button"
                            :disabled="restartForm.processing"
                            class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                            @click="restartForm.post(route('two-factor.store'))"
                        >
                            Configura su un altro telefono
                        </button>

                        <button
                            v-if="!isRequired && !showDisable"
                            type="button"
                            class="rounded border border-red-300 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50"
                            @click="showDisable = true"
                        >
                            Disattiva
                        </button>
                    </div>

                    <p v-if="isRequired" class="mt-3 text-xs text-gray-500">
                        Il tuo ruolo richiede il secondo fattore: non si può disattivare.
                    </p>

                    <!-- La disattivazione chiede la password. -->
                    <form
                        v-if="showDisable"
                        class="mt-4 space-y-3 border-t border-gray-100 pt-4"
                        @submit.prevent="
                            disableForm.delete(route('two-factor.destroy'), {
                                onSuccess: () => (showDisable = false),
                            })
                        "
                    >
                        <label for="password" class="block text-sm font-medium text-gray-700">
                            Conferma con la tua password
                        </label>
                        <input
                            id="password"
                            v-model="disableForm.password"
                            type="password"
                            autocomplete="current-password"
                            class="block w-full max-w-sm rounded border-gray-300 shadow-sm"
                            required
                        />
                        <p v-if="disableForm.errors.password" class="text-sm text-red-600">
                            {{ disableForm.errors.password }}
                        </p>
                        <p class="text-xs text-gray-500">
                            Senza la password, chi si siede davanti a un computer lasciato
                            aperto disattiverebbe la protezione con un clic.
                        </p>
                        <div class="flex gap-2">
                            <button
                                type="submit"
                                :disabled="disableForm.processing"
                                class="rounded bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                            >
                                Disattiva
                            </button>
                            <button
                                type="button"
                                class="rounded border border-gray-300 px-4 py-2 text-sm text-gray-700"
                                @click="showDisable = false"
                            >
                                Annulla
                            </button>
                        </div>
                    </form>
                </section>

                <!-- Configurazione -->
                <section v-else class="rounded-lg bg-white p-5 shadow-sm">
                    <div
                        v-if="isRequired"
                        class="mb-4 rounded border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900"
                    >
                        Il tuo ruolo richiede il secondo fattore: devi configurarlo prima di
                        continuare a lavorare.
                    </div>

                    <h3 class="font-semibold text-gray-900">Come si configura</h3>
                    <ol class="mt-2 list-inside list-decimal space-y-1 text-sm text-gray-700">
                        <li>
                            Installa un'app di autenticazione sul telefono (Google
                            Authenticator, Microsoft Authenticator, Authy, 1Password…).
                        </li>
                        <li>Inquadra il codice qui sotto.</li>
                        <li>Scrivi il codice a sei cifre che l'app mostra.</li>
                    </ol>

                    <div class="mt-5 flex flex-col items-start gap-5 sm:flex-row">
                        <div class="rounded border border-gray-200 bg-white p-3" v-html="qrCode" />

                        <div class="text-sm">
                            <p class="font-medium text-gray-900">
                                Non riesci a inquadrare?
                            </p>
                            <p class="mt-1 text-gray-600">
                                Inserisci questo codice a mano nell'app:
                            </p>
                            <p class="mt-2 select-all rounded bg-gray-100 px-3 py-2 font-mono">
                                {{ secret }}
                            </p>
                        </div>
                    </div>

                    <form
                        class="mt-6 space-y-3 border-t border-gray-100 pt-5"
                        @submit.prevent="confirmForm.post(route('two-factor.confirm'))"
                    >
                        <label for="code" class="block text-sm font-medium text-gray-700">
                            Codice a sei cifre
                        </label>
                        <input
                            id="code"
                            v-model="confirmForm.code"
                            type="text"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            maxlength="6"
                            class="block w-40 rounded border-gray-300 text-center font-mono text-lg tracking-widest shadow-sm"
                            required
                            autofocus
                        />
                        <p v-if="confirmForm.errors.code" class="text-sm text-red-600">
                            {{ confirmForm.errors.code }}
                        </p>

                        <button
                            type="submit"
                            :disabled="confirmForm.processing || confirmForm.code.length < 6"
                            class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                        >
                            Attiva il secondo fattore
                        </button>
                    </form>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
