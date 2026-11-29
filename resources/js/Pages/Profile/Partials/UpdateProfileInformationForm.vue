<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const user = usePage().props.auth.user;

const form = useForm({
    name: user.name,
    email: user.email,
    email_digest_enabled: user.email_digest_enabled,
});
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">
                I tuoi dati
            </h2>

            <p class="mt-1 text-sm text-gray-600">
                Il nome con cui compari nella piattaforma e l'indirizzo email con cui accedi.
            </p>
        </header>

        <form
            @submit.prevent="form.patch(route('profile.update'))"
            class="mt-6 space-y-6"
        >
            <div>
                <InputLabel for="name" value="Nome e cognome" />

                <TextInput
                    id="name"
                    type="text"
                    class="mt-1 block w-full"
                    v-model="form.name"
                    required
                    autofocus
                    autocomplete="name"
                />

                <InputError class="mt-2" :message="form.errors.name" />
            </div>

            <div>
                <InputLabel for="email" value="Indirizzo email" />

                <TextInput
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    required
                    autocomplete="username"
                />

                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div v-if="mustVerifyEmail && user.email_verified_at === null">
                <p class="mt-2 text-sm text-gray-800">
                    Il tuo indirizzo email non è ancora confermato.
                    <Link
                        :href="route('verification.send')"
                        method="post"
                        as="button"
                        class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                    >
                        Mandami di nuovo il link di conferma.
                    </Link>
                </p>

                <div
                    v-show="status === 'verification-link-sent'"
                    class="mt-2 text-sm font-medium text-green-600"
                >
                    Ti abbiamo mandato un nuovo link di conferma.
                </div>
            </div>

            <!--
                Riepiloghi automatici via email.

                Un interruttore solo, per qualunque ruolo: governa il
                riepilogo giornaliero dell'Area Cliente e quello settimanale
                «programmato contro fatto». Il digest degli AVVISI non lo
                guarda, ed e' detto esplicitamente: altrimenti chi lo
                disattiva si aspetta di non ricevere piu' niente e invece
                continua a ricevere la coda di lavoro.
            -->
            <div class="border-t border-gray-100 pt-4">
                <label class="flex items-start gap-2">
                    <input
                        v-model="form.email_digest_enabled"
                        type="checkbox"
                        class="mt-0.5 rounded border-gray-300"
                    />
                    <span class="text-sm text-gray-700">
                        <span class="font-medium">Riepiloghi via email</span>
                        <span class="block text-gray-500">
                            Un riepilogo al giorno con le cose che richiedono una tua azione e,
                            il lunedi', il riepilogo settimanale «programmato contro fatto».
                            Gli avvisi operativi arrivano comunque.
                        </span>
                    </span>
                </label>
                <InputError class="mt-2" :message="form.errors.email_digest_enabled" />
            </div>

            <div class="flex items-center gap-4">
                <PrimaryButton :disabled="form.processing">Salva i dati</PrimaryButton>

                <Transition
                    enter-active-class="transition ease-in-out"
                    enter-from-class="opacity-0"
                    leave-active-class="transition ease-in-out"
                    leave-to-class="opacity-0"
                >
                    <p
                        v-if="form.recentlySuccessful"
                        class="text-sm text-gray-600"
                    >
                        Dati salvati.
                    </p>
                </Transition>
            </div>
        </form>
    </section>
</template>
