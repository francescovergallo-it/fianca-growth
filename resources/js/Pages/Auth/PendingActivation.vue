<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage();
const supportEmail = computed(() => page.props.ownerCompany?.email || '');
</script>

<template>
    <GuestLayout>
        <Head title="Account in attesa di abilitazione" />

        <h1 class="text-lg font-semibold text-gray-900">
            Account in attesa di abilitazione
        </h1>

        <p class="mt-3 text-sm text-gray-600">
            Il tuo accesso è stato creato correttamente, ma non ti è ancora
            stato assegnato un ruolo. Fino a quel momento non puoi consultare
            nessun dato.
        </p>

        <p class="mt-3 text-sm text-gray-600">
            Un amministratore deve completare l'abilitazione. Se l'attesa si
            prolunga, contatta lo studio<span v-if="supportEmail">
                all'indirizzo
                <a
                    :href="`mailto:${supportEmail}`"
                    class="font-medium text-gray-900 underline"
                    >{{ supportEmail }}</a
                ></span
            >.
        </p>

        <div class="mt-6 flex items-center justify-end">
            <Link
                :href="route('logout')"
                method="post"
                as="button"
                class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
            >
                Esci
            </Link>
        </div>
    </GuestLayout>
</template>
