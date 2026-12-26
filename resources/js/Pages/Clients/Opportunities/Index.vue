<script setup>
import ClientNoticeFields from '@/Components/ClientNoticeFields.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SizeDoubt from '@/Components/SizeDoubt.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    size_doubt: { type: Object, default: null },
    needs: { type: Array, required: true },
    opportunities: { type: Array, required: true },
    needCategories: { type: Object, required: true },
    needPriorities: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

// Le proposte si separano per stato: mescolarle farebbe perdere di vista
// quali sono ancora da decidere.
const proposals = computed(() =>
    props.opportunities.filter((o) => o.status === 'proposta_sistema'),
);
const approved = computed(() =>
    props.opportunities.filter((o) => o.status === 'approvata_staff'),
);
const sent = computed(() =>
    props.opportunities.filter((o) =>
        ['inviata_cliente', 'accettata', 'rifiutata'].includes(o.status),
    ),
);
const discarded = computed(() =>
    props.opportunities.filter((o) => o.status === 'scartata'),
);

// --- Bisogni ---
const needForm = useForm({
    category: 'altro',
    title: '',
    description: '',
    priority: 'media',
    notes: '',
});

const submitNeed = () => {
    needForm.post(route('clients.needs.store', props.client.id), {
        preserveScroll: true,
        onSuccess: () => needForm.reset(),
    });
};

const importNeeds = (source) =>
    router.post(
        route('clients.needs.import', props.client.id),
        { source },
        { preserveScroll: true },
    );

const destroyNeed = (id) =>
    router.delete(route('clients.needs.destroy', [props.client.id, id]), {
        preserveScroll: true,
    });

// --- Opportunità ---
const runMatcher = () =>
    router.post(
        route('clients.opportunities.match', props.client.id),
        {},
        { preserveScroll: true },
    );

const approve = (id) =>
    router.post(
        route('clients.opportunities.approve', [props.client.id, id]),
        {},
        { preserveScroll: true },
    );

const discardingId = ref(null);
const discardReason = ref('');

const discard = (id) =>
    router.post(
        route('clients.opportunities.discard', [props.client.id, id]),
        { reason: discardReason.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                discardingId.value = null;
                discardReason.value = '';
            },
        },
    );

const sendingId = ref(null);
const clientMessage = ref('');
const clientNotice = ref('platform_email');

const send = (id) =>
    router.post(
        route('clients.opportunities.send', [props.client.id, id]),
        { client_message: clientMessage.value, notice: clientNotice.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                sendingId.value = null;
                clientMessage.value = '';
            },
        },
    );

const decide = (id, decision) =>
    router.post(
        route('clients.opportunities.decide', [props.client.id, id]),
        { decision },
        { preserveScroll: true },
    );

const convert = (id) =>
    router.post(route('clients.opportunities.convert', [props.client.id, id]));
</script>

<template>
    <Head :title="`Opportunità · ${client.company_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Bisogni e opportunità
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ client.company_name }}
                    </h2>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('clients.profile.show', client.id)">
                        <SecondaryButton>Scheda azienda</SecondaryButton>
                    </Link>
                    <Link :href="route('grant-programs.compare', { azienda: client.id })">
                        <SecondaryButton>Confronta bandi</SecondaryButton>
                    </Link>
                    <PrimaryButton
                        v-if="can.manage"
                        type="button"
                        @click="runMatcher"
                    >
                        Cerca bandi compatibili
                    </PrimaryButton>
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

                <SizeDoubt v-if="size_doubt" :doubt="size_doubt" :can-fix="can.manage" />

                <div
                    class="rounded-lg border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900"
                >
                    Il sistema <strong>propone</strong>, non invia. Nessuna
                    opportunità raggiunge il cliente finché una persona non
                    l'ha approvata e non ha scritto il messaggio: il
                    punteggio nasce da corrispondenze di categoria, non da una
                    lettura del bando.
                </div>

                <!-- Proposte da valutare -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Da valutare ({{ proposals.length }})
                        </h3>
                        <p class="mt-1 text-sm text-gray-500">
                            Proposte del sistema. Il cliente non le vede.
                        </p>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="opportunity in proposals"
                            :key="opportunity.id"
                            class="px-6 py-4"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-3"
                            >
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <Link
                                            :href="
                                                route(
                                                    'grant-programs.show',
                                                    opportunity.grant_program_id,
                                                )
                                            "
                                            class="font-medium text-indigo-600 hover:underline"
                                        >
                                            {{ opportunity.program_name }}
                                        </Link>
                                        <span class="text-xs text-gray-500"
                                            >punteggio
                                            {{ opportunity.score }}</span
                                        >
                                        <span
                                            v-if="opportunity.deadline_text"
                                            class="text-xs text-gray-500"
                                        >
                                            · scadenza:
                                            {{ opportunity.deadline_text }}
                                        </span>
                                    </div>

                                    <!--
                                        Il punteggio da solo non convince
                                        nessuno: le motivazioni sono ciò che
                                        l'operatore spiega al cliente.
                                    -->
                                    <ul
                                        class="mt-2 list-inside list-disc text-sm text-gray-700"
                                    >
                                        <li
                                            v-for="(
                                                reason, i
                                            ) in opportunity.reasons"
                                            :key="i"
                                        >
                                            {{ reason }}
                                        </li>
                                    </ul>
                                </div>

                                <div v-if="can.manage" class="flex flex-wrap gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="approve(opportunity.id)"
                                    >
                                        Approva
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="discardingId = opportunity.id"
                                    >
                                        Scarta
                                    </SecondaryButton>
                                </div>
                            </div>

                            <div
                                v-if="discardingId === opportunity.id"
                                class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3"
                            >
                                <InputLabel
                                    :for="`reason_${opportunity.id}`"
                                    value="Perché non va proposto (obbligatorio)"
                                />
                                <textarea
                                    :id="`reason_${opportunity.id}`"
                                    v-model="discardReason"
                                    rows="2"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    placeholder="Es. Il bando esclude le imprese con sede fuori dalla ZES."
                                ></textarea>
                                <div class="mt-2 flex gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="discard(opportunity.id)"
                                    >
                                        Conferma
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="discardingId = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </div>
                        </li>

                        <li
                            v-if="proposals.length === 0"
                            class="px-6 py-8 text-center text-sm text-gray-500"
                        >
                            Nessuna proposta da valutare. Registra i bisogni
                            dell'azienda e premi «Cerca bandi compatibili».
                        </li>
                    </ul>
                </div>

                <!-- Approvate, non ancora inviate -->
                <div
                    v-if="approved.length"
                    class="overflow-hidden rounded-lg bg-white shadow-sm"
                >
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Approvate, da inviare ({{ approved.length }})
                        </h3>
                        <p class="mt-1 text-sm text-gray-500">
                            Approvate internamente. Il cliente non le vede
                            ancora: l'invio è un atto separato, con un
                            messaggio scritto per lui.
                        </p>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="opportunity in approved"
                            :key="opportunity.id"
                            class="px-6 py-4"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-3"
                            >
                                <div>
                                    <p class="font-medium text-gray-800">
                                        {{ opportunity.program_name }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        approvata da
                                        {{ opportunity.approved_by_name }}
                                    </p>
                                </div>
                                <PrimaryButton
                                    v-if="can.manage"
                                    type="button"
                                    @click="sendingId = opportunity.id"
                                >
                                    Invia al cliente
                                </PrimaryButton>
                            </div>

                            <div
                                v-if="sendingId === opportunity.id"
                                class="mt-3 rounded-md border border-gray-200 p-3"
                            >
                                <InputLabel
                                    :for="`msg_${opportunity.id}`"
                                    value="Messaggio per il cliente (obbligatorio)"
                                />
                                <textarea
                                    :id="`msg_${opportunity.id}`"
                                    v-model="clientMessage"
                                    rows="4"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    placeholder="Es. È uscito un bando regionale che copre il 45% dell'acquisto di macchinari. Vi serve per il tornio di cui parlavamo: ne parliamo in settimana?"
                                ></textarea>
                                <p class="mt-1 text-xs text-gray-500">
                                    Il punteggio del sistema non è un testo da
                                    mostrare: scrivi perché questo bando
                                    interessa a questa azienda.
                                </p>
                                <ClientNoticeFields v-model:notice="clientNotice" class="mt-3" />
                                <div class="mt-3 flex gap-2">
                                    <PrimaryButton
                                        type="button"
                                        @click="send(opportunity.id)"
                                    >
                                        Invia
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="sendingId = null"
                                    >
                                        Annulla
                                    </SecondaryButton>
                                </div>
                            </div>
                        </li>
                    </ul>
                </div>

                <!-- Inviate -->
                <div
                    v-if="sent.length"
                    class="overflow-hidden rounded-lg bg-white shadow-sm"
                >
                    <div class="border-b px-6 py-4">
                        <h3 class="text-base font-semibold text-gray-800">
                            Inviate al cliente ({{ sent.length }})
                        </h3>
                    </div>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="opportunity in sent"
                            :key="opportunity.id"
                            class="flex flex-wrap items-start justify-between gap-3 px-6 py-4"
                        >
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-gray-800">{{
                                        opportunity.program_name
                                    }}</span>
                                    <span
                                        class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                        :class="opportunity.status_classes"
                                    >
                                        {{ opportunity.status_label }}
                                    </span>
                                </div>
                                <p
                                    v-if="opportunity.client_message"
                                    class="mt-1 rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-900"
                                >
                                    Il cliente legge:
                                    «{{ opportunity.client_message }}»
                                </p>
                                <p
                                    v-if="opportunity.client_decision_note"
                                    class="mt-1 text-xs text-gray-600"
                                >
                                    Risposta: {{ opportunity.client_decision_note }}
                                </p>
                            </div>

                            <div v-if="can.manage" class="flex flex-wrap gap-2">
                                <template
                                    v-if="opportunity.status === 'inviata_cliente'"
                                >
                                    <PrimaryButton
                                        type="button"
                                        @click="
                                            decide(opportunity.id, 'accettata')
                                        "
                                    >
                                        Ha accettato
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        @click="
                                            decide(opportunity.id, 'rifiutata')
                                        "
                                    >
                                        Ha rifiutato
                                    </SecondaryButton>
                                </template>

                                <template
                                    v-if="
                                        opportunity.status === 'accettata' &&
                                        !opportunity.grant_application_id
                                    "
                                >
                                    <PrimaryButton
                                        type="button"
                                        @click="convert(opportunity.id)"
                                    >
                                        Apri la pratica
                                    </PrimaryButton>
                                </template>

                                <Link
                                    v-if="opportunity.grant_application_id"
                                    :href="
                                        route(
                                            'grant-applications.show',
                                            opportunity.grant_application_id,
                                        )
                                    "
                                >
                                    <SecondaryButton
                                        >Vai alla pratica</SecondaryButton
                                    >
                                </Link>
                            </div>
                        </li>
                    </ul>
                </div>

                <!-- Scartate -->
                <details
                    v-if="discarded.length"
                    class="rounded-lg bg-white p-6 shadow-sm"
                >
                    <summary
                        class="cursor-pointer text-base font-semibold text-gray-800"
                    >
                        Scartate ({{ discarded.length }})
                    </summary>
                    <ul class="mt-3 space-y-2 text-sm">
                        <li
                            v-for="opportunity in discarded"
                            :key="opportunity.id"
                        >
                            <span class="text-gray-700">{{
                                opportunity.program_name
                            }}</span>
                            <span class="ml-2 text-xs text-gray-500">{{
                                opportunity.discard_reason
                            }}</span>
                        </li>
                    </ul>
                </details>

                <!-- Bisogni -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b px-6 py-4"
                    >
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Bisogni dell'azienda ({{ needs.length }})
                            </h3>
                            <p class="mt-1 text-sm text-gray-500">
                                Sono la base dell'abbinamento: senza bisogni il
                                matcher non ha su cosa lavorare.
                            </p>
                        </div>
                        <div v-if="can.manage" class="flex flex-wrap gap-2">
                            <SecondaryButton
                                type="button"
                                @click="importNeeds('survey_gap')"
                            >
                                Importa dai gap dell'Ascolto
                            </SecondaryButton>
                            <SecondaryButton
                                type="button"
                                @click="importNeeds('intervention')"
                            >
                                Dagli Interventi
                            </SecondaryButton>
                            <SecondaryButton
                                type="button"
                                @click="importNeeds('tech_census')"
                            >
                                Dal Censimento
                            </SecondaryButton>
                        </div>
                    </div>

                    <form
                        v-if="can.manage"
                        class="grid grid-cols-1 gap-3 border-b bg-gray-50 px-6 py-4 sm:grid-cols-4"
                        @submit.prevent="submitNeed"
                    >
                        <div class="sm:col-span-2">
                            <InputLabel for="need_title" value="Bisogno" />
                            <TextInput
                                id="need_title"
                                v-model="needForm.title"
                                class="mt-1 block w-full"
                                placeholder="Es. Sostituire il tornio a fine vita"
                            />
                            <InputError :message="needForm.errors.title" />
                        </div>
                        <div>
                            <InputLabel for="need_category" value="Categoria" />
                            <select
                                id="need_category"
                                v-model="needForm.category"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in needCategories"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="need_priority" value="Priorità" />
                            <select
                                id="need_priority"
                                v-model="needForm.priority"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option
                                    v-for="(label, value) in needPriorities"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div class="sm:col-span-4">
                            <PrimaryButton :disabled="needForm.processing">
                                Aggiungi bisogno
                            </PrimaryButton>
                        </div>
                    </form>

                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="need in needs"
                            :key="need.id"
                            class="flex flex-wrap items-start justify-between gap-3 px-6 py-3"
                        >
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-sm text-gray-800">{{
                                        need.title
                                    }}</span>
                                    <span
                                        class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700"
                                        >{{ need.category_label }}</span
                                    >
                                    <span
                                        class="text-xs"
                                        :class="
                                            need.priority === 'alta'
                                                ? 'font-medium text-amber-800'
                                                : 'text-gray-500'
                                        "
                                        >priorità {{ need.priority }}</span
                                    >
                                    <span
                                        v-if="need.status !== 'aperto'"
                                        class="text-xs text-emerald-700"
                                        >{{ need.status_label }}</span
                                    >
                                </div>
                                <p class="mt-1 text-xs text-gray-500">
                                    {{ need.origin_label }}
                                    <span
                                        v-if="need.category === 'altro'"
                                        class="font-medium text-amber-800"
                                    >
                                        · categoria da correggere: «altro» non
                                        abbina nessun bando
                                    </span>
                                </p>
                            </div>
                            <DangerButton
                                v-if="can.manage"
                                type="button"
                                @click="destroyNeed(need.id)"
                            >
                                Rimuovi
                            </DangerButton>
                        </li>

                        <li
                            v-if="needs.length === 0"
                            class="px-6 py-8 text-center text-sm text-gray-500"
                        >
                            Nessun bisogno registrato.
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
