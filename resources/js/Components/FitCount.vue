<script setup>
import { Link } from '@inertiajs/vue3';

// «15 aziende su 50 potrebbero partecipare», con dentro quante sono sicure.
defineProps({ fit: { type: Object, default: null }, href: { type: String, required: true } });
</script>

<template>
    <span v-if="!fit" class="text-gray-600">Requisiti non ancora letti: chiedi la scheda per il confronto con le aziende.</span>
    <span v-else-if="!fit.total" class="text-gray-600">Nessuna azienda da confrontare.</span>
    <span v-else class="text-gray-700">
        <Link :href="href" class="font-semibold text-growth-700 underline">
            {{ fit.possible }} {{ fit.possible === 1 ? 'azienda' : 'aziende' }} su {{ fit.total }}
            {{ fit.possible === 1 ? 'potrebbe' : 'potrebbero' }} partecipare
        </Link>
        <template v-if="fit.possible"> ({{ fit.compatible }} {{ fit.compatible === 1 ? 'compatibile' : 'compatibili' }}, {{ fit.to_verify }} da verificare)</template>
    </span>
</template>
