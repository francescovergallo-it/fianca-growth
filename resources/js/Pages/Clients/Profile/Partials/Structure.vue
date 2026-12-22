<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    clientId: { type: Number, required: true },
    structure: { type: Object, required: true },
    linkableClients: { type: Array, default: () => [] },
    archiveDocuments: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
});

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const formatPercent = (value) =>
    value === null || value === undefined
        ? '—'
        : `${Number(value).toLocaleString('it-IT', { maximumFractionDigits: 2 })}%`;

// ---------------------------------------------------------------- persone

const showPersonForm = ref(false);
const editingPersonId = ref(null);

const emptyPerson = () => ({
    full_name: '',
    fiscal_code: '',
    is_legal_representative: false,
    is_administrator: false,
    is_shareholder: false,
    role_title: '',
    ownership_percent: '',
    identity_document_type: '',
    identity_document_number: '',
    identity_document_expires_at: '',
    identity_document_id: '',
    email: '',
    phone: '',
    notes: '',
});

const personForm = useForm(emptyPerson());

const openNewPerson = () => {
    editingPersonId.value = null;
    personForm.defaults(emptyPerson());
    personForm.reset();
    personForm.clearErrors();
    showPersonForm.value = true;
};

const openEditPerson = (person) => {
    editingPersonId.value = person.id;
    personForm.clearErrors();
    Object.assign(personForm, {
        full_name: person.full_name ?? '',
        fiscal_code: person.fiscal_code ?? '',
        is_legal_representative: person.is_legal_representative,
        is_administrator: person.is_administrator,
        is_shareholder: person.is_shareholder,
        role_title: person.role_title ?? '',
        ownership_percent: person.ownership_percent ?? '',
        identity_document_type: person.identity_document_type ?? '',
        identity_document_number: person.identity_document_number ?? '',
        identity_document_expires_at: person.identity_document_expires_at ?? '',
        identity_document_id: person.identity_document_id ?? '',
        email: person.email ?? '',
        phone: person.phone ?? '',
        notes: person.notes ?? '',
    });
    showPersonForm.value = true;
};

const submitPerson = () => {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            showPersonForm.value = false;
            editingPersonId.value = null;
            personForm.reset();
        },
    };

    if (editingPersonId.value) {
        personForm.put(
            route('clients.profile.people.update', [
                props.clientId,
                editingPersonId.value,
            ]),
            options,
        );
        return;
    }

    personForm.post(route('clients.profile.people.store', props.clientId), options);
};

const removePerson = (person) => {
    router.delete(
        route('clients.profile.people.destroy', [props.clientId, person.id]),
        { preserveScroll: true },
    );
};

// --------------------------------------------------------- partecipazioni

const showParticipationForm = ref(false);

const participationForm = useForm({
    participated_name: '',
    participated_vat_number: '',
    participated_client_id: '',

    // Il verso: `out` = la nostra azienda possiede l'altra, `in` = l'altra
    // possiede la nostra. Senza il secondo caso, un cliente controllato da
    // una grande impresa risultava autonomo e restava micro.
    direction: 'out',

    ownership_percent: '',

    // I voti si lasciano vuoti quando seguono le quote: vuoto significa
    // «non dichiarato», e il sistema non li assume uguali al capitale.
    voting_percent: '',

    relation_type: '',
    has_control: '',
    is_public_entity: false,
    investor_exception: '',
    source_document_id: '',
    notes: '',
});

const investorExceptions = {
    societa_pubblica_partecipazione: 'Società pubblica di partecipazione',
    venture_capital: 'Società di venture capital',
    business_angel: 'Business angel (entro 1.250.000 €)',
    universita_ricerca: 'Università o centro di ricerca senza scopo di lucro',
    investitore_istituzionale: 'Investitore istituzionale',
    ente_locale_piccolo: 'Ente locale piccolo (bilancio < 10 mln, < 5.000 abitanti)',
};

// Collegando un'azienda in anagrafica il nome si compila da sé: è il
// collegamento che conta, il nome scritto a mano resta solo come dichiarato.
const onLinkedClientChange = () => {
    const linked = props.linkableClients.find(
        (item) => String(item.id) === String(participationForm.participated_client_id),
    );

    if (linked && !participationForm.participated_name) {
        participationForm.participated_name = linked.company_name;
    }
};

const submitParticipation = () => {
    participationForm.post(
        route('clients.profile.participations.store', props.clientId),
        {
            preserveScroll: true,
            onSuccess: () => {
                showParticipationForm.value = false;
                participationForm.reset();
            },
        },
    );
};

const removeParticipation = (participation) => {
    router.delete(
        route('clients.profile.participations.destroy', [
            props.clientId,
            participation.id,
        ]),
        { preserveScroll: true },
    );
};

// ---------------------------------------------------------------- avvisi

const identity = computed(() => props.structure.identity ?? {});
const aggregation = computed(() => props.structure.aggregation ?? {});

const hasIdentityProblem = computed(
    () =>
        (identity.value.expired?.length ?? 0) > 0 ||
        (identity.value.expiring?.length ?? 0) > 0 ||
        (identity.value.missing?.length ?? 0) > 0,
);
</script>

<template>
    <div class="space-y-4">
        <!-- Documenti d'identità: il motivo per cui questa sezione esiste -->
        <div
            v-if="hasIdentityProblem"
            class="rounded-lg border border-amber-200 bg-amber-50 p-4"
        >
            <h3 class="text-sm font-semibold text-amber-900">
                Documenti d'identità da sistemare
            </h3>
            <ul class="mt-2 space-y-1 text-sm text-amber-800">
                <li v-if="identity.expired?.length">
                    <span class="font-medium">Scaduti:</span>
                    {{ identity.expired.join(', ') }}
                </li>
                <li v-if="identity.expiring?.length">
                    <span class="font-medium">
                        In scadenza entro {{ structure.identity_warning_days }} giorni:
                    </span>
                    {{ identity.expiring.join(', ') }}
                </li>
                <li v-if="identity.missing?.length">
                    <span class="font-medium">Senza scadenza registrata:</span>
                    {{ identity.missing.join(', ') }}
                </li>
            </ul>
            <p class="mt-2 text-xs text-amber-700">
                Quasi ogni bando chiede il documento d'identità di amministratori e
                soci. Scaduto uno, la domanda si ferma — e rifarlo richiede
                settimane.
            </p>
        </div>

        <!-- Soggetti -->
        <div class="rounded-lg bg-white p-4 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h3 class="text-base font-semibold text-gray-900">
                        Amministratori e soci
                    </h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Persone fisiche. Le società socie si registrano fra le
                        partecipazioni, qui sotto.
                    </p>
                </div>
                <SecondaryButton
                    v-if="canManage"
                    type="button"
                    @click="openNewPerson"
                >
                    Aggiungi soggetto
                </SecondaryButton>
            </div>

            <div v-if="structure.people.length" class="mt-4 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase text-gray-500">
                            <th class="py-2 pr-3">Nome</th>
                            <th class="py-2 pr-3">Ruolo</th>
                            <th class="py-2 pr-3 text-right">Quota</th>
                            <th class="py-2 pr-3">Documento</th>
                            <th class="py-2 pr-3">Scadenza</th>
                            <th class="py-2 pr-3">Fonte</th>
                            <th v-if="canManage" class="py-2 text-right">Azioni</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-for="person in structure.people" :key="person.id">
                            <td class="py-2 pr-3">
                                <div class="font-medium text-gray-900">
                                    {{ person.full_name }}
                                </div>
                                <div v-if="person.fiscal_code" class="text-xs text-gray-500">
                                    {{ person.fiscal_code }}
                                </div>
                            </td>
                            <td class="py-2 pr-3 text-gray-700">
                                {{ person.roles_label }}
                                <div v-if="person.role_title" class="text-xs text-gray-500">
                                    {{ person.role_title }}
                                </div>
                            </td>
                            <td class="py-2 pr-3 text-right text-gray-700">
                                {{ person.is_shareholder ? formatPercent(person.ownership_percent) : '—' }}
                            </td>
                            <td class="py-2 pr-3 text-gray-700">
                                {{ person.identity_document_type_label || '—' }}
                                <div
                                    v-if="person.identity_document_title"
                                    class="text-xs text-gray-500"
                                >
                                    {{ person.identity_document_title }}
                                </div>
                            </td>
                            <td class="py-2 pr-3">
                                <span
                                    :class="[
                                        person.identity_expired
                                            ? 'font-semibold text-rose-700'
                                            : person.identity_expiring
                                              ? 'font-semibold text-amber-700'
                                              : 'text-gray-700',
                                    ]"
                                >
                                    {{ formatDate(person.identity_document_expires_at) }}
                                </span>
                                <span
                                    v-if="person.identity_expired"
                                    class="ml-1 text-xs text-rose-700"
                                    >scaduto</span
                                >
                            </td>
                            <td class="py-2 pr-3 text-xs text-gray-500">
                                {{ person.source }}
                                <div v-if="person.source_document_title">
                                    {{ person.source_document_title }}
                                </div>
                            </td>
                            <td v-if="canManage" class="py-2 text-right">
                                <button
                                    type="button"
                                    class="text-xs text-indigo-700 underline"
                                    @click="openEditPerson(person)"
                                >
                                    modifica
                                </button>
                                <button
                                    type="button"
                                    class="ml-3 text-xs text-rose-700 underline"
                                    @click="removePerson(person)"
                                >
                                    elimina
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <p
                    v-if="structure.shareholding.people_count"
                    class="mt-2 text-xs text-gray-500"
                >
                    Quote dei soci persona fisica:
                    {{ formatPercent(structure.shareholding.people_percent) }}.
                    {{ structure.shareholding.note }}
                </p>
            </div>

            <p v-else class="mt-4 text-sm text-gray-500">
                Nessun soggetto registrato. Finché non ci sono, non si può sapere
                di chi servono i documenti d'identità.
            </p>

            <!-- Form soggetto -->
            <form
                v-if="showPersonForm"
                class="mt-4 space-y-3 rounded-md border border-gray-200 p-4"
                @submit.prevent="submitPerson"
            >
                <div class="grid gap-3 md:grid-cols-2">
                    <div>
                        <InputLabel for="full_name" value="Nome e cognome" />
                        <TextInput
                            id="full_name"
                            v-model="personForm.full_name"
                            class="mt-1 block w-full"
                            required
                        />
                        <InputError :message="personForm.errors.full_name" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel for="fiscal_code" value="Codice fiscale" />
                        <TextInput
                            id="fiscal_code"
                            v-model="personForm.fiscal_code"
                            class="mt-1 block w-full"
                        />
                        <InputError :message="personForm.errors.fiscal_code" class="mt-1" />
                    </div>
                </div>

                <div class="flex flex-wrap gap-4 text-sm text-gray-700">
                    <label class="flex items-center gap-2">
                        <input
                            v-model="personForm.is_legal_representative"
                            type="checkbox"
                            class="rounded border-gray-300"
                        />
                        Legale rappresentante
                    </label>
                    <label class="flex items-center gap-2">
                        <input
                            v-model="personForm.is_administrator"
                            type="checkbox"
                            class="rounded border-gray-300"
                        />
                        Amministratore
                    </label>
                    <label class="flex items-center gap-2">
                        <input
                            v-model="personForm.is_shareholder"
                            type="checkbox"
                            class="rounded border-gray-300"
                        />
                        Socio
                    </label>
                </div>

                <div class="grid gap-3 md:grid-cols-2">
                    <div>
                        <InputLabel for="role_title" value="Carica (facoltativo)" />
                        <TextInput
                            id="role_title"
                            v-model="personForm.role_title"
                            class="mt-1 block w-full"
                            placeholder="Amministratore unico"
                        />
                    </div>
                    <div v-if="personForm.is_shareholder">
                        <InputLabel for="ownership_percent" value="Quota (%)" />
                        <TextInput
                            id="ownership_percent"
                            v-model="personForm.ownership_percent"
                            class="mt-1 block w-full"
                            inputmode="decimal"
                        />
                        <InputError
                            :message="personForm.errors.ownership_percent"
                            class="mt-1"
                        />
                    </div>
                </div>

                <div class="grid gap-3 md:grid-cols-3">
                    <div>
                        <InputLabel
                            for="identity_document_type"
                            value="Documento d'identità"
                        />
                        <select
                            id="identity_document_type"
                            v-model="personForm.identity_document_type"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        >
                            <option value="">—</option>
                            <option
                                v-for="(label, value) in structure.document_types"
                                :key="value"
                                :value="value"
                            >
                                {{ label }}
                            </option>
                        </select>
                    </div>
                    <div>
                        <InputLabel
                            for="identity_document_number"
                            value="Numero"
                        />
                        <TextInput
                            id="identity_document_number"
                            v-model="personForm.identity_document_number"
                            class="mt-1 block w-full"
                        />
                    </div>
                    <div>
                        <InputLabel
                            for="identity_document_expires_at"
                            value="Scadenza"
                        />
                        <TextInput
                            id="identity_document_expires_at"
                            v-model="personForm.identity_document_expires_at"
                            type="date"
                            min="1900-01-01"
                            max="9999-12-31"
                            class="mt-1 block w-full"
                        />
                        <InputError
                            :message="personForm.errors.identity_document_expires_at"
                            class="mt-1"
                        />
                    </div>
                </div>

                <div>
                    <InputLabel
                        for="identity_document_id"
                        value="File in archivio (facoltativo)"
                    />
                    <select
                        id="identity_document_id"
                        v-model="personForm.identity_document_id"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    >
                        <option value="">—</option>
                        <option
                            v-for="document in archiveDocuments"
                            :key="document.id"
                            :value="document.id"
                        >
                            {{ document.title }}
                        </option>
                    </select>
                    <p class="mt-1 text-xs text-gray-500">
                        Collegare il file evita di cercarlo in archivio quando serve
                        allegarlo a una domanda.
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <PrimaryButton :disabled="personForm.processing">
                        {{ editingPersonId ? 'Salva modifiche' : 'Aggiungi' }}
                    </PrimaryButton>
                    <SecondaryButton type="button" @click="showPersonForm = false">
                        Annulla
                    </SecondaryButton>
                </div>
            </form>
        </div>

        <!-- Partecipazioni -->
        <div class="rounded-lg bg-white p-4 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h3 class="text-base font-semibold text-gray-900">
                        Partecipazioni
                    </h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Società partecipate da questa azienda. Fonte tipica: la nota
                        integrativa del bilancio, sezione partecipate e controllate.
                    </p>
                </div>
                <SecondaryButton
                    v-if="canManage"
                    type="button"
                    @click="showParticipationForm = !showParticipationForm"
                >
                    Aggiungi partecipazione
                </SecondaryButton>
            </div>

            <div
                class="mt-3 rounded-md border border-sky-200 bg-sky-50 p-3 text-xs text-sky-900"
            >
                {{ aggregation.notice }}
                <span v-if="aggregation.unlinked_count" class="mt-1 block font-medium">
                    {{ aggregation.unlinked_count }} partecipazion{{
                        aggregation.unlinked_count === 1 ? 'e' : 'i'
                    }}
                    non collegat{{ aggregation.unlinked_count === 1 ? 'a' : 'e' }} a
                    un'anagrafica ({{ aggregation.unlinked_names.join(', ') }}): di
                    quelle società non abbiamo i dati, quindi il calcolo aggregato
                    resta INCOMPLETO e la classe dimensionale continua a essere
                    quella della singola impresa.
                </span>
            </div>

            <div v-if="structure.participations.length" class="mt-4 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase text-gray-500">
                            <th class="py-2 pr-3">Società partecipata</th>
                            <th class="py-2 pr-3 text-right">Quota</th>
                            <th class="py-2 pr-3">Rapporto</th>
                            <th class="py-2 pr-3">Anagrafica</th>
                            <th class="py-2 pr-3">Fonte</th>
                            <th v-if="canManage" class="py-2 text-right">Azioni</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr
                            v-for="participation in structure.participations"
                            :key="participation.id"
                        >
                            <td class="py-2 pr-3">
                                <Link
                                    v-if="participation.is_linked"
                                    :href="
                                        route(
                                            'clients.profile.show',
                                            participation.participated_client_id,
                                        )
                                    "
                                    class="font-medium text-indigo-700 underline"
                                >
                                    {{ participation.participated_name }}
                                </Link>
                                <span v-else class="font-medium text-gray-900">
                                    {{ participation.participated_name }}
                                </span>
                                <div
                                    v-if="participation.participated_vat_number"
                                    class="text-xs text-gray-500"
                                >
                                    {{ participation.participated_vat_number }}
                                </div>
                            </td>
                            <td class="py-2 pr-3 text-right text-gray-700">
                                {{ formatPercent(participation.ownership_percent) }}
                            </td>
                            <td class="py-2 pr-3 text-gray-700">
                                {{ participation.relation_label || 'da valutare' }}
                                <div
                                    v-if="participation.has_control"
                                    class="text-xs text-gray-500"
                                >
                                    con controllo
                                </div>
                            </td>
                            <td class="py-2 pr-3">
                                <span
                                    v-if="participation.is_linked"
                                    class="text-xs text-emerald-700"
                                    >collegata</span
                                >
                                <span v-else class="text-xs text-amber-700"
                                    >non in anagrafica</span
                                >
                            </td>
                            <td class="py-2 pr-3 text-xs text-gray-500">
                                {{ participation.source }}
                                <div v-if="participation.source_document_title">
                                    {{ participation.source_document_title }}
                                </div>
                            </td>
                            <td v-if="canManage" class="py-2 text-right">
                                <button
                                    type="button"
                                    class="text-xs text-rose-700 underline"
                                    @click="removeParticipation(participation)"
                                >
                                    elimina
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p v-else class="mt-4 text-sm text-gray-500">
                Nessuna partecipazione registrata.
            </p>

            <div
                v-if="structure.participated_by.length"
                class="mt-4 rounded-md bg-gray-50 p-3"
            >
                <h4 class="text-sm font-semibold text-gray-800">
                    Società che partecipano a questa azienda
                </h4>
                <ul class="mt-1 space-y-1 text-sm text-gray-700">
                    <li
                        v-for="row in structure.participated_by"
                        :key="row.id"
                    >
                        <Link
                            :href="route('clients.profile.show', row.owner_client_id)"
                            class="text-indigo-700 underline"
                            >{{ row.owner_name }}</Link
                        >
                        — {{ formatPercent(row.ownership_percent) }}
                    </li>
                </ul>
            </div>

            <!-- Form partecipazione -->
            <form
                v-if="showParticipationForm"
                class="mt-4 space-y-3 rounded-md border border-gray-200 p-4"
                @submit.prevent="submitParticipation"
            >
                <div class="grid gap-3 md:grid-cols-2">
                    <div>
                        <InputLabel
                            for="participated_client_id"
                            value="Azienda in anagrafica"
                        />
                        <select
                            id="participated_client_id"
                            v-model="participationForm.participated_client_id"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            @change="onLinkedClientChange"
                        >
                            <option value="">— non in anagrafica —</option>
                            <option
                                v-for="item in linkableClients"
                                :key="item.id"
                                :value="item.id"
                            >
                                {{ item.company_name }}
                            </option>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">
                            Collegandola, i suoi dati entrano nel dimensionamento
                            aggregato: senza il collegamento il gruppo resta
                            incompleto e la classe non si calcola sul gruppo.
                        </p>
                    </div>
                    <div>
                        <InputLabel
                            for="participated_name"
                            value="Denominazione (come da documento)"
                        />
                        <TextInput
                            id="participated_name"
                            v-model="participationForm.participated_name"
                            class="mt-1 block w-full"
                            required
                        />
                        <InputError
                            :message="participationForm.errors.participated_name"
                            class="mt-1"
                        />
                    </div>
                </div>

                <div class="grid gap-3 md:grid-cols-3">
                    <div>
                        <InputLabel for="participation_direction" value="Verso" />
                        <select
                            id="participation_direction"
                            v-model="participationForm.direction"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        >
                            <option value="out">
                                questa azienda possiede l'altra
                            </option>
                            <option value="in">
                                l'altra possiede questa azienda
                            </option>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">
                            Le partecipazioni in entrata contano quanto quelle in
                            uscita: un'azienda controllata da una grande non è una
                            micro.
                        </p>
                    </div>
                    <div>
                        <InputLabel for="participation_percent" value="Quota di capitale (%)" />
                        <TextInput
                            id="participation_percent"
                            v-model="participationForm.ownership_percent"
                            class="mt-1 block w-full"
                            inputmode="decimal"
                            required
                        />
                        <InputError
                            :message="participationForm.errors.ownership_percent"
                            class="mt-1"
                        />
                    </div>
                    <div>
                        <InputLabel for="voting_percent" value="Diritti di voto (%)" />
                        <TextInput
                            id="voting_percent"
                            v-model="participationForm.voting_percent"
                            class="mt-1 block w-full"
                            inputmode="decimal"
                        />
                        <InputError
                            :message="participationForm.errors.voting_percent"
                            class="mt-1"
                        />
                        <p class="mt-1 text-xs text-gray-500">
                            Solo se differiscono dalle quote: conta la più alta
                            delle due. Vuoto = non dichiarati.
                        </p>
                    </div>
                    <div>
                        <InputLabel
                            for="participated_vat_number"
                            value="Partita IVA"
                        />
                        <TextInput
                            id="participated_vat_number"
                            v-model="participationForm.participated_vat_number"
                            class="mt-1 block w-full"
                        />
                    </div>
                    <div>
                        <InputLabel for="relation_type" value="Rapporto" />
                        <select
                            id="relation_type"
                            v-model="participationForm.relation_type"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        >
                            <option value="">da valutare</option>
                            <option
                                v-for="(label, value) in structure.relation_types"
                                :key="value"
                                :value="value"
                            >
                                {{ label }}
                            </option>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">
                            Lo decide una persona: la percentuale da sola non basta.
                        </p>
                    </div>
                </div>

                <div class="grid gap-3 md:grid-cols-2">
                    <div>
                        <label class="flex items-start gap-2 text-sm text-gray-700">
                            <input
                                v-model="participationForm.is_public_entity"
                                type="checkbox"
                                class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            />
                            <span>
                                È un ente pubblico
                                <span class="block text-xs text-gray-500">
                                    Dal 25% in entrata l'impresa NON è una PMI,
                                    qualunque siano i dati dimensionali.
                                </span>
                            </span>
                        </label>
                    </div>
                    <div>
                        <InputLabel
                            for="investor_exception"
                            value="Investitore escluso (facoltativo)"
                        />
                        <select
                            id="investor_exception"
                            v-model="participationForm.investor_exception"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        >
                            <option value="">nessuna eccezione</option>
                            <option
                                v-for="(label, value) in investorExceptions"
                                :key="value"
                                :value="value"
                            >
                                {{ label }}
                            </option>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">
                            Questi investitori, fino al 50%, non rendono associata
                            l'impresa e non entrano nei dati di gruppo.
                        </p>
                    </div>
                </div>

                <div>
                    <InputLabel
                        for="participation_source_document"
                        value="Documento di origine (facoltativo)"
                    />
                    <select
                        id="participation_source_document"
                        v-model="participationForm.source_document_id"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    >
                        <option value="">—</option>
                        <option
                            v-for="document in archiveDocuments"
                            :key="document.id"
                            :value="document.id"
                        >
                            {{ document.title }}
                        </option>
                    </select>
                </div>

                <div class="flex items-center gap-2">
                    <PrimaryButton :disabled="participationForm.processing">
                        Aggiungi
                    </PrimaryButton>
                    <SecondaryButton
                        type="button"
                        @click="showParticipationForm = false"
                    >
                        Annulla
                    </SecondaryButton>
                </div>
            </form>
        </div>
    </div>
</template>
