<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';

defineProps({
    projects: {
        type: Object,
        required: true,
    },
});

const syncBadgeClass = (status) => {
    const classes = {
        queued: 'bg-yellow-100 text-yellow-800',
        processing: 'bg-blue-100 text-blue-800',
        synced: 'bg-green-100 text-green-800',
        error: 'bg-red-100 text-red-800',
        idle: 'bg-gray-100 text-gray-700',
    };

    return classes[status] || classes.idle;
};

const canManage = usePage().props.auth.can.manage;
</script>

<template>
    <Head title="Progetti" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Progetti</h2>
                <Link v-if="canManage" :href="route('projects.create')" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white">
                    Nuovo progetto
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow sm:rounded-lg">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Progetto</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Cliente</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Bando</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Fase</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Stato</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Sync Visura</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="project in projects.data" :key="project.id">
                                <td class="px-4 py-3 text-sm text-gray-900">{{ project.name }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.client?.company_name || '-' }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.grant_reference_name || '-' }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.current_phase }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.status }}</td>
                                <td class="px-4 py-3 text-sm">
                                    <span
                                        class="inline-flex rounded-full px-2 py-1 text-xs font-medium"
                                        :class="syncBadgeClass(project.visura_sync_status)"
                                    >
                                        {{ project.visura_sync_status || 'idle' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right text-sm">
                                    <Link :href="route('projects.show', project.id)" class="text-blue-600 hover:underline">Dettaglio</Link>
                                </td>
                            </tr>
                            <tr v-if="projects.data.length === 0">
                                <td colspan="7" class="px-4 py-8 text-center text-sm text-gray-500">
                                    Nessun progetto del Metodo 4A. Si apre dalla scheda di un cliente, con
                                    «Nuovo progetto».
                                    <Link :href="route('clients.index')" class="font-semibold text-growth-700 underline">Vai ai clienti</Link>.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
