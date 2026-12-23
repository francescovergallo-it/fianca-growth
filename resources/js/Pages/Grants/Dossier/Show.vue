<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { sumMoney } from '@/utils/number';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/*
 * Un acquisto: il ciclo documentale e la vista affiancata.
 *
 * Progetto ↔ contratto ↔ fatture ↔ pagamenti stanno sulla stessa riga perché
 * lo scostamento si vede solo confrontando: guardati uno alla volta, ogni
 * documento sembra a posto.
 */
const props = defineProps({
    application: { type: Object, required: true },
    procurement: { type: Object, required: true },
    comparison: { type: Object, required: true },
    documents: { type: Array, required: true },
    payments: { type: Array, required: true },
    leasePlan: { type: Object, default: null },
    release: { type: Object, required: true },
    attachable: { type: Array, required: true },
    roles: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatAmount = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const stepTone = (status) =>
    ({
        caricato: 'bg-emerald-50 text-emerald-800',
        verificato: 'bg-emerald-50 text-emerald-800',
        non_applicabile: 'bg-gray-100 text-gray-600',
        da_verificare: 'bg-amber-50 text-amber-800',
        mancante: 'bg-red-50 text-red-800',
    })[status] || 'bg-gray-100 text-gray-700';

const comparisonTone = (status) =>
    ({
        corrispondente: 'text-emerald-700',
        informativo: 'text-gray-600',
        da_verificare: 'text-amber-700',
        entro_tolleranza: 'text-emerald-700',
        scostamento_rilevante: 'text-red-700 font-medium',
        mancante: 'text-amber-700',
        non_confrontabile: 'text-gray-500',
    })[status] || 'text-gray-700';

const humanize = (value) => (value || '').replaceAll('_', ' ');

// --- Allegare un documento ---
const attachForm = useForm({ client_document_id: '', role: '', notes: '' });
const submitAttach = () =>
    attachForm.post(
        route('grant-applications.dossier.attach', [
            props.application.id,
            props.procurement.id,
        ]),
        { preserveScroll: true, onSuccess: () => attachForm.reset() },
    );

const detach = (id) =>
    router.delete(
        route('grant-applications.dossier.detach', [
            props.application.id,
            props.procurement.id,
            id,
        ]),
        { preserveScroll: true },
    );

// --- Pagamenti ---
const verify = (id) =>
    router.post(
        route('grant-applications.dossier.payment.verify', [
            props.application.id,
            id,
        ]),
        {},
        { preserveScroll: true },
    );

const rejecting = ref(null);
const rejectForm = useForm({ reason: '' });
const submitReject = () =>
    rejectForm.post(
        route('grant-applications.dossier.payment.reject', [
            props.application.id,
            rejecting.value,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                rejecting.value = null;
                rejectForm.reset();
            },
        },
    );

// --- Liberatoria del fornitore ---
const releaseRoute = (name) =>
    route(`grant-applications.dossier.release.${name}`, [
        props.application.id,
        props.procurement.id,
    ]);

const openRelease = () =>
    router.post(releaseRoute('open'), {}, { preserveScroll: true });

const sendForm = useForm({ email: '' });
const submitSend = () =>
    sendForm.post(releaseRoute('send'), {
        preserveScroll: true,
        onSuccess: () => sendForm.reset(),
    });

const receiveForm = useForm({ client_document_id: '' });
const submitReceive = () =>
    receiveForm.post(releaseRoute('receive'), {
        preserveScroll: true,
        onSuccess: () => receiveForm.reset(),
    });

const verifyRelease = () =>
    router.post(releaseRoute('verify'), {}, { preserveScroll: true });

const rejectingRelease = ref(false);
const rejectReleaseForm = useForm({ reason: '' });
const submitRejectRelease = () =>
    rejectReleaseForm.post(releaseRoute('reject'), {
        preserveScroll: true,
        onSuccess: () => {
            rejectingRelease.value = false;
            rejectReleaseForm.reset();
        },
    });

// --- Piano canoni del leasing ---
const generator = ref({ count: '', first: '', amount: '', every: 1 });
const leaseForm = useForm({ rows: [], source_document_id: '' });
// Gli importi dei canoni sono testo all'italiana: Number(«1.800,25») è NaN.
// Il totale passa dal parser condiviso.
const leaseTotal = computed(() => sumMoney(leaseForm.rows, 'amount'));
const leaseErrors = computed(() => Object.values(leaseForm.errors).join(' '));

const generateRows = () => {
    const n = Number(generator.value.count || 0);
    const step = Math.max(1, Number(generator.value.every || 1));
    if (!n || !generator.value.first) return;
    const rows = [];
    for (let i = 0; i < n; i++) {
        const d = new Date(generator.value.first);
        d.setMonth(d.getMonth() + i * step);
        rows.push({
            number: i + 1,
            due_date: d.toISOString().slice(0, 10),
            amount: generator.value.amount,
        });
    }
    leaseForm.rows = rows;
};
const submitLease = () =>
    leaseForm.post(
        route('grant-applications.dossier.lease.store', [
            props.application.id,
            props.procurement.id,
        ]),
        { preserveScroll: true, onSuccess: () => leaseForm.reset() },
    );

const eligibilityValue = (r) =>
    r.is_eligible === null || r.is_eligible === undefined ? '' : r.is_eligible ? '1' : '0';
const eligibilityLabel = (r) =>
    ({ '': 'da decidere', 1: 'sì', 0: 'no' })[eligibilityValue(r)];

const eligibilityEdit = ref({});
const eligibilityNote = ref({});
const saveEligibility = (r, value) =>
    router.post(
        route('grant-applications.dossier.lease.eligibility', [props.application.id, r.id]),
        {
            is_eligible: value === '' ? null : value === '1',
            eligibility_note: eligibilityNote.value[r.id] || null,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                eligibilityEdit.value[r.id] = undefined;
            },
        },
    );

// Un «no» chiede il motivo prima di salvare; «sì» e «da decidere» si salvano subito.
const setEligibility = (r, value) => {
    eligibilityEdit.value[r.id] = value;
    if (value !== '0') saveEligibility(r, value);
};
</script>

<template>
    <Head :title="procurement.description" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Acquisto ·
                        {{ application.code || `Pratica #${application.id}` }}
                        · {{ application.client_name }}
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ procurement.description }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ procurement.supplier || 'fornitore non indicato' }}
                        · {{ procurement.nature_label }} ·
                        {{ procurement.invoicing_mode_label }} ·
                        <strong>{{ procurement.status_label }}</strong>
                    </p>
                </div>
                <Link
                    :href="route('grant-applications.dossier.index', application.id)"
                >
                    <SecondaryButton>Torna al dossier</SecondaryButton>
                </Link>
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
                    class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-200"
                >
                    {{ flashError }}
                </div>

                <!-- Vista affiancata -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">
                        Progetto ↔ contratto ↔ fatture ↔ pagamenti
                    </h3>
                    <p
                        v-if="comparison.plan_item_missing"
                        class="mt-2 text-sm text-amber-700"
                    >
                        L'acquisto non è collegato a una voce di piano: il
                        confronto con il progetto non si può fare. Non vuol
                        dire che corrisponda.
                    </p>
                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                        <div>
                            <dt class="text-xs text-gray-500">Previsto nel piano</dt>
                            <dd>{{ formatAmount(comparison.amounts.planned) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">Contratto</dt>
                            <dd>{{ formatAmount(comparison.amounts.contract) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">Fatturato</dt>
                            <dd>{{ formatAmount(comparison.amounts.invoiced) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">Pagato (verificato)</dt>
                            <dd>{{ formatAmount(comparison.amounts.paid) }}</dd>
                        </div>
                    </dl>
                    <ul class="mt-4 divide-y divide-gray-100 text-sm">
                        <li
                            v-for="c in comparison.comparisons"
                            :key="c.key"
                            class="flex flex-wrap justify-between gap-2 py-2"
                        >
                            <span class="text-gray-700">{{ c.label }}</span>
                            <span :class="comparisonTone(c.status)">
                                {{ humanize(c.status) }}
                                <span v-if="c.message" class="text-xs text-gray-500">
                                    — {{ c.message }}</span
                                >
                            </span>
                        </li>
                    </ul>
                </section>

                <!-- Checklist -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">
                        Ciclo documentale
                    </h3>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm">
                        <li
                            v-for="s in procurement.checklist"
                            :key="s.key"
                            class="flex flex-wrap items-start justify-between gap-2 py-2"
                        >
                            <div>
                                <p class="font-medium text-gray-800">
                                    {{ s.label }}
                                    <span
                                        v-if="s.optional"
                                        class="text-xs font-normal text-gray-500"
                                        >(facoltativo)</span
                                    >
                                </p>
                                <p v-if="s.detail" class="text-xs text-gray-500">
                                    {{ s.detail }}
                                </p>
                                <p v-if="s.note" class="text-xs text-amber-700">
                                    {{ s.note }}
                                </p>
                            </div>
                            <span
                                class="rounded-full px-2 py-0.5 text-xs"
                                :class="stepTone(s.status)"
                            >
                                {{ humanize(s.status) }}
                            </span>
                        </li>
                    </ul>
                    <p class="mt-3 text-xs text-gray-500">
                        Liberatoria del fornitore: {{ release.message }}
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Rendicontabile oggi:
                        <strong>{{ formatAmount(procurement.reportable?.amount) }}</strong>
                        <span v-if="procurement.reportable?.note">
                            — {{ procurement.reportable.note }}</span
                        >
                    </p>
                </section>

                <!-- Documenti -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">
                        Documenti dell'acquisto
                    </h3>
                    <p
                        v-if="!documents.length"
                        class="mt-2 text-sm text-gray-500"
                    >
                        Nessun documento allegato.
                    </p>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm">
                        <li
                            v-for="d in documents"
                            :key="d.id"
                            class="flex flex-wrap items-center justify-between gap-2 py-2"
                        >
                            <span>
                                <strong>{{ d.role_label }}</strong> ·
                                {{ d.title || d.type }}
                            </span>
                            <DangerButton
                                v-if="can.update"
                                type="button"
                                @click="detach(d.id)"
                            >
                                Stacca
                            </DangerButton>
                        </li>
                    </ul>

                    <form
                        v-if="can.update"
                        class="mt-4 grid gap-3 sm:grid-cols-3"
                        @submit.prevent="submitAttach"
                    >
                        <div>
                            <InputLabel value="Documento in archivio" />
                            <select
                                v-model="attachForm.client_document_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                            >
                                <option value="">— scegli —</option>
                                <option
                                    v-for="a in attachable"
                                    :key="a.id"
                                    :value="a.id"
                                >
                                    {{ a.label }}
                                </option>
                            </select>
                            <InputError :message="attachForm.errors.client_document_id" />
                        </div>
                        <div>
                            <InputLabel value="Ruolo nel ciclo" />
                            <select
                                v-model="attachForm.role"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                            >
                                <option value="">— scegli —</option>
                                <option
                                    v-for="(label, value) in roles"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                            <InputError :message="attachForm.errors.role" />
                        </div>
                        <div class="flex items-end">
                            <PrimaryButton :disabled="attachForm.processing">
                                Allega
                            </PrimaryButton>
                        </div>
                    </form>
                </section>

                <!-- Pagamenti -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">Pagamenti</h3>
                    <p class="mt-1 text-xs text-gray-500">
                        Conta come pagato solo un pagamento verificato, e si
                        verifica solo con il CRO o il TRN: una disposizione
                        non è un bonifico eseguito.
                    </p>
                    <p
                        v-if="!payments.length"
                        class="mt-2 text-sm text-gray-500"
                    >
                        Nessun pagamento registrato sulle fatture di questo
                        acquisto.
                    </p>
                    <div
                        v-for="p in payments"
                        :key="p.id"
                        class="mt-3 rounded border border-gray-100 p-3 text-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-medium">
                                    {{ formatAmount(p.amount) }} il
                                    {{ formatDate(p.paid_at) }}
                                    <span class="text-xs text-gray-500">
                                        · fattura {{ p.invoice_number || '—' }}</span
                                    >
                                </p>
                                <p class="text-xs text-gray-500">
                                    Riferimento:
                                    {{ p.bank_reference || 'nessuno' }}
                                </p>
                                <p
                                    v-if="p.is_rejected"
                                    class="text-xs text-red-700"
                                >
                                    Respinto: {{ p.verification_note }}
                                </p>
                            </div>
                            <span
                                class="rounded-full px-2 py-0.5 text-xs"
                                :class="
                                    p.is_verified
                                        ? 'bg-emerald-50 text-emerald-800'
                                        : p.is_rejected
                                          ? 'bg-red-50 text-red-800'
                                          : 'bg-amber-50 text-amber-800'
                                "
                            >
                                {{ humanize(p.verification_status) }}
                            </span>
                        </div>
                        <ul
                            v-if="p.review?.problems?.length"
                            class="mt-2 list-inside list-disc text-xs"
                        >
                            <li
                                v-for="(pr, i) in p.review.problems"
                                :key="i"
                                :class="
                                    pr.severity === 'blocking'
                                        ? 'text-red-700'
                                        : 'text-amber-700'
                                "
                            >
                                {{ pr.message }}
                            </li>
                        </ul>
                        <ul
                            v-if="p.review?.not_checked?.length"
                            class="mt-1 list-inside list-disc text-xs text-gray-500"
                        >
                            <li v-for="(n, i) in p.review.not_checked" :key="i">
                                Non controllato — {{ n }}
                            </li>
                        </ul>
                        <div
                            v-if="can.update && !p.is_verified && !p.is_rejected"
                            class="mt-2 flex flex-wrap gap-2"
                        >
                            <PrimaryButton type="button" @click="verify(p.id)">
                                Verifica
                            </PrimaryButton>
                            <DangerButton
                                v-if="rejecting !== p.id"
                                type="button"
                                @click="rejecting = p.id"
                            >
                                Respingi
                            </DangerButton>
                            <form
                                v-else
                                class="flex gap-2"
                                @submit.prevent="submitReject"
                            >
                                <TextInput
                                    v-model="rejectForm.reason"
                                    placeholder="Motivo del rifiuto"
                                />
                                <PrimaryButton :disabled="rejectForm.processing">
                                    Respingi
                                </PrimaryButton>
                            </form>
                        </div>
                        <InputError
                            v-if="rejecting === p.id"
                            :message="rejectForm.errors.reason"
                        />
                    </div>
                </section>

                <!-- Liberatoria del fornitore -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <h3 class="text-sm font-semibold text-gray-800">
                            Liberatoria del fornitore
                        </h3>
                        <span
                            v-if="release.record"
                            class="rounded-full px-2 py-0.5 text-xs"
                            :class="
                                release.record.is_settled
                                    ? 'bg-emerald-50 text-emerald-800'
                                    : 'bg-amber-50 text-amber-800'
                            "
                        >
                            {{ release.record.status_label }}
                        </span>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">{{ release.message }}</p>

                    <div v-if="!release.record" class="mt-3">
                        <PrimaryButton
                            v-if="can.update"
                            type="button"
                            @click="openRelease"
                        >
                            Apri la liberatoria
                        </PrimaryButton>
                    </div>

                    <div v-else class="mt-3 space-y-3 text-sm">
                        <p class="text-xs text-gray-600">
                            <span v-if="release.record.sent_at">
                                Mandata a {{ release.record.sent_to_email }} il
                                {{ formatDate(release.record.sent_at) }}.
                            </span>
                            <span v-if="release.record.link_active">
                                Link di caricamento attivo fino al
                                {{ formatDate(release.record.link_expires_at) }}.
                            </span>
                            <span v-if="release.record.received_at">
                                Firmata ricevuta il
                                {{ formatDate(release.record.received_at) }}.
                            </span>
                            <span v-if="release.record.notes">
                                Nota: {{ release.record.notes }}
                            </span>
                        </p>

                        <div class="flex flex-wrap items-end gap-2">
                            <a :href="releaseRoute('facsimile')">
                                <SecondaryButton type="button">
                                    Scarica il facsimile (PDF)
                                </SecondaryButton>
                            </a>
                        </div>
                        <p
                            v-if="release.record.official_model"
                            class="text-xs text-gray-600"
                        >
                            Il bando ha un modello ufficiale:
                            <a
                                v-if="release.record.official_model.file_url"
                                :href="release.record.official_model.file_url"
                                class="font-medium text-indigo-700 underline"
                                >{{ release.record.official_model.file_name || 'scarica il file' }}</a
                            >
                            <a
                                v-if="release.record.official_model.url"
                                :href="release.record.official_model.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="ml-1 font-medium text-indigo-700 underline"
                                >apri il link</a
                            >. Controlla che il facsimile dica le stesse cose.
                        </p>

                        <form
                            v-if="can.update && !release.record.is_settled"
                            class="flex flex-wrap items-end gap-2"
                            @submit.prevent="submitSend"
                        >
                            <div>
                                <InputLabel value="Email del fornitore" />
                                <TextInput
                                    v-model="sendForm.email"
                                    type="email"
                                    class="mt-1 block w-64"
                                />
                                <InputError :message="sendForm.errors.email" />
                            </div>
                            <PrimaryButton :disabled="sendForm.processing">
                                {{
                                    release.record.sent_at
                                        ? 'Manda di nuovo con un link nuovo'
                                        : 'Manda facsimile e link'
                                }}
                            </PrimaryButton>
                        </form>

                        <form
                            v-if="can.update && !release.record.has_signed_document"
                            class="flex flex-wrap items-end gap-2"
                            @submit.prevent="submitReceive"
                        >
                            <div>
                                <InputLabel value="Firmata arrivata per altra via" />
                                <select
                                    v-model="receiveForm.client_document_id"
                                    class="mt-1 block w-72 rounded-md border-gray-300 text-sm"
                                >
                                    <option value="">— documento in archivio —</option>
                                    <option
                                        v-for="a in attachable"
                                        :key="a.id"
                                        :value="a.id"
                                    >
                                        {{ a.label }}
                                    </option>
                                </select>
                            </div>
                            <SecondaryButton
                                type="submit"
                                :disabled="receiveForm.processing"
                            >
                                Registra come firmata
                            </SecondaryButton>
                        </form>

                        <div
                            v-if="
                                can.update &&
                                release.record.has_signed_document &&
                                !release.record.is_settled
                            "
                            class="flex flex-wrap gap-2"
                        >
                            <PrimaryButton type="button" @click="verifyRelease">
                                Verifica
                            </PrimaryButton>
                            <DangerButton
                                v-if="!rejectingRelease"
                                type="button"
                                @click="rejectingRelease = true"
                            >
                                Rifiuta
                            </DangerButton>
                            <form
                                v-else
                                class="flex gap-2"
                                @submit.prevent="submitRejectRelease"
                            >
                                <TextInput
                                    v-model="rejectReleaseForm.reason"
                                    placeholder="Che cosa deve correggere il fornitore"
                                />
                                <PrimaryButton :disabled="rejectReleaseForm.processing">
                                    Rifiuta
                                </PrimaryButton>
                            </form>
                        </div>
                        <InputError :message="rejectReleaseForm.errors.reason" />
                    </div>
                </section>

                <!-- Leasing -->
                <section
                    v-if="leasePlan"
                    class="rounded-lg bg-white p-4 shadow-sm"
                >
                    <h3 class="text-sm font-semibold text-gray-800">
                        Piano dei canoni
                    </h3>
                    <p
                        class="mt-1 text-sm"
                        :class="leasePlan.has_plan ? 'text-gray-600' : 'text-amber-700'"
                    >
                        {{ leasePlan.message }}
                    </p>

                    <table v-if="leasePlan.has_plan" class="mt-3 w-full text-left text-sm">
                        <thead class="text-xs text-gray-500">
                            <tr>
                                <th class="py-1">N.</th>
                                <th>Scadenza</th>
                                <th>Importo</th>
                                <th>Ammissibile</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="r in leasePlan.instalments" :key="r.id || r.number">
                                <td class="py-1">{{ r.number }}</td>
                                <td>
                                    {{ formatDate(r.due_date) }}
                                    <span v-if="r.is_overdue" class="text-xs text-red-700">scaduto</span>
                                </td>
                                <td>{{ formatAmount(r.amount) }}</td>
                                <td>
                                    <div v-if="can.update" class="flex flex-wrap items-center gap-1">
                                        <select
                                            :value="eligibilityValue(r)"
                                            class="rounded-md border-gray-300 py-0.5 text-xs"
                                            @change="(e) => setEligibility(r, e.target.value)"
                                        >
                                            <option value="">da decidere</option>
                                            <option value="1">sì</option>
                                            <option value="0">no</option>
                                        </select>
                                        <template v-if="eligibilityEdit[r.id] === '0'">
                                            <TextInput
                                                v-model="eligibilityNote[r.id]"
                                                placeholder="Perché no (interessi, riscatto…)"
                                                class="w-56 py-0.5 text-xs"
                                            />
                                            <SecondaryButton type="button" @click="saveEligibility(r, '0')">
                                                Salva
                                            </SecondaryButton>
                                        </template>
                                    </div>
                                    <span v-else>{{ eligibilityLabel(r) }}</span>
                                    <p v-if="r.eligibility_note" class="text-xs text-gray-500">
                                        {{ r.eligibility_note }}
                                    </p>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <!-- Il piano si scrive dal contratto: un generatore, poi la tabella da correggere. -->
                    <div v-if="can.update" class="mt-4 rounded border border-gray-100 p-3">
                        <p class="text-xs font-medium text-gray-700">
                            {{ leasePlan.has_plan ? 'Riscrivi il piano' : 'Registra il piano' }} dal contratto
                        </p>
                        <div class="mt-2 flex flex-wrap items-end gap-2 text-xs">
                            <label>N. canoni
                                <TextInput v-model="generator.count" type="number" min="1" class="mt-1 block w-20" />
                            </label>
                            <label>Prima scadenza
                                <TextInput v-model="generator.first" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block" />
                            </label>
                            <label>Importo
                                <MoneyInput v-model="generator.amount" />
                            </label>
                            <label>Ogni (mesi)
                                <TextInput v-model="generator.every" type="number" min="1" class="mt-1 block w-20" />
                            </label>
                            <SecondaryButton type="button" @click="generateRows">Prepara le righe</SecondaryButton>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            Maxicanone e riscatto di solito hanno importi diversi:
                            correggili qui sotto prima di salvare.
                        </p>

                        <div v-if="leaseForm.rows.length" class="mt-3 space-y-1">
                            <div
                                v-for="(row, i) in leaseForm.rows"
                                :key="i"
                                class="flex flex-wrap items-center gap-2 text-xs"
                            >
                                <TextInput v-model="row.number" type="number" class="w-16 py-0.5" />
                                <TextInput v-model="row.due_date" type="date" min="1900-01-01" max="9999-12-31" class="py-0.5" />
                                <MoneyInput v-model="row.amount" />
                                <button type="button" class="text-red-700" @click="leaseForm.rows.splice(i, 1)">
                                    togli
                                </button>
                            </div>
                            <div class="mt-2 flex flex-wrap items-end gap-2">
                                <label class="text-xs">Contratto di leasing (fonte)
                                    <select
                                        v-model="leaseForm.source_document_id"
                                        class="mt-1 block w-72 rounded-md border-gray-300 text-xs"
                                    >
                                        <option value="">— non indicato —</option>
                                        <option v-for="a in attachable" :key="a.id" :value="a.id">
                                            {{ a.label }}
                                        </option>
                                    </select>
                                </label>
                                <PrimaryButton type="button" :disabled="leaseForm.processing" @click="submitLease">
                                    Salva il piano ({{ leaseForm.rows.length }} canoni, {{ formatAmount(leaseTotal) }})
                                </PrimaryButton>
                            </div>
                            <InputError :message="leaseErrors" />
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
