<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    email: {
        type: String,
        required: true,
    },
    token: {
        type: String,
        required: true,
    },
    // true quando il link l'ha mandato lo studio: utente nuovo o password
    // dimenticata. Cambia solo le parole e il broker che controlla il link.
    setup: {
        type: Boolean,
        default: false,
    },
});

const form = useForm({
    token: props.token,
    email: props.email,
    setup: props.setup,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.store'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="setup ? 'Scegli la tua password' : 'Nuova password'" />

        <div v-if="setup" class="mb-4 text-sm text-gray-600">
            <h1 class="mb-1 text-base font-semibold text-fianca-blu">Scegli la tua password</h1>
            La scegli tu e nessuno dello studio la conosce. Dopo entri con la tua
            email e questa password.
        </div>

        <form @submit.prevent="submit">
            <div>
                <InputLabel for="email" value="Indirizzo email" />

                <TextInput
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                />

                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div class="mt-4">
                <InputLabel for="password" :value="setup ? 'Password' : 'Nuova password'" />

                <TextInput
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autocomplete="new-password"
                />

                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="mt-4">
                <InputLabel
                    for="password_confirmation"
                    :value="setup ? 'Ripeti la password' : 'Ripeti la nuova password'"
                />

                <TextInput
                    id="password_confirmation"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password_confirmation"
                    required
                    autocomplete="new-password"
                />

                <InputError
                    class="mt-2"
                    :message="form.errors.password_confirmation"
                />
            </div>

            <div class="mt-4 flex items-center justify-end">
                <PrimaryButton
                    :class="{ 'opacity-25': form.processing }"
                    :disabled="form.processing"
                >
                    {{ setup ? 'Salva la password' : 'Salva la nuova password' }}
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
