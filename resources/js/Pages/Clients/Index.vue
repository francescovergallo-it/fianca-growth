<script setup>
import DriveRemovalNotice from '@/Components/DriveRemovalNotice.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    clients: {
        type: Object,
        required: true,
    },
    driveRemovals: { type: Array, default: () => [] },
});
</script>

<template>
    <Head title="Clienti" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Clienti</h2>
                <Link :href="route('clients.create')" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white">
                    Nuovo cliente
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <DriveRemovalNotice class="mb-4" :copies="driveRemovals" />
                <div class="overflow-hidden bg-white shadow sm:rounded-lg">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Azienda</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Dimensione</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Settore</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="client in clients.data" :key="client.id">
                                <td class="px-4 py-3 text-sm text-gray-900">{{ client.company_name }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ client.company_size }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ client.sector || '-' }}</td>
                                <td class="px-4 py-3 text-right text-sm">
                                    <Link :href="route('clients.show', client.id)" class="text-blue-600 hover:underline">Dettaglio</Link>
                                </td>
                            </tr>
                            <tr v-if="clients.data.length === 0">
                                <td colspan="4" class="px-4 py-8 text-center text-sm text-gray-500">
                                    Nessuna azienda qui. Un cliente è il punto da cui parte tutto: progetti, pratiche,
                                    documenti, opportunità.
                                    <Link :href="route('clients.create')" class="font-semibold text-growth-700 underline">Inserisci la prima azienda</Link>.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
