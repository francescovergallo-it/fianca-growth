<script setup>
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    from: { type: Object, required: true },
    to: { type: Object, required: true },
    rows: { type: Array, required: true },
});

const formatAmount = (value) =>
    new Intl.NumberFormat('it-IT', {
        style: 'currency',
        currency: 'EUR',
    }).format(value || 0);

const formatDelta = (value) => {
    if (!value) return '—';
    const sign = value > 0 ? '+' : '';
    return sign + formatAmount(value);
};

const deltaClasses = (value) => {
    if (!value) return 'text-gray-500';
    return value > 0 ? 'text-emerald-700' : 'text-rose-700';
};

const totalFrom = computed(() =>
    props.rows.reduce((sum, row) => sum + row.before, 0),
);
const totalTo = computed(() =>
    props.rows.reduce((sum, row) => sum + row.after, 0),
);
</script>

<template>
    <Head title="Confronto piani" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Confronto piani · {{ application.client_name }}
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        v{{ from.version_number }} ({{ from.kind_label }}) →
                        v{{ to.version_number }} ({{ to.kind_label }})
                    </h2>
                </div>
                <Link
                    :href="
                        route(
                            'grant-applications.plan.index',
                            application.id,
                        )
                    "
                >
                    <SecondaryButton>Torna al piano</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="to.reason"
                    class="rounded-lg border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900"
                >
                    <strong>Motivo della variante:</strong> {{ to.reason }}
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Capitolo</th>
                                    <th class="px-4 py-2 text-right">
                                        v{{ from.version_number }}
                                    </th>
                                    <th class="px-4 py-2 text-right">
                                        v{{ to.version_number }}
                                    </th>
                                    <th class="px-4 py-2 text-right">
                                        Differenza
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="row in rows" :key="row.category_id">
                                    <td class="px-4 py-2">
                                        <span class="font-mono text-xs">{{
                                            row.category_code
                                        }}</span>
                                        <p class="text-xs text-gray-500">
                                            {{ row.category_name }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-right text-gray-700">
                                        {{ formatAmount(row.before) }}
                                    </td>
                                    <td class="px-4 py-2 text-right text-gray-700">
                                        {{ formatAmount(row.after) }}
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right font-medium"
                                        :class="deltaClasses(row.delta)"
                                    >
                                        {{ formatDelta(row.delta) }}
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-gray-50 font-semibold">
                                <tr>
                                    <td class="px-4 py-2">Totale</td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(totalFrom) }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(totalTo) }}
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right"
                                        :class="
                                            deltaClasses(totalTo - totalFrom)
                                        "
                                    >
                                        {{ formatDelta(totalTo - totalFrom) }}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <p class="text-sm text-gray-500">
                    Il confronto è per capitolo di spesa, non per singola voce:
                    è il capitolo l'unità su cui si rendiconta, e una voce che
                    cambia fornitore restando nello stesso capitolo non è una
                    variazione del piano.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
