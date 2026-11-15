<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    users: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const removeUser = (id) => {
    if (!confirm('Confermi eliminazione utente?')) {
        return;
    }
    router.delete(route('users.destroy', id));
};
</script>

<template>
    <Head title="Utenti" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Utenti</h2>
                <Link :href="route('users.create')" class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">
                    Nuovo utente
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-4 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ flashSuccess }}</div>
                <div v-if="flashError" class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ flashError }}</div>

                <div class="overflow-hidden rounded bg-white shadow">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Nome</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Email</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Ruolo</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Cliente associato</th>
                                <th class="px-4 py-3 text-right text-xs uppercase text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="user in users.data" :key="user.id">
                                <td class="px-4 py-3 text-sm text-gray-900">{{ user.name }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ user.email }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    <span :class="user.role ? 'text-gray-700' : 'text-amber-700'">{{ user.role_label }}</span>
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ user.client?.company_name || '-' }}</td>
                                <td class="px-4 py-3 text-right text-sm">
                                    <Link :href="route('users.edit', user.id)" class="text-indigo-600 hover:underline">Modifica</Link>
                                    <DangerButton class="ml-3" @click="removeUser(user.id)">Elimina</DangerButton>
                                </td>
                            </tr>
                            <tr v-if="users.data.length === 0">
                                <td colspan="5" class="px-4 py-6 text-center text-sm text-gray-500">Nessun utente disponibile.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
