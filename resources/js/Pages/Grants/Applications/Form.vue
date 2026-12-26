<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ProgramPicker from '@/Components/ProgramPicker.vue';
import CodeHint from './Partials/CodeHint.vue';
import QuickProgramModal from '@/Components/QuickProgramModal.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    application: { type: Object, default: null },
    codeHints: { type: Object, default: () => ({}) },
    options: { type: Object, required: true },
});

const isEdit = computed(() => props.application !== null);

// Tre risposte: '' vuol dire che nessuno l'ha ancora indicato.
const triState = (value) => (value === true ? '1' : value === false ? '0' : '');

const codeRules = [
    ['requires_cup_in_invoice', 'CUP in fattura'],
    ['requires_cup_in_payment_reason', 'CUP nella causale del bonifico'],
    ['requires_cig', 'CIG in fattura'],
];

const form = useForm({
    // Dalla scheda cliente si arriva con ?client_id=: l'azienda e' gia' scelta.
    client_id:
        props.application?.client_id ??
        (new URLSearchParams(window.location.search).get('client_id') || ''),
    // Dalla scheda del bando si arriva con ?grant_program_id=.
    grant_program_id:
        props.application?.grant_program_id ??
        (Number(new URLSearchParams(window.location.search).get('grant_program_id')) || ''),
    program_change_reason: '',
    project_id: props.application?.project_id ?? '',
    code: props.application?.code ?? '',
    cup: props.application?.cup ?? '',
    cig: props.application?.cig ?? '',
    requires_cup_in_invoice: triState(props.application?.requires_cup_in_invoice),
    requires_cup_in_payment_reason: triState(props.application?.requires_cup_in_payment_reason),
    requires_cig: triState(props.application?.requires_cig),
    protocol_number: props.application?.protocol_number ?? '',
    owner_user_id: props.application?.owner_user_id ?? '',
    requested_at: props.application?.requested_at ?? '',
    submitted_at: props.application?.submitted_at ?? '',
    granted_at: props.application?.granted_at ?? '',
    investment_start_date: props.application?.investment_start_date ?? '',
    investment_end_date: props.application?.investment_end_date ?? '',
    interim_report_due_date: props.application?.interim_report_due_date ?? '',
    final_reporting_due_date: props.application?.final_reporting_due_date ?? '',
    planned_investment_amount: props.application?.planned_investment_amount ?? '',
    admitted_investment_amount:
        props.application?.admitted_investment_amount ?? '',
    requested_aid_amount: props.application?.requested_aid_amount ?? '',
    granted_aid_amount: props.application?.granted_aid_amount ?? '',
    disbursed_aid_amount: props.application?.disbursed_aid_amount ?? '',
    internal_notes: props.application?.internal_notes ?? '',
});

// I bandi aggiunti da qui entrano nell'elenco senza ricaricare la pagina: quello
// che è già scritto nella pratica resta com'è.
const programs = ref([...props.options.programs]);
const addingProgram = ref(false);

const onProgramReady = (program) => {
    if (!programs.value.some((p) => p.id === program.id)) {
        programs.value.push(program);
    }
    form.grant_program_id = program.id;
    addingProgram.value = false;
};

const selectedProgram = computed(
    () => programs.value.find((p) => p.id === Number(form.grant_program_id)) ?? null,
);

// La frase vale per il bando salvato e solo finché nessuno ha scelto.
const openHints = computed(() =>
    Number(form.grant_program_id) === Number(props.application?.grant_program_id)
        ? codeRules.filter(([key]) => form[key] === '' && props.codeHints[key])
        : [],
);

// In modifica conta solo se si sceglie un altro bando: la pratica resta dov'è.
const needsValidation = computed(
    () =>
        Boolean(selectedProgram.value?.to_validate) &&
        Number(form.grant_program_id) !== Number(props.application?.grant_program_id),
);
const blocked = computed(() => needsValidation.value && props.options.requires_validation);

const twin = computed(() =>
    form.client_id && form.grant_program_id
        ? props.options.existing.find(
              (a) =>
                  a.client_id === Number(form.client_id) &&
                  a.grant_program_id === Number(form.grant_program_id),
          )
        : null,
);

// Cambio di bando: prima di confermare si vede che cosa cambia nei documenti.
const programChanged = computed(
    () =>
        isEdit.value &&
        form.grant_program_id !== '' &&
        Number(form.grant_program_id) !== Number(props.application.grant_program_id),
);
const preview = ref(null);
const previewError = ref('');

watch(
    () => form.grant_program_id,
    async (id) => {
        preview.value = null;
        previewError.value = '';
        if (!programChanged.value) return;

        try {
            const { data } = await window.axios.get(
                route('grant-applications.program-change', props.application.id),
                { params: { grant_program_id: id } },
            );
            // Nel frattempo si può aver scelto un altro bando.
            if (form.grant_program_id === id) preview.value = data;
        } catch {
            previewError.value =
                'Non riesco a mostrare che cosa cambia. Scegli di nuovo il bando.';
        }
    },
);

const previewRows = computed(() =>
    preview.value === null
        ? []
        : [
              ['Documenti da chiedere in più', preview.value.added],
              ['Richieste che si tolgono (senza file)', preview.value.removed],
              ['Richieste che restano', preview.value.kept],
              ['File che restano, ma il nuovo bando non li chiede', preview.value.released],
          ].filter(([, list]) => list.length),
);

const submit = () => {
    if (isEdit.value) {
        form.put(route('grant-applications.update', props.application.id));
        return;
    }

    form.post(route('grant-applications.store'));
};
</script>

<template>
    <Head :title="isEdit ? 'Modifica pratica' : 'Nuova pratica'" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    {{ isEdit ? 'Modifica pratica' : 'Nuova pratica' }}
                </h2>
                <Link
                    :href="
                        isEdit
                            ? route(
                                  'grant-applications.show',
                                  application.id,
                              )
                            : route('grant-applications.index')
                    "
                >
                    <SecondaryButton>Annulla</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <form
                class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8"
                @submit.prevent="submit"
            >
                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Azienda e bando
                    </h3>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel for="client_id" value="Azienda" />
                            <select
                                id="client_id"
                                v-model="form.client_id"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                                :disabled="isEdit"
                            >
                                <option value="">Seleziona</option>
                                <option
                                    v-for="client in options.clients"
                                    :key="client.id"
                                    :value="client.id"
                                >
                                    {{ client.company_name }}
                                </option>
                            </select>
                            <p v-if="isEdit" class="mt-1 text-xs text-gray-500">
                                L'azienda di una pratica non si cambia:
                                documenti, spese e piano investimenti
                                appartengono a questa. Se serve, crea una
                                pratica nuova.
                            </p>
                            <p v-if="!isEdit && !options.clients.length" class="mt-1 text-xs text-amber-800">
                                Non c'è ancora nessuna azienda.
                                <Link :href="route('clients.create')" class="font-semibold underline">Inseriscila prima</Link>:
                                la pratica appartiene a lei.
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.client_id"
                            />
                        </div>
                        <div>
                            <InputLabel for="grant_program_id" value="Bando" />
                            <ProgramPicker
                                id="grant_program_id"
                                v-model="form.grant_program_id"
                                :programs="programs"
                            />
                            <button
                                v-if="options.can_propose"
                                type="button"
                                class="mt-2 text-sm font-medium text-emerald-700 underline"
                                @click="addingProgram = true"
                            >
                                Non lo trovi? Aggiungi bando al catalogo
                            </button>
                            <p
                                v-if="selectedProgram?.status === 'closed'"
                                class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900"
                            >
                                Questo bando risulta chiuso. Puoi andare avanti,
                                per esempio per una pratica già presentata.
                            </p>
                            <p
                                v-if="selectedProgram?.status === 'suspended'"
                                class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900"
                            >
                                Questo bando risulta sospeso: ora non accetta
                                domande, ma può riaprire.
                            </p>
                            <p
                                v-if="selectedProgram?.needs_deadline_check || selectedProgram?.status === 'to_verify'"
                                class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900"
                            >
                                {{
                                    selectedProgram.needs_deadline_check
                                        ? `Scadenza: ${selectedProgram.deadline_text}.`
                                        : 'Lo stato del bando è da verificare.'
                                }}
                                Controllala sulla fonte ufficiale.
                            </p>
                            <p
                                v-if="needsValidation"
                                class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900"
                            >
                                <template v-if="blocked">
                                    Questo bando va validato prima di associare un cliente. Lo fa chi ha il
                                    permesso «Valida bandi».
                                </template>
                                <template v-else>
                                    I dati di questo bando non sono ancora stati validati. Puoi andare avanti,
                                    ma controllali sul bando ufficiale.
                                </template>
                            </p>
                            <p
                                v-if="twin"
                                class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900"
                            >
                                Questa azienda ha già una pratica su questo bando:
                                <a
                                    :href="route('grant-applications.show', twin.id)"
                                    target="_blank"
                                    class="font-semibold underline"
                                    >{{ twin.code || `pratica ${twin.id}` }}</a
                                >. Se ne serve un'altra, continua.
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.grant_program_id"
                            />
                        </div>
                        <div
                            v-if="programChanged"
                            class="space-y-3 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 sm:col-span-2"
                        >
                            <p class="font-semibold">Stai cambiando il bando della pratica</p>
                            <p v-if="previewError">{{ previewError }}</p>
                            <p v-else-if="!preview">Controllo che cosa cambia…</p>
                            <template v-else>
                                <div v-for="[title, list] in previewRows" :key="title">
                                    <p class="font-medium">{{ title }} ({{ list.length }})</p>
                                    <p class="text-xs">{{ list.join(' · ') }}</p>
                                </div>
                                <p v-if="!previewRows.length">L'elenco dei documenti non cambia.</p>
                                <p class="text-xs">Nessun file già caricato viene eliminato.</p>
                                <p v-if="preview.has_plan" class="text-xs">
                                    Il piano degli investimenti usa i capitoli di spesa del bando di
                                    prima: dopo il cambio va ricontrollato.
                                </p>
                            </template>
                            <div>
                                <InputLabel for="program_change_reason" value="Perché cambi bando" />
                                <TextInput
                                    id="program_change_reason"
                                    v-model="form.program_change_reason"
                                    class="mt-1 block w-full"
                                    maxlength="500"
                                    required
                                />
                                <InputError class="mt-2" :message="form.errors.program_change_reason" />
                            </div>
                        </div>
                        <div>
                            <InputLabel
                                for="project_id"
                                value="Commessa 4A collegata (facoltativa)"
                            />
                            <select
                                id="project_id"
                                v-model="form.project_id"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Nessuna</option>
                                <option
                                    v-for="project in options.projects"
                                    :key="project.id"
                                    :value="project.id"
                                >
                                    {{ project.name }}
                                </option>
                            </select>
                            <p
                                v-if="!isEdit"
                                class="mt-1 text-xs text-gray-500"
                            >
                                L'elenco delle commesse compare dopo il
                                salvataggio, filtrato sull'azienda scelta.
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.project_id"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="owner_user_id"
                                value="Responsabile interno"
                            />
                            <select
                                id="owner_user_id"
                                v-model="form.owner_user_id"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Non assegnato</option>
                                <option
                                    v-for="owner in options.owners"
                                    :key="owner.id"
                                    :value="owner.id"
                                >
                                    {{ owner.name }}
                                </option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Riferimenti
                    </h3>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel for="code" value="Codice pratica" />
                            <TextInput
                                id="code"
                                v-model="form.code"
                                class="mt-1 block w-full"
                            />
                        </div>
                    </div>

                    <div class="rounded-md bg-gray-50 p-4">
                        <p class="text-sm font-medium text-gray-700">
                            Da compilare alla presentazione
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            CUP, CIG e protocollo li assegna l'ente quando la
                            domanda viene presentata. Alla creazione si lasciano
                            vuoti: si inseriscono alla presentazione.
                        </p>
                        <div
                            class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3"
                        >
                            <div>
                                <InputLabel for="cup" value="CUP" />
                                <TextInput
                                    id="cup"
                                    v-model="form.cup"
                                    class="mt-1 block w-full font-mono"
                                />
                            </div>
                            <div>
                                <InputLabel for="cig" value="CIG" />
                                <TextInput
                                    id="cig"
                                    v-model="form.cig"
                                    class="mt-1 block w-full font-mono"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="protocol_number"
                                    value="Protocollo"
                                />
                                <TextInput
                                    id="protocol_number"
                                    v-model="form.protocol_number"
                                    class="mt-1 block w-full"
                                />
                            </div>
                        </div>
                        <p class="mt-4 text-sm font-medium text-gray-700">
                            Dove vanno riportati
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            Con «Sì» Growth avvisa quando il codice manca o è
                            diverso da quello della pratica.
                        </p>
                        <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div v-for="[key, label] in codeRules" :key="key">
                                <InputLabel :for="key" :value="label" />
                                <select
                                    :id="key"
                                    v-model="form[key]"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                >
                                    <option value="">Non indicato</option>
                                    <option value="1">Sì, obbligatorio</option>
                                    <option value="0">No</option>
                                </select>
                                <InputError class="mt-1" :message="form.errors[key]" />
                            </div>
                        </div>
                        <CodeHint
                            v-for="[key, label] in openHints"
                            :key="`hint_${key}`"
                            :label="label"
                            :hint="codeHints[key]"
                            class="mt-3"
                        />
                    </div>
                </div>

                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">Date</h3>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <InputLabel for="requested_at" value="Richiesta" />
                            <TextInput
                                id="requested_at"
                                v-model="form.requested_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError class="mt-2" :message="form.errors.requested_at" />
                        </div>
                        <div>
                            <InputLabel
                                for="submitted_at"
                                value="Presentazione"
                            />
                            <TextInput
                                id="submitted_at"
                                v-model="form.submitted_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.submitted_at"
                            />
                        </div>
                        <div>
                            <InputLabel for="granted_at" value="Concessione" />
                            <TextInput
                                id="granted_at"
                                v-model="form.granted_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.granted_at"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="investment_start_date"
                                value="Inizio investimento"
                            />
                            <TextInput
                                id="investment_start_date"
                                v-model="form.investment_start_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError class="mt-2" :message="form.errors.investment_start_date" />
                        </div>
                        <div>
                            <InputLabel
                                for="investment_end_date"
                                value="Fine investimento"
                            />
                            <TextInput
                                id="investment_end_date"
                                v-model="form.investment_end_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.investment_end_date"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="interim_report_due_date"
                                value="Scadenza SAL"
                            />
                            <TextInput
                                id="interim_report_due_date"
                                v-model="form.interim_report_due_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError class="mt-2" :message="form.errors.interim_report_due_date" />
                        </div>
                        <div>
                            <InputLabel
                                for="final_reporting_due_date"
                                value="Rendicontazione finale"
                            />
                            <TextInput
                                id="final_reporting_due_date"
                                v-model="form.final_reporting_due_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full"
                            />
                            <InputError class="mt-2" :message="form.errors.final_reporting_due_date" />
                        </div>
                    </div>
                </div>

                <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Importi
                    </h3>
                    <p class="text-sm text-gray-500">
                        Sono cinque perché nel corso della pratica divergono:
                        si chiede un importo, ne viene ammesso un altro,
                        concesso un terzo, erogato un quarto.
                    </p>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <InputLabel
                                for="planned_investment_amount"
                                value="Investimento previsto (EUR)"
                            />
                            <MoneyInput
                                id="planned_investment_amount"
                                v-model="form.planned_investment_amount"
                                :error="form.errors.planned_investment_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="admitted_investment_amount"
                                value="Investimento ammesso (EUR)"
                            />
                            <MoneyInput
                                id="admitted_investment_amount"
                                v-model="form.admitted_investment_amount"
                                :error="form.errors.admitted_investment_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="requested_aid_amount"
                                value="Agevolazione richiesta (EUR)"
                            />
                            <MoneyInput
                                id="requested_aid_amount"
                                v-model="form.requested_aid_amount"
                                :error="form.errors.requested_aid_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="granted_aid_amount"
                                value="Agevolazione concessa (EUR)"
                            />
                            <MoneyInput
                                id="granted_aid_amount"
                                v-model="form.granted_aid_amount"
                                :error="form.errors.granted_aid_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="disbursed_aid_amount"
                                value="Importo erogato (EUR)"
                            />
                            <MoneyInput
                                id="disbursed_aid_amount"
                                v-model="form.disbursed_aid_amount"
                                :error="form.errors.disbursed_aid_amount"
                            />
                        </div>
                    </div>
                </div>

                <div class="space-y-2 rounded-lg bg-white p-6 shadow-sm">
                    <InputLabel for="internal_notes" value="Note interne" />
                    <p class="text-xs text-gray-500">
                        Non vengono mai mostrate al cliente.
                    </p>
                    <textarea
                        id="internal_notes"
                        v-model="form.internal_notes"
                        rows="4"
                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                    ></textarea>
                </div>

                <div class="flex items-center justify-end gap-3">
                    <Link
                        :href="
                            isEdit
                                ? route(
                                      'grant-applications.show',
                                      application.id,
                                  )
                                : route('grant-applications.index')
                        "
                    >
                        <SecondaryButton type="button">Annulla</SecondaryButton>
                    </Link>
                    <PrimaryButton :disabled="form.processing || blocked">
                        {{ isEdit ? 'Salva modifiche' : 'Crea pratica' }}
                    </PrimaryButton>
                </div>
            </form>
        </div>

        <QuickProgramModal
            :show="addingProgram"
            :statuses="options.program_statuses"
            :deadline-types="options.deadline_types"
            @close="addingProgram = false"
            @ready="onProgramReady"
        />
    </AuthenticatedLayout>
</template>
