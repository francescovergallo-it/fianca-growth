<script setup>
// Gli addetti non tornano con la dimensione: si dice, e la cambia una persona.
import { Link } from '@inertiajs/vue3';

defineProps({
    doubt: { type: Object, required: true },
    canFix: { type: Boolean, default: false },
});
</script>

<template>
    <div role="status" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300">
        <p class="font-semibold">{{ doubt.text }}</p>
        <p class="mt-1">{{ doubt.note }}</p>
        <Link
            v-if="canFix"
            :href="doubt.url"
            class="mt-3 inline-flex rounded-md bg-growth-700 px-3 py-2 text-sm font-medium text-white hover:bg-growth-800"
        >{{ doubt.action }}</Link>
    </div>
</template>
