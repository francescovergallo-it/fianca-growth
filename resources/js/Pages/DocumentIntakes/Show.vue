<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FileRow from '@/Pages/DocumentIntakes/Partials/FileRow.vue';
import FileUploader from '@/Pages/DocumentIntakes/Partials/FileUploader.vue';
import { useReadingRefresh } from '@/Pages/Grants/Programs/Partials/useReadingRefresh';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    intake: { type: Object, required: true },
    tab: { type: String, required: true },
    files: { type: Object, required: true },
    ai: { type: Object, required: true },
    clients: { type: Array, required: true },
    types: { type: Array, required: true },
    upload: { type: Object, required: true },
    drive: { type: Boolean, default: false },
});

const TABS = { da_riconoscere: 'Da riconoscere', pronti: 'Da confermare', non_letti: 'Non letti', fatti: 'Fatti' };

const flash = computed(() => usePage().props.flash ?? {});
const counts = computed(() => props.intake.counts);
const isOpenTab = computed(() => ['da_riconoscere', 'pronti'].includes(props.tab));

const selected = ref([]);
const ids = computed(() => props.files.data.map((file) => file.id));
watch(ids, (now) => (selected.value = selected.value.filter((id) => now.includes(id))));
const toggle = (id) => (selected.value = selected.value.includes(id) ? selected.value.filter((item) => item !== id) : [...selected.value, id]);

// «Tutti» lascia fuori i doppioni: quelli si decidono guardandoli.
const choosable = computed(() => props.files.data.filter((file) => !file.flags.includes('doppione')).map((file) => file.id));
const allChosen = computed(() => choosable.value.length > 0 && choosable.value.every((id) => selected.value.includes(id)));
const toggleAll = () => (selected.value = allChosen.value ? [] : [...choosable.value]);

const busy = ref(false);
const post = (name, data = {}, done = () => {}) => {
    busy.value = true;
    router.post(route(`document-intakes.${name}`, props.intake.id), data, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: done,
        onFinish: () => (busy.value = false),
    });
};
const onSelected = (name, data = {}) => post(name, { ids: selected.value, ...data }, () => (selected.value = []));

const fileCount = (count) => (count === 1 ? 'un file' : `${count} file`);

const discarding = ref(false);
const reading = ref(false);
const deleting = ref(false);
const remove = () => {
    deleting.value = false;
    busy.value = true;
    router.delete(route('document-intakes.destroy', props.intake.id), { onFinish: () => (busy.value = false) });
};
const waiting = computed(() => counts.value.da_riconoscere + counts.value.pronti);
const toRead = computed(() => Math.min(props.ai.readings, props.ai.max));
const leftOut = computed(() =>
    [
        props.ai.no_client && `${fileCount(props.ai.no_client)} senza azienda, scegli prima quella`,
        props.ai.no_consent && `${fileCount(props.ai.no_consent)} di aziende che non hanno autorizzato l'AI`,
        props.ai.reserved && `${fileCount(props.ai.reserved)} forse ${props.ai.reserved === 1 ? 'riservato' : 'riservati'} (identità, centrale rischi, estratti conto)`,
    ].filter(Boolean),
);

useReadingRefresh(() => props.intake.running || props.ai.running > 0, ['intake', 'files', 'ai']);
</script>

<template>
    <Head title="Documenti da riconoscere" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="break-words text-xl font-semibold leading-tight text-gray-800">{{ intake.label }}</h2>
                    <p class="mt-1 text-sm text-gray-600">
                        <template v-if="intake.application">
                            Per la pratica
                            <Link :href="route('grant-applications.show', intake.application.id)" class="text-indigo-700 hover:underline">{{ intake.application.code || `#${intake.application.id}` }}</Link>
                            di
                        </template>
                        {{ intake.client_name }}
                        <a v-if="intake.folder_url" :href="intake.folder_url" target="_blank" rel="noopener" class="text-indigo-700 hover:underline">Apri la cartella sul Drive</a>
                    </p>
                </div>
                <Link v-if="intake.application" :href="route('grant-applications.dossier.index', { grantApplication: intake.application.id, scheda: 'import' })">
                    <SecondaryButton>Torna alla pratica</SecondaryButton>
                </Link>
                <Link v-else :href="route('document-intakes.index')"><SecondaryButton>Tutti i gruppi di file</SecondaryButton></Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <p v-if="flash.success" class="break-words rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">{{ flash.success }}</p>
                <p v-if="flash.error" class="break-words rounded-md bg-red-50 px-4 py-3 text-sm text-red-900" role="alert">{{ flash.error }}</p>

                <p v-if="intake.running" class="rounded-md bg-white px-4 py-3 text-sm text-gray-800 shadow-sm" role="status">
                    Sto leggendo i file<template v-if="counts.in_coda">: ne mancano {{ counts.in_coda }}</template>. Puoi chiudere la pagina, il lavoro continua.
                </p>
                <div v-else-if="intake.can_resume" class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p>
                        {{ intake.error || 'Il lavoro si è fermato prima di finire.' }}
                        <template v-if="counts.in_coda + counts.da_riprendere"> Restano {{ fileCount(counts.in_coda + counts.da_riprendere) }}.</template>
                    </p>
                    <PrimaryButton type="button" :disabled="busy" @click="post('start')">Riprendi</PrimaryButton>
                </div>
                <p v-else-if="intake.error" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">{{ intake.error }}</p>
                <details v-if="intake.problems.length" class="rounded-md bg-white px-4 py-3 text-sm text-gray-800 shadow-sm">
                    <summary class="cursor-pointer">{{ intake.problems.length === 1 ? 'Una cartella non letta' : `${intake.problems.length} cartelle non lette` }}</summary>
                    <ul class="mt-2 list-disc break-words pl-5"><li v-for="line in intake.problems" :key="line">{{ line }}</li></ul>
                </details>

                <div v-if="counts.da_riconoscere && (ai.readings || ai.running || ai.single.length || leftOut.length)" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-4 text-sm shadow-sm">
                    <p v-if="ai.running" role="status">{{ ai.service }} sta leggendo {{ fileCount(ai.running) }}.</p>
                    <div v-else class="min-w-0 flex-1 text-gray-800">
                        <p v-if="ai.readings">
                            {{ ai.service }} può provare a riconoscere {{ fileCount(ai.readings) }}: {{ ai.readings === 1 ? 'una lettura' : `${ai.readings} letture` }} a pagamento.
                        </p>
                        <p v-if="ai.single.length">
                            {{ ai.single.length === 1 ? 'Una scansione o foto non è riconosciuta: la mandi tu, dopo averla aperta' : `${ai.single.length} scansioni o foto non sono riconosciute: le mandi tu, una per una, dopo averle aperte` }}.
                        </p>
                        <p v-if="leftOut.length" class="text-gray-600">Non si mandano all'AI: {{ leftOut.join('; ') }}.</p>
                    </div>
                    <SecondaryButton v-if="ai.readings && !ai.running" :disabled="busy" @click="reading = true">Leggi con l'AI</SecondaryButton>
                </div>

                <div class="rounded-lg bg-white shadow-sm">
                    <nav class="flex flex-wrap gap-x-6 border-b border-gray-200 px-4" aria-label="Elenchi">
                        <Link
                            v-for="(label, key) in TABS"
                            :key="key"
                            :href="route('document-intakes.show', { documentIntake: intake.id, elenco: key })"
                            preserve-scroll
                            class="border-b-2 py-3 text-sm"
                            :class="tab === key ? 'border-fianca-blu font-semibold text-gray-900' : 'border-transparent text-gray-700 hover:text-gray-900'"
                            :aria-current="tab === key ? 'page' : undefined"
                            >{{ label }} ({{ counts[key] }})</Link
                        >
                    </nav>

                    <div v-if="isOpenTab && files.data.length" class="flex flex-wrap items-center gap-3 border-b border-gray-200 bg-gray-50 px-4 py-3 text-sm">
                        <label class="flex items-center gap-2 text-gray-800">
                            <input type="checkbox" :checked="allChosen" :disabled="!choosable.length" class="rounded border-gray-300" @change="toggleAll" />
                            {{ selected.length ? `${selected.length} scelti` : 'Scegli tutti in questa pagina' }}
                        </label>
                        <template v-if="selected.length">
                            <select class="max-w-full rounded-md border-gray-300 py-1.5 text-sm" aria-label="Azienda per tutti" :disabled="busy" @change="onSelected('assign', { client_id: Number($event.target.value) })">
                                <option value="" selected disabled>Stessa azienda…</option>
                                <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                            </select>
                            <select class="max-w-full rounded-md border-gray-300 py-1.5 text-sm" aria-label="Tipo per tutti" :disabled="busy" @change="onSelected('assign', { document_type_id: Number($event.target.value) })">
                                <option value="" selected disabled>Stesso tipo…</option>
                                <option v-for="type in types" :key="type.id" :value="type.id">{{ type.name }}</option>
                            </select>
                            <PrimaryButton v-if="tab === 'pronti'" type="button" :disabled="busy" @click="onSelected('confirm')">Conferma {{ fileCount(selected.length) }}</PrimaryButton>
                            <SecondaryButton :disabled="busy" @click="discarding = true">Scarta</SecondaryButton>
                        </template>
                    </div>

                    <ul v-if="files.data.length" class="divide-y divide-gray-200">
                        <FileRow
                            v-for="file in files.data"
                            :key="file.id"
                            :file="file"
                            :intake-id="intake.id"
                            :clients="clients"
                            :types="types"
                            :selected="selected.includes(file.id)"
                            :ai="ai"
                            @toggle="toggle(file.id)"
                        />
                    </ul>
                    <p v-else class="p-6 text-sm text-gray-700">Nessun file in questo elenco.</p>

                    <nav v-if="files.last_page > 1" class="flex items-center justify-between border-t border-gray-200 px-4 py-3 text-sm" aria-label="Pagine">
                        <Link v-if="files.prev_page_url" :href="files.prev_page_url" class="text-indigo-700 hover:underline">Precedenti</Link><span v-else />
                        <span class="text-gray-700">Pagina {{ files.current_page }} di {{ files.last_page }}</span>
                        <Link v-if="files.next_page_url" :href="files.next_page_url" class="text-indigo-700 hover:underline">Successivi</Link><span v-else />
                    </nav>
                </div>

                <div v-if="intake.source === 'caricamento'" class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="mb-2 text-sm font-medium text-gray-800">Aggiungi altri file</h3>
                    <FileUploader :intake-id="intake.id" :limits="upload" />
                </div>
                <SecondaryButton v-else-if="drive && !intake.running && !intake.can_resume" :disabled="busy" @click="post('start')">Cerca file nuovi nella cartella</SecondaryButton>

                <div v-if="!intake.running && !ai.running" class="flex justify-end">
                    <DangerButton type="button" :disabled="busy" @click="deleting = true">Elimina il gruppo di file</DangerButton>
                </div>
            </div>
        </div>

        <Modal :show="discarding" max-width="md" @close="discarding = false">
            <div class="p-6 text-sm text-gray-800">
                <h3 class="text-lg font-semibold text-gray-900">Scartare {{ fileCount(selected.length) }}?</h3>
                <p class="mt-2">
                    {{ intake.source === 'drive' ? 'Escono da questo elenco. Gli originali restano sul Drive.' : 'Escono da questo elenco e si cancellano da Growth. Non si possono recuperare: se servono, vanno caricati di nuovo.' }}
                </p>
                <div class="mt-5 flex justify-end gap-2">
                    <SecondaryButton @click="discarding = false">Annulla</SecondaryButton>
                    <DangerButton type="button" @click="((discarding = false), onSelected('discard'))">Scarta</DangerButton>
                </div>
            </div>
        </Modal>

        <Modal :show="deleting" max-width="md" @close="deleting = false">
            <div class="p-6 text-sm text-gray-800">
                <h3 class="text-lg font-semibold text-gray-900">Eliminare questo gruppo di file?</h3>
                <p class="mt-2">
                    <template v-if="waiting">{{ fileCount(waiting) }} mai {{ waiting === 1 ? 'confermato si cancella' : 'confermati si cancellano' }} da Growth, senza poterli recuperare. </template>
                    <template v-if="counts.fatti">I documenti già confermati restano in archivio. </template>
                    <template v-if="intake.source === 'drive'">Gli originali restano sul Drive.</template>
                </p>
                <div class="mt-5 flex justify-end gap-2">
                    <SecondaryButton @click="deleting = false">Annulla</SecondaryButton>
                    <DangerButton type="button" @click="remove">Elimina</DangerButton>
                </div>
            </div>
        </Modal>

        <Modal :show="reading" max-width="md" @close="reading = false">
            <div class="p-6 text-sm text-gray-800">
                <h3 class="text-lg font-semibold text-gray-900">{{ toRead === 1 ? 'Una lettura' : `${toRead} letture` }} con {{ ai.service }}</h3>
                <p v-if="ai.readings > ai.max" class="mt-2">I file sono {{ ai.readings }}: se ne leggono al massimo {{ ai.max }} per volta.</p>
                <p class="mt-2">Di ogni file si manda solo l'inizio del testo.</p>
                <p v-if="ai.whole" class="mt-2 font-medium">
                    {{ ai.whole === 1 ? 'Un file si manda intero: è una scansione o una foto' : `${ai.whole} file si mandano interi: sono scansioni o foto` }} con il tipo già indicato. Se non sei sicuro del tipo, controlla prima.
                </p>
                <p class="mt-2">Restano fuori i file che dal nome, dalla cartella o dal testo sembrano documenti d'identità, centrale rischi o estratti conto.</p>
                <p v-if="ai.max_eur" class="mt-2">Costa al massimo {{ ai.max_eur }} €.</p>
                <p class="mt-2">Il risultato è una proposta: la confermi tu.</p>
                <div class="mt-5 flex justify-end gap-2">
                    <SecondaryButton @click="reading = false">Annulla</SecondaryButton>
                    <PrimaryButton type="button" @click="((reading = false), post('read'))">Avvia</PrimaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
