<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    projects: { type: Array, required: true },
});
</script>

<template>
    <Head title="Area Cliente" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Area Cliente</h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-4 sm:px-6 lg:px-8">
                <div class="rounded bg-white p-4 shadow">
                    <p class="text-sm text-gray-700">Qui puoi consultare lo stato delle tue commesse e aprire i dettagli/report.</p>
                </div>

                <div class="overflow-hidden rounded bg-white shadow">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Commessa</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Bando</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Fase</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Stato</th>
                                <th class="px-4 py-3 text-right text-xs uppercase text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="project in projects" :key="project.id">
                                <td class="px-4 py-3 text-sm text-gray-900">{{ project.name }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.grant_reference_name || '-' }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.current_phase }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ project.status }}</td>
                                <td class="px-4 py-3 text-right text-sm">
                                    <Link :href="route('projects.show', project.id)" class="text-indigo-600 hover:underline">Dettaglio</Link>
                                </td>
                            </tr>
                            <tr v-if="projects.length === 0">
                                <td colspan="5" class="px-4 py-6 text-center text-sm text-gray-500">Nessuna commessa disponibile.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
