<script setup>
// A che punto è la lettura dei documenti, sulla pagina del bando.
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ReadingProgress from './ReadingProgress.vue';
import { useReadingRefresh } from './useReadingRefresh';

const props = defineProps({
    programId: { type: Number, required: true },
    reading: { type: Object, default: null },
    canUpdate: { type: Boolean, default: false },
    /** Che cosa resta da fare (`utils/readingAction`): decide il pulsante. */
    action: { type: Object, default: null },
});

useReadingRefresh(() => props.reading?.running, ['reading']);

const text = computed(() => {
    const r = props.reading;

    if (!r && props.action?.kind === 'upload') {
        return 'Il bando non ha né il link ufficiale né documenti: carica l\'avviso e Growth ti propone i dati.';
    }
    if (!r) {
        return 'Growth può scaricare l\'avviso e proporti i dati, con la pagina da cui vengono.';
    }
    if (r.status === 'errore') {
        return r.error;
    }
    if (r.running) {
        return 'Puoi continuare a lavorare: la pagina si aggiorna da sola.';
    }

    return r.pending === 0
        ? 'I dati letti dai documenti sono stati tutti controllati.'
        : r.pending === 1
          ? 'Un dato aspetta la tua conferma. Finché non confermi, sul bando non cambia niente.'
          : `${r.pending} dati aspettano la tua conferma. Finché non confermi, sul bando non cambia niente.`;
});

const tone = computed(() =>
    props.reading?.status === 'errore' && !props.reading.approve_up_to
        ? 'border-rose-200 bg-rose-50 text-rose-900'
        : props.action
          ? 'border-amber-300 bg-amber-50 text-amber-900'
          : 'border-indigo-200 bg-indigo-50 text-indigo-900',
);

// Il blocco vero contro due letture insieme è sul server; qui si evita il doppio clic.
const sending = ref(false);
const start = () => {
    if (sending.value) {
        return;
    }
    sending.value = true;
    router.post(route('grant-programs.reading.start', props.programId), {}, { preserveScroll: true, onFinish: () => (sending.value = false) });
};

const button =
    'pulse inline-flex items-center rounded-md bg-amber-700 px-5 py-2.5 text-base font-semibold text-white hover:bg-amber-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-fianca-blu focus-visible:ring-offset-2 disabled:opacity-60';
</script>

<template>
    <div v-if="reading || canUpdate" class="rounded-lg border p-4 text-sm" :class="tone" role="status">
        <h3 class="font-semibold">Dati dai documenti ufficiali<template v-if="reading">: {{ reading.label.toLowerCase() }}</template></h3>
        <p class="mt-1">{{ text }}</p>
        <ReadingProgress v-if="reading?.running" :since="reading.step_at" />
        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
            <button v-if="action?.kind === 'start'" type="button" :class="button" :disabled="sending" @click="start">
                {{ sending ? 'Avvio la lettura…' : action.label }}
            </button>
            <Link v-else-if="action" :href="route('grant-programs.reading', programId)" :class="button">{{ action.label }}</Link>
            <Link v-if="!action || action.kind === 'start'" :href="route('grant-programs.reading', programId)" class="inline-flex items-center rounded-md border border-fianca-blu bg-white px-4 py-2 font-semibold text-fianca-blu hover:bg-[#EEF0F4] focus:outline-none focus-visible:ring-2 focus-visible:ring-fianca-ottone focus-visible:ring-offset-2">
                Apri documenti e dati letti
            </Link>
        </div>
        <p v-if="action?.kind === 'start'" class="mt-2">La lettura consuma credito AI.</p>
    </div>
</template>

<style scoped>
/* Tre battiti morbidi all'apertura (meno di 5 secondi), poi fermo. */
.pulse {
    animation: pulse-ring 1.4s ease-out 3;
}

@keyframes pulse-ring {
    0% {
        box-shadow: 0 0 0 0 rgba(138, 109, 47, 0.65);
    }
    70%,
    100% {
        box-shadow: 0 0 0 14px rgba(138, 109, 47, 0);
    }
}

@media (prefers-reduced-motion: reduce) {
    .pulse {
        animation: none;
    }
}
</style>
