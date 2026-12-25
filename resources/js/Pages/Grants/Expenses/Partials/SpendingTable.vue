<script setup>
import { formatEuro } from '@/utils/money';

defineProps({
    spending: { type: Object, required: true },
    aid: { type: Object, required: true },
});

const COLUMNS = {
    planned: ['Previsto', 'Il piano in vigore'],
    admitted: ['Ammesso', "Quanto ha approvato l'ente"],
    committed: ['Impegnato', 'Contratti e fatture registrati'],
    paid: ['Pagato', 'Pagamenti verificati, senza IVA'],
    reported: ['Rendicontato', 'Già in un SAL inviato'],
    available: ['Disponibile', 'Quanto si può ancora impegnare'],
};
const show = (value) => (value === null || value === undefined ? '—' : formatEuro(value));
</script>

<template>
    <div class="space-y-6">
        <section class="overflow-hidden rounded-lg bg-white shadow-sm">
            <h3 class="border-b px-6 py-4 text-base font-semibold text-gray-800">Riepilogo per capitolo</h3>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-xs text-gray-600">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left align-top">Capitolo</th>
                            <th v-for="([label, hint], key) in COLUMNS" :key="key" scope="col" class="px-4 py-2 text-right align-top">
                                <span class="block font-semibold text-gray-800">{{ label }}</span>
                                <span class="block font-normal">{{ hint }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-for="row in spending.categories" :key="row.id">
                            <td class="px-4 py-2 text-gray-800">{{ row.name }}</td>
                            <td
                                v-for="(column, key) in COLUMNS"
                                :key="key"
                                class="whitespace-nowrap px-4 py-2 text-right"
                                :class="key === 'available' && row.available < 0 ? 'font-semibold text-rose-700' : 'text-gray-800'"
                            >
                                {{ show(row[key]) }}
                            </td>
                        </tr>
                        <tr v-if="!spending.categories.length">
                            <td :colspan="7" class="px-4 py-6 text-center text-gray-600">Non ci sono ancora importi: servono un piano o una spesa.</td>
                        </tr>
                    </tbody>
                    <tfoot class="bg-gray-50 font-semibold text-gray-900">
                        <tr>
                            <td class="px-4 py-2">Totale</td>
                            <td
                                v-for="(column, key) in COLUMNS"
                                :key="key"
                                class="whitespace-nowrap px-4 py-2 text-right"
                                :class="key === 'available' && spending.totals.available < 0 ? 'text-rose-700' : ''"
                            >
                                {{ show(spending.totals[key]) }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p v-if="spending.unclassified > 0" class="border-t px-6 py-3 text-sm text-amber-900">
                Il totale impegnato comprende {{ formatEuro(spending.unclassified) }} senza capitolo: assegnalo per vederlo nella riga giusta.
            </p>
        </section>

        <section class="rounded-lg bg-white p-6 shadow-sm">
            <h3 class="text-base font-semibold text-gray-800">
                Contributo
                <span class="ml-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-800 ring-1 ring-sky-200">stima</span>
            </h3>
            <p v-if="aid.planned.reason && !aid.confirmed.amount" class="mt-2 text-sm text-gray-700">Non si può stimare. {{ aid.planned.reason }}</p>
            <dl v-else class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-gray-600">Sulle spese già confermate</dt>
                    <dd class="text-lg font-semibold text-gray-900">{{ show(aid.confirmed.amount) }}</dd>
                </div>
                <div>
                    <dt class="text-gray-600">Se si realizza tutto il piano</dt>
                    <dd class="text-lg font-semibold text-gray-900">{{ aid.planned.reason ? 'Non si può stimare' : show(aid.planned.amount) }}</dd>
                    <dd v-if="aid.planned.reason" class="text-gray-700">{{ aid.planned.reason }}</dd>
                </div>
            </dl>
            <p v-if="aid.planned.capped" class="mt-2 text-sm text-gray-700">Fermato al contributo massimo del bando.</p>
            <p class="mt-2 text-xs text-gray-600">L'importo vero lo decide l'ente. Non è una promessa di contributo.</p>
        </section>
    </div>
</template>
