<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    variant: {
        type: String,
        default: 'icon',
    },
});

// I percorsi dei file restano quelli attuali: il brand kit FIANCA non è
// ancora disponibile, quindi si continua a usare il logo dello studio.
// Quando arriverà basterà sostituire i due file, senza toccare il codice.
const source = computed(() =>
    props.variant === 'horizontal'
        ? '/storage/pan4a/branding/logos/logo_pan_small.png'
        : '/storage/pan4a/branding/logos/logo_pan.png',
);

const page = usePage();
const label = computed(
    () => page.props.ownerCompany?.display_name || page.props.product?.name || '',
);
</script>

<template>
    <img :src="source" :alt="label" v-bind="$attrs" >
</template>
