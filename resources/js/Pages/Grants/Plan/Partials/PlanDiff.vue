<script setup>
import { formatDelta, formatEuro } from '@/utils/money';

defineProps({ diff: { type: Object, required: true } });

const BADGES = {
    nuova: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    tolta: 'bg-rose-50 text-rose-800 ring-rose-200',
    cambiata: 'bg-amber-50 text-amber-800 ring-amber-200',
};
</script>

<template>
    <div>
        <p class="text-sm text-gray-700">
            Totale: {{ formatEuro(diff.before) }} → <strong>{{ formatEuro(diff.after) }}</strong>
            ({{ Math.abs(diff.delta) < 0.005 ? 'invariato' : formatDelta(diff.delta) }}).
            <template v-if="diff.unchanged">{{ diff.unchanged === 1 ? 'Una voce resta uguale.' : `${diff.unchanged} voci restano uguali.` }}</template>
        </p>
        <p v-if="!diff.rows.length" class="mt-2 text-sm text-gray-600">Nessuna differenza rispetto al piano di partenza.</p>
        <ul v-else class="mt-2 divide-y divide-gray-200 text-sm">
            <li v-for="(row, index) in diff.rows" :key="index" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2">
                <span>
                    <span class="mr-2 inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1" :class="BADGES[row.status]">{{ row.status }}</span>
                    {{ row.description }}
                    <span v-if="row.old_description" class="text-gray-600">(prima: {{ row.old_description }})</span>
                    <span v-if="row.changed.length" class="block text-xs text-gray-600">Cambia: {{ row.changed.join(', ').toLowerCase() }}</span>
                </span>
                <span class="whitespace-nowrap text-gray-700">
                    {{ formatEuro(row.before) }} → {{ formatEuro(row.after) }} <strong>{{ formatDelta(row.delta) }}</strong>
                </span>
            </li>
        </ul>
    </div>
</template>
