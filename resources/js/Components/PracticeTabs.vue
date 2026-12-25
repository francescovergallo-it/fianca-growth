<script setup>
import { PRACTICE_SECTIONS } from '@/utils/practice';
import { Link } from '@inertiajs/vue3';

defineProps({
    applicationId: { type: Number, required: true },
    /** Nome della rotta della sezione aperta. */
    current: { type: String, required: true },
});
</script>

<template>
    <nav aria-label="Sezioni della pratica" class="mt-4 flex gap-1 overflow-x-auto overflow-y-hidden border-b border-gray-200">
        <Link
            v-for="(label, name) in PRACTICE_SECTIONS"
            :key="name"
            :href="route(name, applicationId)"
            :aria-current="name === current ? 'page' : undefined"
            class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium"
            :class="name === current ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900'"
        >
            {{ label }}
        </Link>
    </nav>
</template>
