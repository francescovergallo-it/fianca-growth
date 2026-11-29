<script setup>
/*
 * Il codice del secondo fattore, quando l'accesso passa dall'hub FIANCA.
 *
 * Un campo solo: accetta le sei cifre dell'app o un codice di recupero.
 * Chi ha appena perso il telefono non deve anche capire dove incollare
 * (contratto dell'hub, §6). La sfida resta sul server, non in questa pagina.
 */
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const form = useForm({ codice: '' });

const submit = () => {
    form.post(route('hub.totp.verify'), {
        onFinish: () => form.reset('codice'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Codice di accesso" />

        <div class="mb-4">
            <h1 class="text-base font-semibold text-fianca-blu">Il codice del secondo fattore</h1>
            <p class="mt-1 text-sm text-gray-600">
                Scrivi le sei cifre dell'app di autenticazione collegata al tuo profilo FIANCA, oppure
                uno dei codici di recupero. Il codice vale cinque minuti.
            </p>
        </div>

        <form @submit.prevent="submit">
            <InputLabel for="codice" value="Codice" />
            <TextInput
                id="codice"
                v-model="form.codice"
                class="mt-1 block w-full font-mono tracking-widest"
                required
                autofocus
                maxlength="40"
                autocomplete="one-time-code"
                inputmode="text"
            />
            <InputError class="mt-2" :message="form.errors.codice" />

            <div class="mt-4 flex items-center justify-between">
                <Link :href="route('login')" class="text-sm text-gray-600 underline hover:text-gray-900">
                    Ricomincia dall'accesso
                </Link>
                <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing">
                    Entra
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
