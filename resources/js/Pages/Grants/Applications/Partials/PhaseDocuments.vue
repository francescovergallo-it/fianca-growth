<script setup>
import InputError from '@/Components/InputError.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AddDocument from './AddDocument.vue';

const props = defineProps({
    application: { type: Object, required: true },
    phases: { type: Array, required: true },
    openable: { type: Array, default: () => [] },
    canUpdate: { type: Boolean, default: false },
    canOpen: { type: Boolean, default: false },
    // Aggiungere o togliere documenti: solo finché la pratica è in corso.
    canEdit: { type: Boolean, default: false },
    canAddToProgram: { type: Boolean, default: false },
    types: { type: Array, default: () => [] },
    // Per ogni documento richiesto, i file dell'archivio che si possono collegare.
    linkable: { type: Object, default: () => ({}) },
    statusClasses: { type: Function, required: true },
});

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '—');

const formatMoment = (value) => new Date(value).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });

const groups = computed(() =>
    props.phases.map((phase) => ({
        ...phase,
        items: props.application.documents.filter((document) => document.phase === phase.key && !document.not_required),
        dropped: props.application.documents.filter((document) => document.phase === phase.key && document.not_required),
    })),
);

const openPhase = (phase) =>
    router.post(route('grant-applications.phases.store', props.application.id), { phase }, { preserveScroll: true });

const review = (document, phase) =>
    router.post(
        route('grant-applications.documents.review', [props.application.id, document.id]),
        { phase },
        { preserveScroll: true },
    );

const adding = ref(false);

const linking = ref(null);
const linkForm = useForm({ client_document_id: '' });
const startLinking = (document) => {
    linkForm.clearErrors();
    linkForm.client_document_id = props.linkable[document.id][0].id;
    linking.value = document.id;
};
const link = (document) =>
    linkForm.post(route('grant-applications.documents.link', [props.application.id, document.id]), {
        preserveScroll: true,
        onSuccess: () => (linking.value = null),
    });
const fileLabel = (file) =>
    [
        file.title,
        file.date ? `del ${formatDate(file.date)}` : 'senza data',
        file.valid_until ? `valido fino al ${formatDate(file.valid_until)}` : null,
        file.verified ? null : 'da verificare',
    ]
        .filter(Boolean)
        .join(', ');

const excluding = ref(null);
const exclusion = useForm({ reason: '' });
const startExcluding = (document) => {
    exclusion.reset();
    exclusion.clearErrors();
    excluding.value = document.id;
};
const exclude = (document) =>
    exclusion.post(route('grant-applications.documents.exclude', [props.application.id, document.id]), {
        preserveScroll: true,
        onSuccess: () => (excluding.value = null),
    });

const readmit = (document) =>
    router.delete(route('grant-applications.documents.readmit', [props.application.id, document.id]), { preserveScroll: true });
</script>

<template>
    <div class="mt-4 space-y-6">
        <section v-for="group in groups" :key="group.key">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-gray-200 pb-1">
                <h4 class="text-sm font-semibold text-gray-800">
                    {{ group.label }}<span v-if="!group.open" class="font-normal text-gray-600">: non ancora aperta, il cliente non la vede</span>
                </h4>
                <p v-if="group.open && group.mandatory" class="text-sm text-gray-700">
                    {{ group.mandatory_satisfied }} di {{ group.mandatory }} documenti obbligatori
                </p>
            </div>
            <p v-if="group.open && group.opened_at && group.phase !== 'application'" class="mt-1 text-xs text-gray-600">
                Aperta il {{ formatDate(group.opened_at) }}<span v-if="group.opened_by"> da {{ group.opened_by }}</span>
            </p>

            <p v-if="!group.configured" class="mt-2 text-sm" :class="group.open ? 'text-amber-900' : 'text-gray-600'">
                I documenti di questa fase sono da configurare nel bando.
                <template v-if="group.open">
                    Il cliente legge che stiamo preparando l'elenco. Quando li aggiungi al bando arrivano anche qui.
                </template>
                <Link
                    :href="route('grant-programs.show', application.grant_program_id)"
                    class="font-medium text-growth-700 underline"
                    >Apri il bando</Link
                >
            </p>
            <p v-else-if="!group.items.length && !group.dropped.length" class="mt-2 text-sm text-gray-600">
                {{
                    group.without_documents && group.total === 0 && group.open
                        ? 'Nessun documento richiesto in questa fase.'
                        : 'I documenti arrivano qui quando la fase si apre.'
                }}
            </p>

            <ul v-if="group.items.length" class="divide-y divide-gray-100">
                <li v-for="document in group.items" :key="document.id" class="py-3 text-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium text-gray-900">{{ document.title }}</span>
                        <span
                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                            :class="statusClasses(document.status)"
                            >{{ document.status_label }}</span
                        >
                        <span class="text-xs text-gray-600">
                            {{ document.is_mandatory ? 'obbligatorio' : 'facoltativo' }}<template v-if="document.is_reusable">, aziendale</template>
                        </span>
                        <span
                            class="text-xs"
                            :class="document.origin_label === 'Aggiunto qui' ? 'font-medium text-growth-700' : 'text-gray-600'"
                            >{{ document.origin_label }}</span
                        >
                    </div>

                    <p v-if="document.client_document_title" class="mt-1 text-xs text-gray-600">
                        Collegato: {{ document.client_document_title
                        }}<span v-if="document.expires_at">, scade il {{ formatDate(document.expires_at) }}</span>
                    </p>
                    <p v-if="document.max_age_days" class="mt-1 text-xs text-gray-700">
                        Il bando lo vuole di non più di {{ document.max_age_days }} giorni.
                    </p>
                    <p v-if="document.google_drive_file_url" class="mt-1 text-xs">
                        <a :href="document.google_drive_file_url" target="_blank" rel="noopener" class="text-growth-700 underline"
                            >Apri su Drive</a
                        >
                    </p>
                    <p v-if="document.internal_notes" class="mt-1 whitespace-pre-line text-xs text-gray-700">
                        <span class="font-medium">Nota interna:</span> {{ document.internal_notes }}
                    </p>
                    <p v-if="document.note" class="mt-1 whitespace-pre-line text-xs text-gray-600">{{ document.note }}</p>

                    <div v-if="document.needs_review" class="mt-2 flex flex-wrap items-center gap-2 text-sm text-amber-900">
                        <span>Da rivedere: la fase non è certa.</span>
                        <template v-if="canUpdate">
                            <label :for="`review_${document.id}`">È della fase</label>
                            <select
                                :id="`review_${document.id}`"
                                class="rounded-md border-gray-300 py-1 text-sm text-gray-900 shadow-sm"
                                @change="review(document, $event.target.value)"
                            >
                                <option value="" selected disabled>Scegli</option>
                                <option v-for="phase in phases" :key="phase.key" :value="phase.key">{{ phase.label }}</option>
                            </select>
                        </template>
                    </div>

                    <form
                        v-if="linking === document.id && linkable[document.id]"
                        class="mt-2 space-y-2 rounded-md bg-gray-50 p-3"
                        @submit.prevent="link(document)"
                    >
                        <label :for="`link_${document.id}`" class="block text-sm text-gray-800">Quale file dell'archivio?</label>
                        <select
                            :id="`link_${document.id}`"
                            v-model="linkForm.client_document_id"
                            class="block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        >
                            <option v-for="file in linkable[document.id]" :key="file.id" :value="file.id">{{ fileLabel(file) }}</option>
                        </select>
                        <InputError :message="linkForm.errors.client_document_id" />
                        <div class="flex flex-wrap gap-2">
                            <SecondaryButton type="submit" :disabled="linkForm.processing">Collega</SecondaryButton>
                            <button type="button" class="text-sm text-gray-700 underline" @click="linking = null">Annulla</button>
                        </div>
                    </form>

                    <template v-if="canEdit">
                        <button
                            v-if="linkable[document.id] && linking !== document.id"
                            type="button"
                            class="mr-4 mt-1 text-xs text-growth-700 underline"
                            @click="startLinking(document)"
                        >
                            {{ document.client_document_id ? 'Usa un altro file dell\'archivio' : 'Collega un file dell\'archivio' }}
                        </button>
                        <button
                            v-if="excluding !== document.id"
                            type="button"
                            class="mt-1 text-xs text-gray-700 underline"
                            @click="startExcluding(document)"
                        >
                            Non serve per questo cliente
                        </button>
                        <form v-else class="mt-2 space-y-2 rounded-md bg-gray-50 p-3" @submit.prevent="exclude(document)">
                            <label :for="`reason_${document.id}`" class="block text-sm text-gray-800">Perché non serve? (facoltativo)</label>
                            <input
                                :id="`reason_${document.id}`"
                                v-model="exclusion.reason"
                                type="text"
                                maxlength="500"
                                class="block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            />
                            <InputError :message="exclusion.errors.reason" />
                            <p class="text-xs text-gray-600">Vale solo per questa pratica. I file già caricati restano in archivio.</p>
                            <div class="flex flex-wrap gap-2">
                                <SecondaryButton type="submit" :disabled="exclusion.processing">Segna come non richiesto</SecondaryButton>
                                <button type="button" class="text-sm text-gray-700 underline" @click="excluding = null">Annulla</button>
                            </div>
                        </form>
                    </template>
                </li>
            </ul>

            <ul v-if="group.dropped.length" class="mt-2 divide-y divide-gray-100 rounded-md bg-gray-50 px-3">
                <li v-for="document in group.dropped" :key="document.id" class="py-2 text-sm text-gray-700">
                    <p>
                        <span class="font-medium">{{ document.title }}</span
                        >: {{ document.not_required.by_program ? 'il bando non lo chiede più' : 'Non richiesto per questo cliente' }}
                    </p>
                    <p v-if="document.not_required.reason" class="text-xs">Motivo: {{ document.not_required.reason }}</p>
                    <p v-if="document.client_document_title || document.google_drive_file_url" class="text-xs">
                        Il file resta: {{ document.client_document_title
                        }}<a
                            v-if="document.google_drive_file_url"
                            :href="document.google_drive_file_url"
                            target="_blank"
                            rel="noopener"
                            class="ml-1 text-growth-700 underline"
                            >apri su Drive</a
                        >
                    </p>
                    <p class="text-xs text-gray-600">
                        Dal {{ formatDate(document.not_required.at) }}<span v-if="document.not_required.by">, {{ document.not_required.by }}</span>
                        <button
                            v-if="canEdit && !document.not_required.by_program"
                            type="button"
                            class="ml-2 text-growth-700 underline"
                            @click="readmit(document)"
                        >
                            Richiedilo di nuovo
                        </button>
                    </p>
                </li>
            </ul>
        </section>

        <div v-if="canEdit" class="border-t border-gray-200 pt-4">
            <AddDocument
                v-if="adding"
                :application-id="application.id"
                :phases="phases"
                :types="types"
                :can-add-to-program="canAddToProgram"
                @close="adding = false"
            />
            <SecondaryButton v-else type="button" @click="adding = true">Aggiungi un documento</SecondaryButton>
        </div>

        <div v-if="canOpen && openable.length" class="flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4">
            <SecondaryButton v-for="item in openable" :key="item.phase" type="button" @click="openPhase(item.phase)">
                Apri {{ item.label }}
            </SecondaryButton>
            <p class="text-sm text-gray-600">Il cliente vede i documenti di una fase solo dopo che è aperta.</p>
        </div>

        <details v-if="application.document_history.length" class="border-t border-gray-200 pt-4">
            <summary class="cursor-pointer text-sm font-medium text-gray-800">
                Modifiche ai documenti richiesti ({{ application.document_history.length }})
            </summary>
            <p class="mt-1 text-xs text-gray-600">Il cliente non le vede.</p>
            <ol class="mt-3 space-y-3">
                <li v-for="change in application.document_history" :key="change.id" class="border-l-2 border-gray-200 pl-3 text-sm">
                    <p class="text-gray-800">
                        <span class="font-medium">{{ change.title }}</span> ({{ change.phase_label }}): {{ change.text }}
                    </p>
                    <p v-if="change.reason" class="text-xs text-gray-700">Motivo: {{ change.reason }}</p>
                    <p class="text-xs text-gray-600">
                        {{ formatMoment(change.changed_at) }}<span v-if="change.user_name">, {{ change.user_name }}</span>. {{ change.scope_label }}
                    </p>
                </li>
            </ol>
        </details>
    </div>
</template>
