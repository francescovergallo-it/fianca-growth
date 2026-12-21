<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DeleteUserForm from './Partials/DeleteUserForm.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
    // Il cliente locale vive dentro Growth, non sull'hub: cambia la password qui.
    clienteLocale: {
        type: Boolean,
        default: false,
    },
});

// Con l'accesso dall'hub password, secondo fattore e utenza stanno su FIANCA —
// ma non per il cliente locale, che non è sull'hub.
const hub = computed(() => usePage().props.hubAccesso);
</script>

<template>
    <Head title="Il mio profilo" />

    <AuthenticatedLayout>
        <template #header>
            <h2
                class="text-xl font-semibold leading-tight text-gray-800"
            >
                Il mio profilo
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-6 lg:px-8">
                <div
                    class="bg-white p-4 shadow sm:rounded-lg sm:p-8"
                >
                    <UpdateProfileInformationForm
                        :must-verify-email="mustVerifyEmail"
                        :status="status"
                        class="max-w-xl"
                    />
                </div>

                <div v-if="hub && !clienteLocale" class="bg-white p-4 shadow sm:rounded-lg sm:p-8">
                    <section class="max-w-xl">
                        <h2 class="text-lg font-medium text-gray-900">Password e secondo fattore</h2>
                        <p class="mt-1 text-sm text-gray-600">
                            Entri con il tuo profilo FIANCA, lo stesso degli altri programmi FIANCA:
                            password e secondo fattore si cambiano lì, una volta per tutti.
                        </p>
                        <div class="mt-4 flex flex-wrap gap-4 text-sm">
                            <a :href="hub.sicurezza" class="font-semibold text-growth-700 underline">Secondo fattore</a>
                            <a :href="hub.password_dimenticata" class="font-semibold text-growth-700 underline">Cambia la password</a>
                        </div>
                    </section>
                </div>

                <template v-else>
                    <div
                        class="bg-white p-4 shadow sm:rounded-lg sm:p-8"
                    >
                        <UpdatePasswordForm class="max-w-xl" />
                    </div>

                    <!-- L'autoeliminazione resta fuori dall'hub: con l'hub acceso
                         il cliente locale lo toglie lo studio dalla pagina Utenti. -->
                    <div
                        v-if="!hub"
                        class="bg-white p-4 shadow sm:rounded-lg sm:p-8"
                    >
                        <DeleteUserForm class="max-w-xl" />
                    </div>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
