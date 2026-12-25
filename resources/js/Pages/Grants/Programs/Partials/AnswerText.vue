<script setup>
// La risposta è testo, mai HTML: qui si riconoscono solo gli elenchi.
import { answerBlocks } from '@/utils/answerBlocks';
import { computed } from 'vue';

const props = defineProps({ text: { type: String, default: '' } });
const blocks = computed(() => answerBlocks(props.text));
</script>

<template>
    <div class="space-y-2 break-words text-sm leading-relaxed text-gray-800">
        <template v-for="(block, index) in blocks" :key="index">
            <ul v-if="block.items" class="list-disc space-y-1 pl-5">
                <li v-for="(item, key) in block.items" :key="key">{{ item }}</li>
            </ul>
            <p v-else class="whitespace-pre-line">{{ block.text }}</p>
        </template>
    </div>
</template>
