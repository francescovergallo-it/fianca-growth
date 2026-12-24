<script setup>
// A che punto è la lettura dei documenti, sulla pagina del bando.
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useReadingRefresh } from './useReadingRefresh';

const props = defineProps({
    programId: { type: Number, required: true },
    reading: { type: Object, default: null },
    canUpdate: { type: Boolean, default: false },
});

useReadingRefresh(() => props.reading?.running, ['reading']);

const text = computed(() => {
    const r = props.reading;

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
    props.reading?.status === 'errore' ? 'border-rose-200 bg-rose-50 text-rose-900' : 'border-indigo-200 bg-indigo-50 text-indigo-900',
);
</script>

<template>
    <div v-if="reading || canUpdate" class="rounded-lg border p-4 text-sm" :class="tone" role="status">
        <h3 class="font-semibold">Dati dai documenti ufficiali<template v-if="reading">: {{ reading.label.toLowerCase() }}</template></h3>
        <p class="mt-1">{{ text }}</p>
        <Link :href="route('grant-programs.reading', programId)" class="mt-2 inline-block font-semibold underline">
            {{ reading?.pending ? 'Controlla e conferma' : 'Apri documenti e dati letti' }}
        </Link>
    </div>
</template>
