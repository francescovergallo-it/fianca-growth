<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    programId: { type: Number, required: true },
    current: { type: String, required: true },
});

const tabs = { 'grant-programs.space': 'Domande', 'grant-programs.drafts': 'Documenti di progetto' };
</script>

<template>
    <nav aria-label="Sezioni dello Spazio AI" class="mt-4 flex gap-1 border-b border-gray-200">
        <Link
            v-for="(label, name) in tabs"
            :key="name"
            :href="route(name, programId)"
            :aria-current="name === current ? 'page' : undefined"
            class="-mb-px border-b-2 px-3 py-2 text-sm font-medium"
            :class="name === current ? 'border-growth-700 text-growth-700' : 'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900'"
        >{{ label }}</Link>
    </nav>
</template>
