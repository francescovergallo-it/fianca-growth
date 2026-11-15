<script setup>
import { computed } from 'vue';

const props = defineProps({
    variant: {
        type: String,
        default: 'icon',
    },
});

const source = computed(() => {
    return props.variant === 'horizontal'
        ? '/storage/pan4a/branding/logos/logo_pan_small.png'
        : '/storage/pan4a/branding/logos/logo_pan.png';
});
</script>

<template>
    <img
        :src="source"
        alt="PAN 4A"
        v-bind="$attrs"
    >
</template>
