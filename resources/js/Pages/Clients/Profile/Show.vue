<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DocumentRequests from '@/Pages/Clients/Profile/Partials/DocumentRequests.vue';
import Structure from '@/Pages/Clients/Profile/Partials/Structure.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    financials: { type: Array, required: true },
    sizeComputation: { type: Object, default: null },
    deMinimis: { type: Object, required: true },
    capacity: { type: Object, default: () => ({ sectors: {}, assumed_sector_count: 0 }) },
    stateAids: { type: Array, required: true },
    applications: { type: Array, required: true },
    expiringDocuments: { type: Array, required: true },
    balanceDocuments: { type: Array, default: () => [] },
    structure: { type: Object, required: true },
    documentRequests: { type: Object, required: true },
    documentTypes: { type: Array, default: () => [] },
    linkableClients: { type: Array, default: () => [] },
    archiveDocuments: { type: Array, default: () => [] },
    aiConsent: { type: Boolean, default: false },
    options: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
// Riuscito, ma con qualcosa da controllare: un esercizio gia' confermato che
// non e' stato sovrascritto.
const flashWarning = computed(() => page.props.flash?.warning || '');

const formatAmount = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
              maximumFractionDigits: 0,
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const financialForm = useForm({
    year: new Date().getFullYear() - 1,
    revenue: '',
    balance_sheet_total: '',
    employees_ula: '',
    net_profit: '',
    notes: '',
});

const submitFinancial = () => {
    financialForm.post(route('clients.profile.financials.store', props.client.id), {
        preserveScroll: true,
        onSuccess: () => financialForm.reset(),
    });
};

const confirmFinancial = (id) => {
    router.post(
        route('clients.profile.financials.confirm', [props.client.id, id]),
        {},
        { preserveScroll: true },
    );
};

/*
 * Legge i dati di bilancio da un documento in archivio.
 *
 * Si chiede conferma perche' manda il documento intero a un servizio esterno:
 * e' un'azione con un costo e con un'implicazione sui dati, non un filtro.
 */
const extractFinancials = (documentId) => {
    if (
        !confirm(
            'Il bilancio viene mandato al servizio AI per leggerne i dati. ' +
                'I valori estratti resteranno da confermare. Procedo?',
        )
    ) {
        return;
    }

    router.post(
        route('clients.profile.financials.extract', [props.client.id, documentId]),
        {},
        { preserveScroll: true },
    );
};

const sizeNote = ref('');

const confirmSize = () => {
    router.post(
        route('clients.profile.size.confirm', props.client.id),
        { note: sizeNote.value || null },
        { preserveScroll: true },
    );
};

const aidForm = useForm({
    authority: '',
    measure_name: '',
    aid_scheme: 'de_minimis',
    de_minimis_sector: 'general',
    granted_at: '',
    amount: '',
    source: 'manual',
    rna_reference: '',
    grant_application_id: '',
    notes: '',
});

const submitAid = () => {
    aidForm.post(route('clients.profile.aids.store', props.client.id), {
        preserveScroll: true,
        onSuccess: () => aidForm.reset(),
    });
};

const destroyAid = (id) => {
    router.delete(route('clients.profile.aids.destroy', [props.client.id, id]), {
        preserveScroll: true,
    });
};

/*
 * I settori da mostrare.
 *
 * Quelli usati, quelli con domande in corso, e il generale sempre: un settore
 * mai toccato e senza richieste non dice niente, e mostrarlo nasconde quelli
 * che contano.
 */
const capacityRows = computed(() =>
    Object.values(props.capacity.sectors ?? {}).filter(
        (row) =>
            row.used > 0 ||
            row.pending_amount > 0 ||
            row.sector === 'general',
    ),
);

const showAidForm = ref(false);
</script>

<template>
    <Head :title="`Scheda · ${client.company_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Scheda azienda
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ client.company_name }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        <span v-if="client.vat_number"
                            >P.IVA {{ client.vat_number }}</span
                        >
                        <span v-if="client.ateco_code">
                            · ATECO {{ client.ateco_code }}</span
                        >
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('clients.documents.index', client.id)">
                        <SecondaryButton>Archivio documenti</SecondaryButton>
                    </Link>
                    <Link :href="route('clients.opportunities.index', client.id)">
                        <SecondaryButton>Bisogni e opportunità</SecondaryButton>
                    </Link>
                    <Link :href="route('clients.show', client.id)">
                        <SecondaryButton>Anagrafica</SecondaryButton>
                    </Link>
                </div>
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
                <!--
                    Riuscito, ma da leggere: un esercizio già confermato che
                    non è stato sovrascritto, con le differenze trovate.
                -->
                <div
                    v-if="flashWarning"
                    class="rounded-md bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900 ring-1 ring-amber-300"
                >
                    {{ flashWarning }}
                </div>

                <!-- Dimensione d'impresa -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Dimensione d'impresa
                    </h3>

                    <dl class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-gray-500">
                                Dichiarata in anagrafica
                            </dt>
                            <dd class="font-medium text-gray-800">
                                {{ client.company_size_declared }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">
                                Calcolata dai bilanci
                            </dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    client.company_size_computed_label ||
                                    'Dati insufficienti'
                                }}
                                <span
                                    v-if="client.company_size_computed_year"
                                    class="font-normal text-gray-500"
                                >
                                    (esercizio
                                    {{ client.company_size_computed_year }})
                                </span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Verifica</dt>
                            <dd>
                                <span
                                    v-if="client.company_size_verified"
                                    class="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200"
                                >
                                    Verificata il
                                    {{
                                        formatDate(
                                            client.company_size_verified_at,
                                        )
                                    }}
                                </span>
                                <span
                                    v-else
                                    class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                                >
                                    Da verificare
                                </span>
                            </dd>
                        </div>
                    </dl>

                    <!--
                        Il calcolo non è una decisione: imprese associate e
                        collegate vanno valutate da una persona, e il sistema
                        non conosce la compagine societaria.
                    -->
                    <div
                        class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                    >
                        <strong>Il calcolo non basta.</strong> La dimensione
                        qui sopra deriva dai soli dati di bilancio di questa
                        azienda. Le <strong>imprese associate e collegate</strong>
                        vanno valutate a parte: il sistema non conosce la
                        compagine societaria, e la classe dimensionale cambia
                        l'intensità di aiuto.
                        <span
                            v-if="sizeComputation"
                            class="mt-1 block text-xs"
                        >
                            {{ sizeComputation.reason }}
                        </span>
                    </div>

                    <p
                        v-if="client.company_size_note"
                        class="mt-3 text-sm text-gray-700"
                    >
                        Nota della verifica: {{ client.company_size_note }}
                    </p>

                    <div
                        v-if="can.manage && client.company_size_computed"
                        class="mt-4 space-y-2"
                    >
                        <InputLabel
                            for="size_note"
                            value="Nota sulla verifica (es. imprese collegate valutate)"
                        />
                        <TextInput
                            id="size_note"
                            v-model="sizeNote"
                            class="block w-full max-w-xl"
                        />
                        <PrimaryButton type="button" @click="confirmSize">
                            Dichiaro di aver verificato la dimensione
                        </PrimaryButton>
                    </div>
                </div>

                <!-- Plafond de minimis -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Plafond de minimis
                    </h3>
                    <p class="mt-1 text-sm text-gray-500">
                        Calcolato sul registro degli aiuti, su periodo mobile.
                        Il residuo è attendibile solo se il registro è
                        completo.
                    </p>

                    <div class="mt-4 space-y-3">
                        <div
                            v-for="row in capacityRows"
                            :key="row.sector"
                            class="rounded-md border border-gray-200 p-4"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span class="font-medium text-gray-800">{{
                                    row.sector_label
                                }}</span>
                                <span class="text-sm text-gray-600">
                                    {{ formatAmount(row.used) }} su
                                    {{ formatAmount(row.ceiling) }}
                                    ({{ row.used_percent }}%)
                                </span>
                            </div>

                            <div
                                class="mt-2 h-2 w-full overflow-hidden rounded-full bg-gray-200"
                            >
                                <div
                                    class="h-2 rounded-full"
                                    :class="
                                        row.exceeded
                                            ? 'bg-rose-500'
                                            : row.near_ceiling
                                              ? 'bg-amber-500'
                                              : 'bg-emerald-500'
                                    "
                                    :style="{
                                        width:
                                            Math.min(100, row.used_percent) +
                                            '%',
                                    }"
                                ></div>
                            </div>

                            <p class="mt-2 text-sm">
                                <span
                                    v-if="row.exceeded"
                                    class="font-medium text-rose-700"
                                >
                                    Plafond superato.
                                </span>
                                <span
                                    v-else-if="row.near_ceiling"
                                    class="font-medium text-amber-800"
                                >
                                    Residuo {{ formatAmount(row.remaining) }}:
                                    il plafond è quasi esaurito.
                                </span>
                                <span v-else class="text-gray-700">
                                    Residuo {{ formatAmount(row.remaining) }}.
                                </span>
                                <span class="text-xs text-gray-500">
                                    <!--
                                        Il periodo non e' lo stesso per tutti i
                                        settori: la pesca si conta a esercizi
                                        finanziari, non a mesi mobili. La frase
                                        la scrive il calcolo, perche' scritta
                                        qui sarebbe falsa per un settore su
                                        quattro.
                                    -->
                                    {{ row.period_note }} Dal
                                    {{ formatDate(row.period_from) }} ·
                                    {{ row.aid_count }} aiuti registrati
                                </span>
                            </p>

                            <!--
                                Su quante imprese e' contato.

                                Il numero da solo non dice se e' affidabile: un
                                residuo calcolato senza gli aiuti di una
                                collegata e' un residuo MASSIMO, e la
                                differenza decide se si presenta la domanda.
                            -->
                            <p
                                v-if="row.single_undertaking && !row.single_undertaking.complete"
                                class="mt-2 rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-900 ring-1 ring-rose-200"
                            >
                                <strong>Conteggio incompleto.</strong>
                                {{
                                    row.single_undertaking.unresolved.join(', ')
                                }}
                                {{
                                    row.single_undertaking.unresolved.length === 1
                                        ? 'è una collegata che non è'
                                        : 'sono collegate che non sono'
                                }}
                                in anagrafica, quindi i loro aiuti de minimis
                                non sono contati: il consumo reale è più alto
                                di questo. Il RNA calcola il plafond
                                sull'impresa unica.
                            </p>
                            <p
                                v-else-if="row.single_undertaking && row.single_undertaking.is_group"
                                class="mt-2 text-xs text-gray-600"
                            >
                                Contato sull'impresa unica:
                                {{ row.single_undertaking.members }} imprese
                                collegate ({{
                                    Object.values(row.single_undertaking.names).join(', ')
                                }}). Le associate non entrano in questo
                                conteggio.
                            </p>

                            <p
                                v-if="row.validation_state !== 'validata'"
                                class="mt-2 inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-900 ring-1 ring-amber-200"
                            >
                                Massimale da validare: il valore in
                                configurazione non è stato verificato su fonte
                                normativa.
                            </p>

                            <!--
                                Capienza prospettica.

                                E' la domanda vera: non «quanto ho usato» ma
                                «se concedono anche le domande in corso, ci
                                sta?». A mano nessuno la rifa' ogni volta, e
                                sbagliata costa un diniego.
                            -->
                            <div
                                v-if="row.pending_count > 0"
                                class="mt-3 rounded border px-3 py-2 text-sm"
                                :class="
                                    row.projected_overflow > 0
                                        ? 'border-rose-300 bg-rose-50 text-rose-900'
                                        : 'border-gray-200 bg-gray-50 text-gray-700'
                                "
                            >
                                <p class="font-medium">
                                    Con le {{ row.pending_count }} domande in corso
                                    ({{ formatAmount(row.pending_amount) }}):
                                    {{ formatAmount(row.projected) }} su
                                    {{ formatAmount(row.ceiling) }}
                                    ({{ row.projected_percent }}%)
                                </p>
                                <p v-if="row.projected_overflow > 0" class="mt-1">
                                    Concedendole tutte si sforerebbe di
                                    <strong>{{ formatAmount(row.projected_overflow) }}</strong>.
                                    Una delle due va ridotta, rinviata, o portata su un
                                    altro regime.
                                </p>
                                <p v-else class="mt-1">
                                    Resterebbero
                                    {{ formatAmount(row.projected_remaining) }}.
                                </p>

                                <ul class="mt-2 space-y-0.5 text-xs">
                                    <li
                                        v-for="pending in row.pending"
                                        :key="pending.application_id"
                                    >
                                        {{ pending.code }} · {{ pending.measure_name }}
                                        · {{ pending.status_label }} ·
                                        {{ formatAmount(pending.amount) }}
                                    </li>
                                </ul>
                            </div>

                            <!--
                                Quanto pesa ogni misura, e quando esce dal
                                periodo mobile: e' l'informazione che dice su
                                quale aspettare.
                            -->
                            <div v-if="row.aids.length" class="mt-3">
                                <p class="text-xs font-medium uppercase tracking-wide text-gray-500">
                                    Da quali misure
                                </p>
                                <ul class="mt-1 space-y-1 text-sm">
                                    <li
                                        v-for="aid in row.aids"
                                        :key="aid.id"
                                        class="flex flex-wrap items-baseline justify-between gap-2"
                                    >
                                        <span class="text-gray-800">
                                            {{ aid.measure_name }}
                                            <span
                                                v-if="aid.application_code"
                                                class="text-xs text-gray-500"
                                                >({{ aid.application_code }})</span
                                            >
                                            <span
                                                v-if="aid.is_automatic"
                                                class="ml-1 rounded-full bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600"
                                                title="Registrato dalla piattaforma alla concessione: si aggiorna da sé."
                                                >auto</span
                                            >
                                        </span>
                                        <span class="text-xs text-gray-600">
                                            {{ formatAmount(aid.amount) }}
                                            · {{ aid.share_percent }}% del plafond
                                            · esce dal periodo il
                                            {{ formatDate(aid.leaves_period_on) }}
                                        </span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <!--
                        Il settore assunto va dichiarato.

                        I massimali per settore differiscono di un ordine di
                        grandezza: un contributo agricolo scalato dal plafond
                        generale farebbe risultare capiente un'azienda che non
                        lo e'.
                    -->
                    <p
                        v-if="capacity.assumed_sector_count > 0"
                        class="mt-4 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                    >
                        {{ capacity.assumed_sector_count }} misure non dichiarano il
                        settore de minimis: il calcolo assume il <strong>generale</strong>.
                        Il settore si imposta sulla scheda del bando — i massimali per
                        settore differiscono di molto.
                    </p>

                    <p class="mt-3 text-xs text-gray-500">
                        {{ capacity.cumulation_note }}
                    </p>
                </div>

                <!-- Registro aiuti -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b px-6 py-4"
                    >
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Registro degli aiuti ricevuti
                            </h3>
                            <p class="mt-1 text-sm text-gray-500">
                                Include gli aiuti ottenuti altrove: sono quelli
                                che fanno la differenza sul plafond.
                            </p>
                        </div>
                        <SecondaryButton
                            v-if="can.manage"
                            type="button"
                            @click="showAidForm = !showAidForm"
                        >
                            {{ showAidForm ? 'Chiudi' : 'Registra aiuto' }}
                        </SecondaryButton>
                    </div>

                    <form
                        v-if="showAidForm"
                        class="grid grid-cols-1 gap-3 border-b bg-gray-50 px-6 py-4 sm:grid-cols-4"
                        @submit.prevent="submitAid"
                    >
                        <div>
                            <InputLabel for="a_authority" value="Ente" />
                            <TextInput
                                id="a_authority"
                                v-model="aidForm.authority"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="aidForm.errors.authority" />
                        </div>
                        <div>
                            <InputLabel for="a_measure" value="Misura" />
                            <TextInput
                                id="a_measure"
                                v-model="aidForm.measure_name"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                :message="aidForm.errors.measure_name"
                            />
                        </div>
                        <div>
                            <InputLabel for="a_scheme" value="Regime" />
                            <select
                                id="a_scheme"
                                v-model="aidForm.aid_scheme"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in options.aid_schemes"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="a_sector" value="Settore" />
                            <select
                                id="a_sector"
                                v-model="aidForm.de_minimis_sector"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in options.sectors"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel
                                for="a_granted"
                                value="Data di concessione"
                            />
                            <TextInput
                                id="a_granted"
                                v-model="aidForm.granted_at"
                                type="date"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="aidForm.errors.granted_at" />
                        </div>
                        <div>
                            <InputLabel for="a_amount" value="Importo" />
                            <TextInput
                                id="a_amount"
                                v-model="aidForm.amount"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="aidForm.errors.amount" />
                        </div>
                        <div>
                            <InputLabel for="a_source" value="Fonte" />
                            <select
                                id="a_source"
                                v-model="aidForm.source"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in options.sources"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel
                                for="a_application"
                                value="Pratica collegata"
                            />
                            <select
                                id="a_application"
                                v-model="aidForm.grant_application_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Nessuna (aiuto esterno)</option>
                                <option
                                    v-for="application in applications"
                                    :key="application.id"
                                    :value="application.id"
                                >
                                    {{ application.code }}
                                </option>
                            </select>
                            <InputError
                                :message="aidForm.errors.grant_application_id"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <PrimaryButton :disabled="aidForm.processing">
                                Registra
                            </PrimaryButton>
                        </div>
                    </form>

                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Misura</th>
                                    <th class="px-4 py-2 text-left">Ente</th>
                                    <th class="px-4 py-2 text-left">Regime</th>
                                    <th class="px-4 py-2 text-left">Data</th>
                                    <th class="px-4 py-2 text-right">Importo</th>
                                    <th class="px-4 py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="aid in stateAids" :key="aid.id">
                                    <td class="px-4 py-2">
                                        {{ aid.measure_name }}
                                        <p
                                            v-if="aid.application_code"
                                            class="text-xs text-gray-500"
                                        >
                                            pratica {{ aid.application_code }}
                                        </p>
                                        <p
                                            v-if="aid.rna_reference"
                                            class="text-xs text-gray-500"
                                        >
                                            RNA {{ aid.rna_reference }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-gray-700">
                                        {{ aid.authority }}
                                    </td>
                                    <td class="px-4 py-2 text-gray-700">
                                        {{ aid.aid_scheme_label }}
                                        <p class="text-xs text-gray-500">
                                            {{ aid.sector_label }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-gray-700">
                                        {{ formatDate(aid.granted_at) }}
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right font-medium text-gray-800"
                                    >
                                        {{ formatAmount(aid.amount) }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        <DangerButton
                                            v-if="can.manage"
                                            type="button"
                                            @click="destroyAid(aid.id)"
                                        >
                                            Rimuovi
                                        </DangerButton>
                                    </td>
                                </tr>
                                <tr v-if="stateAids.length === 0">
                                    <td
                                        colspan="6"
                                        class="px-4 py-8 text-center text-sm text-gray-500"
                                    >
                                        Nessun aiuto registrato. Il plafond
                                        risulta pieno, ma solo perché il
                                        registro è vuoto.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Dati economici -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Dati economici per esercizio
                        </h3>
                    </div>

                    <form
                        v-if="can.manage"
                        class="grid grid-cols-1 gap-3 border-b bg-gray-50 px-6 py-4 sm:grid-cols-5"
                        @submit.prevent="submitFinancial"
                    >
                        <div>
                            <InputLabel for="f_year" value="Anno" />
                            <TextInput
                                id="f_year"
                                v-model="financialForm.year"
                                type="number"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="financialForm.errors.year" />
                        </div>
                        <div>
                            <InputLabel for="f_revenue" value="Fatturato" />
                            <TextInput
                                id="f_revenue"
                                v-model="financialForm.revenue"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="f_balance"
                                value="Attivo di bilancio"
                            />
                            <TextInput
                                id="f_balance"
                                v-model="financialForm.balance_sheet_total"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel for="f_ula" value="ULA" />
                            <TextInput
                                id="f_ula"
                                v-model="financialForm.employees_ula"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                            <p class="mt-1 text-xs text-gray-500">
                                Anche con decimali: i part-time contano in
                                frazione.
                            </p>
                        </div>
                        <div>
                            <InputLabel for="f_profit" value="Utile" />
                            <TextInput
                                id="f_profit"
                                v-model="financialForm.net_profit"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div class="sm:col-span-5">
                            <PrimaryButton
                                :disabled="financialForm.processing"
                            >
                                Salva esercizio
                            </PrimaryButton>
                        </div>
                    </form>

                    <!--
                        Lettura dal bilancio in archivio.

                        I valori estratti nascono DA CONFERMARE e non entrano
                        nel calcolo della classe dimensionale: una classe
                        sbagliata cambia l'intensita' di aiuto, e l'errore
                        emergerebbe solo dal provvedimento.
                    -->
                    <div
                        v-if="can.manage && balanceDocuments.length"
                        class="mb-6 rounded border border-indigo-200 bg-indigo-50 p-4"
                    >
                        <p class="text-sm font-medium text-indigo-900">
                            Leggi i dati da un bilancio in archivio
                        </p>
                        <p class="mt-1 text-xs text-indigo-900">
                            I valori letti restano <strong>da confermare</strong> e non vengono
                            usati per la dimensione d'impresa finché non li confronti col
                            documento. Un esercizio già confermato non viene sovrascritto.
                        </p>

                        <p v-if="!aiConsent" class="mt-2 text-xs font-medium text-amber-900">
                            Serve il consenso al trattamento tramite AI: il bilancio viene
                            mandato intero e non è mascherabile.
                        </p>

                        <div v-else class="mt-3 flex flex-wrap gap-2">
                            <button
                                v-for="document in balanceDocuments"
                                :key="document.id"
                                type="button"
                                class="rounded border border-indigo-300 bg-white px-3 py-1.5 text-xs font-medium text-indigo-800 hover:bg-indigo-100"
                                @click="extractFinancials(document.id)"
                            >
                                {{ document.title }}
                                <span v-if="document.year">({{ document.year }})</span>
                            </button>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left">Anno</th>
                                    <th class="px-4 py-2 text-right">
                                        Fatturato
                                    </th>
                                    <th class="px-4 py-2 text-right">Attivo</th>
                                    <th class="px-4 py-2 text-right">ULA</th>
                                    <th class="px-4 py-2 text-right">Utile</th>
                                    <th class="px-4 py-2 text-left">Stato</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="row in financials" :key="row.id">
                                    <td class="px-4 py-2 font-medium">
                                        {{ row.year }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(row.revenue) }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{
                                            formatAmount(
                                                row.balance_sheet_total,
                                            )
                                        }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ row.employees_ula ?? '—' }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        {{ formatAmount(row.net_profit) }}
                                    </td>
                                    <td class="px-4 py-2">
                                        <!--
                                            Un dato estratto con AI e non
                                            confermato non si usa per la
                                            dimensione: una classe sbagliata
                                            cambia l'intensità di aiuto.
                                        -->
                                        <span
                                            v-if="row.needs_confirmation"
                                            class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                                        >
                                            estratto con AI, da confermare
                                        </span>
                                        <span
                                            v-else-if="!row.usable_for_sizing"
                                            class="text-xs text-gray-500"
                                        >
                                            dati incompleti per il calcolo
                                        </span>
                                        <span
                                            v-else
                                            class="text-xs text-emerald-700"
                                            >utilizzabile</span
                                        >
                                        <PrimaryButton
                                            v-if="
                                                can.manage &&
                                                row.needs_confirmation
                                            "
                                            class="ml-2"
                                            type="button"
                                            @click="confirmFinancial(row.id)"
                                        >
                                            Confermo
                                        </PrimaryButton>
                                    </td>
                                </tr>
                                <tr v-if="financials.length === 0">
                                    <td
                                        colspan="6"
                                        class="px-4 py-8 text-center text-sm text-gray-500"
                                    >
                                        Nessun dato di bilancio: la dimensione
                                        d'impresa non si può calcolare.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Documenti richiesti: il registro -->
                <DocumentRequests
                    :client-id="client.id"
                    :register="documentRequests"
                    :document-types="documentTypes"
                    :applications="applications"
                    :can-manage="can.manage"
                />

                <!-- Soggetti e partecipazioni -->
                <Structure
                    :client-id="client.id"
                    :structure="structure"
                    :linkable-clients="linkableClients"
                    :archive-documents="archiveDocuments"
                    :can-manage="can.manage"
                />

                <!-- Documenti in scadenza -->
                <div
                    v-if="expiringDocuments.length"
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4"
                >
                    <h3 class="text-sm font-semibold text-amber-900">
                        Documenti in scadenza
                    </h3>
                    <ul class="mt-2 space-y-1 text-sm text-amber-800">
                        <li
                            v-for="document in expiringDocuments"
                            :key="document.id"
                        >
                            {{ document.title }} — scade il
                            {{ formatDate(document.expires_at) }}
                        </li>
                    </ul>
                    <Link
                        :href="route('clients.documents.index', client.id)"
                        class="mt-2 inline-block text-sm font-medium text-amber-900 underline"
                        >Vai all'archivio</Link
                    >
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
