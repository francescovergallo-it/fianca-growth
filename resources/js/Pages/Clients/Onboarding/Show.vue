<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    onboarding: { type: Object, default: null },
    statusOptions: { type: Object, required: true },
    clientTexts: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatDateTime = (value) =>
    value
        ? new Date(value).toLocaleString('it-IT', {
              dateStyle: 'short',
              timeStyle: 'short',
          })
        : '—';

const start = () =>
    router.post(route('clients.onboarding.start', props.client.id));

const targetStatus = ref(props.onboarding?.suggested_next || '');
const advanceNote = ref('');

const advance = () =>
    router.post(
        route('clients.onboarding.advance', [
            props.client.id,
            props.onboarding.id,
        ]),
        { status: targetStatus.value, note: advanceNote.value || null },
        {
            preserveScroll: true,
            onSuccess: () => {
                advanceNote.value = '';
            },
        },
    );

const appointmentAt = ref('');

const confirmAppointment = () =>
    router.post(
        route('clients.onboarding.appointment', [
            props.client.id,
            props.onboarding.id,
        ]),
        { appointment_at: appointmentAt.value || null },
        { preserveScroll: true },
    );

const refreshDocuments = () =>
    router.post(
        route('clients.onboarding.documents', [
            props.client.id,
            props.onboarding.id,
        ]),
        {},
        { preserveScroll: true },
    );

const selectedClientText = computed(
    () => props.clientTexts[targetStatus.value] || null,
);
</script>

<template>
    <Head :title="`Avvio · ${client.company_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Percorso di avvio
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ client.company_name }}
                    </h2>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('clients.profile.show', client.id)">
                        <SecondaryButton>Scheda azienda</SecondaryButton>
                    </Link>
                    <Link :href="route('clients.documents.index', client.id)">
                        <SecondaryButton>Archivio documenti</SecondaryButton>
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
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

                <!-- Non avviato -->
                <div
                    v-if="!onboarding"
                    class="rounded-lg bg-white p-6 text-center shadow-sm"
                >
                    <p class="text-sm text-gray-600">
                        Nessun percorso di avvio aperto per questa azienda.
                    </p>
                    <PrimaryButton
                        v-if="can.manage"
                        class="mt-4"
                        type="button"
                        @click="start"
                    >
                        Apri il percorso di avvio
                    </PrimaryButton>
                    <p class="mt-2 text-xs text-gray-500">
                        Prepara la checklist dei documenti base e collega
                        quelli già presenti in archivio.
                    </p>
                </div>

                <template v-else>
                    <!-- Stato -->
                    <div class="rounded-lg bg-white p-6 shadow-sm">
                        <div
                            class="flex flex-wrap items-start justify-between gap-4"
                        >
                            <div>
                                <h3 class="text-base font-semibold text-gray-800">
                                    {{ onboarding.status_label }}
                                </h3>
                                <p class="mt-1 text-sm text-gray-500">
                                    Passo {{ onboarding.step }} di
                                    {{ onboarding.total_steps }}
                                </p>
                            </div>
                            <p class="text-sm text-gray-500">
                                Responsabile:
                                {{ onboarding.owner_name || 'non assegnato' }}
                            </p>
                        </div>

                        <div
                            class="mt-3 h-2 w-full overflow-hidden rounded-full bg-gray-200"
                        >
                            <div
                                class="h-2 rounded-full bg-indigo-500"
                                :style="{
                                    width: onboarding.progress_percent + '%',
                                }"
                            ></div>
                        </div>

                        <!--
                            Il testo che legge il cliente, accanto a quello
                            interno: «analisi_iniziale» non dice niente a un
                            imprenditore, e vederli affiancati è l'unico modo
                            per accorgersi se il secondo è scritto male.
                        -->
                        <div
                            class="mt-4 rounded-md bg-sky-50 px-4 py-3 text-sm text-sky-900"
                        >
                            <p class="font-medium">
                                Il cliente legge:
                                «{{ onboarding.client_status_label }}»
                            </p>
                            <p class="mt-1">
                                {{ onboarding.client_status_description }}
                            </p>
                        </div>

                        <div v-if="can.manage" class="mt-5 border-t pt-5">
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div>
                                    <InputLabel
                                        for="status"
                                        value="Porta il percorso a"
                                    />
                                    <select
                                        id="status"
                                        v-model="targetStatus"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option value="">Seleziona</option>
                                        <option
                                            v-for="(
                                                label, value
                                            ) in statusOptions"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                    <p
                                        v-if="onboarding.suggested_next_label"
                                        class="mt-1 text-xs text-gray-500"
                                    >
                                        Consigliato:
                                        {{ onboarding.suggested_next_label }}
                                    </p>
                                </div>
                                <div class="sm:col-span-2">
                                    <InputLabel
                                        for="note"
                                        value="Nota interna (facoltativa)"
                                    />
                                    <TextInput
                                        id="note"
                                        v-model="advanceNote"
                                        class="mt-1 block w-full"
                                    />
                                </div>
                            </div>

                            <p
                                v-if="selectedClientText"
                                class="mt-3 rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-700"
                            >
                                Dopo il passaggio il cliente leggerà:
                                «{{ selectedClientText.label }} —
                                {{ selectedClientText.description }}»
                            </p>

                            <PrimaryButton
                                class="mt-3"
                                type="button"
                                :disabled="!targetStatus"
                                @click="advance"
                            >
                                Aggiorna il percorso
                            </PrimaryButton>
                        </div>
                    </div>

                    <!-- Appuntamento -->
                    <div class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">
                            Appuntamento
                        </h3>

                        <dl class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
                            <div>
                                <dt class="text-gray-500">
                                    Proposto dal cliente
                                </dt>
                                <dd class="font-medium text-gray-800">
                                    {{
                                        formatDateTime(
                                            onboarding.appointment_proposed_at,
                                        )
                                    }}
                                </dd>
                                <dd
                                    v-if="onboarding.appointment_proposal_note"
                                    class="mt-1 text-xs text-gray-600"
                                >
                                    {{ onboarding.appointment_proposal_note }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-gray-500">
                                    Confermato dallo studio
                                </dt>
                                <dd class="font-medium text-gray-800">
                                    {{
                                        formatDateTime(
                                            onboarding.appointment_at,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>

                        <!--
                            Due date distinte: una proposta non è un
                            appuntamento preso, e confonderle farebbe mancare
                            qualcuno all'incontro.
                        -->
                        <div
                            v-if="onboarding.has_pending_proposal"
                            class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            Il cliente ha proposto una data e attende conferma.
                            Finché non confermi, l'appuntamento
                            <strong>non è fissato</strong>.
                        </div>

                        <div v-if="can.manage" class="mt-4">
                            <InputLabel
                                for="appointment_at"
                                value="Data confermata (vuoto = conferma quella proposta)"
                            />
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <TextInput
                                    id="appointment_at"
                                    v-model="appointmentAt"
                                    type="datetime-local"
                                    class="block"
                                />
                                <InputError class="mt-2" :message="$page.props.errors.appointment_at" />
                                <PrimaryButton
                                    type="button"
                                    @click="confirmAppointment"
                                >
                                    Confermo
                                </PrimaryButton>
                            </div>
                        </div>

                        <p class="mt-3 text-xs text-gray-500">
                            La creazione automatica dell'evento su Google
                            Calendar è predisposta ma non attiva: è una
                            decisione ancora da prendere.
                        </p>
                    </div>

                    <!-- Documenti base -->
                    <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                        <div
                            class="flex flex-wrap items-center justify-between gap-3 border-b px-6 py-4"
                        >
                            <div>
                                <h3 class="text-base font-semibold text-gray-800">
                                    Documenti base
                                </h3>
                                <p class="mt-1 text-sm text-gray-500">
                                    Servono a capire a quali bandi l'azienda
                                    può accedere, prima di sceglierne uno.
                                </p>
                            </div>
                            <SecondaryButton
                                v-if="can.manage"
                                type="button"
                                @click="refreshDocuments"
                            >
                                Rileggi l'archivio
                            </SecondaryButton>
                        </div>

                        <div
                            v-if="onboarding.missing_mandatory.length"
                            class="border-b bg-amber-50 px-6 py-3 text-sm text-amber-900"
                        >
                            Mancano {{ onboarding.missing_mandatory.length }}
                            documenti obbligatori:
                            {{ onboarding.missing_mandatory.join(', ') }}.
                        </div>

                        <ul class="divide-y divide-gray-100">
                            <li
                                v-for="document in onboarding.documents"
                                :key="document.id"
                                class="px-6 py-3"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-sm text-gray-800">{{
                                        document.title
                                    }}</span>
                                    <span
                                        class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                        :class="
                                            document.is_satisfied
                                                ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                                : 'bg-amber-50 text-amber-800 ring-amber-200'
                                        "
                                    >
                                        {{ document.client_status_label }}
                                    </span>
                                    <span
                                        v-if="!document.is_mandatory"
                                        class="text-xs text-gray-500"
                                        >facoltativo</span
                                    >
                                </div>
                                <p
                                    v-if="document.client_instructions"
                                    class="mt-1 text-xs text-gray-600"
                                >
                                    {{ document.client_instructions }}
                                </p>
                            </li>

                            <li
                                v-if="onboarding.documents.length === 0"
                                class="px-6 py-8 text-center text-sm text-gray-500"
                            >
                                Nessun documento base configurato nel catalogo
                                dei tipi.
                            </li>
                        </ul>
                    </div>

                    <div
                        v-if="onboarding.client_notes"
                        class="rounded-lg bg-white p-6 shadow-sm"
                    >
                        <h3 class="text-base font-semibold text-gray-800">
                            Cosa ha scritto il cliente
                        </h3>
                        <p class="mt-2 whitespace-pre-line text-sm text-gray-700">
                            {{ onboarding.client_notes }}
                        </p>
                    </div>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
