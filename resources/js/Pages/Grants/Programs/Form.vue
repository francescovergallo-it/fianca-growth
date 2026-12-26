<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import DangerButton from '@/Components/DangerButton.vue';
import DuplicatePrograms from '@/Components/DuplicatePrograms.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DocumentChangesModal from '@/Components/DocumentChangesModal.vue';
import { useDocumentChanges } from '@/Components/useDocumentChanges';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ruleStatement } from '@/utils/grantRules';
import { computed } from 'vue';
import { toRequirements, toRows } from '@/utils/documentRows';
import ChapterFields from './Partials/ChapterFields.vue';
import DocumentFields from './Partials/DocumentFields.vue';
import ReportingFields from './Partials/ReportingFields.vue';
import ProgramSheetFields from './Partials/ProgramSheetFields.vue';
import RuleFields from './Partials/RuleFields.vue';
import { ruleFromForm } from './Partials/ruleFromForm';

const props = defineProps({
    program: { type: Object, default: null },
    options: { type: Object, required: true },
    suggestedDocuments: { type: Array, default: () => [] },
});

const isEdit = computed(() => props.program !== null);

// null → '' (non letto), true → '1', false → '0': il valore vuoto torna null
// sul server, e «non letto» resta diverso da «no».
const triState = (v) => (v === null || v === undefined ? '' : v ? '1' : '0');

const form = useForm({
    name: props.program?.name ?? '',
    slug: props.program?.slug ?? '',
    code: props.program?.code ?? '',
    edition: props.program?.edition ?? '',
    confirm_duplicate: false,
    funding_entity: props.program?.funding_entity ?? '',
    measure: props.program?.measure ?? '',
    territory: props.program?.territory ?? '',
    description: props.program?.description ?? '',
    official_url: props.program?.official_url ?? '',
    aid_scheme: props.program?.aid_scheme ?? 'not_applicable',
    aid_forms: props.program?.aid_forms ?? [],
    cumulation_notes: props.program?.cumulation_notes ?? '',
    cumulation_source: props.program?.cumulation_source ?? '',
    retention_months: props.program?.retention_months ?? '',

    // Rendicontazione. I sì/no sono tre stati: '' = «nessuno l'ha letto».
    partial_payment_reporting: props.program?.partial_payment_reporting ?? 'none',
    spending_constraint: props.program?.spending_constraint ?? 'vincolo_dettaglio_preventivo',
    spending_constraint_note: props.program?.spending_constraint_note ?? '',
    requires_cup_in_payment_reason: triState(props.program?.requires_cup_in_payment_reason),
    requires_invoice_in_payment_reason: triState(props.program?.requires_invoice_in_payment_reason),
    integration_response_days: props.program?.integration_response_days ?? '',
    requires_supplier_release: triState(props.program?.requires_supplier_release),
    supplier_release_template: props.program?.supplier_release_template ?? '',
    requires_sworn_appraisal_related: triState(props.program?.requires_sworn_appraisal_related),
    incentive_reference_event: props.program?.incentive_reference_event ?? '',
    incentive_reference_date: props.program?.incentive_reference_date ?? '',
    window_opens_at: props.program?.window_opens_at ?? '',
    window_closes_at: props.program?.window_closes_at ?? '',
    status: props.program?.status ?? 'open',
    deadline_type: props.program?.deadline_type ?? '',
    window_closes_time: props.program?.window_closes_time ?? '',
    window_source: props.program?.window_source ?? '',
    window_note: props.program?.window_note ?? '',
    eligible_company_sizes: props.program?.eligible_company_sizes ?? [],
    ownership_requirements: props.program?.ownership_requirements ?? [],
    ateco_included: (props.program?.ateco_included ?? []).join(', '),
    ateco_excluded: (props.program?.ateco_excluded ?? []).join(', '),
    need_categories: [...(props.program?.need_categories ?? [])],
    tags: (props.program?.tags ?? []).join(', '),
    notes: props.program?.notes ?? '',
    google_drive_folder_id: props.program?.google_drive_folder_id ?? '',
    is_active: props.program?.is_active ?? true,

    max_aid_amount: props.program?.max_aid_amount ?? '',
    min_aid_amount: props.program?.min_aid_amount ?? '',
    territory_level: props.program?.territory_level ?? '',
    selection_mode: props.program?.selection_mode ?? '',
    beneficiaries: props.program?.beneficiaries ?? '',
    total_budget: props.program?.total_budget ?? '',
    min_investment_amount: props.program?.min_investment_amount ?? '',
    max_investment_amount: props.program?.max_investment_amount ?? '',
    amount_notes: props.program?.amount_notes ?? '',
    excluded_expenses: props.program?.excluded_expenses ?? '',
    reporting_rules: props.program?.reporting_rules ?? '',
    requires_cig: triState(props.program?.requires_cig),
    requires_cup_in_invoice: triState(props.program?.requires_cup_in_invoice),
    sworn_appraisal: props.program?.sworn_appraisal ?? '',
    sworn_appraisal_condition: props.program?.sworn_appraisal_condition ?? '',
    supplier_release_url: props.program?.supplier_release_url ?? '',
    reporting_sources: Object.fromEntries(
        Object.keys(props.options.reporting_rules).map((key) => [
            key,
            {
                source: props.program?.reporting_sources?.[key]?.source ?? '',
                note: props.program?.reporting_sources?.[key]?.note ?? '',
            },
        ]),
    ),

    expense_categories: (props.program?.expense_categories ?? []).map((c) => ({
        id: c.id,
        code: c.code,
        name: c.name,
        description: c.description ?? '',
        min_share_percent: c.min_share_percent ?? '',
        max_share_percent: c.max_share_percent ?? '',
        min_amount: c.min_amount ?? '',
        max_amount: c.max_amount ?? '',
        counts_toward_threshold: c.counts_toward_threshold,
        threshold_group: c.threshold_group ?? '',
        is_active: c.is_active,
    })),

    aid_intensities: (props.program?.aid_intensities ?? []).map((i) => ({
        id: i.id,
        category_code: i.category_code ?? '',
        company_size: i.company_size ?? '',
        percentage: i.percentage ?? '',
        max_amount: i.max_amount ?? '',
        notes: i.notes ?? '',
    })),

    rules: (props.program?.rules ?? []).map((r) => ({
        id: r.id,
        type: r.type,
        // Un testo uguale alla frase generata non è scritto da nessuno: si
        // lascia vuoto, così segue la regola quando i numeri cambiano.
        message:
            r.message === ruleStatement(r, props.program.expense_categories)
                ? ''
                : r.message,
        source: r.source ?? '',
        note: r.note ?? '',
        severity: r.severity,
        // I parametri si modificano come campi separati e non come JSON
        // grezzo: chi configura un bando non deve scrivere JSON a mano.
        param_percent: r.params?.percent ?? '',
        param_amount: r.params?.amount ?? '',
        param_months: r.params?.months ?? '',
        param_days: r.params?.days ?? '',
        param_event: r.params?.event ?? '',
        scope_category_codes: [...(r.scope?.category_codes ?? [])],
        scope_threshold_group: r.scope?.threshold_group ?? '',
        is_active: r.is_active,
    })),

    has_interim_reports: props.program?.has_interim_reports ?? false,
    phases_without_documents: [...(props.program?.phases_without_documents ?? [])],
    document_rows: toRows(props.program?.document_requirements ?? []),
});

// Le parole scritte a mano prima dell'elenco restano, e si possono togliere.
const needOptions = {
    ...props.options.needs,
    ...Object.fromEntries(
        (props.program?.need_categories ?? [])
            .filter((need) => !(need in props.options.needs))
            .map((need) => [need, `${need} (fuori elenco)`]),
    ),
};
const needError = computed(() => Object.entries(form.errors).find(([key]) => key.startsWith('need_categories'))?.[1]);

// «Non trovata» non ha una data; una data scritta dopo «Non trovata» sì.
const onDeadlineType = () => {
    if (form.deadline_type === 'unknown') {
        form.window_closes_at = '';
        form.window_closes_time = '';
    }
};

const addIntensity = () => {
    form.aid_intensities.push({
        category_code: '',
        company_size: '',
        percentage: '',
        max_amount: '',
        notes: '',
    });
};

const splitList = (value) =>
    String(value || '')
        .split(',')
        .map((item) => item.trim())
        .filter((item) => item !== '');

const nullIfBlank = (value) => (value === '' || value === null ? null : value);

// La trasformazione avviene qui e non nel controller: il payload inviato al
// server è già nella forma che il FormRequest valida, così i messaggi di
// errore tornano indicizzati sulle righe giuste.
const createAnyway = () => {
    form.confirm_duplicate = true;
    submit();
};

const { preview, catchPreview, close: closePreview } = useDocumentChanges();

// `approval`: la conferma dell'anteprima, quando i documenti toccano pratiche aperte.
const submit = (approval = {}) => {
    form
        .transform((data) => ({
            ...data,
            ateco_included: splitList(data.ateco_included),
            ateco_excluded: splitList(data.ateco_excluded),
            tags: splitList(data.tags),

            expense_categories: data.expense_categories.map((c, index) => ({
                ...c,
                min_share_percent: nullIfBlank(c.min_share_percent),
                max_share_percent: nullIfBlank(c.max_share_percent),
                min_amount: nullIfBlank(c.min_amount),
                max_amount: nullIfBlank(c.max_amount),
                threshold_group: nullIfBlank(c.threshold_group),
                sort_order: index,
            })),

            aid_intensities: data.aid_intensities.map((i) => ({
                ...i,
                category_code: nullIfBlank(i.category_code),
                company_size: nullIfBlank(i.company_size),
                percentage: nullIfBlank(i.percentage),
                max_amount: nullIfBlank(i.max_amount),
            })),

            rules: data.rules.map((r, index) => {
                const saved = ruleFromForm(r);

                return {
                    id: r.id,
                    ...saved,
                    message:
                        r.message.trim() ||
                        ruleStatement(saved, data.expense_categories),
                    source: nullIfBlank(r.source),
                    note: nullIfBlank(r.note),
                    severity: r.severity,
                    is_active: r.is_active,
                    sort_order: index,
                };
            }),

            document_rows: undefined,
            document_requirements: toRequirements(data.document_rows),
            ...approval,
        }))
        [isEdit.value ? 'put' : 'post'](
            isEdit.value
                ? route('grant-programs.update', props.program.id)
                : route('grant-programs.store'),
            { onError: catchPreview },
        );
};
</script>

<template>
    <Head :title="isEdit ? 'Modifica bando' : 'Nuovo bando'" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    {{ isEdit ? 'Modifica bando' : 'Nuovo bando' }}
                </h2>
                <Link :href="route('grant-programs.index')">
                    <SecondaryButton>Annulla</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <form
                class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8"
                @submit.prevent="submit()"
            >
                <div
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    I dati restano «da validare» finché chi ha il permesso
                    «Valida bandi» non li controlla sul bando ufficiale. Se un
                    bando è già validato, cambiare scadenza, beneficiari,
                    territorio, regime, requisiti, regole di spesa o documenti
                    della Domanda lo porta a «da rivalidare». Note interne e tag
                    no.
                </div>

                <DuplicatePrograms
                    v-if="form.errors.duplicate"
                    :duplicates="$page.props.flash?.duplicates ?? []"
                    @confirm="createAnyway"
                />

                <!-- Anagrafica -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Dati del bando
                    </h3>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel for="name" value="Nome del bando" />
                            <TextInput
                                id="name"
                                v-model="form.name"
                                class="mt-1 block w-full"
                                required
                            />
                            <InputError class="mt-2" :message="form.errors.name" />
                        </div>
                        <div>
                            <InputLabel for="edition" value="Edizione o anno" />
                            <TextInput
                                id="edition"
                                v-model="form.edition"
                                class="mt-1 block w-full"
                                maxlength="100"
                            />
                            <InputError class="mt-2" :message="form.errors.edition" />
                        </div>
                        <div>
                            <InputLabel for="program_code" value="Codice del bando" />
                            <TextInput
                                id="program_code"
                                v-model="form.code"
                                class="mt-1 block w-full"
                                maxlength="100"
                            />
                            <InputError class="mt-2" :message="form.errors.code" />
                        </div>
                        <div>
                            <InputLabel for="funding_entity" value="Ente erogatore" />
                            <TextInput
                                id="funding_entity"
                                v-model="form.funding_entity"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.funding_entity"
                            />
                        </div>
                        <div>
                            <InputLabel for="measure" value="Misura o linea" />
                            <TextInput
                                id="measure"
                                v-model="form.measure"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel for="territory" value="Territorio" />
                            <TextInput
                                id="territory"
                                v-model="form.territory"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel for="aid_scheme" value="Regime di aiuto" />
                            <select
                                id="aid_scheme"
                                v-model="form.aid_scheme"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in options.aid_schemes"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                            <InputError
                                class="mt-2"
                                :message="form.errors.aid_scheme"
                            />
                        </div>
                        <div id="sportello">
                            <InputLabel for="status" value="Stato dello sportello" />
                            <select
                                id="status"
                                v-model="form.status"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in options.statuses"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-gray-500">
                                Cambia da solo quando passano le date. Se lo
                                cambi tu, vale la tua scelta.
                            </p>
                        </div>
                        <div>
                            <InputLabel
                                for="window_opens_at"
                                value="Apertura sportello"
                            />
                            <TextInput
                                id="window_opens_at"
                                v-model="form.window_opens_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel for="deadline_type" value="Tipo di scadenza" />
                            <select
                                id="deadline_type"
                                v-model="form.deadline_type"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                @change="onDeadlineType"
                            >
                                <option value="">Come dalla data qui sotto</option>
                                <option v-for="(label, value) in options.deadline_types" :key="value" :value="value">
                                    {{ label }}
                                </option>
                            </select>
                            <InputError class="mt-2" :message="form.errors.deadline_type" />
                        </div>
                        <div v-if="form.deadline_type !== 'unknown'">
                            <InputLabel
                                for="window_closes_at"
                                :value="form.deadline_type === 'until_exhausted' ? 'Ultima data possibile, se indicata' : 'Chiusura sportello'"
                            />
                            <TextInput
                                id="window_closes_at"
                                v-model="form.window_closes_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.window_closes_at"
                            />
                        </div>
                        <div v-if="form.deadline_type !== 'unknown'">
                            <InputLabel for="window_closes_time" value="Ora di chiusura, se indicata" />
                            <TextInput
                                id="window_closes_time"
                                v-model="form.window_closes_time"
                                type="time"
                                class="mt-1 block w-full"
                            />
                            <p class="mt-1 text-xs text-gray-500">Ora italiana. Vuota: vale tutto il giorno.</p>
                            <InputError class="mt-2" :message="form.errors.window_closes_time" />
                        </div>
                        <div>
                            <InputLabel for="window_source" value="Fonte di scadenza e stato" />
                            <TextInput
                                id="window_source"
                                v-model="form.window_source"
                                class="mt-1 block w-full"
                                placeholder="Link o documento in cui l'hai letto"
                            />
                            <InputError class="mt-2" :message="form.errors.window_source" />
                        </div>
                        <div>
                            <InputLabel for="window_note" value="Nota su scadenza e stato" />
                            <textarea
                                id="window_note"
                                v-model="form.window_note"
                                rows="2"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            />
                            <InputError class="mt-2" :message="form.errors.window_note" />
                        </div>
                        <div>
                            <InputLabel for="official_url" value="Link ufficiale" />
                            <TextInput
                                id="official_url"
                                v-model="form.official_url"
                                type="url"
                                class="mt-1 block w-full"
                                placeholder="https://"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.official_url"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="google_drive_folder_id"
                                value="Cartella Drive del bando"
                            />
                            <TextInput
                                id="google_drive_folder_id"
                                v-model="form.google_drive_folder_id"
                                class="mt-1 block w-full"
                            />
                        </div>
                    </div>

                    <div>
                        <InputLabel value="Forma dell'agevolazione" />
                        <div class="mt-2 flex flex-wrap gap-4">
                            <label
                                v-for="(label, value) in options.aid_forms"
                                :key="value"
                                class="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    v-model:checked="form.aid_forms"
                                    :value="value"
                                />
                                {{ label }}
                            </label>
                        </div>
                    </div>

                    <div>
                        <InputLabel value="Dimensioni d'impresa ammesse" />
                        <div class="mt-2 flex flex-wrap gap-4">
                            <label
                                v-for="(label, value) in options.company_sizes"
                                :key="value"
                                class="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    v-model:checked="form.eligible_company_sizes"
                                    :value="value"
                                />
                                {{ label }}
                            </label>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            Nessuna selezione = nessun limite dimensionale.
                        </p>
                    </div>

                    <div>
                        <InputLabel value="Imprese giovanili e femminili" />
                        <div class="mt-2 flex flex-wrap gap-4">
                            <label v-for="(label, value) in options.ownership" :key="value" class="flex items-center gap-2 text-sm">
                                <Checkbox v-model:checked="form.ownership_requirements" :value="value" />
                                {{ label }}
                            </label>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">Se il bando ammette solo le une o le altre, spunta tutte e due: ne basta una. Il confronto usa i soci e gli amministratori di ogni azienda.</p>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel
                                for="ateco_included"
                                value="ATECO ammessi (separati da virgola)"
                            />
                            <TextInput
                                id="ateco_included"
                                v-model="form.ateco_included"
                                class="mt-1 block w-full"
                                placeholder="10.71, 25.62"
                            />
                            <a :href="route('ateco.index')" target="_blank" class="mt-1 inline-block text-sm font-medium text-indigo-600 hover:underline">Cerca un codice ATECO</a>
                        </div>
                        <div>
                            <InputLabel
                                for="ateco_excluded"
                                value="ATECO esclusi (separati da virgola)"
                            />
                            <TextInput
                                id="ateco_excluded"
                                v-model="form.ateco_excluded"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="tags"
                                value="Tag (separati da virgola)"
                            />
                            <TextInput
                                id="tags"
                                v-model="form.tags"
                                class="mt-1 block w-full"
                            />
                            <p v-if="options.tags.length" class="mt-1 text-xs text-gray-500">
                                Già in uso: {{ options.tags.join(', ') }}
                            </p>
                        </div>
                    </div>

                    <fieldset>
                        <legend class="text-sm font-medium text-gray-700">
                            Bisogni a cui risponde (per l'abbinamento con le aziende)
                        </legend>
                        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-2">
                            <label v-for="(label, value) in needOptions" :key="value" class="flex items-center gap-2 text-sm">
                                <Checkbox v-model:checked="form.need_categories" :value="value" />
                                {{ label }}
                            </label>
                        </div>
                        <InputError class="mt-2" :message="needError" />
                    </fieldset>

                    <ProgramSheetFields :form="form" :options="options" />

                    <div>
                        <InputLabel for="description" value="Descrizione" />
                        <textarea
                            id="description"
                            v-model="form.description"
                            rows="3"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                        ></textarea>
                    </div>

                    <div>
                        <InputLabel
                            for="cumulation_notes"
                            value="Note sulla cumulabilità"
                        />
                        <textarea
                            id="cumulation_notes"
                            v-model="form.cumulation_notes"
                            rows="3"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                        ></textarea>
                        <InputLabel for="cumulation_source" value="Dove è scritto" class="mt-3" />
                        <TextInput
                            id="cumulation_source"
                            v-model="form.cumulation_source"
                            class="mt-1 block w-full"
                            placeholder="Documento e pagina, oppure il link"
                        />
                        <InputError class="mt-2" :message="form.errors.cumulation_source" />
                        <p class="mt-1 text-xs text-gray-600">
                            Senza una fonte il confronto fra bandi mostra «Da verificare».
                        </p>
                    </div>

                    <div>
                        <InputLabel for="program_notes" value="Note del bando" />
                        <textarea
                            id="program_notes"
                            v-model="form.notes"
                            rows="4"
                            maxlength="5000"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                        ></textarea>
                        <p class="mt-1 text-xs text-gray-500">
                            Le legge chi lavora sul bando, i clienti no. Non scrivere dati di un'azienda.
                        </p>
                    </div>

                    <div>
                        <InputLabel
                            for="retention_months"
                            value="Durata del vincolo (mesi dalla fine dell'investimento)"
                        />
                        <TextInput
                            id="retention_months"
                            v-model="form.retention_months"
                            type="number"
                            min="0"
                            class="mt-1 block w-40"
                            placeholder="36"
                        />
                        <p class="mt-1 text-xs text-gray-500">
                            Si confronta con la scadenza del titolo di
                            disponibilità della sede: un contratto che finisce
                            prima è valido alla domanda e insufficiente per la
                            misura. Lasciandolo vuoto il confronto non si fa.
                        </p>
                        <InputError
                            class="mt-1"
                            :message="form.errors.retention_months"
                        />
                    </div>

                    <label class="flex items-center gap-2 text-sm">
                        <Checkbox v-model:checked="form.is_active" />
                        Bando attivo
                    </label>
                </div>

                <div
                    v-if="program?.rule_issues?.length"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <h3 class="font-semibold">Regole da chiarire</h3>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        <li v-for="issue in program.rule_issues" :key="issue">{{ issue }}</li>
                    </ul>
                    <p class="mt-2">
                        Growth non le corregge da solo: controlla il bando e sistemale qui sotto.
                    </p>
                </div>

                <ReportingFields :form="form" :options="options" :program="program" />

                <ChapterFields :form="form" :in-use="Boolean(program?.is_in_use)" />

                <!-- Intensità -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel for="min_aid_amount" value="Contributo minimo per progetto, in euro" />
                            <MoneyInput id="min_aid_amount" v-model="form.min_aid_amount" :error="form.errors.min_aid_amount" />
                        </div>
                        <div>
                            <InputLabel for="max_aid_amount" value="Contributo massimo per progetto, in euro" />
                            <MoneyInput id="max_aid_amount" v-model="form.max_aid_amount" :error="form.errors.max_aid_amount" />
                        </div>
                    </div>
                    <div class="flex items-center justify-between">
                        <div class="max-w-3xl">
                            <h3 class="text-base font-semibold text-gray-800">
                                Intensità di aiuto: quanto contributo spetta
                            </h3>
                            <p class="text-sm text-gray-500">
                                È la parte di spesa ammissibile che il bando
                                restituisce. Non è la quota del capitolo:
                                un capitolo può pesare il 30-40% del progetto e
                                ricevere un contributo del 70%.
                            </p>
                        </div>
                        <SecondaryButton type="button" @click="addIntensity">
                            Aggiungi intensità
                        </SecondaryButton>
                    </div>

                    <div
                        v-for="(intensity, index) in form.aid_intensities"
                        :key="index"
                        class="grid grid-cols-1 gap-3 rounded-md border border-gray-200 p-4 sm:grid-cols-6"
                    >
                        <div>
                            <InputLabel
                                :for="`int_cat_${index}`"
                                value="Capitolo"
                            />
                            <select
                                :id="`int_cat_${index}`"
                                v-model="intensity.category_code"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                            >
                                <option value="">Tutti</option>
                                <option
                                    v-for="category in form.expense_categories"
                                    :key="category.code"
                                    :value="category.code"
                                >
                                    {{ category.code }} — {{ category.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel
                                :for="`int_size_${index}`"
                                value="Dimensione"
                            />
                            <select
                                :id="`int_size_${index}`"
                                v-model="intensity.company_size"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                            >
                                <option value="">Tutte</option>
                                <option
                                    v-for="(label, value) in options.company_sizes"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel
                                :for="`int_pct_${index}`"
                                value="Contributo (% della spesa ammissibile)"
                            />
                            <TextInput
                                :id="`int_pct_${index}`"
                                v-model="intensity.percentage"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel
                                :for="`int_amount_${index}`"
                                value="Contributo massimo in euro"
                            />
                            <MoneyInput
                                :id="`int_amount_${index}`"
                                v-model="intensity.max_amount"
                            />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel
                                :for="`int_notes_${index}`"
                                value="Note"
                            />
                            <TextInput
                                :id="`int_notes_${index}`"
                                v-model="intensity.notes"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div class="sm:col-span-6">
                            <DangerButton
                                type="button"
                                @click="form.aid_intensities.splice(index, 1)"
                            >
                                Rimuovi
                            </DangerButton>
                        </div>
                    </div>
                </div>

                <RuleFields :form="form" :options="options" />

                <DocumentFields :form="form" :options="options" :suggested="suggestedDocuments" />

                <div class="flex items-center justify-end gap-3">
                    <Link :href="route('grant-programs.index')">
                        <SecondaryButton type="button">Annulla</SecondaryButton>
                    </Link>
                    <PrimaryButton :disabled="form.processing">
                        {{ isEdit ? 'Salva modifiche' : 'Crea bando' }}
                    </PrimaryButton>
                </div>
            </form>
        </div>
        <DocumentChangesModal :preview="preview" :busy="form.processing" @confirm="submit" @close="closePreview" />
    </AuthenticatedLayout>
</template>
