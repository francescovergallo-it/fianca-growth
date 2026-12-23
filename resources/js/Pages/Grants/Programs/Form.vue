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
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    program: { type: Object, default: null },
    options: { type: Object, required: true },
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
    ateco_included: (props.program?.ateco_included ?? []).join(', '),
    ateco_excluded: (props.program?.ateco_excluded ?? []).join(', '),
    need_categories: (props.program?.need_categories ?? []).join(', '),
    tags: (props.program?.tags ?? []).join(', '),
    notes: props.program?.notes ?? '',
    google_drive_folder_id: props.program?.google_drive_folder_id ?? '',
    is_active: props.program?.is_active ?? true,

    expense_categories: (props.program?.expense_categories ?? []).map((c) => ({
        code: c.code,
        name: c.name,
        description: c.description ?? '',
        min_share_percent: c.min_share_percent ?? '',
        max_share_percent: c.max_share_percent ?? '',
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
        message: r.message,
        severity: r.severity,
        // I parametri si modificano come campi separati e non come JSON
        // grezzo: chi configura un bando non deve scrivere JSON a mano.
        param_percent: r.params?.percent ?? '',
        param_amount: r.params?.amount ?? '',
        param_months: r.params?.months ?? '',
        param_days: r.params?.days ?? '',
        param_event: r.params?.event ?? '',
        scope_category_codes: (r.scope?.category_codes ?? []).join(', '),
        scope_threshold_group: r.scope?.threshold_group ?? '',
        is_active: r.is_active,
    })),

    document_requirements: (props.program?.document_requirements ?? []).map(
        (d) => ({
            document_type_id: d.document_type_id,
            phase: d.phase,
            is_mandatory: d.is_mandatory,
            scope: d.scope,
            client_instructions: d.client_instructions ?? '',
            min_investment_amount: d.min_investment_amount ?? '',
            template_url: d.template_url ?? '',
            is_active: d.is_active,
        }),
    ),
});

// «Non trovata» non ha una data; una data scritta dopo «Non trovata» sì.
const onDeadlineType = () => {
    if (form.deadline_type === 'unknown') {
        form.window_closes_at = '';
        form.window_closes_time = '';
    }
};

const addCategory = () => {
    form.expense_categories.push({
        code: '',
        name: '',
        description: '',
        min_share_percent: '',
        max_share_percent: '',
        max_amount: '',
        counts_toward_threshold: false,
        threshold_group: '',
        is_active: true,
    });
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

const addRule = () => {
    form.rules.push({
        type: 'min_share',
        message: '',
        severity: 'warning',
        param_percent: '',
        param_amount: '',
        param_months: '',
        param_days: '',
        param_event: '',
        scope_category_codes: '',
        scope_threshold_group: '',
        is_active: true,
    });
};

const addRequirement = () => {
    form.document_requirements.push({
        document_type_id: '',
        phase: 'application',
        is_mandatory: true,
        scope: 'specific',
        client_instructions: '',
        min_investment_amount: '',
        template_url: '',
        is_active: true,
    });
};

const requiredParamsFor = (type) =>
    props.options.rule_required_params[type] ?? [];

const splitList = (value) =>
    String(value || '')
        .split(',')
        .map((item) => item.trim())
        .filter((item) => item !== '');

// Accanto ai codici scritti a mano, i nomi: un codice sbagliato si vede subito.
const chapterNames = (codes) =>
    splitList(codes)
        .map((code) => {
            const chapter = form.expense_categories.find((c) => c.code === code);

            return chapter
                ? `${code} — ${chapter.name}`
                : `${code}: capitolo non trovato`;
        })
        .join(', ');

const nullIfBlank = (value) => (value === '' || value === null ? null : value);

// La trasformazione avviene qui e non nel controller: il payload inviato al
// server è già nella forma che il FormRequest valida, così i messaggi di
// errore tornano indicizzati sulle righe giuste.
const createAnyway = () => {
    form.confirm_duplicate = true;
    submit();
};

const submit = () => {
    form
        .transform((data) => ({
            ...data,
            ateco_included: splitList(data.ateco_included),
            ateco_excluded: splitList(data.ateco_excluded),
            need_categories: splitList(data.need_categories),
            tags: splitList(data.tags),

            expense_categories: data.expense_categories.map((c, index) => ({
                ...c,
                min_share_percent: nullIfBlank(c.min_share_percent),
                max_share_percent: nullIfBlank(c.max_share_percent),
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
                const params = {};
                if (r.param_percent !== '') params.percent = r.param_percent;
                if (r.param_amount !== '') params.amount = r.param_amount;
                if (r.param_months !== '') params.months = r.param_months;
                if (r.param_days !== '') params.days = r.param_days;
                if (r.param_event !== '') params.event = r.param_event;

                const scope = {};
                const codes = splitList(r.scope_category_codes);
                if (codes.length) scope.category_codes = codes;
                if (r.scope_threshold_group !== '')
                    scope.threshold_group = r.scope_threshold_group;

                return {
                    id: r.id,
                    type: r.type,
                    message: r.message,
                    severity: r.severity,
                    params,
                    scope,
                    is_active: r.is_active,
                    sort_order: index,
                };
            }),

            document_requirements: data.document_requirements.map(
                (d, index) => ({
                    ...d,
                    template_url: nullIfBlank(d.template_url),
                    sort_order: index,
                }),
            ),
        }))
        [isEdit.value ? 'put' : 'post'](
            isEdit.value
                ? route('grant-programs.update', props.program.id)
                : route('grant-programs.store'),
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
                @submit.prevent="submit"
            >
                <div
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    I dati inseriti restano marcati «da validare» finché un
                    amministratore non dichiara di averli verificati sul bando
                    ufficiale. Modificare un bando già validato lo riporta a
                    «da validare»: i numeri nuovi non li ha controllati
                    nessuno.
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
                                for="need_categories"
                                value="Categorie di bisogno (per l'abbinamento)"
                            />
                            <TextInput
                                id="need_categories"
                                v-model="form.need_categories"
                                class="mt-1 block w-full"
                                placeholder="macchinari, digitalizzazione"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="tags"
                                value="Tag (esg, economia circolare, crisi)"
                            />
                            <TextInput
                                id="tags"
                                v-model="form.tags"
                                class="mt-1 block w-full"
                            />
                        </div>
                    </div>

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
                        <p class="mt-1 text-xs text-gray-500">
                            Testo libero: la cumulabilità è materia da leggere,
                            non da calcolare.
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

                <!-- Rendicontazione: i dati che si leggono sull'Avviso -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <div>
                        <h3 class="text-base font-semibold text-gray-800">Rendicontazione</h3>
                        <p class="text-sm text-gray-500">
                            Dati da leggere sull'Avviso. «Non letto» non è «no»: finché un
                            campo resta su «non letto», il controllo che lo usa si dichiara
                            non verificato invece di assumere una risposta.
                        </p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel value="Spese pagate in parte" />
                            <select v-model="form.partial_payment_reporting" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="none">Non si rendicontano finché non sono pagate per intero</option>
                                <option value="pro_quota">Si rendiconta la quota pagata</option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.partial_payment_reporting" />
                        </div>

                        <div>
                            <InputLabel value="Vincolo di spesa" />
                            <select v-model="form.spending_constraint" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option v-for="(label, value) in options.spending_constraints" :key="value" :value="value">
                                    {{ label }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.spending_constraint" />
                        </div>

                        <div class="sm:col-span-2">
                            <InputLabel value="Il vincolo, a parole (se serve)" />
                            <textarea v-model="form.spending_constraint_note" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm"></textarea>
                        </div>

                        <div v-for="campo in [
                            ['requires_cup_in_payment_reason', 'CUP nella causale del bonifico'],
                            ['requires_invoice_in_payment_reason', 'Riferimento alla fattura nella causale'],
                            ['requires_supplier_release', 'Liberatoria del fornitore obbligatoria'],
                            ['requires_sworn_appraisal_related', 'Perizia giurata per forniture da collegate'],
                        ]" :key="campo[0]">
                            <InputLabel :value="campo[1]" />
                            <select v-model="form[campo[0]]" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">Non letto</option>
                                <option value="1">Sì, la pretende</option>
                                <option value="0">No</option>
                            </select>
                            <InputError class="mt-1" :message="form.errors[campo[0]]" />
                        </div>

                        <div>
                            <InputLabel value="Giorni per rispondere a un'integrazione" />
                            <TextInput v-model="form.integration_response_days" type="number" min="1" class="mt-1 block w-40" />
                            <p class="mt-1 text-xs text-gray-500">
                                Si propone il termine dalla data di ricezione della PEC; vuoto, non si propone niente.
                            </p>
                            <InputError class="mt-1" :message="form.errors.integration_response_days" />
                        </div>

                        <div>
                            <InputLabel value="Effetto incentivazione: impegni non prima di" />
                            <select v-model="form.incentive_reference_event" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">Presentazione della domanda (predefinito)</option>
                                <option v-for="(label, value) in options.incentive_events" :key="value" :value="value">
                                    {{ label }}
                                </option>
                            </select>
                            <TextInput
                                v-if="form.incentive_reference_event === 'data_fissa'"
                                v-model="form.incentive_reference_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-2 block"
                            />
                            <InputError class="mt-1" :message="form.errors.incentive_reference_date" />
                        </div>

                        <div class="sm:col-span-2">
                            <InputLabel value="Modello di liberatoria dell'Avviso (se ne ha uno)" />
                            <textarea v-model="form.supplier_release_template" rows="4" class="mt-1 block w-full rounded-md border-gray-300 text-sm"></textarea>
                            <p class="mt-1 text-xs text-gray-500">
                                Se c'è, vince sul testo di cortesia del facsimile.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Capitoli di spesa -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Capitoli di spesa
                            </h3>
                            <p class="text-sm text-gray-500">
                                Il codice identifica il capitolo nel tempo: non
                                cambiarlo su un bando già in uso, perché le
                                spese già classificate lo usano.
                            </p>
                        </div>
                        <SecondaryButton type="button" @click="addCategory">
                            Aggiungi capitolo
                        </SecondaryButton>
                    </div>

                    <div
                        v-for="(category, index) in form.expense_categories"
                        :key="index"
                        class="rounded-md border border-gray-200 p-4"
                    >
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-6">
                            <div>
                                <InputLabel :for="`cat_code_${index}`" value="Codice" />
                                <TextInput
                                    :id="`cat_code_${index}`"
                                    v-model="category.code"
                                    class="mt-1 block w-full font-mono"
                                    maxlength="50"
                                />
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `expense_categories.${index}.code`
                                        ]
                                    "
                                />
                            </div>
                            <div class="sm:col-span-2">
                                <InputLabel :for="`cat_name_${index}`" value="Nome" />
                                <TextInput
                                    :id="`cat_name_${index}`"
                                    v-model="category.name"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `expense_categories.${index}.name`
                                        ]
                                    "
                                />
                            </div>
                            <div>
                                <InputLabel
                                    :for="`cat_min_${index}`"
                                    value="Quota min. %"
                                />
                                <TextInput
                                    :id="`cat_min_${index}`"
                                    v-model="category.min_share_percent"
                                    type="number"
                                    step="0.01"
                                    class="mt-1 block w-full"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    :for="`cat_max_${index}`"
                                    value="Quota max. %"
                                />
                                <TextInput
                                    :id="`cat_max_${index}`"
                                    v-model="category.max_share_percent"
                                    type="number"
                                    step="0.01"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `expense_categories.${index}.max_share_percent`
                                        ]
                                    "
                                />
                            </div>
                            <div>
                                <InputLabel
                                    :for="`cat_amount_${index}`"
                                    value="Massimale EUR"
                                />
                                <MoneyInput
                                    :id="`cat_amount_${index}`"
                                    v-model="category.max_amount"
                                />
                            </div>
                        </div>

                        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div class="sm:col-span-2">
                                <InputLabel
                                    :for="`cat_group_${index}`"
                                    value="Gruppo soglia"
                                />
                                <TextInput
                                    :id="`cat_group_${index}`"
                                    v-model="category.threshold_group"
                                    class="mt-1 block w-full"
                                    placeholder="innovazione_marketing"
                                />
                                <p class="mt-1 text-xs text-gray-500">
                                    Capitoli con lo stesso gruppo vengono
                                    sommati dalle regole di quota.
                                </p>
                            </div>
                            <div class="flex flex-col justify-center gap-2 pt-5">
                                <label class="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        v-model:checked="
                                            category.counts_toward_threshold
                                        "
                                    />
                                    Concorre alla soglia
                                </label>
                                <label class="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        v-model:checked="category.is_active"
                                    />
                                    Attivo
                                </label>
                            </div>
                        </div>

                        <p class="mt-2 text-xs text-gray-500">
                            Per rimuovere un capitolo togli la spunta
                            «Attivo»: eliminarlo staccherebbe le spese già
                            imputate.
                        </p>
                    </div>
                </div>

                <!-- Intensità -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex items-center justify-between">
                        <h3 class="text-base font-semibold text-gray-800">
                            Intensità di aiuto
                        </h3>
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
                                value="Percentuale"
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
                                value="Massimale EUR"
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

                <!-- Regole -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Regole verificate sulle pratiche
                            </h3>
                            <p class="text-sm text-gray-500">
                                Compila i parametri richiesti dal tipo: una
                                regola senza parametro non verifica nulla.
                            </p>
                        </div>
                        <SecondaryButton type="button" @click="addRule">
                            Aggiungi regola
                        </SecondaryButton>
                    </div>

                    <div
                        v-for="(rule, index) in form.rules"
                        :key="index"
                        class="space-y-3 rounded-md border border-gray-200 p-4"
                    >
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div>
                                <InputLabel
                                    :for="`rule_type_${index}`"
                                    value="Tipo"
                                />
                                <select
                                    :id="`rule_type_${index}`"
                                    v-model="rule.type"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                                >
                                    <option
                                        v-for="(label, value) in options.rule_types"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <div>
                                <InputLabel
                                    :for="`rule_sev_${index}`"
                                    value="Gravità"
                                />
                                <select
                                    :id="`rule_sev_${index}`"
                                    v-model="rule.severity"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                                >
                                    <option
                                        v-for="(label, value) in options.severities"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <div class="flex items-center gap-2 pt-6">
                                <label class="flex items-center gap-2 text-sm">
                                    <Checkbox v-model:checked="rule.is_active" />
                                    Attiva
                                </label>
                            </div>
                        </div>

                        <div>
                            <InputLabel
                                :for="`rule_msg_${index}`"
                                value="Messaggio mostrato all'operatore"
                            />
                            <textarea
                                :id="`rule_msg_${index}`"
                                v-model="rule.message"
                                rows="2"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            ></textarea>
                            <InputError
                                class="mt-1"
                                :message="form.errors[`rules.${index}.message`]"
                            />
                        </div>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-5">
                            <div
                                v-if="requiredParamsFor(rule.type).includes('percent')"
                            >
                                <InputLabel
                                    :for="`rule_pct_${index}`"
                                    value="Percentuale"
                                />
                                <TextInput
                                    :id="`rule_pct_${index}`"
                                    v-model="rule.param_percent"
                                    type="number"
                                    step="0.01"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `rules.${index}.params.percent`
                                        ]
                                    "
                                />
                            </div>
                            <div
                                v-if="requiredParamsFor(rule.type).includes('amount')"
                            >
                                <InputLabel
                                    :for="`rule_amt_${index}`"
                                    value="Importo EUR"
                                />
                                <MoneyInput
                                    :id="`rule_amt_${index}`"
                                    v-model="rule.param_amount"
                                    :error="
                                        form.errors[
                                            `rules.${index}.params.amount`
                                        ]
                                    "
                                />
                            </div>
                            <div
                                v-if="requiredParamsFor(rule.type).includes('months')"
                            >
                                <InputLabel
                                    :for="`rule_mon_${index}`"
                                    value="Mesi"
                                />
                                <TextInput
                                    :id="`rule_mon_${index}`"
                                    v-model="rule.param_months"
                                    type="number"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `rules.${index}.params.months`
                                        ]
                                    "
                                />
                            </div>
                            <div
                                v-if="requiredParamsFor(rule.type).includes('days')"
                            >
                                <InputLabel
                                    :for="`rule_day_${index}`"
                                    value="Giorni"
                                />
                                <TextInput
                                    :id="`rule_day_${index}`"
                                    v-model="rule.param_days"
                                    type="number"
                                    class="mt-1 block w-full"
                                />
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[`rules.${index}.params.days`]
                                    "
                                />
                            </div>
                            <div
                                v-if="requiredParamsFor(rule.type).includes('event')"
                            >
                                <InputLabel
                                    :for="`rule_evt_${index}`"
                                    value="Evento di riferimento"
                                />
                                <select
                                    :id="`rule_evt_${index}`"
                                    v-model="rule.param_event"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                                >
                                    <option value="">—</option>
                                    <option value="granted_at">Concessione</option>
                                    <option value="submitted_at">Presentazione</option>
                                    <option value="investment_start_date">
                                        Inizio investimento
                                    </option>
                                </select>
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `rules.${index}.params.event`
                                        ]
                                    "
                                />
                            </div>
                        </div>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <InputLabel
                                    :for="`rule_codes_${index}`"
                                    value="Capitoli (codici separati da virgola)"
                                />
                                <TextInput
                                    :id="`rule_codes_${index}`"
                                    v-model="rule.scope_category_codes"
                                    class="mt-1 block w-full"
                                    placeholder="INN, MKT"
                                />
                                <p
                                    v-if="chapterNames(rule.scope_category_codes)"
                                    class="mt-1 text-xs text-gray-500"
                                >
                                    {{ chapterNames(rule.scope_category_codes) }}
                                </p>
                            </div>
                            <div>
                                <InputLabel
                                    :for="`rule_group_${index}`"
                                    value="Oppure gruppo soglia"
                                />
                                <TextInput
                                    :id="`rule_group_${index}`"
                                    v-model="rule.scope_threshold_group"
                                    class="mt-1 block w-full"
                                    placeholder="innovazione_marketing"
                                />
                            </div>
                        </div>
                        <InputError
                            :message="form.errors[`rules.${index}.scope`]"
                        />

                        <DangerButton
                            type="button"
                            @click="form.rules.splice(index, 1)"
                        >
                            Rimuovi regola
                        </DangerButton>
                    </div>
                </div>

                <!-- Documenti richiesti -->
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Documenti richiesti
                            </h3>
                            <p class="text-sm text-gray-500">
                                Le istruzioni che scrivi qui sono quelle che
                                legge il cliente nella sua area.
                            </p>
                        </div>
                        <SecondaryButton type="button" @click="addRequirement">
                            Aggiungi documento
                        </SecondaryButton>
                    </div>

                    <div
                        v-for="(requirement, index) in form.document_requirements"
                        :key="index"
                        class="space-y-3 rounded-md border border-gray-200 p-4"
                    >
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                            <div>
                                <InputLabel
                                    :for="`req_type_${index}`"
                                    value="Tipo di documento"
                                />
                                <select
                                    :id="`req_type_${index}`"
                                    v-model="requirement.document_type_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                                >
                                    <option value="">Seleziona</option>
                                    <option
                                        v-for="type in options.document_types"
                                        :key="type.id"
                                        :value="type.id"
                                    >
                                        {{ type.name }}
                                    </option>
                                </select>
                                <InputError
                                    class="mt-1"
                                    :message="
                                        form.errors[
                                            `document_requirements.${index}.document_type_id`
                                        ]
                                    "
                                />
                            </div>
                            <div>
                                <InputLabel
                                    :for="`req_phase_${index}`"
                                    value="Fase"
                                />
                                <select
                                    :id="`req_phase_${index}`"
                                    v-model="requirement.phase"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                                >
                                    <option
                                        v-for="(label, value) in options.phases"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <div>
                                <InputLabel
                                    :for="`req_scope_${index}`"
                                    value="Ambito"
                                />
                                <select
                                    :id="`req_scope_${index}`"
                                    v-model="requirement.scope"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm"
                                >
                                    <option
                                        v-for="(
                                            label, value
                                        ) in options.requirement_scopes"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <div class="flex flex-col justify-center gap-2 pt-5">
                                <label class="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        v-model:checked="requirement.is_mandatory"
                                    />
                                    Obbligatorio
                                </label>
                                <label class="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        v-model:checked="requirement.is_active"
                                    />
                                    Attivo
                                </label>
                            </div>
                        </div>

                        <div>
                            <InputLabel
                                :for="`req_instr_${index}`"
                                value="Istruzioni per il cliente"
                            />
                            <textarea
                                :id="`req_instr_${index}`"
                                v-model="requirement.client_instructions"
                                rows="2"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                placeholder="Serve la visura camerale aggiornata. Possiamo richiederla noi se preferite."
                            ></textarea>
                        </div>

                        <div>
                            <InputLabel
                                :for="`req_threshold_${index}`"
                                value="Richiesto solo sopra un investimento di (€)"
                            />
                            <MoneyInput
                                :id="`req_threshold_${index}`"
                                v-model="requirement.min_investment_amount"
                            />
                            <p class="mt-1 text-xs text-gray-500">
                                Vuoto = sempre richiesto. Con la soglia, sotto non si chiede e
                                senza investimento noto si chiede comunque.
                            </p>
                        </div>

                        <DangerButton
                            type="button"
                            @click="form.document_requirements.splice(index, 1)"
                        >
                            Rimuovi documento
                        </DangerButton>
                    </div>
                </div>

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
    </AuthenticatedLayout>
</template>
