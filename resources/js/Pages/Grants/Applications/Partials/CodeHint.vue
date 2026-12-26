<script setup>
// La frase del bando che parla di un codice: informa, non sceglie al posto di nessuno.
defineProps({
    label: { type: String, required: true },
    hint: { type: Object, required: true },
});
</script>

<template>
    <div class="rounded-md bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
        <span class="font-semibold">{{ label }}.</span>
        Nei documenti del bando: «{{ hint.passage }}»
        <a :href="hint.url" target="_blank" rel="noopener" class="font-medium underline"
            >{{ hint.document }}, pagina {{ hint.page }}</a
        >.
    </div>
</template>
