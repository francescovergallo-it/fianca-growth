<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import RuleBlocks from './Partials/RuleBlocks.vue';

const props = defineProps({
    application: { type: Object, required: true },
    completeness: { type: Object, required: true },
    transitions: { type: Array, required: true },
    work: { type: Object, default: () => ({ items: [], progress: {}, split: [] }) },
    assignees: { type: Array, default: () => [] },
    workReadiness: { type: Object, default: () => ({ allowed: true, reason: null }) },
    ruleBlocks: { type: Object, default: () => ({ current: [], history: [] }) },
    referenceLabel: { type: String, default: null },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const transitionNote = ref('');

// ------------------------------------------------------------------ lavoro

const generateWork = () =>
    router.post(
        route('grant-applications.work-items.generate', props.application.id),
        {},
        { preserveScroll: true },
    );

const assignForm = useForm({ assigned_to: '', reason: '' });
const assigningId = ref(null);

const dueForm = useForm({ due_at: '' });
const reschedulingId = ref(null);

const toggleReschedule = (item) => {
    dueForm.clearErrors();
    dueForm.due_at = item.due_at || '';
    reschedulingId.value = reschedulingId.value === item.id ? null : item.id;
};

const reschedule = (item) =>
    dueForm.post(
        route('grant-applications.work-items.reschedule', [props.application.id, item.id]),
        {
            preserveScroll: true,
            onSuccess: () => {
                reschedulingId.value = null;
            },
        },
    );

const assign = (item) => {
    assignForm.post(
        route('grant-applications.work-items.assign', [props.application.id, item.id]),
        {
            preserveScroll: true,
            onSuccess: () => {
                assigningId.value = null;
                assignForm.reset();
            },
        },
    );
};

const blockForm = useForm({ action: 'block', reason: '' });
const blockingId = ref(null);

const transition = (item, action) =>
    router.post(
        route('grant-applications.work-items.transition', [props.application.id, item.id]),
        { action },
        { preserveScroll: true },
    );

const block = (item) => {
    blockForm.post(
        route('grant-applications.work-items.transition', [props.application.id, item.id]),
        {
            preserveScroll: true,
            onSuccess: () => {
                blockingId.value = null;
                blockForm.reset();
            },
        },
    );
};

const verify = (item) =>
    router.post(
        route('grant-applications.work-items.verify', [props.application.id, item.id]),
        {},
        { preserveScroll: true },
    );

const workStatusClass = (item) => {
    if (item.is_late) return 'text-rose-700';
    if (item.status === 'blocked') return 'text-rose-700';
    if (item.status === 'done') return 'text-emerald-700';
    if (item.status === 'in_progress') return 'text-indigo-700';
    return 'text-gray-600';
};

const formatAmount = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const documentsByPhase = computed(() => {
    const groups = new Map();

    props.application.documents.forEach((document) => {
        if (!groups.has(document.phase)) {
            groups.set(document.phase, {
                key: document.phase,
                label: document.phase_label,
                items: [],
            });
        }
        groups.get(document.phase).items.push(document);
    });

    return [...groups.values()];
});

const documentStatusClasses = (status) => {
    if (status === 'verified') return 'bg-emerald-50 text-emerald-700 ring-emerald-200';
    if (status === 'provided') return 'bg-sky-50 text-sky-700 ring-sky-200';
    if (status === 'rejected') return 'bg-rose-50 text-rose-700 ring-rose-200';
    if (status === 'expired') return 'bg-amber-50 text-amber-800 ring-amber-200';
    return 'bg-gray-100 text-gray-600 ring-gray-200';
};

const applyTransition = (status) => {
    router.post(
        route('grant-applications.transition', props.application.id),
        { status, note: transitionNote.value || null },
        {
            preserveScroll: true,
            onSuccess: () => {
                transitionNote.value = '';
            },
        },
    );
};

const syncDocuments = () => {
    router.post(
        route('grant-applications.documents.sync', props.application.id),
        {},
        { preserveScroll: true },
    );
};

// Chiede al cliente i soli documenti obbligatori che non ci sono: richiederne
// uno gia' mandato e' il modo piu' diretto per far smettere di rispondere.
const requestMissingDocuments = () => {
    router.post(
        route('grant-applications.request-documents', props.application.id),
        {},
        { preserveScroll: true },
    );
};

const destroy = () => {
    router.delete(route('grant-applications.destroy', props.application.id));
};
</script>

<template>
    <Head :title="application.code || `Pratica #${application.id}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Pratica ·
                        <Link
                            :href="route('clients.show', application.client_id)"
                            class="text-indigo-600 hover:underline"
                        >
                            {{ application.client_name }}
                        </Link>
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ application.code || `Pratica #${application.id}` }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        <Link
                            :href="
                                route(
                                    'grant-programs.show',
                                    application.grant_program_id,
                                )
                            "
                            class="text-indigo-600 hover:underline"
                        >
                            {{ application.program_name }}
                        </Link>
                        <span v-if="application.program_funding_entity">
                            · {{ application.program_funding_entity }}
                        </span>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Link :href="route('grant-applications.index')">
                        <SecondaryButton>Tutte le pratiche</SecondaryButton>
                    </Link>
                    <Link
                        :href="
                            route(
                                'grant-applications.plan.index',
                                application.id,
                            )
                        "
                    >
                        <SecondaryButton>Piano investimenti</SecondaryButton>
                    </Link>
                    <Link
                        :href="
                            route(
                                'grant-applications.expenses.index',
                                application.id,
                            )
                        "
                    >
                        <SecondaryButton>Spese e bussola</SecondaryButton>
                    </Link>
                    <Link
                        :href="
                            route(
                                'grant-applications.dossier.index',
                                application.id,
                            )
                        "
                    >
                        <SecondaryButton>Dossier di spesa</SecondaryButton>
                    </Link>
                    <Link
                        :href="
                            route(
                                'grant-applications.reports.index',
                                application.id,
                            )
                        "
                    >
                        <SecondaryButton>Rendicontazione</SecondaryButton>
                    </Link>
                    <Link
                        :href="
                            route(
                                'clients.documents.index',
                                application.client_id,
                            )
                        "
                    >
                        <SecondaryButton>Archivio documenti</SecondaryButton>
                    </Link>
                    <Link
                        v-if="can.update"
                        :href="
                            route('grant-applications.edit', application.id)
                        "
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
                    v-if="application.program_has_unvalidated_rules"
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <strong>Regole da validare.</strong> Il bando di questa
                    pratica contiene dati non verificati su fonte normativa:
                    controllali sul bando ufficiale prima di usarli.
                </div>

                <div
                    v-if="application.migrated_from_project_id"
                    class="rounded-lg border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900"
                >
                    Pratica creata dalla migrazione della commessa
                    #{{ application.migrated_from_project_id }}. Importi, date
                    e stato sono stati dedotti: verificali.
                </div>

                <!-- Stato e avanzamento -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Stato
                            </h3>
                            <div class="mt-2 flex items-center gap-3">
                                <span
                                    class="inline-flex rounded-full px-3 py-1 text-sm font-medium ring-1"
                                    :class="application.status_classes"
                                >
                                    {{ application.status_label }}
                                </span>
                                <span class="text-sm text-gray-500">
                                    da {{ application.days_in_status }} giorni
                                </span>
                            </div>
                            <!--
                                Il testo che legge il cliente si mostra anche
                                allo staff: è l'unico modo per accorgersi se
                                dice qualcosa di sbagliato.
                            -->
                            <p class="mt-3 max-w-2xl text-sm text-gray-600">
                                <span class="font-medium"
                                    >Il cliente legge:</span
                                >
                                «{{ application.status_client_label }} —
                                {{ application.status_client_description }}»
                            </p>
                        </div>
                    </div>

                    <div v-if="can.transition" class="mt-5 border-t pt-5">
                        <h4 class="text-sm font-semibold text-gray-700">
                            Passa a
                        </h4>
                        <div class="mt-2">
                            <label
                                for="transition_note"
                                class="block text-xs text-gray-500"
                                >Nota sul passaggio (facoltativa, resta nello
                                storico)</label
                            >
                            <textarea
                                id="transition_note"
                                v-model="transitionNote"
                                rows="2"
                                class="mt-1 block w-full max-w-xl rounded-md border-gray-300 text-sm shadow-sm"
                            ></textarea>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <div
                                v-for="transition in transitions"
                                :key="transition.status"
                            >
                                <!--
                                    Le transizioni bloccate si mostrano con il
                                    motivo, invece di essere nascoste: un
                                    pulsante che non appare lascia l'operatore
                                    a chiedersi perché.
                                -->
                                <button
                                    v-if="transition.allowed"
                                    type="button"
                                    class="rounded-md bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700"
                                    @click="applyTransition(transition.status)"
                                >
                                    {{ transition.label }}
                                </button>
                                <div
                                    v-else
                                    class="rounded-md bg-gray-100 px-3 py-2 text-sm text-gray-500"
                                    :title="transition.blockers.join(' ')"
                                >
                                    {{ transition.label }}
                                    <p class="mt-1 text-xs text-amber-700">
                                        {{ transition.blockers.join(' ') }}
                                    </p>
                                </div>
                            </div>
                            <p
                                v-if="transitions.length === 0"
                                class="text-sm text-gray-500"
                            >
                                La pratica è in uno stato finale: non ci sono
                                passaggi successivi.
                            </p>
                        </div>
                    </div>
                </div>

                <RuleBlocks
                    v-if="ruleBlocks.current.length || ruleBlocks.history.length"
                    :application-id="application.id"
                    :blocks="ruleBlocks"
                    :can-override="can.override_rules"
                />

                <!-- Dati e importi -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Dati della pratica
                    </h3>
                    <dl
                        class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <div>
                            <dt class="text-gray-500">CUP</dt>
                            <dd class="font-mono text-gray-800">
                                {{ application.cup || '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">CIG</dt>
                            <dd class="font-mono text-gray-800">
                                {{ application.cig || '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Protocollo</dt>
                            <dd class="text-gray-800">
                                {{ application.protocol_number || '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Responsabile</dt>
                            <dd class="text-gray-800">
                                {{ application.owner_name || '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Commessa 4A</dt>
                            <dd class="text-gray-800">
                                <Link
                                    v-if="application.project_id"
                                    :href="
                                        route(
                                            'projects.show',
                                            application.project_id,
                                        )
                                    "
                                    class="text-indigo-600 hover:underline"
                                >
                                    {{ application.project_name }}
                                </Link>
                                <span v-else>—</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Richiesta</dt>
                            <dd class="text-gray-800">
                                {{ formatDate(application.requested_at) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Presentazione</dt>
                            <dd class="text-gray-800">
                                {{ formatDate(application.submitted_at) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Concessione</dt>
                            <dd class="text-gray-800">
                                {{ formatDate(application.granted_at) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Investimento</dt>
                            <dd class="text-gray-800">
                                {{
                                    formatDate(
                                        application.investment_start_date,
                                    )
                                }}
                                –
                                {{
                                    formatDate(application.investment_end_date)
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Scadenza SAL</dt>
                            <dd class="text-gray-800">
                                {{
                                    formatDate(
                                        application.interim_report_due_date,
                                    )
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">
                                Rendicontazione finale
                            </dt>
                            <dd class="text-gray-800">
                                {{
                                    formatDate(
                                        application.final_reporting_due_date,
                                    )
                                }}
                            </dd>
                        </div>
                    </dl>

                    <h4
                        class="mt-6 text-sm font-semibold uppercase tracking-wide text-gray-600"
                    >
                        Importi
                    </h4>
                    <!--
                        Cinque importi e non uno: nel corso della pratica
                        divergono, e tenerne uno solo rende impossibile
                        spiegare al cliente perché ha incassato meno di quanto
                        si aspettava.
                    -->
                    <dl
                        class="mt-2 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-5"
                    >
                        <div>
                            <dt class="text-gray-500">Investimento previsto</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    formatAmount(
                                        application.planned_investment_amount,
                                    )
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Investimento ammesso</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    formatAmount(
                                        application.admitted_investment_amount,
                                    )
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Richiesto</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    formatAmount(
                                        application.requested_aid_amount,
                                    )
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Concesso</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    formatAmount(application.granted_aid_amount)
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Erogato</dt>
                            <dd class="font-medium text-gray-800">
                                {{
                                    formatAmount(
                                        application.disbursed_aid_amount,
                                    )
                                }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <!-- Istruttoria: il lavoro della pratica -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Istruttoria
                            </h3>
                            <p class="mt-1 max-w-3xl text-sm text-gray-500">
                                Il lavoro spacchettato in attività con un peso.
                                <template v-if="referenceLabel">
                                    Le scadenze sono calcolate a ritroso dalla
                                    <strong>{{ referenceLabel }}</strong>;
                                    se il giorno calcolato è già passato,
                                    l'attività nasce senza scadenza.
                                </template>
                                <template v-else>
                                    Nessuna data di riferimento: senza
                                    presentazione né chiusura sportello, le
                                    attività nascono senza scadenza.
                                </template>
                            </p>
                        </div>
                        <SecondaryButton
                            v-if="can.update"
                            type="button"
                            @click="generateWork"
                        >
                            Genera le attività
                        </SecondaryButton>
                    </div>

                    <!-- Il vincolo del pagamento, quando è acceso -->
                    <div
                        v-if="!workReadiness.allowed"
                        class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"
                    >
                        {{ workReadiness.reason }}
                    </div>

                    <!-- Avanzamento in peso -->
                    <div v-if="work.items.length" class="mt-4">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                            <span class="text-gray-700">
                                Avanzamento
                                <strong>{{ work.progress.percent }}%</strong>
                                <span class="text-gray-500">
                                    ({{ work.progress.done_weight }} di
                                    {{ work.progress.total_weight }} punti)
                                </span>
                            </span>
                            <span
                                v-if="work.progress.late_count"
                                class="text-rose-700"
                            >
                                {{ work.progress.late_count }} in ritardo
                            </span>
                        </div>
                        <div class="mt-1 h-2 w-full rounded bg-gray-200">
                            <div
                                class="h-2 rounded bg-indigo-600"
                                :style="{ width: `${work.progress.percent}%` }"
                            ></div>
                        </div>

                        <p
                            v-if="work.split.length > 1"
                            class="mt-2 text-xs text-gray-500"
                        >
                            Divisione:
                            <span
                                v-for="(quota, index) in work.split"
                                :key="quota.user_id ?? 'none'"
                            >
                                {{ quota.name }} {{ quota.percent }}%<span
                                    v-if="index < work.split.length - 1"
                                >, </span>
                            </span>
                        </p>
                    </div>

                    <!-- Le attività -->
                    <div v-if="work.items.length" class="mt-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase text-gray-500">
                                    <th class="py-2 pr-3">Attività</th>
                                    <th class="py-2 pr-3 text-right">Peso</th>
                                    <th class="py-2 pr-3">Incaricato</th>
                                    <th class="py-2 pr-3">Scadenza</th>
                                    <th class="py-2 pr-3">Stato</th>
                                    <th v-if="can.update" class="py-2 text-right">Azioni</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="item in work.items" :key="item.id">
                                    <td class="py-2 pr-3">
                                        <div class="font-medium text-gray-900">{{ item.title }}</div>
                                        <div
                                            v-if="item.blocked_reason"
                                            class="text-xs text-rose-700"
                                        >
                                            Ferma: {{ item.blocked_reason }}
                                        </div>
                                        <div
                                            v-else-if="item.description"
                                            class="text-xs text-gray-500"
                                        >
                                            {{ item.description }}
                                        </div>
                                    </td>
                                    <td class="py-2 pr-3 text-right text-gray-700">
                                        {{ item.weight }}
                                    </td>
                                    <td class="py-2 pr-3 text-gray-700">
                                        {{ item.assignee || '—' }}
                                        <div
                                            v-if="item.handovers"
                                            class="text-xs text-gray-500"
                                        >
                                            {{ item.handovers }} passaggi
                                        </div>
                                    </td>
                                    <td class="py-2 pr-3">
                                        <span :class="item.is_late ? 'font-semibold text-rose-700' : 'text-gray-700'">
                                            {{ item.due_at ? formatDate(item.due_at) : 'Senza scadenza' }}
                                        </span>
                                        <div
                                            v-if="item.due_source === 'manual'"
                                            class="text-xs text-gray-500"
                                        >
                                            forzata
                                        </div>
                                    </td>
                                    <td class="py-2 pr-3" :class="workStatusClass(item)">
                                        {{ item.status_label }}
                                        <div
                                            v-if="item.verified_at"
                                            class="text-xs text-emerald-700"
                                        >
                                            verificata da {{ item.verified_by }}
                                        </div>
                                        <div
                                            v-else-if="item.awaits_verification"
                                            class="text-xs text-amber-700"
                                        >
                                            da controllare
                                        </div>
                                    </td>
                                    <td v-if="can.update" class="py-2 text-right">
                                        <div class="flex flex-wrap justify-end gap-2 text-xs">
                                            <button
                                                v-if="item.status === 'todo'"
                                                type="button"
                                                class="text-indigo-700 underline"
                                                @click="transition(item, 'start')"
                                            >
                                                avvia
                                            </button>
                                            <button
                                                v-if="['todo', 'in_progress'].includes(item.status)"
                                                type="button"
                                                class="text-rose-700 underline"
                                                @click="blockingId = blockingId === item.id ? null : item.id"
                                            >
                                                blocca
                                            </button>
                                            <button
                                                v-if="['todo', 'in_progress', 'blocked'].includes(item.status)"
                                                type="button"
                                                class="text-emerald-700 underline"
                                                @click="transition(item, 'complete')"
                                            >
                                                fatta
                                            </button>
                                            <button
                                                type="button"
                                                class="text-gray-700 underline"
                                                @click="assigningId = assigningId === item.id ? null : item.id"
                                            >
                                                assegna
                                            </button>
                                            <button
                                                v-if="['todo', 'in_progress', 'blocked'].includes(item.status)"
                                                type="button"
                                                class="text-gray-700 underline"
                                                @click="toggleReschedule(item)"
                                            >
                                                scadenza
                                            </button>
                                            <button
                                                v-if="item.awaits_verification && can.verify_work"
                                                type="button"
                                                class="text-emerald-800 underline"
                                                @click="verify(item)"
                                            >
                                                verifica
                                            </button>
                                        </div>

                                        <!-- Blocca: il motivo è obbligatorio -->
                                        <form
                                            v-if="blockingId === item.id"
                                            class="mt-2 text-left"
                                            @submit.prevent="block(item)"
                                        >
                                            <TextInput
                                                v-model="blockForm.reason"
                                                class="block w-full text-xs"
                                                placeholder="Perché è ferma"
                                            />
                                            <button
                                                type="submit"
                                                class="mt-1 text-xs text-indigo-700 underline"
                                            >
                                                conferma
                                            </button>
                                        </form>

                                        <!-- Scadenza: vuota la toglie -->
                                        <form
                                            v-if="reschedulingId === item.id"
                                            class="mt-2 text-left"
                                            novalidate
                                            @submit.prevent="reschedule(item)"
                                        >
                                            <TextInput
                                                v-model="dueForm.due_at"
                                                type="date"
                                                min="1900-01-01"
                                                max="9999-12-31"
                                                aria-label="Nuova scadenza"
                                                class="block w-full text-xs"
                                            />
                                            <InputError class="mt-1" :message="dueForm.errors.due_at" />
                                            <button
                                                type="submit"
                                                class="mt-1 text-xs text-indigo-700 underline"
                                            >
                                                salva scadenza
                                            </button>
                                        </form>

                                        <!-- Assegna: con carico ed esperienza -->
                                        <form
                                            v-if="assigningId === item.id"
                                            class="mt-2 text-left"
                                            @submit.prevent="assign(item)"
                                        >
                                            <select
                                                v-model="assignForm.assigned_to"
                                                class="block w-full rounded-md border-gray-300 text-xs shadow-sm"
                                            >
                                                <option value="">— nessuno —</option>
                                                <option
                                                    v-for="person in assignees"
                                                    :key="person.id"
                                                    :value="person.id"
                                                >
                                                    {{ person.name }} ·
                                                    carico {{ person.weight }}
                                                    <template v-if="person.load_percent !== null">
                                                        ({{ person.load_percent }}%)
                                                    </template>
                                                    · {{ person.experience }} su questo bando
                                                </option>
                                            </select>
                                            <TextInput
                                                v-model="assignForm.reason"
                                                class="mt-1 block w-full text-xs"
                                                placeholder="Motivo del passaggio (facoltativo)"
                                            />
                                            <button
                                                type="submit"
                                                class="mt-1 text-xs text-indigo-700 underline"
                                            >
                                                conferma
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <p v-else class="mt-4 text-sm text-gray-500">
                        Nessuna attività. «Genera le attività» le crea dai
                        modelli del bando, o da quelli generici dello studio.
                    </p>
                </div>

                <!-- Documenti -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Documenti
                            </h3>
                            <p class="mt-1 text-sm text-gray-500">
                                I documenti aziendali si collegano da soli
                                dall'archivio del cliente, se validi.
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <SecondaryButton
                                v-if="can.update"
                                type="button"
                                @click="requestMissingDocuments"
                            >
                                Chiedi al cliente quelli che mancano
                            </SecondaryButton>
                            <SecondaryButton
                                v-if="can.update"
                                type="button"
                                @click="syncDocuments"
                            >
                                Allinea al bando
                            </SecondaryButton>
                        </div>
                    </div>

                    <div class="mt-4 space-y-5">
                        <div
                            v-for="group in documentsByPhase"
                            :key="group.key"
                        >
                            <div class="flex items-center justify-between">
                                <h4
                                    class="text-sm font-semibold uppercase tracking-wide text-gray-600"
                                >
                                    {{ group.label }}
                                </h4>
                                <p
                                    v-if="completeness[group.key]"
                                    class="text-xs text-gray-500"
                                >
                                    obbligatori:
                                    {{
                                        completeness[group.key]
                                            .mandatory_satisfied
                                    }}/{{ completeness[group.key].mandatory }}
                                </p>
                            </div>

                            <ul class="mt-2 space-y-2">
                                <li
                                    v-for="document in group.items"
                                    :key="document.id"
                                    class="rounded-md border border-gray-200 p-3 text-sm"
                                >
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span class="font-medium text-gray-800">
                                            {{ document.title }}
                                        </span>
                                        <span
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                            :class="
                                                documentStatusClasses(
                                                    document.status,
                                                )
                                            "
                                        >
                                            {{ document.status_label }}
                                        </span>
                                        <span
                                            v-if="document.is_mandatory"
                                            class="text-xs text-gray-500"
                                            >obbligatorio</span
                                        >
                                        <span
                                            v-if="document.is_reusable"
                                            class="inline-flex rounded-full bg-sky-50 px-2 py-0.5 text-xs text-sky-700 ring-1 ring-sky-200"
                                            >aziendale</span
                                        >
                                    </div>

                                    <p
                                        v-if="document.client_document_title"
                                        class="mt-1 text-xs text-gray-600"
                                    >
                                        Collegato:
                                        {{ document.client_document_title }}
                                        <span v-if="document.expires_at">
                                            · scade il
                                            {{ formatDate(document.expires_at) }}
                                        </span>
                                    </p>
                                    <p
                                        v-if="document.google_drive_file_url"
                                        class="mt-1 text-xs"
                                    >
                                        <a
                                            :href="
                                                document.google_drive_file_url
                                            "
                                            target="_blank"
                                            rel="noopener"
                                            class="text-indigo-600 hover:underline"
                                            >Apri su Drive</a
                                        >
                                    </p>
                                    <p
                                        v-if="document.note"
                                        class="mt-1 whitespace-pre-line text-xs text-gray-500"
                                    >
                                        {{ document.note }}
                                    </p>
                                </li>
                            </ul>
                        </div>

                        <p
                            v-if="documentsByPhase.length === 0"
                            class="py-6 text-center text-sm text-gray-500"
                        >
                            Nessun documento richiesto. Il bando non ne ha
                            configurati, oppure va allineato.
                        </p>
                    </div>
                </div>

                <!-- Cumulo -->
                <div
                    v-if="application.cumulations.length"
                    class="rounded-lg bg-white p-6 shadow-sm"
                >
                    <h3 class="text-base font-semibold text-gray-800">
                        Altri aiuti sugli stessi costi
                    </h3>
                    <p class="mt-1 text-sm text-gray-500">
                        Il sistema somma e segnala; la valutazione del cumulo
                        resta all'operatore.
                    </p>
                    <ul class="mt-3 space-y-2 text-sm">
                        <li
                            v-for="cumulation in application.cumulations"
                            :key="cumulation.id"
                            class="rounded-md border border-gray-200 p-3"
                        >
                            <p class="font-medium text-gray-800">
                                {{ cumulation.description }}
                            </p>
                            <p class="text-xs text-gray-500">
                                {{ cumulation.authority || 'Ente non indicato' }}
                                · {{ cumulation.aid_scheme_label }} ·
                                {{ formatAmount(cumulation.amount) }}
                            </p>
                        </li>
                    </ul>
                </div>

                <!-- Note interne -->
                <div
                    v-if="application.internal_notes"
                    class="rounded-lg bg-white p-6 shadow-sm"
                >
                    <h3 class="text-base font-semibold text-gray-800">
                        Note interne
                    </h3>
                    <p class="mt-1 text-xs text-gray-500">
                        Non vengono mai mostrate al cliente.
                    </p>
                    <p class="mt-2 whitespace-pre-line text-sm text-gray-700">
                        {{ application.internal_notes }}
                    </p>
                </div>

                <!-- Storico -->
                <details class="rounded-lg bg-white p-6 shadow-sm">
                    <summary class="cursor-pointer text-base font-semibold text-gray-800">
                        Storico dei passaggi
                        <span class="text-sm font-normal text-gray-500">
                            ({{ application.status_history.length }})
                        </span>
                    </summary>
                    <ol class="mt-4 space-y-3">
                        <li
                            v-for="change in application.status_history"
                            :key="change.id"
                            class="border-l-2 border-gray-200 pl-3 text-sm"
                        >
                            <p class="text-gray-800">
                                <span v-if="change.from_label">
                                    {{ change.from_label }} →
                                </span>
                                <span class="font-medium">{{
                                    change.to_label
                                }}</span>
                            </p>
                            <p class="text-xs text-gray-500">
                                {{ change.changed_at }}
                                <span v-if="change.user_name">
                                    · {{ change.user_name }}
                                </span>
                            </p>
                            <p
                                v-if="change.note"
                                class="mt-1 text-xs text-gray-600"
                            >
                                {{ change.note }}
                            </p>
                        </li>
                    </ol>
                </details>

                <div
                    v-if="can.delete"
                    class="rounded-lg border border-rose-200 bg-rose-50 p-4"
                >
                    <h3 class="text-sm font-semibold text-rose-900">
                        Elimina la pratica
                    </h3>
                    <p class="mt-1 text-sm text-rose-800">
                        La pratica viene archiviata e non compare più negli
                        elenchi. I dati restano a database.
                    </p>
                    <DangerButton class="mt-3" @click="destroy">
                        Elimina
                    </DangerButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
