<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { formatEuro } from '@/utils/money';
import { ref } from 'vue';

defineProps({
    overview: { type: Object, required: true },
    available: { type: Number, default: null },
});
defineEmits(['open']);

const all = ref(false);
</script>

<template>
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="rounded-lg bg-white p-6 shadow-sm">
            <h3 class="text-sm font-medium text-gray-600">A che punto siamo</h3>
            <p class="mt-2 text-base font-medium text-gray-900">{{ overview.state }}</p>
        </section>

        <section class="rounded-lg bg-white p-6 shadow-sm">
            <h3 class="text-sm font-medium text-gray-600">Quanto si può ancora impegnare</h3>
            <p v-if="available === null" class="mt-2 text-base text-gray-700">Si saprà quando c'è il piano.</p>
            <p v-else class="mt-1 text-3xl font-semibold" :class="available < 0 ? 'text-rose-700' : 'text-gray-900'">{{ formatEuro(available) }}</p>
            <p v-if="available !== null && available < 0" class="text-sm text-rose-700">Si è andati oltre il previsto.</p>
        </section>

        <section class="rounded-lg bg-white p-6 shadow-sm">
            <h3 class="text-sm font-medium text-gray-600">Problemi</h3>
            <p v-if="!overview.problems.length" class="mt-2 text-base font-medium text-emerald-800">Nessun problema.</p>
            <template v-else>
                <ul class="mt-2 space-y-2 text-sm">
                    <li v-for="(problem, index) in all ? overview.problems : overview.problems.slice(0, 3)" :key="index" class="flex items-start justify-between gap-3">
                        <span class="text-gray-900">{{ problem.text }}</span>
                        <button type="button" class="whitespace-nowrap text-indigo-700 underline" @click="$emit('open', problem.view)">Vedi</button>
                    </li>
                </ul>
                <button v-if="overview.problems.length > 3" type="button" class="mt-3 text-sm text-indigo-700 underline" @click="all = !all">
                    {{ all ? 'Mostra meno' : `Mostra tutti (${overview.problems.length})` }}
                </button>
            </template>
        </section>

        <section class="rounded-lg bg-white p-6 shadow-sm">
            <h3 class="text-sm font-medium text-gray-600">Che cosa fare adesso</h3>
            <p class="mt-2 text-base font-medium text-gray-900">{{ overview.next.text }}</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <PrimaryButton type="button" @click="$emit('open', overview.next.view)">{{ overview.next.label }}</PrimaryButton>
                <SecondaryButton type="button" @click="$emit('open', 'simula')">Simula un acquisto</SecondaryButton>
            </div>
        </section>
    </div>
</template>
