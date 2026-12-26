<script setup>
/*
 * Le pratiche già avviate fuori da Growth, registrate tutte insieme: da un
 * foglio Excel, a mano, o le due cose. Il foglio riempie le righe; si salva
 * solo con «Registra».
 */
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import SaveBar from '@/Components/SaveBar.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useUnsavedChanges } from '@/Components/useUnsavedChanges';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { emptyRow, isEmptyRow, mergeRows } from '@/utils/practiceRows';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    clients: { type: Array, required: true },
    programs: { type: Array, required: true },
    statuses: { type: Array, required: true },
    owners: { type: Array, required: true },
    maxRows: { type: Number, required: true },
});

const form = useForm({ owner_user_id: '', rows: [emptyRow()] });
const { saving } = useUnsavedChanges(form);

const sheet = ref(null);
const reading = ref(false);
const notice = ref('');
const problem = ref('');

const filled = computed(() => form.rows.filter((row) => !isEmptyRow(row)).length);
const label = computed(() => (filled.value > 1 ? `Registra ${filled.value} pratiche` : 'Registra la pratica'));

const programName = (p) => [p.name, p.edition].filter(Boolean).join(' — ') + (p.to_validate ? ' (da validare)' : '');

const details = [
    ['protocol_number', 'Protocollo', 'text'],
    ['cup', 'CUP', 'text'],
    ['submitted_at', 'Data di presentazione', 'date'],
    ['granted_at', 'Data di concessione', 'date'],
    ['planned_investment_amount', 'Investimento previsto', 'money'],
    ['requested_aid_amount', 'Agevolazione richiesta', 'money'],
    ['granted_aid_amount', 'Agevolazione concessa', 'money'],
];

const error = (index, field) => form.errors[`rows.${index}.${field}`];
const writtenDetails = (row) => details.filter(([key]) => row[key]).length;
const detailsOpen = (row, index) => details.some(([key]) => error(index, key));

const readSheet = async (event) => {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file) return;

    notice.value = '';
    problem.value = '';
    reading.value = true;

    try {
        const data = new FormData();
        data.append('file', file);
        const { data: read } = await window.axios.post(route('grant-applications.imports.sheet'), data);
        const merged = mergeRows(form.rows, read.rows, props.maxRows);
        const left = merged.left + read.skipped;
        const doubts = read.rows.filter((row) => row.unread.length).length;

        form.clearErrors();
        form.rows = merged.rows;
        notice.value =
            `${read.rows.length === 1 ? 'Letta una riga' : `Lette ${read.rows.length} righe`}. ` +
            (doubts ? `${doubts === 1 ? 'In una' : `In ${doubts}`} c'è qualcosa da scegliere a mano. ` : 'Controllale e registra. ') +
            (left ? `${left} righe non ci stanno: registra queste e poi carica le altre.` : '');
    } catch (failure) {
        problem.value =
            failure.response?.data?.errors?.file?.[0] ?? failure.response?.data?.message ?? 'Il foglio non è stato letto. Riprova.';
    } finally {
        reading.value = false;
    }
};

const addRow = () => form.rows.push(emptyRow());
const removeRow = (index) => {
    form.clearErrors();
    form.rows.splice(index, 1);
    if (!form.rows.length) addRow();
};

const refreshing = ref(false);
const refresh = () =>
    router.reload({
        only: ['clients', 'programs'],
        onStart: () => (refreshing.value = true),
        onFinish: () => (refreshing.value = false),
    });

const submit = () => {
    saving();
    // Le righe vuote non sono pratiche: se si togliessero solo all'invio, gli errori cadrebbero sulla riga sbagliata.
    const rows = form.rows.filter((row) => !isEmptyRow(row));
    form.rows = rows.length ? rows : [emptyRow()];
    form.transform((data) => ({ ...data, rows: data.rows.map(({ unread, ...row }) => row) })).post(route('grant-applications.imports.store'), {
        preserveScroll: true,
    });
};
</script>

<template>
    <Head title="Registra pratiche già avviate" />

    <AuthenticatedLayout>
        <SaveBar form-id="register-form" title="Registra pratiche già avviate" :label="label" :form="form" :disabled="!filled">
            <Link :href="route('grant-applications.imports.overview')" class="text-sm text-gray-700 underline">Annulla</Link>
        </SaveBar>

        <div class="py-8">
            <form id="register-form" class="mx-auto max-w-6xl space-y-6 px-4 sm:px-6 lg:px-8" @submit.prevent="submit">
                <section class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
                    <p class="text-sm text-gray-700">
                        Per ogni pratica servono <strong>azienda, bando e stato</strong>. Il resto è facoltativo: protocollo, CUP,
                        date e importi si possono leggere dopo dalla domanda e dalla concessione. Ai clienti non parte nessun
                        avviso.
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <a :href="route('grant-applications.imports.template')">
                            <SecondaryButton type="button" tabindex="-1">Scarica il modello Excel</SecondaryButton>
                        </a>
                        <SecondaryButton type="button" :disabled="reading" @click="sheet.click()">
                            {{ reading ? 'Leggo il foglio…' : 'Carica il foglio compilato' }}
                        </SecondaryButton>
                        <input ref="sheet" type="file" accept=".xlsx,.xls,.csv" class="hidden" aria-label="Foglio delle pratiche" @change="readSheet" />
                    </div>
                    <p v-if="notice" role="status" class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-900">{{ notice }}</p>
                    <p v-if="problem" role="alert" class="rounded-md bg-red-50 px-3 py-2 text-sm text-red-800">{{ problem }}</p>

                    <div class="max-w-md">
                        <InputLabel for="owner_user_id" value="Responsabile interno, uguale per tutte (facoltativo)" />
                        <select id="owner_user_id" v-model="form.owner_user_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Non assegnato</option>
                            <option v-for="owner in owners" :key="owner.id" :value="owner.id">{{ owner.name }}</option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.owner_user_id" />
                    </div>

                    <p class="text-sm text-gray-600">
                        Manca un'azienda?
                        <a :href="route('clients.create')" target="_blank" class="font-medium text-emerald-700 underline">Inseriscila in un'altra scheda</a>,
                        poi
                        <button type="button" class="font-medium text-emerald-700 underline" :disabled="refreshing" @click="refresh">
                            {{ refreshing ? 'aggiorno…' : 'aggiorna gli elenchi' }}</button>: le righe già scritte restano.
                    </p>
                    <InputError :message="form.errors.rows" />
                </section>

                <fieldset v-for="(row, index) in form.rows" :key="index" class="rounded-lg bg-white p-6 shadow-sm">
                    <legend class="sr-only">Pratica {{ index + 1 }}</legend>
                    <div class="space-y-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="text-base font-semibold text-gray-800">Pratica {{ index + 1 }}</h3>
                            <button type="button" class="text-sm text-gray-700 underline" :aria-label="`Togli la pratica ${index + 1}`" @click="removeRow(index)">
                                Togli
                            </button>
                        </div>

                        <p v-if="row.unread?.length" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
                            Nel foglio c'era scritto, ma non lo riconosco: {{ row.unread.join(' · ') }}. Sceglilo qui sotto.
                        </p>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <InputLabel :for="`client-${index}`" value="Azienda" />
                                <select :id="`client-${index}`" v-model="row.client_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                    <option value="">Seleziona</option>
                                    <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                                </select>
                                <InputError class="mt-2" :message="error(index, 'client_id')" />
                            </div>
                            <div>
                                <InputLabel :for="`program-${index}`" value="Bando" />
                                <select :id="`program-${index}`" v-model="row.grant_program_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                    <option value="">Seleziona</option>
                                    <option v-for="program in programs" :key="program.id" :value="program.id">{{ programName(program) }}</option>
                                </select>
                                <InputError class="mt-2" :message="error(index, 'grant_program_id')" />
                            </div>
                            <div>
                                <InputLabel :for="`status-${index}`" value="A che punto è" />
                                <select :id="`status-${index}`" v-model="row.status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                    <option value="">Seleziona</option>
                                    <option v-for="status in statuses" :key="status.value" :value="status.value">{{ status.label }}</option>
                                </select>
                                <InputError class="mt-2" :message="error(index, 'status')" />
                            </div>
                            <div>
                                <InputLabel :for="`code-${index}`" value="Codice pratica (facoltativo)" />
                                <TextInput :id="`code-${index}`" v-model="row.code" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="error(index, 'code')" />
                            </div>
                        </div>

                        <div v-if="error(index, 'another') || row.another" class="rounded-md bg-amber-50 px-3 py-2">
                            <InputError :message="error(index, 'another')" />
                            <label class="mt-1 flex items-center gap-2 text-sm text-amber-900">
                                <input v-model="row.another" type="checkbox" class="rounded border-gray-300" />
                                È un'altra pratica: registrala lo stesso
                            </label>
                        </div>

                        <details :open="detailsOpen(row, index)">
                            <summary class="cursor-pointer text-sm font-medium text-emerald-700">
                                Altri dati{{ writtenDetails(row) ? ` (${writtenDetails(row)} già scritti)` : ' (facoltativi)' }}
                            </summary>
                            <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <div v-for="[key, name, kind] in details" :key="key">
                                    <InputLabel :for="`${key}-${index}`" :value="name" />
                                    <MoneyInput v-if="kind === 'money'" :id="`${key}-${index}`" v-model="row[key]" />
                                    <TextInput v-else-if="kind === 'date'" :id="`${key}-${index}`" v-model="row[key]" type="date" max="9999-12-31" class="mt-1 block w-full" />
                                    <TextInput v-else :id="`${key}-${index}`" v-model="row[key]" class="mt-1 block w-full" />
                                    <InputError class="mt-2" :message="error(index, key)" />
                                </div>
                            </div>
                        </details>
                    </div>
                </fieldset>

                <SecondaryButton v-if="form.rows.length < maxRows" type="button" @click="addRow">Aggiungi un'altra pratica</SecondaryButton>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
