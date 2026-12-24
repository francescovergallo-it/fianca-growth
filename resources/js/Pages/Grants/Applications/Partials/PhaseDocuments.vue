<script setup>
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    phases: { type: Array, required: true },
    openable: { type: Array, default: () => [] },
    canUpdate: { type: Boolean, default: false },
    canOpen: { type: Boolean, default: false },
    statusClasses: { type: Function, required: true },
});

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '—');

const groups = computed(() =>
    props.phases.map((phase) => ({
        ...phase,
        items: props.application.documents.filter((document) => document.phase === phase.key),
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
                    Il cliente legge che stiamo preparando l'elenco. Appena il bando è pronto arrivano qui da soli.
                </template>
                <Link
                    :href="route('grant-programs.show', application.grant_program_id)"
                    class="font-medium text-growth-700 underline"
                    >Apri il bando</Link
                >
            </p>
            <p v-else-if="!group.items.length" class="mt-2 text-sm text-gray-600">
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
                    </div>

                    <p v-if="document.client_document_title" class="mt-1 text-xs text-gray-600">
                        Collegato: {{ document.client_document_title
                        }}<span v-if="document.expires_at">, scade il {{ formatDate(document.expires_at) }}</span>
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
                </li>
            </ul>
        </section>

        <div v-if="canOpen && openable.length" class="flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4">
            <SecondaryButton v-for="item in openable" :key="item.phase" type="button" @click="openPhase(item.phase)">
                Apri {{ item.label }}
            </SecondaryButton>
            <p class="text-sm text-gray-600">Il cliente vede i documenti di una fase solo dopo che è aperta.</p>
        </div>
    </div>
</template>
