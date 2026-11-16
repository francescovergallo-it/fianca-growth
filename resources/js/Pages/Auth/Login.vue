<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';

defineProps({
    canResetPassword: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const page = usePage();
const ownerCompany = page.props.ownerCompany ?? {};
const product = page.props.product ?? {};
const softwareOwner = page.props.softwareOwner ?? {};

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="`Accedi a ${product.name}`" />

        <div class="mb-6">
            <h1 class="text-lg font-semibold text-gray-900">{{ product.name }}</h1>
            <p v-if="product.tagline" class="mt-1 text-sm text-gray-600">{{ product.tagline }}</p>
        </div>

        <div v-if="status" class="mb-4 text-sm font-medium text-green-600">
            {{ status }}
        </div>

        <form @submit.prevent="submit">
            <div>
                <InputLabel for="email" value="Email" />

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
                <InputLabel for="password" value="Password" />

                <TextInput
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                />

                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="mt-4 block">
                <label class="flex items-center">
                    <Checkbox name="remember" v-model:checked="form.remember" />
                    <span class="ms-2 text-sm text-gray-600"
                        >Remember me</span
                    >
                </label>
            </div>

            <div class="mt-4 flex items-center justify-end">
                <Link
                    v-if="canResetPassword"
                    :href="route('password.request')"
                    class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    Forgot your password?
                </Link>

                <PrimaryButton
                    class="ms-4"
                    :class="{ 'opacity-25': form.processing }"
                    :disabled="form.processing"
                >
                    Accedi
                </PrimaryButton>
            </div>
        </form>

        <!-- Lo studio che eroga il servizio: è lui il riferimento per il cliente. -->
        <div
            v-if="ownerCompany.display_name"
            class="mt-6 rounded-md border border-indigo-100 bg-indigo-50 p-3 text-xs text-indigo-900"
        >
            <p class="font-semibold">{{ ownerCompany.display_name }}</p>
            <p v-if="ownerCompany.vat_number">P.IVA: {{ ownerCompany.vat_number }}</p>
            <p v-if="ownerCompany.rea_number">REA: {{ ownerCompany.rea_number }}</p>
            <p v-if="ownerCompany.pec">PEC: {{ ownerCompany.pec }}</p>
        </div>

        <p v-if="softwareOwner.name" class="mt-4 text-center text-xs text-gray-400">
            {{ product.name }} — software di {{ softwareOwner.name }}
        </p>
    </GuestLayout>
</template>
