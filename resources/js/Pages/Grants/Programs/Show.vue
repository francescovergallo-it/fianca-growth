<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import WorkItemTemplateEditor from '@/Components/WorkItemTemplateEditor.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { chapterLabel, chapterLimits, ruleConsequence, ruleStatement } from '@/utils/grantRules';
import { computed } from 'vue';
import FundableProjects from './Partials/FundableProjects.vue';
import ReadingNotice from './Partials/ReadingNotice.vue';
import ReportingSummary from './Partials/ReportingSummary.vue';
import { readingAction } from '@/utils/readingAction';
import GrantFaqs from './Partials/GrantFaqs.vue';
import SourcesPanel from './Partials/SourcesPanel.vue';
import ValidationPanel from './Partials/ValidationPanel.vue';

const props = defineProps({
    program: { type: Object, required: true },
    workTemplates: { type: Object, required: true },
    projects: { type: Object, required: true },
    windowHistory: { type: Array, default: () => [] },
    driveFolderId: { type: String, default: null },
    reportingLabels: { type: Object, required: true },
    sourceWarnings: { type: Array, default: () => [] },
    reading: { type: Object, default: null },
    canStartReading: { type: Boolean, default: false },
    sources: { type: Object, required: true },
    proposedNotes: { type: Array, default: () => [] },
    validation: { type: Object, required: true },
    faqs: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();

const decideNote = (id, decision) =>
    router.post(route(`grant-programs.notes.${decision}`, [props.program.id, id]), {}, { preserveScroll: true });

// Se c'è qualcosa da fare, o la lettura è in corso, il riquadro sta in vista.
const todo = computed(() => readingAction(props.reading, { canUpdate: props.can.update, canStart: props.canStartReading }));
const readingFirst = computed(() => todo.value !== null || props.reading?.running === true);
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const formatAmount = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
          }).format(value);

const formatPercent = (value) =>
    value === null || value === undefined ? '—' : `${value}%`;

// Solo i dati che qualcuno ha letto: una riga vuota non dice niente.
const sheet = computed(() => {
    const p = props.program;
    const amount = (value) => (value === null ? null : formatAmount(value));

    return [
        { label: 'Modalità', value: p.selection_mode_label },
        { label: 'Dotazione', value: amount(p.total_budget) },
        { label: 'Investimento minimo', value: amount(p.min_investment_amount) },
        { label: 'Investimento massimo', value: amount(p.max_investment_amount) },
        { label: 'Importi diversi per tipo d\'impresa', value: p.amount_notes, long: true },
        { label: 'CIG richiesto', value: p.requires_cig === null ? null : p.requires_cig ? 'Sì' : 'No' },
        { label: 'Beneficiari', value: p.beneficiaries, long: true },
        { label: 'Spese non ammesse', value: p.excluded_expenses, long: true },
        { label: 'Regole di rendicontazione', value: p.reporting_rules, long: true },
    ].filter((row) => row.value);
});

// Le fasi si presentano in ordine, con i documenti raggruppati: è l'ordine in
// cui l'operatore li chiede al cliente.
const requirementsByPhase = computed(() =>
    props.program.document_phases.map((phase) => ({
        ...phase,
        items: props.program.document_requirements.filter((requirement) => requirement.phase === phase.key),
    })),
);

const thresholdGroups = computed(() => {
    const groups = new Map();

    props.program.expense_categories
        .filter((category) => category.threshold_group)
        .forEach((category) => {
            if (!groups.has(category.threshold_group)) {
                groups.set(category.threshold_group, []);
            }
            groups.get(category.threshold_group).push(chapterLabel(category));
        });

    return [...groups.entries()].map(([name, codes]) => ({ name, codes }));
});

const destroy = () => {
    router.delete(route('grant-programs.destroy', props.program.id));
};
</script>

<template>
    <Head :title="program.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Catalogo bandi
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ program.name }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ program.funding_entity || 'Ente non indicato' }}
                        <span v-if="program.measure"> · {{ program.measure }}</span>
                        <span v-if="program.edition"> · {{ program.edition }}</span>
                        <span v-if="program.code"> · codice {{ program.code }}</span>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Link :href="route('grant-programs.index')">
                        <SecondaryButton>Torna al catalogo</SecondaryButton>
                    </Link>
                    <Link :href="route('grant-programs.space', program.id)">
                        <SecondaryButton>Spazio AI</SecondaryButton>
                    </Link>
                    <Link :href="route('grant-programs.fit', program.id)">
                        <SecondaryButton>Aziende adatte</SecondaryButton>
                    </Link>
                    <Link
                        v-if="can.apply && !validation.blocks"
                        :href="route('grant-applications.create', { grant_program_id: program.id })"
                    >
                        <SecondaryButton>Associa cliente</SecondaryButton>
                    </Link>
                    <Link
                        v-if="can.update"
                        :href="route('grant-programs.edit', program.id)"
                    >
                        <PrimaryButton>Modifica</PrimaryButton>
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

                <div
                    v-if="program.needs_deadline_check || program.status === 'to_verify' || sourceWarnings.length"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
                    role="status"
                >
                    <h3 class="font-semibold">Scadenza e stato da verificare</h3>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        <li v-if="program.deadline_missing">Scadenza: {{ program.deadline_text }}.</li>
                        <li v-if="sources.conflict"><strong>Fonti discordanti.</strong> {{ sources.conflict }}.</li>
                        <li v-if="program.status === 'to_verify'">Non si sa se lo sportello accetta domande.</li>
                        <li v-for="warning in sourceWarnings" :key="warning">{{ warning }}</li>
                    </ul>
                    <p class="mt-2">
                        Controlla sulla fonte ufficiale
                        <template v-if="can.update">
                            e
                            <Link :href="`${route('grant-programs.edit', program.id)}#sportello`" class="font-semibold underline">scrivi scadenza e stato</Link>.
                        </template>
                        <template v-else>e segnala il dato a chi amministra il catalogo.</template>
                    </p>
                </div>

                <ReadingNotice v-if="readingFirst" :program-id="program.id" :reading="reading" :action="todo" :can-update="can.update" />

                <SourcesPanel :program="program" :sources="sources" :can-update="can.update" />

                <ReadingNotice v-if="!readingFirst" :program-id="program.id" :reading="reading" :can-update="can.update" />

                <!-- In cima: un massimale non controllato usato come certo fa sbagliare una pratica. -->
                <ValidationPanel :program="program" :validation="validation" :can-validate="can.validate" />

                <GrantFaqs :program-id="program.id" :faqs="faqs.rows" :can-write="faqs.can_write" />

                <FundableProjects :program-id="program.id" :projects="projects" :can-update="can.update" />

                <!-- Anagrafica del bando -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Dati del bando
                    </h3>
                    <dl
                        class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <div>
                            <dt class="text-gray-500">Territorio</dt>
                            <dd class="font-medium text-gray-800">
                                {{ program.territory || '—' }}
                                <span v-if="program.territory_level_label" class="font-normal text-gray-500">({{ program.territory_level_label }})</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Regime di aiuto</dt>
                            <dd class="font-medium text-gray-800">
                                {{ program.aid_scheme_label }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Forma</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    program.aid_form_labels.length
                                        ? program.aid_form_labels.join(', ')
                                        : '—'
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Sportello</dt>
                            <dd class="font-medium text-gray-800">
                                {{ program.status_label }}
                                <span v-if="program.window_opens_at" class="font-normal text-gray-500">
                                    (apertura {{ formatDate(program.window_opens_at) }})
                                </span>
                            </dd>
                            <dd v-if="program.status_locked" class="mt-1 text-xs text-amber-700">
                                Stato scelto a mano: le date direbbero altro.
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Scadenza</dt>
                            <dd class="font-medium" :class="program.needs_deadline_check ? 'text-amber-800' : 'text-gray-800'">
                                {{ program.deadline_text }}
                            </dd>
                            <dd v-if="program.window_closes_at && !program.window_closes_time" class="mt-1 text-xs text-gray-500">
                                Ora non indicata: vale tutto il giorno.
                            </dd>
                            <dd v-if="program.window_source" class="mt-1 break-words text-xs text-gray-500">
                                Fonte: {{ program.window_source }}
                            </dd>
                            <dd v-if="program.window_note" class="mt-1 whitespace-pre-line text-xs text-gray-500">
                                {{ program.window_note }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Dimensioni ammesse</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    program.eligible_company_sizes.length
                                        ? program.eligible_company_sizes.join(
                                              ', ',
                                          )
                                        : 'Non limitate'
                                }}
                            </dd>
                        </div>
                        <div v-if="program.ownership_labels.length">
                            <dt class="text-gray-500">Imprese giovanili e femminili</dt>
                            <dd class="font-medium text-gray-800">{{ program.ownership_labels.join(', ') }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Link ufficiale</dt>
                            <dd class="font-medium">
                                <a
                                    v-if="program.official_url"
                                    :href="program.official_url"
                                    target="_blank"
                                    rel="noopener"
                                    class="text-indigo-600 hover:underline"
                                >
                                    Apri il bando
                                </a>
                                <span v-else class="text-gray-800">—</span>
                            </dd>
                        </div>
                        <div v-if="driveFolderId">
                            <dt class="text-gray-500">Cartella sul Drive</dt>
                            <dd class="font-medium">
                                <a
                                    :href="`https://drive.google.com/drive/folders/${driveFolderId}`"
                                    target="_blank"
                                    rel="noopener"
                                    class="text-indigo-600 hover:underline"
                                >
                                    Apri la cartella
                                </a>
                            </dd>
                        </div>
                    </dl>

                    <dl v-if="sheet.length" class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <div v-for="row in sheet" :key="row.label" :class="row.long ? 'sm:col-span-2 lg:col-span-3' : ''">
                            <dt class="text-gray-500">{{ row.label }}</dt>
                            <dd class="whitespace-pre-line text-gray-800" :class="row.long ? '' : 'font-medium'">{{ row.value }}</dd>
                        </div>
                    </dl>

                    <div v-if="program.description" class="mt-4">
                        <dt class="text-sm text-gray-500">Descrizione</dt>
                        <p class="mt-1 whitespace-pre-line text-sm text-gray-700">
                            {{ program.description }}
                        </p>
                    </div>

                    <div v-if="program.cumulation_notes" class="mt-4">
                        <dt class="text-sm text-gray-500">Cumulabilità</dt>
                        <p class="mt-1 whitespace-pre-line text-sm text-gray-700">
                            {{ program.cumulation_notes }}
                        </p>
                        <p class="mt-1 break-words text-sm" :class="program.cumulation_source ? 'text-gray-600' : 'font-medium text-amber-900'">
                            {{ program.cumulation_source ? `Fonte: ${program.cumulation_source}` : 'Da verificare: manca la fonte.' }}
                        </p>
                    </div>

                    <div v-if="program.notes" class="mt-4">
                        <dt class="text-sm text-gray-500">Note del bando</dt>
                        <p class="mt-1 whitespace-pre-line text-sm text-gray-700">{{ program.notes }}</p>
                    </div>

                    <div v-if="proposedNotes.length" class="mt-4 space-y-3 rounded-md border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                        <h3 class="font-semibold">Note proposte, da controllare</h3>
                        <div v-for="note in proposedNotes" :key="note.id">
                            <p class="whitespace-pre-line">{{ note.text }}</p>
                            <p v-if="note.by" class="mt-1 text-xs">Proposta da {{ note.by }}</p>
                            <div class="mt-2 flex gap-2">
                                <PrimaryButton type="button" @click="decideNote(note.id, 'add')">Aggiungi alle note</PrimaryButton>
                                <SecondaryButton type="button" @click="decideNote(note.id, 'discard')">Scarta</SecondaryButton>
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="program.rule_issues.length"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <h3 class="font-semibold">Regole da chiarire</h3>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        <li v-for="issue in program.rule_issues" :key="issue">{{ issue }}</li>
                    </ul>
                    <p class="mt-2">Growth non le corregge da solo: va controllato il bando.</p>
                </div>

                <!-- Capitoli di spesa -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Capitoli di spesa
                    </h3>
                    <p class="mt-1 text-sm text-gray-500">
                        Sono l'unità su cui si rendiconta: il fornitore può
                        cambiare, il capitolo no.
                    </p>

                    <div class="mt-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-3 py-2 text-left">Capitolo</th>
                                    <th class="px-3 py-2 text-left">Quanto si può spendere</th>
                                    <th
                                        v-if="thresholdGroups.length"
                                        class="px-3 py-2 text-left"
                                    >
                                        Gruppo con limite comune
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="category in program.expense_categories"
                                    :key="category.id"
                                    :class="
                                        category.is_active ? '' : 'text-gray-400'
                                    "
                                >
                                    <td class="px-3 py-2">
                                        {{ chapterLabel(category) }}
                                        <span
                                            v-if="!category.is_active"
                                            class="ml-1 text-xs"
                                            >(disattivato)</span
                                        >
                                        <p
                                            v-if="category.description"
                                            class="text-xs text-gray-500"
                                        >
                                            {{ category.description }}
                                        </p>
                                    </td>
                                    <td class="px-3 py-2">
                                        {{ chapterLimits(category) || 'Nessun limite' }}
                                    </td>
                                    <td
                                        v-if="thresholdGroups.length"
                                        class="px-3 py-2 text-xs text-gray-600"
                                    >
                                        {{ category.threshold_group || '—' }}
                                    </td>
                                </tr>
                                <tr v-if="program.expense_categories.length === 0">
                                    <td
                                        colspan="3"
                                        class="px-3 py-6 text-center text-gray-500"
                                    >
                                        Nessun capitolo configurato.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-if="thresholdGroups.length"
                        class="mt-3 text-xs text-gray-600"
                    >
                        <p
                            v-for="group in thresholdGroups"
                            :key="group.name"
                        >
                            Gruppo «{{ group.name }}»:
                            {{ group.codes.join(' + ') }}. Le regole che lo usano
                            sommano questi capitoli.
                        </p>
                    </div>
                </div>

                <!-- Intensità -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Intensità di aiuto: quanto contributo spetta
                    </h3>
                    <p v-if="program.min_aid_amount !== null" class="mt-1 text-sm text-gray-700">
                        Contributo minimo per progetto: {{ formatAmount(program.min_aid_amount) }}
                    </p>
                    <p v-if="program.max_aid_amount !== null" class="mt-1 text-sm text-gray-700">
                        Contributo massimo per progetto: {{ formatAmount(program.max_aid_amount) }}
                    </p>
                    <div class="mt-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-3 py-2 text-left">Capitolo</th>
                                    <th class="px-3 py-2 text-left">Dimensione</th>
                                    <th class="px-3 py-2 text-right">% della spesa ammissibile</th>
                                    <th class="px-3 py-2 text-right">Contributo massimo</th>
                                    <th class="px-3 py-2 text-left">Note</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="intensity in program.aid_intensities"
                                    :key="intensity.id"
                                >
                                    <td class="px-3 py-2">
                                        {{
                                            intensity.category_code
                                                ? `${intensity.category_code} — ${intensity.category_name}`
                                                : 'Tutti i capitoli'
                                        }}
                                    </td>
                                    <td class="px-3 py-2">
                                        {{
                                            intensity.company_size_label ||
                                            'Tutte le dimensioni'
                                        }}
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        {{ formatPercent(intensity.percentage) }}
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        {{ formatAmount(intensity.max_amount) }}
                                    </td>
                                    <td class="px-3 py-2 text-xs text-gray-600">
                                        {{ intensity.notes || '—' }}
                                    </td>
                                </tr>
                                <tr v-if="program.aid_intensities.length === 0">
                                    <td
                                        colspan="5"
                                        class="px-3 py-6 text-center text-gray-500"
                                    >
                                        Nessuna intensità configurata.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Regole -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Regole verificate sulle pratiche
                    </h3>

                    <ul class="mt-4 space-y-3">
                        <li
                            v-for="rule in program.rules"
                            :key="rule.id"
                            class="rounded-md border border-gray-200 p-3"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                    :class="rule.severity_classes"
                                >
                                    {{ rule.severity_label }}
                                </span>
                                <span class="text-xs text-gray-500">
                                    {{ rule.type_label }}
                                </span>
                                <span
                                    v-if="rule.validation_state !== 'validata'"
                                    class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                                >
                                    Regola da validare
                                </span>
                                <span
                                    v-if="rule.is_incomplete"
                                    class="inline-flex rounded-full bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
                                    title="Senza questo parametro la regola non verifica nulla"
                                >
                                    Parametro mancante
                                </span>
                                <span
                                    v-if="!rule.is_active"
                                    class="text-xs text-gray-400"
                                    >disattivata</span
                                >
                            </div>
                            <p class="mt-2 text-sm font-medium text-gray-800">
                                {{ ruleStatement(rule, program.expense_categories) }}
                            </p>
                            <p
                                v-if="rule.message !== ruleStatement(rule, program.expense_categories)"
                                class="mt-1 text-sm text-gray-700"
                            >
                                Testo mostrato: {{ rule.message }}
                            </p>
                            <p class="mt-1 text-xs text-gray-600">
                                {{ ruleConsequence(rule) }}
                            </p>
                            <p v-if="rule.source || rule.note" class="mt-1 text-xs text-gray-500">
                                <span v-if="rule.source">Fonte: {{ rule.source }}</span>
                                <span v-if="rule.source && rule.note"> · </span>
                                <span v-if="rule.note">{{ rule.note }}</span>
                            </p>
                        </li>
                        <li
                            v-if="program.rules.length === 0"
                            class="py-6 text-center text-sm text-gray-500"
                        >
                            Nessuna regola configurata.
                        </li>
                    </ul>
                </div>

                <ReportingSummary :program="program" :labels="reportingLabels" />

                <!-- Documenti richiesti -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Documenti richiesti
                    </h3>
                    <p class="mt-1 text-sm text-gray-500">
                        I documenti marcati «aziendale» si cercano
                        nell'archivio del cliente prima di chiederglieli di
                        nuovo.
                    </p>

                    <div class="mt-4 space-y-5">
                        <div
                            v-for="group in requirementsByPhase"
                            :key="group.key"
                        >
                            <h4
                                class="text-sm font-semibold uppercase tracking-wide text-gray-600"
                            >
                                {{ group.label }}
                            </h4>
                            <p v-if="!group.items.length" class="mt-1 text-sm" :class="group.configured ? 'text-gray-600' : 'text-amber-800'">
                                {{ group.configured ? 'In questa fase non servono documenti.' : 'Da configurare. Il bando si può già usare.' }}
                            </p>
                            <ul class="mt-2 space-y-2">
                                <li
                                    v-for="requirement in group.items"
                                    :key="requirement.id"
                                    class="rounded-md border border-gray-200 p-3 text-sm"
                                >
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-gray-800">
                                            {{ requirement.document_type_name }}
                                        </span>
                                        <span
                                            v-if="requirement.is_mandatory"
                                            class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700"
                                            >obbligatorio</span
                                        >
                                        <span
                                            v-else
                                            class="inline-flex rounded-full bg-gray-50 px-2 py-0.5 text-xs text-gray-500"
                                            >facoltativo</span
                                        >
                                        <span
                                            v-if="requirement.scope === 'base'"
                                            class="inline-flex rounded-full bg-sky-50 px-2 py-0.5 text-xs text-sky-700 ring-1 ring-sky-200"
                                            >aziendale, riusabile</span
                                        >
                                    </div>
                                    <p
                                        v-if="requirement.client_instructions"
                                        class="mt-1 text-xs text-gray-600"
                                    >
                                        Testo per il cliente:
                                        {{ requirement.client_instructions }}
                                    </p>
                                    <p v-if="requirement.internal_notes" class="mt-1 whitespace-pre-line text-xs text-gray-600">
                                        Nota interna, il cliente non la vede: {{ requirement.internal_notes }}
                                    </p>
                                    <p v-if="requirement.needs_review" class="mt-1 text-xs font-medium text-amber-800">
                                        Da rivedere: la fase non era certa. Si conferma dalla modifica del bando.
                                    </p>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!--
                    Le attivita' dell'istruttoria.
                    Vive nella pagina del bando perche' la domanda «cosa si fa
                    per questo bando» si fa guardando il bando.
                -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div
                        class="flex flex-wrap items-start justify-between gap-3"
                    >
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Attività dell'istruttoria
                            </h3>
                            <p class="mt-1 text-sm text-gray-600">
                                {{ workTemplates.notice }}
                            </p>
                        </div>
                        <span
                            v-if="workTemplates.in_use !== 'none'"
                            class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs text-gray-700"
                        >
                            peso totale {{ workTemplates.total_weight }}
                        </span>
                    </div>

                    <div class="mt-5">
                        <WorkItemTemplateEditor
                            :templates="workTemplates.own"
                            :store-url="
                                route(
                                    'grant-programs.work-item-templates.store',
                                    program.id,
                                )
                            "
                            :can-manage="can.manageWorkTemplates"
                        />
                    </div>

                    <!--
                        I generici si mostrano solo quando valgono davvero.
                        Elencarli accanto a quelli del bando quando non si
                        usano farebbe credere che si sommino, e qualcuno li
                        duplicherebbe su ogni bando per sicurezza.
                    -->
                    <div
                        v-if="
                            workTemplates.in_use === 'generic' &&
                            workTemplates.generic.length > 0
                        "
                        class="mt-6 border-t border-gray-100 pt-5"
                    >
                        <h4 class="text-sm font-semibold text-gray-700">
                            Modelli generici dello studio, in uso qui
                        </h4>
                        <p class="mt-1 text-xs text-gray-500">
                            Si modificano
                            <Link
                                :href="route('work-item-templates.index')"
                                class="font-medium text-indigo-600 hover:text-indigo-500"
                                >dalla pagina dei modelli</Link
                            >: da qui no, perché cambiarli cambierebbe il
                            processo di ogni bando.
                        </p>
                        <div class="mt-3">
                            <WorkItemTemplateEditor
                                :templates="workTemplates.generic"
                                :store-url="route('work-item-templates.store')"
                                :can-manage="can.manageWorkTemplates"
                                :read-only="true"
                            />
                        </div>
                    </div>
                </div>

                <details v-if="windowHistory.length" class="rounded-lg bg-white p-6 shadow-sm">
                    <summary class="cursor-pointer text-base font-semibold text-gray-800">
                        Storico di stato e scadenza ({{ windowHistory.length }})
                    </summary>
                    <ul class="mt-4 divide-y divide-gray-100 text-sm">
                        <li v-for="change in windowHistory" :key="change.id" class="py-2">
                            <p class="text-gray-800">
                                <strong>{{ change.field }}</strong>:
                                <template v-if="change.from">{{ change.from }} → </template>{{ change.to || 'tolta' }}
                            </p>
                            <p class="break-words text-xs text-gray-500">
                                {{ change.at }}<template v-if="change.author"> · {{ change.author }}</template>
                                · {{ change.source ? `fonte: ${change.source}` : 'fonte non indicata' }}
                            </p>
                            <p v-if="change.note" class="whitespace-pre-line text-xs text-gray-500">{{ change.note }}</p>
                        </li>
                    </ul>
                </details>

                <div
                    v-if="can.delete"
                    class="rounded-lg border border-rose-200 bg-rose-50 p-4"
                >
                    <h3 class="text-sm font-semibold text-rose-900">
                        Elimina il bando
                    </h3>
                    <p class="mt-1 text-sm text-rose-800">
                        Se il bando è collegato a commesse non viene eliminato:
                        in quel caso disattivalo dalla modifica.
                    </p>
                    <DangerButton class="mt-3" @click="destroy">
                        Elimina
                    </DangerButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
