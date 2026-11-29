<script setup>
/*
 * L'intestazione della collana FIANCA (kit brand §3): identica in tutti i
 * programmi, cambia solo il colore fascicolo e il descrittore.
 *
 *   [logo GST]       F I A N C A  G R O W T H       [logo P.A.N.]
 *               PIATTAFORMA PROGETTI E FINANZA AGEVOLATA
 *
 * Bordo superiore 3px nel colore fascicolo di Growth (#2D5674): è la
 * linguetta che rende il programma riconoscibile a colpo d'occhio. Su
 * schermo stretto i due loghi si nascondono: sono attribuzione, non
 * navigazione.
 */
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage();
const partner = computed(() => page.props.partner ?? {});

defineProps({
    compact: { type: Boolean, default: false },
});
</script>

<template>
    <div class="border-b border-fianca-bordo border-t-[3px] border-t-growth-700 bg-white">
        <div
            class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 sm:px-6 lg:px-8"
            :class="compact ? 'py-2' : 'py-3'"
        >
            <img
                src="/brand/partner/logo-gst.png"
                alt="Growth Solution Technology"
                class="hidden w-auto object-contain sm:block"
                :class="compact ? 'h-8' : 'h-11'"
            >

            <div class="flex-1 text-center leading-none">
                <div
                    class="font-display font-extrabold uppercase text-fianca-blu"
                    :class="compact ? 'text-xl' : 'text-[26px]'"
                    style="letter-spacing: 0.04em"
                >
                    FIANCA <span class="text-growth-700">Growth</span>
                </div>
                <div
                    class="mt-1 font-mono text-[11px] font-medium uppercase text-fianca-ardesia"
                    style="letter-spacing: 0.18em"
                >
                    Piattaforma progetti e finanza agevolata
                </div>
            </div>

            <img
                v-if="partner.logo"
                :src="partner.logo"
                :alt="partner.name"
                class="hidden w-auto object-contain sm:block"
                :class="compact ? 'h-8' : 'h-11'"
            >
        </div>
    </div>
</template>
