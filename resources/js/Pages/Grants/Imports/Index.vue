<script setup>
/*
 * L'import delle pratiche già gestite, a colpo d'occhio (§11.4).
 *
 * I quattro passi si calcolano dai dati: «piano» acceso vuol dire che c'è un
 * piano confermato, non che qualcuno l'ha spuntato. Le pratiche chiuse vanno
 * in fondo.
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const success = computed(() => usePage().props.flash?.success);

defineProps({
    applications: { type: Array, required: true },
    can_create: { type: Boolean, default: false },
});

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';
</script>

<template>
    <Head title="Import delle pratiche" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Import delle pratiche</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Domanda → piano → documenti → verifica, pratica per pratica.
                    </p>
                </div>
                <Link v-if="can_create" :href="route('grant-applications.imports.register')">
                    <PrimaryButton>Registra pratiche già avviate</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6 lg:px-8">
                <p v-if="success" role="status" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-900 ring-1 ring-emerald-200">
                    {{ success }}
                </p>
                <div class="overflow-x-auto rounded-lg bg-white shadow-sm">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-4 py-2">Pratica</th>
                                <th class="px-4 py-2">Passi</th>
                                <th class="px-4 py-2">Import da confermare</th>
                                <th class="px-4 py-2">Chiusa</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-if="!applications.length">
                                <td colspan="4" class="px-4 py-6 text-gray-500">Nessuna pratica.</td>
                            </tr>
                            <tr v-for="a in applications" :key="a.id">
                                <td class="px-4 py-2">
                                    <Link
                                        :href="route('grant-applications.dossier.index', { grantApplication: a.id, scheda: 'import' })"
                                        class="font-medium text-indigo-700 hover:underline"
                                    >
                                        {{ a.code || `#${a.id}` }}
                                    </Link>
                                    <p class="text-xs text-gray-500">
                                        {{ a.client_name }} · {{ a.program_name }} · {{ a.status_label }}
                                    </p>
                                    <p v-if="a.missing.length" class="text-xs text-amber-800">
                                        Mancano: {{ a.missing.join(', ') }}
                                    </p>
                                </td>
                                <td class="px-4 py-2">
                                    <div class="flex flex-wrap gap-1">
                                        <span
                                            v-for="s in a.steps"
                                            :key="s.label"
                                            class="rounded-full px-2 py-0.5 text-xs"
                                            :class="s.done ? 'bg-emerald-50 text-emerald-800' : 'bg-gray-100 text-gray-500'"
                                        >
                                            {{ s.done ? '✓' : '○' }} {{ s.label }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-2">
                                    <span v-if="a.pending_batches" class="text-amber-700">{{ a.pending_batches }}</span>
                                    <span v-else class="text-gray-400">—</span>
                                </td>
                                <td class="px-4 py-2">{{ formatDate(a.completed_at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
