<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    variant: {
        type: String,
        default: 'icon',
    },
});

/*
 * Il logo dello studio P.A.N. (People AI Needs), da `public/assets/branding/`:
 * completo per la pagina di accesso, il solo simbolo per le intestazioni.
 *
 * Fino al 27/11/2026 il componente puntava a due PNG in `storage/…` che in
 * questa installazione non esistono: la pagina di accesso mostrava l'icona
 * dell'immagine rotta. I file in `public/assets` sono serviti direttamente,
 * senza dipendere dal collegamento `storage:link`. Quando arriverà il brand
 * kit FIANCA basterà sostituire questi due file.
 */
const source = computed(() =>
    props.variant === 'horizontal'
        ? '/assets/branding/logo-pan.png'
        : '/assets/branding/logo-pan-icon.png',
);

const page = usePage();
const label = computed(
    () => page.props.ownerCompany?.display_name || page.props.product?.name || '',
);

// Se l'immagine non si carica, il nome dello studio al posto dell'icona rotta.
const broken = ref(false);
</script>

<template>
    <img v-if="!broken" :src="source" :alt="label" v-bind="$attrs" @error="broken = true" >
    <span v-else class="text-lg font-semibold text-gray-800">{{ label }}</span>
</template>
