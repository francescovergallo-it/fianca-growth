<script setup>
// L'anteprima di una modifica ai documenti del bando: chi cambia, chi resta
// fuori e perché, e se avvisare i clienti. Finché non si conferma non è salvato niente.
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    preview: { type: Object, default: null },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['confirm', 'close']);

const notice = ref('none');
// Alla chiusura il testo resta finché la finestra non è sparita.
const shown = ref(props.preview);
watch(
    () => props.preview,
    (now, before) => {
        if (now) shown.value = now;
        if (now && !before) notice.value = 'none';
    },
    { immediate: true },
);

const changing = computed(() => (shown.value?.applications ?? []).filter((item) => item.changes.length));
const unchanged = computed(() => (shown.value?.applications ?? []).filter((item) => !item.changes.length));

const NOTICES = [
    ['none', 'Nessun avviso', 'Il promemoria automatico sui documenti obbligatori mancanti resta attivo.'],
    ['platform', 'Solo in piattaforma', 'Un messaggio solo per cliente, con tutte le novità.'],
    ['platform_email', 'In piattaforma e per email', 'Lo stesso messaggio entra anche nel riepilogo email del prossimo mattino lavorativo.'],
];
</script>

<template>
    <Modal :show="preview !== null" max-width="2xl" @close="$emit('close')">
        <div class="max-h-[85vh] overflow-y-auto p-6" aria-labelledby="titolo-anteprima" role="document">
            <h2 id="titolo-anteprima" class="text-lg font-semibold text-gray-900">
                {{
                    changing.length === 0
                        ? 'Nessuna pratica cambia'
                        : changing.length === 1
                          ? 'Questa modifica cambia 1 pratica'
                          : `Questa modifica cambia ${changing.length} pratiche`
                }}
            </h2>
            <p class="mt-1 text-sm text-gray-600">Non è ancora stato salvato niente.</p>
            <p v-if="shown?.stale" class="mt-3 rounded-md bg-amber-50 p-3 text-sm text-amber-900" role="alert">
                Nel frattempo i dati sono cambiati: questa è l'anteprima aggiornata.
            </p>

            <section v-if="changing.length" class="mt-4">
                <h3 class="text-sm font-semibold text-gray-800">Pratiche che cambiano</h3>
                <ul class="mt-1 divide-y divide-gray-100 text-sm">
                    <li v-for="item in changing" :key="item.id" class="py-2">
                        <p class="font-medium text-gray-900">{{ item.client }} <span class="font-normal text-gray-600">{{ item.code }}</span></p>
                        <ul class="mt-0.5 space-y-0.5 text-gray-700">
                            <li v-for="line in item.changes" :key="line">{{ line }}</li>
                            <li v-for="line in item.skipped" :key="line" class="text-gray-600">Resta com'è. {{ line }}</li>
                        </ul>
                    </li>
                </ul>
            </section>

            <section v-if="unchanged.length" class="mt-4">
                <h3 class="text-sm font-semibold text-gray-800">Pratiche che restano come sono</h3>
                <ul class="mt-1 divide-y divide-gray-100 text-sm">
                    <li v-for="item in unchanged" :key="item.id" class="py-2">
                        <p class="font-medium text-gray-900">{{ item.client }} <span class="font-normal text-gray-600">{{ item.code }}</span></p>
                        <p v-for="line in item.skipped" :key="line" class="mt-0.5 text-gray-600">{{ line }}</p>
                    </li>
                </ul>
            </section>

            <fieldset v-if="changing.length" class="mt-4 space-y-2 text-sm">
                <legend class="font-semibold text-gray-800">Vuoi avvisare i clienti?</legend>
                <label v-for="[value, label, help] in NOTICES" :key="value" class="flex items-start gap-2">
                    <input v-model="notice" type="radio" name="documents_notice" :value="value" class="mt-1 border-gray-300 text-growth-700" />
                    <span>
                        <span class="text-gray-900">{{ label }}</span>
                        <span class="block text-xs text-gray-600">{{ help }}</span>
                    </span>
                </label>
            </fieldset>

            <div class="mt-6 flex flex-wrap justify-end gap-3">
                <SecondaryButton type="button" @click="$emit('close')">Annulla</SecondaryButton>
                <PrimaryButton
                    type="button"
                    :disabled="busy"
                    @click="emit('confirm', { documents_token: shown.token, documents_notice: notice })"
                >
                    Conferma e salva
                </PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
