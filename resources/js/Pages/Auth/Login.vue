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
    // Presente quando l'accesso passa dall'hub FIANCA.
    hub: {
        type: Object,
        default: null,
    },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const page = usePage();
const product = page.props.product ?? {};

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

            <p v-if="hub?.attiva_su" class="mt-3 text-sm text-gray-700">
                <a :href="hub.attiva_su" class="font-semibold text-growth-700 underline">Attiva il secondo fattore sul tuo profilo FIANCA</a>,
                poi torna qui ed entra.
            </p>

            <p v-if="hub" class="mt-4 text-xs text-gray-500">
                Entri con le credenziali del tuo profilo FIANCA, le stesse degli altri programmi FIANCA.
            </p>

            <p v-if="hub" class="mt-2 text-xs text-gray-500">
                Sei un cliente dello studio? La password la scegli dall'invito. Se l'hai dimenticata, chiedi allo studio un nuovo invito.
            </p>

            <div v-if="!hub" class="mt-4 block">
                <label class="flex items-center">
                    <Checkbox name="remember" v-model:checked="form.remember" />
                    <span class="ms-2 text-sm text-gray-600"
                        >Ricordami su questo dispositivo</span
                    >
                </label>
            </div>

            <div class="mt-4 flex items-center justify-end">
                <a
                    v-if="hub"
                    :href="hub.password_dimenticata"
                    class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    Password dimenticata?
                </a>
                <Link
                    v-else-if="canResetPassword"
                    :href="route('password.request')"
                    class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    Password dimenticata?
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

        <!-- Studio e produttore del software sono nel piede della collana (FiancaFooter). -->
    </GuestLayout>
</template>
