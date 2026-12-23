<script setup>
import SecondaryButton from '@/Components/SecondaryButton.vue';

// Bandi già in catalogo che sembrano quello che si sta creando: decide chi legge.
defineProps({
    duplicates: { type: Array, required: true },
    // Dove si sta creando una pratica, il bando trovato si può usare subito.
    selectable: { type: Boolean, default: false },
});

defineEmits(['confirm', 'pick']);
</script>

<template>
    <div class="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="alert">
        <p class="font-semibold">Forse questo bando è già nel catalogo</p>
        <ul class="space-y-2">
            <li v-for="d in duplicates" :key="d.id" class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <a :href="route('grant-programs.show', d.id)" target="_blank" class="font-medium underline">{{ d.name }}</a>
                <span class="text-xs">{{ [d.edition, d.territory, d.reason].filter(Boolean).join(' · ') }}</span>
                <button v-if="selectable" type="button" class="text-xs font-semibold underline" @click="$emit('pick', d)">
                    Usa questo
                </button>
            </li>
        </ul>
        <p class="text-xs">Se è un'altra edizione o un'altra linea, puoi crearlo lo stesso.</p>
        <SecondaryButton type="button" @click="$emit('confirm')">È un bando diverso, crealo</SecondaryButton>
    </div>
</template>
