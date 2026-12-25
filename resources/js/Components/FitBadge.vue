<script setup>
// L'esito del confronto fra azienda e bando: sempre scritto, mai solo un colore.
const props = defineProps({ outcome: { type: String, required: true }, label: { type: String, required: true } });

const classes = {
    compatibile: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    da_verificare: 'bg-amber-50 text-amber-900 ring-amber-200',
    non_compatibile: 'bg-gray-100 text-gray-700 ring-gray-300',
};
</script>

<template>
    <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ring-1" :class="classes[props.outcome]">{{ label }}</span>
</template>
