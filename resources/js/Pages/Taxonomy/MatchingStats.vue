<script setup>
/*
 * Quanto funziona la classificazione assistita (§5.3).
 *
 * Tre numeri per decidere dopo la prova: quante proposte vengono confermate
 * per origine (AI, impresa, parole chiave), quante restano in coda, e quanto
 * ci mette la coda a chiudersi. Sotto le 20 proposte la percentuale non si
 * mostra: «il 100% accettate» su due casi è vero e non significa niente.
 */
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    stats: { type: Object, required: true },
    clientClassificationEnabled: { type: Boolean, default: false },
});

const rate = (s) => (s.proposed >= 20 ? `${Math.round((s.confirmed / s.proposed) * 100)}%` : '—');
</script>

<template>
    <Head title="Statistiche dell'abbinamento" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">Censimento delle spese</p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Statistiche dell'abbinamento
                    </h2>
                </div>
                <Link :href="route('taxonomy.index')">
                    <SecondaryButton>Torna al censimento</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
                <p class="rounded-lg bg-gray-50 p-4 text-sm text-gray-700">
                    La classificazione da parte dell'impresa è
                    <strong>{{ clientClassificationEnabled ? 'ACCESA' : 'SPENTA' }}</strong>
                    (<code>FIANCA_CLIENT_CLASSIFICATION_ENABLED</code>). Questi numeri servono a decidere
                    dopo la prova se tenerla.
                </p>

                <div class="grid gap-4 sm:grid-cols-4">
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs text-gray-500">Proposte</p>
                        <p class="text-2xl font-semibold text-gray-800">{{ stats.total }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs text-gray-500">Confermate</p>
                        <p class="text-2xl font-semibold text-emerald-700">{{ stats.confirmed }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs text-gray-500">In coda</p>
                        <p class="text-2xl font-semibold text-amber-700">{{ stats.pending }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs text-gray-500">Chiusura della coda (mediana)</p>
                        <p class="text-2xl font-semibold text-gray-800">
                            {{ stats.median_hours_to_confirm === null ? '—' : `${stats.median_hours_to_confirm} h` }}
                        </p>
                    </div>
                </div>

                <div class="rounded-lg bg-white shadow-sm">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-4 py-2">Origine della proposta</th>
                                <th class="px-4 py-2">Proposte</th>
                                <th class="px-4 py-2">Confermate</th>
                                <th class="px-4 py-2">Percentuale</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-if="!Object.keys(stats.by_source).length">
                                <td colspan="4" class="px-4 py-6 text-gray-500">Ancora nessuna proposta.</td>
                            </tr>
                            <tr v-for="(s, key) in stats.by_source" :key="key">
                                <td class="px-4 py-2">{{ s.label }}</td>
                                <td class="px-4 py-2">{{ s.proposed }}</td>
                                <td class="px-4 py-2">{{ s.confirmed }}</td>
                                <td class="px-4 py-2">{{ rate(s) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-if="stats.rate_note" class="text-sm text-gray-500">{{ stats.rate_note }}</p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
