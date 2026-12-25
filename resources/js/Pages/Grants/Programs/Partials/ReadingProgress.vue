<script setup>
// La lettura è in corso: qualcosa si muove e il tempo scorre. Il tempo serve
// anche da solo, a chi ha le animazioni spente nel sistema.
import { elapsed } from '@/utils/elapsed';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    /** Quando è cominciato il passo che si sta facendo. */
    since: { type: String, default: null },
});

const now = ref(Date.now());
let timer;

onMounted(() => (timer = setInterval(() => (now.value = Date.now()), 1000)));
onBeforeUnmount(() => clearInterval(timer));

const time = computed(() => elapsed(props.since, now.value));
</script>

<template>
    <!-- Fuori dagli annunci: un lettore di schermo ripeterebbe i secondi. -->
    <div class="mt-3 max-w-md" aria-hidden="true">
        <div class="flex items-center gap-2 text-sm font-medium text-fianca-blu">
            <span class="spinner h-5 w-5 shrink-0 rounded-full border-2 border-fianca-blu/25 border-t-fianca-blu"></span>
            <span class="tabular-nums">Al lavoro{{ time ? ` da ${time}` : '' }}</span>
        </div>
        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-fianca-blu/15">
            <div class="bar h-full w-1/3 rounded-full bg-fianca-blu"></div>
        </div>
    </div>
</template>

<style scoped>
.spinner {
    animation: turn 1s linear infinite;
}

.bar {
    animation: slide 1.8s ease-in-out infinite;
}

@keyframes turn {
    to {
        transform: rotate(360deg);
    }
}

@keyframes slide {
    from {
        transform: translateX(-100%);
    }
    to {
        transform: translateX(300%);
    }
}

@media (prefers-reduced-motion: reduce) {
    .spinner,
    .bar {
        animation: none;
    }
}
</style>
