<script setup>
/*
 * Il caricamento delle pratiche già gestite, a colpo d'occhio (§11.4).
 *
 * I quattro passi si calcolano dai dati: «piano» acceso vuol dire che c'è un
 * piano confermato, non che qualcuno l'ha spuntato. Le pratiche chiuse vanno
 * in fondo.
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const success = computed(() => usePage().props.flash?.success);

const props = defineProps({
    applications: { type: Array, required: true },
    can_create: { type: Boolean, default: false },
});

const groups = computed(() =>
    [
        { title: 'Da completare', rows: props.applications.filter((a) => !a.completed_at) },
        { title: 'Finite', rows: props.applications.filter((a) => a.completed_at) },
    ].filter((group) => group.rows.length),
);

const action = (a) => {
    if (a.completed_at || !a.can_update) return 'Apri';
    return a.started ? 'Continua' : 'Carica documenti';
};

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';
</script>

<template>
    <Head title="Caricamento delle pratiche" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Caricamento delle pratiche</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        I documenti delle pratiche già avviate, una pratica per volta.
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
                <p v-if="!applications.length" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">Nessuna pratica.</p>

                <section v-for="group in groups" :key="group.title" class="space-y-2">
                    <h3 class="text-sm font-semibold text-gray-800">{{ group.title }} ({{ group.rows.length }})</h3>
                    <ul class="divide-y divide-gray-200 rounded-lg bg-white shadow-sm">
                        <li v-for="a in group.rows" :key="a.id" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 p-4">
                            <div class="min-w-0 flex-1 basis-72 space-y-1">
                                <p class="font-medium text-gray-900">{{ a.client_name }}</p>
                                <p class="text-sm text-gray-700">{{ [a.program_name, a.code || `#${a.id}`, a.status_label].filter(Boolean).join(' · ') }}</p>
                                <p v-if="a.completed_at" class="text-sm text-gray-600">Finita il {{ formatDate(a.completed_at) }}</p>
                                <template v-else>
                                    <p v-if="a.missing.length" class="text-sm text-amber-800">Mancano: {{ a.missing.join(', ') }}</p>
                                    <p v-if="a.pending_batches" class="text-sm text-amber-800">
                                        {{ a.pending_batches === 1 ? 'Un caricamento' : `${a.pending_batches} caricamenti` }} da confermare
                                    </p>
                                    <ul class="flex flex-wrap gap-1">
                                        <li
                                            v-for="s in a.steps"
                                            :key="s.label"
                                            class="rounded-full px-2 py-0.5 text-xs"
                                            :class="s.done ? 'bg-emerald-50 text-emerald-800' : 'bg-gray-100 text-gray-700'"
                                        >
                                            {{ s.done ? '✓' : '○' }} {{ s.label }}
                                        </li>
                                    </ul>
                                </template>
                            </div>
                            <Link :href="route('grant-applications.dossier.index', { grantApplication: a.id, scheda: 'import' })">
                                <SecondaryButton :aria-label="`${action(a)}: ${a.client_name}, ${a.program_name}`">{{ action(a) }}</SecondaryButton>
                            </Link>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
