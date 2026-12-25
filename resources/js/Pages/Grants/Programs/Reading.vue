<script setup>
import DriveCopyStatus from '@/Components/DriveCopyStatus.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ReadingField from './Partials/ReadingField.vue';
import ReadingProgress from './Partials/ReadingProgress.vue';
import { useReadingRefresh } from './Partials/useReadingRefresh';

const props = defineProps({
    program: { type: Object, required: true },
    reading: { type: Object, default: null },
    groups: { type: Object, required: true },
    fields: { type: Array, required: true },
    documents: { type: Array, required: true },
    kinds: { type: Object, required: true },
    maxUploadMb: { type: Number, required: true },
    can: { type: Object, required: true },
});

useReadingRefresh(() => props.reading?.running, ['reading', 'fields', 'documents', 'flash']);

const page = usePage();
const sending = ref(false);
const running = computed(() => props.reading?.running === true);
const clear = computed(() => props.fields.filter((field) => field.clear).length);

const onlyOpen = ref(false);
const isOpen = (field) => field.status === 'proposto' || field.new_candidates.length > 0;
const sections = computed(() =>
    Object.entries(props.groups)
        .map(([key, label]) => ({
            key,
            label,
            fields: props.fields.filter((field) => field.group === key && (!onlyOpen.value || isOpen(field))),
        }))
        .filter((section) => section.fields.length),
);

const post = (name, data = {}) => {
    sending.value = true;
    router.post(route(name, props.program.id), data, { preserveScroll: true, onFinish: () => (sending.value = false) });
};

const input = ref(null);
const upload = useForm({ files: [], kind: 'avviso' });
// Oltre questo peso il server rifiuta l'invio prima ancora di leggerlo: lo si dice qui.
const tooHeavy = computed(() => upload.files.reduce((sum, file) => sum + file.size, 0) > props.maxUploadMb * 1024 * 1024);
const sendFiles = () =>
    upload.post(route('grant-programs.documents.store', props.program.id), {
        preserveScroll: true,
        onSuccess: () => {
            upload.reset();
            input.value.value = '';
        },
    });

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '');
</script>

<template>
    <Head :title="`Dati dai documenti — ${program.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs uppercase tracking-wide text-gray-500">Dati dai documenti ufficiali</p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ program.name }}</h2>
                </div>
                <Link :href="route('grant-programs.show', program.id)"><SecondaryButton>Torna al bando</SecondaryButton></Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <p v-if="page.props.flash?.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">
                    {{ page.props.flash.success }}
                </p>
                <p v-if="page.props.flash?.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">
                    {{ page.props.flash.error }}
                </p>

                <section class="rounded-lg bg-white p-6 shadow-sm" aria-labelledby="stato-lettura">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div role="status">
                            <h3 id="stato-lettura" class="text-base font-semibold text-gray-800">
                                {{ reading ? reading.label : 'Nessuna lettura fatta' }}
                            </h3>
                            <p v-if="reading?.error" class="mt-1 text-sm text-rose-700">{{ reading.error }}</p>
                            <p v-else-if="running" class="mt-1 text-sm text-gray-600">
                                Può volerci qualche minuto. La pagina si aggiorna da sola.
                            </p>
                            <p v-else-if="reading?.finished_at" class="mt-1 text-sm text-gray-500">Letto il {{ formatDate(reading.finished_at) }}</p>
                            <p v-else class="mt-1 text-sm text-gray-600">
                                {{ program.official_url ? 'Scarico l\'avviso dalla pagina ufficiale e propongo i dati.' : 'Il bando non ha il link ufficiale: carica qui sotto l\'avviso.' }}
                            </p>
                            <ReadingProgress v-if="running" :since="reading.step_at" />
                        </div>
                        <PrimaryButton
                            v-if="can.update && reading?.approve_up_to"
                            type="button"
                            :disabled="sending"
                            @click="post('grant-programs.reading.start', { approve: true })"
                        >
                            Leggi, fino a {{ reading.approve_up_to }} €
                        </PrimaryButton>
                        <PrimaryButton
                            v-else-if="can.update && (program.official_url || documents.length)"
                            type="button"
                            :disabled="sending || running"
                            :class="{ 'cursor-not-allowed opacity-50': running }"
                            @click="post('grant-programs.reading.start')"
                        >
                            {{ running ? 'Lettura in corso…' : !reading ? 'Leggi i documenti' : reading.status === 'errore' ? 'Riprova' : 'Leggi di nuovo' }}
                        </PrimaryButton>
                    </div>

                    <div v-if="reading?.problems?.length" class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        <p class="font-semibold">Documenti che mancano alla lettura</p>
                        <ul class="mt-1 space-y-1">
                            <li v-for="(problem, index) in reading.problems" :key="index" class="break-words">
                                <a v-if="problem.url" :href="problem.url" target="_blank" rel="noopener noreferrer" class="font-medium underline">{{ problem.title }}</a>
                                <span v-else class="font-medium">{{ problem.title }}</span>: {{ problem.reason }}
                            </li>
                        </ul>
                        <p v-if="can.update" class="mt-2">Se riesci ad aprirli tu, scaricali e caricali qui sotto.</p>
                    </div>
                </section>

                <section class="rounded-lg bg-white p-6 shadow-sm" aria-labelledby="documenti">
                    <h3 id="documenti" class="text-base font-semibold text-gray-800">Documenti in archivio</h3>
                    <p v-if="!documents.length" class="mt-2 text-sm text-gray-500">Ancora nessuno.</p>
                    <ul v-else class="mt-2 divide-y divide-gray-100 text-sm">
                        <li v-for="document in documents" :key="document.id" class="py-3">
                            <a
                                :href="route('grant-programs.documents.show', [program.id, document.id])"
                                target="_blank"
                                rel="noopener"
                                class="break-words font-medium text-indigo-600 hover:underline"
                                >{{ document.title }}</a
                            >
                            <p class="mt-0.5 text-xs text-gray-500">
                                {{ document.kind_label }}<template v-if="document.pages"> · {{ document.pages }} {{ document.pages === 1 ? 'pagina' : 'pagine' }}</template>
                                · {{ document.source_url ? 'scaricato' : 'caricato' }} il {{ formatDate(document.acquired_at) }}
                                <template v-if="!document.is_current"> · versione superata</template>
                                <template v-if="document.source_url">
                                    · <a :href="document.source_url" target="_blank" rel="noopener noreferrer" class="underline">indirizzo originale</a>
                                </template>
                            </p>
                            <p v-if="document.note" class="mt-0.5 text-xs text-amber-800">{{ document.note }}</p>
                            <DriveCopyStatus
                                :copy="document.drive"
                                :retry-url="route('grant-programs.documents.drive-copy', [program.id, document.id])"
                                :can-retry="can.update"
                            />
                        </li>
                    </ul>

                    <form v-if="can.update" class="mt-4 border-t border-gray-100 pt-4" @submit.prevent="sendFiles">
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="min-w-0 max-w-full">
                                <label for="files" class="block text-sm font-medium text-gray-700">Carica PDF pubblicati dall'ente</label>
                                <input
                                    id="files"
                                    ref="input"
                                    type="file"
                                    accept="application/pdf"
                                    multiple
                                    class="mt-1 block w-full text-sm"
                                    @change="upload.files = [...$event.target.files]"
                                />
                            </div>
                            <div>
                                <label for="kind" class="block text-sm font-medium text-gray-700">Tipo</label>
                                <select id="kind" v-model="upload.kind" class="mt-1 rounded-md border-gray-300 text-sm shadow-sm">
                                    <option v-for="(label, value) in kinds" :key="value" :value="value">{{ label }}</option>
                                </select>
                            </div>
                            <SecondaryButton type="submit" :disabled="upload.processing || !upload.files.length || tooHeavy">Carica e leggi</SecondaryButton>
                        </div>
                        <p class="mt-2 text-xs text-gray-500">Solo documenti pubblici del bando: niente documenti dei clienti. Al massimo {{ maxUploadMb }} MB per invio, 25 MB per file.</p>
                        <p v-if="tooHeavy" class="mt-2 text-sm text-red-600" role="alert">I file scelti insieme superano {{ maxUploadMb }} MB: caricali in più volte.</p>
                        <InputError class="mt-2" :message="Object.values(upload.errors)[0]" />
                    </form>
                </section>

                <section v-if="fields.length" class="rounded-lg bg-white p-6 shadow-sm" aria-labelledby="dati-letti">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h3 id="dati-letti" class="text-base font-semibold text-gray-800">Dati letti</h3>
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input v-model="onlyOpen" type="checkbox" class="rounded border-gray-300 text-indigo-600" />
                                Solo da confermare
                            </label>
                            <PrimaryButton
                                v-if="can.update && clear > 0"
                                type="button"
                                :disabled="sending || running"
                                @click="post('grant-programs.reading.confirm-clear')"
                            >
                                {{ clear === 1 ? 'Conferma quello senza dubbi' : `Conferma i ${clear} senza dubbi` }}
                            </PrimaryButton>
                        </div>
                    </div>
                    <p class="mt-1 text-sm text-gray-500">
                        Restano da guardare uno per uno i dati in cui i documenti non concordano, quelli da verificare e quelli che
                        cambierebbero qualcosa già scritto nel bando.
                    </p>
                    <p v-if="reading?.problems?.length" class="mt-2 text-sm text-amber-800">
                        Alcuni documenti non sono stati letti (vedi sopra): un dato «non trovato» potrebbe essere lì.
                    </p>

                    <p v-if="!sections.length" class="mt-6 text-sm text-gray-600">Niente da confermare.</p>
                    <div v-for="section in sections" :key="section.key" class="mt-6">
                        <h4 class="text-sm font-semibold uppercase tracking-wide text-gray-500">{{ section.label }}</h4>
                        <ReadingField
                            v-for="field in section.fields"
                            :key="field.key"
                            :program-id="program.id"
                            :field="field"
                            :can-update="can.update && !running"
                        />
                    </div>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
