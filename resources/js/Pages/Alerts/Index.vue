<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    alerts: { type: Object, required: true },
    filters: { type: Object, required: true },
    counts: { type: Object, required: true },
    statusOptions: { type: Object, required: true },
    typeOptions: { type: Object, required: true },
    severityOptions: { type: Object, required: true },
    clients: { type: Array, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const isClientUser = computed(() => page.props.auth.can.is_client);
const canAdminister = computed(() => page.props.auth.can.administer);

const status = ref(props.filters.status || '');
const type = ref(props.filters.type || '');
const severity = ref(props.filters.severity || '');
const clientId = ref(props.filters.client_id || '');
const onlyMine = ref(Boolean(props.filters.only_mine));

const applyFilters = () => {
    router.get(
        route('alerts.index'),
        {
            status: status.value || undefined,
            type: type.value || undefined,
            severity: severity.value || undefined,
            client_id: clientId.value || undefined,
            only_mine: onlyMine.value ? 1 : undefined,
        },
        { preserveState: true, replace: true },
    );
};

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : null;

const take = (id) =>
    router.post(route('alerts.take', id), {}, { preserveScroll: true });

const resolvingId = ref(null);
const resolveNote = ref('');

const resolve = (id) =>
    router.post(
        route('alerts.resolve', id),
        { note: resolveNote.value || null },
        {
            preserveScroll: true,
            onSuccess: () => {
                resolvingId.value = null;
                resolveNote.value = '';
            },
        },
    );

const ignoringId = ref(null);
const ignoreReason = ref('');

const ignore = (id) =>
    router.post(
        route('alerts.ignore', id),
        { reason: ignoreReason.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                ignoringId.value = null;
                ignoreReason.value = '';
            },
        },
    );

const refreshAlerts = () =>
    router.post(route('alerts.refresh'), {}, { preserveScroll: true });
</script>

<template>
    <Head title="Avvisi" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ isClientUser ? 'Cosa ci serve da voi' : 'Avvisi e scadenze' }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{
                            isClientUser
                                ? 'Qui compare solo ciò su cui potete agire.'
                                : 'Gli avvisi rientrati si chiudono da soli: quelli che restano sono da gestire.'
                        }}
                    </p>
                </div>
                <SecondaryButton
                    v-if="canAdminister"
                    type="button"
                    @click="refreshAlerts"
                >
                    Ricalcola ora
                </SecondaryButton>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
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

                <!-- Contatori -->
                <div
                    v-if="!isClientUser"
                    class="grid grid-cols-2 gap-4 lg:grid-cols-4"
                >
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Aperti
                        </p>
                        <p class="text-2xl font-semibold text-gray-800">
                            {{ counts.open }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Da sbloccare
                        </p>
                        <p class="text-2xl font-semibold text-rose-700">
                            {{ counts.blocking }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Scadenza passata
                        </p>
                        <p class="text-2xl font-semibold text-amber-700">
                            {{ counts.overdue }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Assegnati a me
                        </p>
                        <p class="text-2xl font-semibold text-gray-800">
                            {{ counts.mine }}
                        </p>
                    </div>
                </div>

                <!-- Filtri -->
                <div
                    v-if="!isClientUser"
                    class="rounded-lg bg-white p-4 shadow-sm"
                >
                    <form
                        class="flex flex-wrap items-end gap-3"
                        @submit.prevent="applyFilters"
                    >
                        <div>
                            <InputLabel for="status" value="Stato" />
                            <select
                                id="status"
                                v-model="status"
                                class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Aperti</option>
                                <option
                                    v-for="(label, value) in statusOptions"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="severity" value="Gravità" />
                            <select
                                id="severity"
                                v-model="severity"
                                class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Tutte</option>
                                <option
                                    v-for="(label, value) in severityOptions"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="type" value="Tipo" />
                            <select
                                id="type"
                                v-model="type"
                                class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Tutti</option>
                                <option
                                    v-for="(label, value) in typeOptions"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="client_id" value="Azienda" />
                            <select
                                id="client_id"
                                v-model="clientId"
                                class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Tutte</option>
                                <option
                                    v-for="client in clients"
                                    :key="client.id"
                                    :value="client.id"
                                >
                                    {{ client.company_name }}
                                </option>
                            </select>
                        </div>
                        <label
                            class="flex items-center gap-2 pb-2 text-sm text-gray-700"
                        >
                            <Checkbox v-model:checked="onlyMine" />
                            Solo i miei
                        </label>
                        <PrimaryButton type="submit">Filtra</PrimaryButton>
                    </form>
                </div>

                <!-- Elenco -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="alert in alerts.data"
                            :key="alert.id"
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
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                            :class="alert.severity_classes"
                                        >
                                            {{
                                                alert.blocks_progress
                                                    ? 'Da sbloccare'
                                                    : alert.severity_label
                                            }}
                                        </span>
                                        <span
                                            class="text-sm font-medium text-gray-800"
                                            >{{ alert.type_label }}</span
                                        >
                                        <span
                                            v-if="alert.status !== 'aperto'"
                                            class="text-xs text-gray-500"
                                            >{{ alert.status_label }}</span
                                        >
                                        <span
                                            v-if="alert.is_overdue"
                                            class="inline-flex rounded-full bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
                                            >scadenza passata</span
                                        >
                                    </div>

                                    <p
                                        v-if="!isClientUser"
                                        class="mt-1 text-sm text-gray-700"
                                    >
                                        {{ alert.staff_message }}
                                    </p>
                                    <p v-else class="mt-1 text-sm text-gray-700">
                                        {{ alert.client_message }}
                                    </p>

                                    <p
                                        v-if="!isClientUser"
                                        class="mt-1 text-xs text-gray-500"
                                    >
                                        <Link
                                            v-if="alert.client_id"
                                            :href="
                                                route(
                                                    'clients.show',
                                                    alert.client_id,
                                                )
                                            "
                                            class="text-indigo-600 hover:underline"
                                            >{{ alert.client_name }}</Link
                                        >
                                        <Link
                                            v-if="alert.application_id"
                                            :href="
                                                route(
                                                    'grant-applications.show',
                                                    alert.application_id,
                                                )
                                            "
                                            class="ml-2 text-indigo-600 hover:underline"
                                            >pratica
                                            {{ alert.application_code }}</Link
                                        >
                                        <Link
                                            v-if="alert.type === 'programs_to_validate'"
                                            :href="route('grant-programs.index', { to_validate: 1 })"
                                            class="text-indigo-600 hover:underline"
                                            >Apri i bandi da validare</Link
                                        >
                                        <Link
                                            v-if="alert.type === 'documents_to_recognize'"
                                            :href="route('document-intakes.index')"
                                            class="text-indigo-600 hover:underline"
                                            >Apri i documenti da riconoscere</Link
                                        >
                                        <Link
                                            v-if="alert.program_id"
                                            :href="route('grant-programs.show', alert.program_id)"
                                            class="text-indigo-600 hover:underline"
                                            >{{ alert.program_name }}</Link
                                        >
                                        <span v-if="alert.due_date">
                                            · scadenza
                                            {{ formatDate(alert.due_date) }}
                                        </span>
                                        <span v-if="alert.assignee_name">
                                            · {{ alert.assignee_name }}
                                        </span>
                                    </p>

                                    <!--
                                        Lo staff vede anche il testo che
                                        leggerà il cliente: è l'unico modo per
                                        accorgersi se dice qualcosa di
                                        sbagliato.
                                    -->
                                    <p
                                        v-if="
                                            !isClientUser &&
                                            alert.client_message
                                        "
                                        class="mt-2 rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-900"
                                    >
                                        Il cliente legge:
                                        «{{ alert.client_message }}»
                                    </p>
                                    <p
                                        v-else-if="!isClientUser"
                                        class="mt-1 text-xs text-gray-400"
                                    >
                                        Non visibile al cliente.
                                    </p>

                                    <p
                                        v-if="alert.resolution_note"
                                        class="mt-2 text-xs text-gray-600"
                                    >
                                        Nota: {{ alert.resolution_note }}
                                    </p>
                                </div>

                                <div
                                    v-if="can.manage && alert.status !== 'risolto' && alert.status !== 'ignorato'"
                                    class="flex flex-wrap gap-2"
                                >
                                    <SecondaryButton
                                        v-if="alert.status === 'aperto'"
                                        type="button"
                                        @click="take(alert.id)"
                                    >
                                        Prendo in carico
                                    </SecondaryButton>
                                    <PrimaryButton
                                        type="button"
                                        @click="resolvingId = alert.id"
                                    >
                                        Risolvi
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="ignoringId = alert.id"
                                    >
                                        Ignora
                                    </SecondaryButton>
                                </div>
                            </div>

                            <div
                                v-if="resolvingId === alert.id"
                                class="mt-3 rounded-md border border-gray-200 p-3"
                            >
                                <InputLabel
                                    :for="`note_${alert.id}`"
                                    value="Nota (facoltativa)"
                                />
                                <textarea
                                    :id="`note_${alert.id}`"
                                    v-model="resolveNote"
                                    rows="2"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                ></textarea>
                                <div class="mt-2 flex gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="resolve(alert.id)"
                                    >
                                        Conferma
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="resolvingId = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </div>

                            <div
                                v-if="ignoringId === alert.id"
                                class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3"
                            >
                                <InputLabel
                                    :for="`reason_${alert.id}`"
                                    value="Perché si può ignorare (obbligatorio)"
                                />
                                <textarea
                                    :id="`reason_${alert.id}`"
                                    v-model="ignoreReason"
                                    rows="2"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    placeholder="Es. Il documento è stato già richiesto all'ente, risposta attesa entro il mese."
                                ></textarea>
                                <p class="mt-1 text-xs text-amber-800">
                                    Senza motivazione, chi ritrova l'avviso non
                                    sa che era già stato valutato.
                                </p>
                                <div class="mt-2 flex gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="ignore(alert.id)"
                                    >
                                        Conferma
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="ignoringId = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </div>
                        </li>

                        <li
                            v-if="alerts.data.length === 0"
                            class="px-6 py-12 text-center text-sm text-gray-500"
                        >
                            {{
                                isClientUser
                                    ? 'Non ci serve nulla da voi al momento.'
                                    : 'Nessun avviso aperto.'
                            }}
                        </li>
                    </ul>
                </div>

                <div
                    v-if="alerts.links && alerts.links.length > 3"
                    class="flex flex-wrap gap-1"
                >
                    <Link
                        v-for="link in alerts.links"
                        :key="link.label"
                        :href="link.url || '#'"
                        class="rounded-md px-3 py-1 text-sm"
                        :class="
                            link.active
                                ? 'bg-indigo-600 text-white'
                                : 'bg-white text-gray-700 ring-1 ring-gray-200'
                        "
                        v-html="link.label"
                    />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
