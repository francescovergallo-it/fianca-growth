<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatEuro } from '@/utils/number';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    application: { type: Object, default: null },
    options: { type: Object, required: true },
});

const isEdit = computed(() => props.application !== null);

const form = useForm({
    // Dalla scheda cliente si arriva con ?client_id=: l'azienda e' gia' scelta.
    client_id:
        props.application?.client_id ??
        (new URLSearchParams(window.location.search).get('client_id') || ''),
    grant_program_id: props.application?.grant_program_id ?? '',
    project_id: props.application?.project_id ?? '',
    code: props.application?.code ?? '',
    cup: props.application?.cup ?? '',
    cig: props.application?.cig ?? '',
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
                            <select
                                id="grant_program_id"
                                v-model="form.grant_program_id"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Seleziona</option>
                                <option
                                    v-for="program in options.programs"
                                    :key="program.id"
                                    :value="program.id"
                                >
                                    {{ program.name }}
                                    <template v-if="program.funding_entity">
                                        — {{ program.funding_entity }}
                                    </template>
                                </option>
                            </select>
                            <p v-if="!options.programs.length" class="mt-1 text-xs text-amber-800">
                                Nel catalogo non c'è ancora un bando attivo.
                                Aggiungilo dal
                                <Link :href="route('grant-programs.index')" class="font-semibold underline">catalogo</Link>
                                o portalo dal
                                <Link :href="route('radar.index')" class="font-semibold underline">radar</Link>,
                                poi attivalo.
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.grant_program_id"
                            />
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
                            <TextInput
                                id="planned_investment_amount"
                                v-model="form.planned_investment_amount"
                                type="text"
                                inputmode="decimal"
                                placeholder="180.000,50"
                                class="mt-1 block w-full"
                            />
                            <p
                                v-if="formatEuro(form.planned_investment_amount)"
                                class="mt-1 text-xs text-gray-500"
                            >
                                {{ formatEuro(form.planned_investment_amount) }}
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.planned_investment_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="admitted_investment_amount"
                                value="Investimento ammesso (EUR)"
                            />
                            <TextInput
                                id="admitted_investment_amount"
                                v-model="form.admitted_investment_amount"
                                type="text"
                                inputmode="decimal"
                                placeholder="180.000,50"
                                class="mt-1 block w-full"
                            />
                            <p
                                v-if="formatEuro(form.admitted_investment_amount)"
                                class="mt-1 text-xs text-gray-500"
                            >
                                {{ formatEuro(form.admitted_investment_amount) }}
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.admitted_investment_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="requested_aid_amount"
                                value="Agevolazione richiesta (EUR)"
                            />
                            <TextInput
                                id="requested_aid_amount"
                                v-model="form.requested_aid_amount"
                                type="text"
                                inputmode="decimal"
                                placeholder="180.000,50"
                                class="mt-1 block w-full"
                            />
                            <p
                                v-if="formatEuro(form.requested_aid_amount)"
                                class="mt-1 text-xs text-gray-500"
                            >
                                {{ formatEuro(form.requested_aid_amount) }}
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.requested_aid_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="granted_aid_amount"
                                value="Agevolazione concessa (EUR)"
                            />
                            <TextInput
                                id="granted_aid_amount"
                                v-model="form.granted_aid_amount"
                                type="text"
                                inputmode="decimal"
                                placeholder="180.000,50"
                                class="mt-1 block w-full"
                            />
                            <p
                                v-if="formatEuro(form.granted_aid_amount)"
                                class="mt-1 text-xs text-gray-500"
                            >
                                {{ formatEuro(form.granted_aid_amount) }}
                            </p>
                            <InputError
                                class="mt-2"
                                :message="form.errors.granted_aid_amount"
                            />
                        </div>
                        <div>
                            <InputLabel
                                for="disbursed_aid_amount"
                                value="Importo erogato (EUR)"
                            />
                            <TextInput
                                id="disbursed_aid_amount"
                                v-model="form.disbursed_aid_amount"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                class="mt-2"
                                :message="form.errors.disbursed_aid_amount"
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
                    <PrimaryButton :disabled="form.processing">
                        {{ isEdit ? 'Salva modifiche' : 'Crea pratica' }}
                    </PrimaryButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
