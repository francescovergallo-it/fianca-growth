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
 * Il marchio FIANCA (public/brand/logo): il logo orizzontale per la pagina
 * di accesso, il solo segno per le barre di navigazione.
 *
 * Dal 29/11/2026 la piattaforma si chiama FIANCA Growth e usa il brand
 * della collana. Lo studio P.A.N. resta come partner, nell'intestazione e nel
 * piede (FiancaHeader, FiancaFooter): non è più il logo del programma.
 * Gli SVG sono l'originale; i PNG servono solo dove l'SVG non entra.
 */
const source = computed(() =>
    props.variant === 'horizontal'
        ? '/brand/logo/fianca-logo-orizzontale.svg'
        : '/brand/logo/fianca-mark.svg',
);

const page = usePage();
const label = computed(() => page.props.product?.name || 'FIANCA Growth');

// Se l'immagine non si carica, il nome del prodotto al posto dell'icona rotta.
const broken = ref(false);
</script>

<template>
    <img v-if="!broken" :src="source" :alt="label" v-bind="$attrs" @error="broken = true" >
    <span v-else class="font-display text-lg font-extrabold uppercase text-fianca-blu">{{ label }}</span>
</template>
