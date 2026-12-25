<script setup>
defineProps({ programId: { type: Number, required: true }, citations: { type: Array, required: true } });
</script>

<template>
    <ul class="mt-2 space-y-3 text-sm">
        <li v-for="(citation, index) in citations" :key="index" class="text-gray-700">
            <span class="font-medium">[{{ citation.number }}]</span>
            {{ ' ' }}
            <span v-if="citation.gone" class="font-medium">{{ citation.document }}, pagina {{ citation.page }} (documento sostituito o tolto)</span>
            <a
                v-else
                :href="`${route(citation.kind === 'studio' ? 'grant-programs.space.file' : 'grant-programs.documents.show', [programId, citation.document_id])}#page=${citation.page}`"
                target="_blank"
                rel="noopener"
                class="font-medium text-growth-700 underline"
            >{{ citation.document }}, pagina {{ citation.page }}</a>
            <span v-if="citation.kind === 'studio'"> · documento dello studio</span>
            <span class="mt-0.5 block break-words text-gray-600">«{{ citation.passage }}»</span>
            <span v-if="!citation.verified" class="mt-0.5 block font-medium text-amber-900">Passaggio non ritrovato nel documento: controllalo.</span>
        </li>
    </ul>
</template>
