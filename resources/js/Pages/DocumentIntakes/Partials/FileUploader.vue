<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { droppedFiles } from '@/utils/droppedFiles';
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';

const props = defineProps({
    intakeId: { type: Number, default: null },
    destination: { type: Object, default: () => ({}) },
    limits: { type: Object, required: true },
    /** Caricare è l'azione principale della pagina. */
    primary: { type: Boolean, default: false },
});

const files = ref(null);
const folder = ref(null);
const total = ref(0);
const sent = ref(0);
const skipped = ref([]);
const failure = ref('');
const sending = ref(false);
const dragging = ref(false);

const accept = computed(() => props.limits.extensions.map((extension) => `.${extension}`).join(','));

const reasonToSkip = (file) => {
    const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
    if (!props.limits.extensions.includes(extension)) return 'formato non ammesso';
    if (file.size > props.limits.max_mb * 1024 * 1024) return `supera i ${props.limits.max_mb} MB`;
    return file.size === 0 ? 'è vuoto' : null;
};

const keepPage = (event) => event.preventDefault();
onBeforeUnmount(() => window.removeEventListener('beforeunload', keepPage));

/** Un file per volta: se si ferma, ricaricando gli stessi quelli già arrivati non si raddoppiano. */
const send = async (all) => {
    const chosen = all.filter(({ file }) => !file.name.startsWith('.') && !file.name.startsWith('~$'));
    const good = chosen.filter(({ file }) => !reasonToSkip(file));
    skipped.value = chosen.filter(({ file }) => reasonToSkip(file)).map(({ file }) => `${file.name}: ${reasonToSkip(file)}`);
    failure.value = '';
    if (!good.length) {
        failure.value = 'Nessuno di questi file si può caricare.';
        return;
    }

    total.value = good.length;
    sent.value = 0;
    sending.value = true;
    window.addEventListener('beforeunload', keepPage);
    let id = props.intakeId;

    try {
        id ??= (await window.axios.post(route('document-intakes.store'), props.destination)).data.id;

        for (const { file, folder } of good) {
            const form = new FormData();
            form.append('file', file);
            form.append('folder', folder);
            try {
                await window.axios.post(route('document-intakes.upload', id), form);
            } catch (error) {
                if (error.response?.status !== 422) throw error;
                skipped.value.push(`${file.name}: ${error.response.data?.errors?.file?.[0] ?? 'non accettato'}`);
            }
            sent.value += 1;
        }
    } catch {
        failure.value = `Il caricamento si è fermato dopo ${sent.value} file su ${total.value}. Scegli di nuovo gli stessi file: quelli già arrivati non si raddoppiano.`;
    }

    window.removeEventListener('beforeunload', keepPage);
    sending.value = false;
    if (id !== null && sent.value > 0) {
        router.post(route('document-intakes.start', id), {}, { preserveState: props.intakeId !== null, preserveScroll: true });
    }
};

const pick = (event) => {
    const all = [...event.target.files].map((file) => ({ file, folder: (file.webkitRelativePath || '').split('/').slice(0, -1).join('/') }));
    event.target.value = '';
    if (all.length) send(all);
};

const drop = async (event) => {
    dragging.value = false;
    if (sending.value || !event.dataTransfer.types.includes('Files')) return;

    try {
        await send(await droppedFiles(event.dataTransfer));
    } catch {
        failure.value = 'Non riesco a leggere quello che hai trascinato: usa «Scegli una cartella».';
    }
};
</script>

<template>
    <div
        :class="primary && ['rounded-lg border-2 border-dashed p-5', dragging ? 'border-fianca-blu bg-[#EEF0F4]' : 'border-gray-300']"
        @dragover.prevent="dragging = true"
        @dragleave="dragging = false"
        @drop.prevent="drop"
    >
        <div class="flex flex-wrap gap-2">
            <component :is="primary ? PrimaryButton : SecondaryButton" type="button" class="disabled:opacity-50" :disabled="sending" @click="files.click()">
                Scegli i file
            </component>
            <SecondaryButton :disabled="sending" @click="folder.click()">Scegli una cartella</SecondaryButton>
        </div>
        <p v-if="primary" class="mt-3 text-sm text-gray-700">
            <span class="hidden sm:inline">Puoi anche trascinare qui file e cartelle. </span>PDF, fatture elettroniche, foto, Word ed Excel, fino a
            {{ limits.max_mb }} MB l'uno.
        </p>
        <input ref="files" type="file" multiple :accept="accept" class="hidden" aria-label="File da caricare" @change="pick" />
        <input ref="folder" type="file" webkitdirectory class="hidden" aria-label="Cartella da caricare" @change="pick" />

        <div v-if="sending" class="mt-3" role="status">
            <progress :value="sent" :max="total" class="h-2 w-full" aria-label="Caricamento" />
            <p class="text-sm text-gray-700">{{ sent }} di {{ total }} caricati. Non chiudere la pagina.</p>
        </div>
        <p v-if="failure" class="mt-3 text-sm text-red-700" role="alert">{{ failure }}</p>
        <details v-if="skipped.length" class="mt-2 text-sm text-gray-700">
            <summary class="cursor-pointer">{{ skipped.length }} file non caricati</summary>
            <ul class="mt-1 max-h-40 list-disc overflow-y-auto break-words pl-5"><li v-for="line in skipped" :key="line">{{ line }}</li></ul>
        </details>
    </div>
</template>
