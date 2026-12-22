<script setup>
/*
 * Archivio documenti, lato cliente.
 *
 * L'archivio serve a una cosa sola: non far ricaricare dieci volte la stessa
 * visura. Quindi in cima stanno i documenti da rifare e quelli in scadenza, e
 * sotto l'elenco di quello che c'è già.
 */
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import ClientLayout from '@/Layouts/ClientLayout.vue';
import DocumentDateFields from '@/Components/ClientArea/DocumentDateFields.vue';
import StatementRedactor from '@/Components/ClientArea/StatementRedactor.vue';

const props = defineProps({
    companyName: { type: String, default: null },
    documents: { type: Array, default: () => [] },
    documentTypes: { type: Array, default: () => [] },
    // Timbro e firma: solo lo stato, mai l'immagine. null a modulo spento.
    signatures: { type: Array, default: null },
});

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const toRedo = computed(() =>
    props.documents.filter(
        (document) => document.status_label === 'Da rifare' || document.is_expired
    )
);

const current = computed(() =>
    props.documents.filter(
        (document) => document.status_label !== 'Da rifare' && !document.is_expired
    )
);

const showForm = ref(false);

const form = useForm({
    document_type_id: null,
    file: null,
    title: '',
    reference_year: null,
    document_date: '',
    expires_at: '',
    has_no_expiry: false,
});

const selectedType = computed(() =>
    props.documentTypes.find((type) => type.id === Number(form.document_type_id))
);

/*
 * L'estratto conto passa SEMPRE dallo strumento di oscuramento.
 *
 * Il server rifiuterebbe comunque un estratto conto con il testo dentro: farlo
 * passare dallo strumento evita il rifiuto, e soprattutto evita che i
 * movimenti di un conto aziendale viaggino in chiaro fino al server.
 */
const isStatement = computed(() => selectedType.value?.code === 'estratto_conto');
const redactedReady = ref(false);
const onRedacted = (file) => {
    form.file = file;
    redactedReady.value = true;
};

const signatureForm = useForm({ kind: 'timbro', file: null });
const submitSignature = () =>
    signatureForm.post(route('client-area.signatures.store'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => signatureForm.reset(),
    });
const revokeSignature = (id) =>
    router.post(route('client-area.signatures.revoke', id), {}, { preserveScroll: true });

const submit = () => {
    form.post(route('client-area.documents.store'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            showForm.value = false;
            form.reset();
        },
    });
};
</script>

<template>
    <Head title="I vostri documenti" />

    <ClientLayout title="I vostri documenti" :company-name="companyName">
        <div class="space-y-6">
            <!-- Carica un documento -->
            <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <button
                    v-if="!showForm"
                    type="button"
                    class="w-full rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 sm:w-auto"
                    @click="showForm = true"
                >
                    Carica un documento
                </button>

                <form v-else class="space-y-4" @submit.prevent="submit">
                    <div>
                        <label for="type" class="block text-sm font-medium text-gray-700">
                            Che documento è
                        </label>
                        <select
                            id="type"
                            v-model="form.document_type_id"
                            class="mt-1 block w-full rounded-lg border-gray-300 py-3 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            required
                        >
                            <option :value="null" disabled>Scegliete dall'elenco</option>
                            <option v-for="type in documentTypes" :key="type.id" :value="type.id">
                                {{ type.name }}
                            </option>
                        </select>
                        <p
                            v-if="selectedType?.description"
                            class="mt-1 text-sm text-gray-600"
                        >
                            {{ selectedType.description }}
                        </p>
                        <p v-if="form.errors.document_type_id" class="mt-1 text-sm text-red-600">
                            {{ form.errors.document_type_id }}
                        </p>
                    </div>

                    <!-- L'anno si chiede solo se il tipo lo richiede. -->
                    <div v-if="selectedType?.requires_year">
                        <label for="year" class="block text-sm font-medium text-gray-700">
                            Anno di riferimento
                        </label>
                        <input
                            id="year"
                            v-model="form.reference_year"
                            type="number"
                            inputmode="numeric"
                            min="1900"
                            max="2100"
                            class="mt-1 block w-full rounded-lg border-gray-300 py-3 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        />
                        <p v-if="form.errors.reference_year" class="mt-1 text-sm text-red-600">
                            {{ form.errors.reference_year }}
                        </p>
                    </div>

                    <DocumentDateFields :form="form" :needed="selectedType?.date_needed" />

                    <div v-if="isStatement">
                        <p v-if="redactedReady" class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                            Versione oscurata pronta ({{ Math.round((form.file?.size || 0) / 1024) }} KB). Potete inviarla.
                            <button type="button" class="ml-2 underline" @click="redactedReady = false; form.file = null">Rifai</button>
                        </p>
                        <StatementRedactor
                            v-else
                            @ready="onRedacted"
                            @cancel="showForm = false"
                        />
                        <p v-if="form.errors.file" class="mt-1 text-sm text-red-600">
                            {{ form.errors.file }}
                        </p>
                    </div>

                    <div v-else>
                        <label for="file" class="block text-sm font-medium text-gray-700">
                            Il file
                        </label>
                        <input
                            id="file"
                            type="file"
                            class="mt-1 block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-indigo-700"
                            required
                            @change="form.file = $event.target.files[0]"
                        />
                        <p v-if="form.errors.file" class="mt-1 text-sm text-red-600">
                            {{ form.errors.file }}
                        </p>
                    </div>

                    <div class="flex flex-col gap-2 sm:flex-row">
                        <button
                            type="submit"
                            :disabled="form.processing || !form.file || !form.document_type_id"
                            class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50"
                        >
                            {{ form.processing ? 'Invio…' : 'Invia' }}
                        </button>
                        <button
                            type="button"
                            class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700"
                            @click="showForm = false"
                        >
                            Annulla
                        </button>
                    </div>
                </form>
            </section>

            <!-- Timbro e firma per lo studio: si caricano, non si rivedono. -->
            <section v-if="signatures" class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Timbro e firma per lo studio</h2>
                <p class="mt-1 text-sm text-gray-600">
                    Lo studio li appone solo sui moduli che prepara per voi, con la vostra delega e
                    registrando ogni uso. Dopo il caricamento non sono più visibili da qui: li conserviamo
                    cifrati. Potete revocarli quando volete.
                </p>
                <ul v-if="signatures.length" class="mt-3 divide-y divide-gray-100 text-sm">
                    <li v-for="s in signatures" :key="s.id" class="flex items-center justify-between py-2">
                        <span>{{ s.kind_label }} · caricato il {{ formatDate(s.uploaded_at) }}</span>
                        <button type="button" class="text-sm text-red-700 hover:underline" @click="revokeSignature(s.id)">
                            Revoca
                        </button>
                    </li>
                </ul>
                <form class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="submitSignature">
                    <select v-model="signatureForm.kind" class="rounded-lg border-gray-300 text-sm">
                        <option value="timbro">Timbro</option>
                        <option value="firma">Firma (immagine)</option>
                    </select>
                    <input type="file" accept="image/png,image/jpeg" class="text-sm" @input="signatureForm.file = $event.target.files[0]" />
                    <button
                        type="submit"
                        :disabled="signatureForm.processing || !signatureForm.file"
                        class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                    >
                        Carica
                    </button>
                </form>
                <p v-if="signatureForm.errors.file" class="mt-1 text-sm text-red-600">{{ signatureForm.errors.file }}</p>
            </section>

            <!-- Da rifare o scaduti: in cima, perché sono le azioni. -->
            <section v-if="toRedo.length" class="space-y-3">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Documenti da rifare
                </h2>

                <article
                    v-for="document in toRedo"
                    :key="document.id"
                    class="rounded-xl border-2 border-amber-300 bg-amber-50 p-4"
                >
                    <h3 class="font-medium text-gray-900">{{ document.title }}</h3>
                    <p class="text-xs text-gray-600">{{ document.type_name }}</p>

                    <p
                        v-if="document.rejection_reason"
                        class="mt-2 rounded-lg bg-white p-3 text-sm text-gray-800"
                    >
                        {{ document.rejection_reason }}
                    </p>
                    <p v-else-if="document.is_expired" class="mt-2 text-sm text-amber-900">
                        È scaduto il {{ formatDate(document.expires_at) }}: ce ne serve uno nuovo.
                    </p>
                </article>
            </section>

            <!-- Quello che c'è -->
            <section class="space-y-3">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Documenti in archivio
                </h2>

                <p
                    v-if="current.length === 0"
                    class="rounded-lg bg-white p-4 text-sm text-gray-600"
                >
                    L'archivio è ancora vuoto. Quello che caricate resta qui e non ve lo chiediamo
                    più finché è valido.
                </p>

                <ul
                    v-else
                    class="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 bg-white"
                >
                    <li
                        v-for="document in current"
                        :key="document.id"
                        class="flex items-start justify-between gap-3 px-4 py-3"
                    >
                        <div class="min-w-0">
                            <p class="truncate font-medium text-gray-900">{{ document.title }}</p>
                            <p class="text-xs text-gray-500">
                                {{ document.type_name }}
                                <span v-if="document.reference_year">
                                    · {{ document.reference_year }}</span
                                >
                            </p>
                            <p
                                v-if="document.days_to_expiry !== null && document.days_to_expiry <= 60"
                                class="mt-1 text-xs text-amber-700"
                            >
                                Scade fra {{ document.days_to_expiry }} giorni
                            </p>
                        </div>

                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <span class="text-xs font-medium text-gray-600">
                                {{ document.status_label }}
                            </span>
                            <a
                                :href="route('client-area.documents.download', document.id)"
                                class="text-sm text-indigo-600 hover:underline"
                            >
                                Scarica
                            </a>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </ClientLayout>
</template>
