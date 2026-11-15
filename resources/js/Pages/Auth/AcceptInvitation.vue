<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    email: { type: String, required: true },
    roleLabel: { type: String, required: true },
    companyName: { type: String, default: null },
    acceptUrl: { type: String, required: true },
});

const form = useForm({
    password: '',
    password_confirmation: '',
});

const submit = () => {
    // Si rimanda alla stessa URL firmata da cui arriva il link.
    form.post(props.acceptUrl, {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Attiva il tuo accesso" />

        <h1 class="text-lg font-semibold text-gray-900">Attiva il tuo accesso</h1>

        <p class="mt-3 text-sm text-gray-600">
            Stai attivando l'accesso per <strong>{{ email }}</strong>
            <span v-if="companyName"> ({{ companyName }})</span>
            con il profilo <strong>{{ roleLabel }}</strong>.
            Scegli una password per completare l'attivazione.
        </p>

        <form class="mt-6" @submit.prevent="submit">
            <div>
                <InputLabel for="password" value="Password" />
                <TextInput
                    id="password"
                    v-model="form.password"
                    type="password"
                    class="mt-1 block w-full"
                    required
                    autocomplete="new-password"
                    autofocus
                />
                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="mt-4">
                <InputLabel for="password_confirmation" value="Conferma password" />
                <TextInput
                    id="password_confirmation"
                    v-model="form.password_confirmation"
                    type="password"
                    class="mt-1 block w-full"
                    required
                    autocomplete="new-password"
                />
                <InputError class="mt-2" :message="form.errors.password_confirmation" />
            </div>

            <div class="mt-6 flex items-center justify-end">
                <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing">
                    Attiva e accedi
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
