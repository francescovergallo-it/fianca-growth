<script setup>
import ClientNoticeFields from '@/Components/ClientNoticeFields.vue';
import DangerButton from '@/Components/DangerButton.vue';
import DriveCopyStatus from '@/Components/DriveCopyStatus.vue';
import DriveRemovalNotice from '@/Components/DriveRemovalNotice.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    documents: { type: Array, required: true },
    documentTypes: { type: Array, required: true },
    expiring: { type: Array, required: true },
    driveRemovals: { type: Array, default: () => [] },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({
    document_type_id: '',
    file: null,
    title: '',
    reference_year: '',
    document_date: '',
    expires_at: '',
    has_no_expiry: false,
    notes: '',
});

const selectedType = computed(() =>
    props.documentTypes.find(
        (type) => String(type.id) === String(form.document_type_id),
    ),
);

const submit = () => {
    form.post(route('clients.documents.store', props.client.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => form.reset(),
    });
};

// Il motivo del rifiuto lo legge il cliente: senza, un documento rifiutato è
// un vicolo cieco e si ricarica lo stesso file.
const rejectingId = ref(null);
const rejectReason = ref('');
const rejectNotice = ref('platform_email');

const startReject = (id) => {
    rejectingId.value = id;
    rejectReason.value = '';
};

const confirmReject = (id) => {
    router.post(
        route('clients.documents.reject', [props.client.id, id]),
        { reason: rejectReason.value, notice: rejectNotice.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                rejectingId.value = null;
                rejectReason.value = '';
            },
        },
    );
};

// Un file arrivato da una cartella può non avere la data: senza, varrebbe per
// sempre. Si chiede prima di verificarlo.
const datingId = ref(null);
const dateForm = useForm({ document_date: '', expires_at: '', has_no_expiry: false });

const verify = (document) => {
    if (document.missing_date && datingId.value !== document.id) {
        dateForm.reset();
        dateForm.clearErrors();
        datingId.value = document.id;
        return;
    }

    dateForm.post(route('clients.documents.verify', [props.client.id, document.id]), {
        preserveScroll: true,
        onSuccess: (page) => {
            if (!page.props.flash?.error) datingId.value = null;
        },
    });
};

const destroy = (id) => {
    router.delete(route('clients.documents.destroy', [props.client.id, id]), {
        preserveScroll: true,
    });
};

const verificationClasses = (status) => {
    if (status === 'verificato') return 'bg-emerald-50 text-emerald-700 ring-emerald-200';
    if (status === 'rifiutato') return 'bg-rose-50 text-rose-700 ring-rose-200';
    return 'bg-amber-50 text-amber-800 ring-amber-200';
};

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const formatSize = (bytes) => {
    if (!bytes) return '—';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};

const sourceLabel = (source) => {
    if (source === 'client_upload') return 'caricato dal cliente';
    if (source === 'drive_import') return 'importato da Drive';
    return 'caricato dallo studio';
};

const currentDocuments = computed(() =>
    props.documents.filter((document) => document.is_current),
);

const previousVersions = computed(() =>
    props.documents.filter((document) => !document.is_current),
);
</script>

<template>
    <Head :title="`Documenti · ${client.company_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Archivio documentale
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ client.company_name }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        I documenti caricati qui valgono per tutte le pratiche
                        aperte: non vanno ricaricati bando per bando.
                    </p>
                </div>
                <Link :href="route('clients.show', client.id)">
                    <SecondaryButton>Scheda azienda</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashError"
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    {{ flashError }}
                </div>

                <DriveRemovalNotice :copies="driveRemovals" />

                <div
                    v-if="expiring.length"
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4"
                >
                    <h3 class="text-sm font-semibold text-amber-900">
                        Documenti in scadenza
                    </h3>
                    <ul class="mt-2 space-y-1 text-sm text-amber-800">
                        <li v-for="item in expiring" :key="item.id">
                            {{ item.title }} — scade il
                            {{ formatDate(item.expires_at) }}
                            <span v-if="item.days_to_expiry !== null">
                                (fra {{ item.days_to_expiry }} giorni)
                            </span>
                        </li>
                    </ul>
                </div>

                <!-- Caricamento -->
                <div
                    v-if="can.upload"
                    class="space-y-4 rounded-lg bg-white p-6 shadow-sm"
                >
                    <h3 class="text-base font-semibold text-gray-800">
                        Carica un documento
                    </h3>

                    <form class="space-y-4" @submit.prevent="submit">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <InputLabel
                                    for="document_type_id"
                                    value="Tipo di documento"
                                />
                                <select
                                    id="document_type_id"
                                    v-model="form.document_type_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                >
                                    <option value="">Seleziona</option>
                                    <option
                                        v-for="type in documentTypes"
                                        :key="type.id"
                                        :value="type.id"
                                    >
                                        {{ type.name }}
                                    </option>
                                </select>
                                <p
                                    v-if="
                                        selectedType?.default_validity_days &&
                                        !selectedType?.expires_on_document
                                    "
                                    class="mt-1 text-xs text-gray-500"
                                >
                                    Questo documento vale
                                    {{ selectedType.default_validity_days }}
                                    giorni dalla sua data: la scadenza viene
                                    calcolata da sola.
                                </p>
                                <p
                                    v-else-if="selectedType?.expires_on_document"
                                    class="mt-1 text-xs text-amber-800"
                                >
                                    La scadenza di questo documento è scritta
                                    sul documento stesso: va trascritta qui
                                    sotto, altrimenti risulterebbe valido per
                                    sempre.
                                </p>
                                <p
                                    v-else-if="selectedType?.per_application"
                                    class="mt-1 text-xs text-amber-800"
                                >
                                    Vale per una domanda sola: non viene
                                    riutilizzato su altre pratiche, va rifatto
                                    per ognuna.
                                </p>
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.document_type_id"
                                />
                            </div>
                            <div>
                                <InputLabel for="file" value="File" />
                                <input
                                    id="file"
                                    type="file"
                                    class="mt-1 block w-full text-sm"
                                    @input="form.file = $event.target.files[0]"
                                />
                                <p class="mt-1 text-xs text-gray-500">
                                    PDF, XML o P7M della fattura, immagini,
                                    Office. Il tipo viene verificato sul
                                    contenuto del file.
                                </p>
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.file"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="title"
                                    value="Titolo (facoltativo)"
                                />
                                <TextInput
                                    id="title"
                                    v-model="form.title"
                                    class="mt-1 block w-full"
                                    :placeholder="
                                        selectedType
                                            ? selectedType.name
                                            : 'Nome del documento'
                                    "
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="document_date"
                                    value="Data del documento"
                                />
                                <TextInput
                                    id="document_date"
                                    v-model="form.document_date"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.document_date"
                                />
                            </div>
                            <div v-if="selectedType?.expires_on_document">
                                <InputLabel
                                    for="expires_at"
                                    value="Scadenza (come scritta sul documento)"
                                />
                                <TextInput
                                    id="expires_at"
                                    v-model="form.expires_at"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                    :disabled="form.has_no_expiry"
                                />
                                <p class="mt-1 text-xs text-gray-500">
                                    Per il titolo di disponibilità della sede è
                                    la fine del contratto; per il documento
                                    d'identità la data stampata sopra.
                                </p>
                                <!--
                                    La via d'uscita per i casi veri: la sede in
                                    proprieta' non ha una fine del contratto.
                                    Dichiarata e non predefinita, perche' la
                                    svista deve fermarsi al campo vuoto.
                                -->
                                <label
                                    class="mt-2 flex items-start gap-2 text-xs text-gray-700"
                                >
                                    <input
                                        v-model="form.has_no_expiry"
                                        type="checkbox"
                                        class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span>
                                        Questo documento non ha scadenza
                                        (proprietà, durata indeterminata)
                                    </span>
                                </label>
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.expires_at"
                                />
                            </div>
                            <div v-if="selectedType?.requires_year">
                                <InputLabel
                                    for="reference_year"
                                    value="Anno di riferimento"
                                />
                                <TextInput
                                    id="reference_year"
                                    v-model="form.reference_year"
                                    type="number"
                                    class="mt-1 block w-full"
                                    placeholder="2025"
                                />
                                <InputError
                                    class="mt-2"
                                    :message="form.errors.reference_year"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="notes"
                                    value="Note (facoltative)"
                                />
                                <TextInput
                                    id="notes"
                                    v-model="form.notes"
                                    class="mt-1 block w-full"
                                />
                            </div>
                        </div>

                        <div class="flex items-center gap-3">
                            <PrimaryButton :disabled="form.processing">
                                Carica
                            </PrimaryButton>
                            <span
                                v-if="form.progress"
                                class="text-sm text-gray-500"
                            >
                                {{ form.progress.percentage }}%
                            </span>
                        </div>
                    </form>
                </div>

                <!-- Documenti correnti -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Documenti in archivio
                        </h3>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="document in currentDocuments"
                            :key="document.id"
                            class="px-6 py-4"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-3"
                            >
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span
                                            class="font-medium text-gray-800"
                                            >{{ document.title }}</span
                                        >
                                        <span
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                            :class="
                                                verificationClasses(
                                                    document.verification_status,
                                                )
                                            "
                                        >
                                            {{ document.verification_label }}
                                        </span>
                                        <span
                                            v-if="document.is_expired"
                                            class="inline-flex rounded-full bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
                                            >scaduto</span
                                        >
                                        <span
                                            v-if="document.is_base_document"
                                            class="inline-flex rounded-full bg-sky-50 px-2 py-0.5 text-xs text-sky-700 ring-1 ring-sky-200"
                                            >aziendale</span
                                        >
                                        <span
                                            v-if="document.version > 1"
                                            class="text-xs text-gray-500"
                                            >v{{ document.version }}</span
                                        >
                                    </div>

                                    <p class="mt-1 text-xs text-gray-500">
                                        {{ document.document_type_name }}
                                        <span v-if="document.reference_year">
                                            · anno
                                            {{ document.reference_year }}
                                        </span>
                                        · del
                                        {{ formatDate(document.document_date) }}
                                        <span v-if="document.expires_at">
                                            · scade il
                                            {{ formatDate(document.expires_at) }}
                                        </span>
                                    </p>

                                    <p class="mt-1 text-xs text-gray-500">
                                        {{ document.original_filename }} ·
                                        {{ formatSize(document.size_bytes) }} ·
                                        {{ sourceLabel(document.source) }}
                                        <span v-if="document.uploaded_by_name">
                                            da
                                            {{ document.uploaded_by_name }}
                                        </span>
                                    </p>

                                    <!--
                                        Lo stato della scansione si dice: un
                                        file che nessuno ha esaminato non deve
                                        sembrare controllato.
                                    -->
                                    <p
                                        v-if="
                                            document.scan_status === 'infetto'
                                        "
                                        class="mt-1 text-xs font-medium text-rose-700"
                                    >
                                        La scansione ha segnalato questo file
                                        come infetto: non apritelo.
                                    </p>
                                    <p
                                        v-else-if="
                                            document.scan_status ===
                                            'non_eseguita'
                                        "
                                        class="mt-1 text-xs text-gray-400"
                                    >
                                        Nessuna scansione antivirus eseguita su
                                        questo file.
                                    </p>

                                    <DriveCopyStatus
                                        :copy="document.drive_copy"
                                        :can-retry="can.verify"
                                        :retry-url="
                                            route(
                                                'clients.documents.drive-copy',
                                                [client.id, document.id],
                                            )
                                        "
                                    />

                                    <p
                                        v-if="document.verification_note"
                                        class="mt-2 rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-800"
                                    >
                                        Motivo del rifiuto:
                                        {{ document.verification_note }}
                                    </p>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <span
                                        v-if="!document.can_download"
                                        class="text-sm text-gray-600"
                                    >
                                        Riservato: lo apre chi lavora
                                        sull'azienda
                                    </span>
                                    <a
                                        v-else
                                        :href="
                                            route(
                                                'clients.documents.download',
                                                [client.id, document.id],
                                            )
                                        "
                                        class="rounded-md bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50"
                                    >
                                        Scarica
                                    </a>
                                    <SecondaryButton
                                        v-if="
                                            can.verify &&
                                            document.missing_date &&
                                            document.verification_status ===
                                                'verificato'
                                        "
                                        type="button"
                                        @click="verify(document)"
                                    >
                                        Scrivi la data
                                    </SecondaryButton>
                                    <template
                                        v-if="
                                            can.verify &&
                                            document.verification_status !==
                                                'verificato'
                                        "
                                    >
                                        <PrimaryButton
                                            type="button"
                                            @click="verify(document)"
                                        >
                                            Verifica
                                        </PrimaryButton>
                                    </template>
                                    <SecondaryButton
                                        v-if="
                                            can.verify &&
                                            document.verification_status !==
                                                'rifiutato'
                                        "
                                        type="button"
                                        @click="startReject(document.id)"
                                    >
                                        Rifiuta
                                    </SecondaryButton>
                                    <DangerButton
                                        v-if="can.verify"
                                        type="button"
                                        @click="destroy(document.id)"
                                    >
                                        Elimina
                                    </DangerButton>
                                </div>
                            </div>

                            <p
                                v-if="document.missing_date && datingId !== document.id"
                                class="mt-2 text-sm text-amber-900"
                            >
                                Manca la data: finché non c'è, non sappiamo quando
                                scade.
                            </p>
                            <form
                                v-if="datingId === document.id"
                                class="mt-3 rounded-md bg-gray-50 p-3"
                                @submit.prevent="verify(document)"
                            >
                                <template v-if="document.missing_date === 'expires_at'">
                                    <InputLabel :for="`exp_${document.id}`" value="Scadenza scritta sul documento" />
                                    <TextInput
                                        :id="`exp_${document.id}`"
                                        v-model="dateForm.expires_at"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        class="mt-1 block"
                                        :disabled="dateForm.has_no_expiry"
                                    />
                                    <label class="mt-2 flex items-center gap-2 text-sm text-gray-800">
                                        <input v-model="dateForm.has_no_expiry" type="checkbox" class="rounded border-gray-300 text-growth-700" />
                                        Questo documento non scade
                                    </label>
                                    <InputError class="mt-1" :message="dateForm.errors.expires_at" />
                                </template>
                                <template v-else>
                                    <InputLabel :for="`date_${document.id}`" value="Data del documento" />
                                    <TextInput
                                        :id="`date_${document.id}`"
                                        v-model="dateForm.document_date"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        class="mt-1 block"
                                    />
                                    <InputError class="mt-1" :message="dateForm.errors.document_date" />
                                </template>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <PrimaryButton :disabled="dateForm.processing">
                                        {{ document.verification_status === 'verificato' ? 'Salva la data' : 'Salva la data e verifica' }}
                                    </PrimaryButton>
                                    <SecondaryButton type="button" @click="datingId = null">Annulla</SecondaryButton>
                                </div>
                            </form>

                            <div
                                v-if="rejectingId === document.id"
                                class="mt-3 rounded-md border border-rose-200 bg-rose-50 p-3"
                            >
                                <InputLabel
                                    :for="`reason_${document.id}`"
                                    value="Perché va sostituito (il cliente lo legge)"
                                />
                                <textarea
                                    :id="`reason_${document.id}`"
                                    v-model="rejectReason"
                                    rows="2"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    placeholder="Es. La visura è di 8 mesi fa: serve una più recente."
                                ></textarea>
                                <ClientNoticeFields v-model:notice="rejectNotice" class="mt-3" />
                                <div class="mt-3 flex gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="confirmReject(document.id)"
                                    >
                                        Conferma rifiuto
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="rejectingId = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </div>
                        </li>

                        <li
                            v-if="currentDocuments.length === 0"
                            class="px-6 py-10 text-center text-sm text-gray-500"
                        >
                            Nessun documento in archivio.
                        </li>
                    </ul>
                </div>

                <!-- Versioni precedenti -->
                <div
                    v-if="previousVersions.length"
                    class="overflow-hidden rounded-lg bg-white shadow-sm"
                >
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Versioni precedenti
                        </h3>
                        <p class="mt-1 text-sm text-gray-500">
                            Si conservano: una di queste potrebbe essere la
                            versione allegata a una domanda già presentata.
                        </p>
                    </div>
                    <ul class="divide-y divide-gray-100 text-sm">
                        <li
                            v-for="document in previousVersions"
                            :key="document.id"
                            class="flex flex-wrap items-center justify-between gap-3 px-6 py-3"
                        >
                            <div>
                                <span class="text-gray-700">{{
                                    document.title
                                }}</span>
                                <span class="ml-2 text-xs text-gray-500"
                                    >v{{ document.version }} · del
                                    {{ formatDate(document.document_date) }}</span
                                >
                            </div>
                            <span
                                v-if="!document.can_download"
                                class="text-sm text-gray-600"
                                >Riservato</span
                            >
                            <a
                                v-else
                                :href="
                                    route('clients.documents.download', [
                                        client.id,
                                        document.id,
                                    ])
                                "
                                class="text-sm text-indigo-600 hover:underline"
                                >Scarica</a
                            >
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
