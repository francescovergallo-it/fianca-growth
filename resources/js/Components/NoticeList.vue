<script setup>
import { formatEuro } from '@/utils/money';

/** Avvisi su limiti, date e codici: limite, valore attuale, differenza. */
defineProps({ notices: { type: Array, required: true } });
</script>

<template>
    <ul class="space-y-3">
        <li v-for="notice in notices" :key="notice.key" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
            <p class="font-semibold">{{ notice.title }}</p>
            <dl v-if="notice.limit !== null" class="mt-2 grid grid-cols-3 gap-3">
                <div><dt class="text-xs">Limite</dt><dd class="font-medium">{{ formatEuro(notice.limit) }}</dd></div>
                <div><dt class="text-xs">Si arriva a</dt><dd class="font-medium">{{ formatEuro(notice.value) }}</dd></div>
                <div><dt class="text-xs">In più</dt><dd class="font-semibold text-rose-800">{{ formatEuro(notice.difference) }}</dd></div>
            </dl>
            <p v-else class="mt-1">{{ notice.text }}</p>
        </li>
    </ul>
</template>
