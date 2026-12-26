<script setup>
// I nomi accanto ai codici: da soli i numeri non dicono niente a chi controlla.
defineProps({ codes: { type: Array, required: true }, summary: { type: String, default: 'Vedi i nomi dei codici' } });
</script>

<template>
    <details v-if="codes.length" class="mt-1 text-sm">
        <summary class="cursor-pointer font-medium text-indigo-600">{{ summary }}</summary>
        <ul class="mt-1 space-y-0.5 text-gray-700">
            <li v-for="c in codes" :key="c.code"><span class="font-medium">{{ c.code }}</span> {{ c.title ?? 'non è fra i codici Istat' }}</li>
        </ul>
    </details>
</template>
