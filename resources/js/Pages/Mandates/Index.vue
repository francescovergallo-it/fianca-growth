<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    mandates: { type: Array, required: true },
    programs: { type: Array, default: () => [] },
    schedules: { type: Array, default: () => [] },
    scopeOptions: { type: Object, required: true },
    billing: { type: Object, default: () => ({ items: [], total_formatted: '', note: '' }) },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const showForm = ref(false);

const form = useForm({
    scope: 'framework',
    grant_program_id: '',
    valid_from: '',
    valid_until: '',
    setup_fee: '',
    success_fee_minimum: '',
    reporting_included: '',
    reporting_fee: '',
    conditions_note: '',
});

const submit = () => {
    form.transform((data) => ({
        ...data,
        // «da decidere» non è «no»: si manda null, non false.
        reporting_included:
            data.reporting_included === ''
                ? null
                : data.reporting_included === 'si',
    })).post(route('clients.mandates.store', props.client.id), {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false;
            form.reset();
        },
    });
};

const signingId = ref(null);
const signForm = useForm({
    signed_at: '',
    signed_by_name: '',
    signature_method: 'paper',
});

const sign = (mandate) => {
    signForm.post(route('clients.mandates.sign', [props.client.id, mandate.id]), {
        preserveScroll: true,
        onSuccess: () => {
            signingId.value = null;
            signForm.reset();
        },
    });
};

const send = (mandate) =>
    router.post(
        route('clients.mandates.send', [props.client.id, mandate.id]),
        {},
        { preserveScroll: true },
    );

const statusClass = (mandate) => {
    if (mandate.status === 'signed') {
        return mandate.is_active ? 'text-emerald-700' : 'text-amber-700';
    }
    if (['declined', 'cancelled'].includes(mandate.status)) {
        return 'text-gray-500';
    }
    return 'text-indigo-700';
};
</script>

<template>
    <Head title="Mandati" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Mandati professionali
                    </p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ client.company_name }}
                    </h2>
                </div>
                <Link :href="route('clients.profile.show', client.id)">
                    <SecondaryButton>Torna alla scheda</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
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

                <!-- Da fatturare -->
                <div
                    v-if="billing.items.length"
                    class="rounded-lg border border-emerald-200 bg-emerald-50 p-4"
                >
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-sm font-semibold text-emerald-900">
                            Da fatturare
                        </h3>
                        <span class="text-sm font-semibold text-emerald-900">
                            {{ billing.total_formatted }}
                        </span>
                    </div>
                    <ul class="mt-2 space-y-1 text-sm text-emerald-900">
                        <li v-for="item in billing.items" :key="item.id">
                            {{ item.description }} — {{ item.amount_formatted }}
                            <div v-if="item.explanation" class="text-xs text-emerald-800">
                                {{ item.explanation }}
                            </div>
                        </li>
                    </ul>
                    <p class="mt-2 text-xs text-emerald-800">{{ billing.note }}</p>
                </div>

                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-800">
                                Mandati
                            </h3>
                            <p class="mt-1 max-w-3xl text-sm text-gray-500">
                                Le condizioni economiche vengono
                                <strong>congelate</strong> sul mandato: ritoccare
                                un listino non cambia quanto deve un cliente che
                                ha già firmato.
                            </p>
                        </div>
                        <SecondaryButton
                            v-if="can.manage"
                            type="button"
                            @click="showForm = !showForm"
                        >
                            Nuovo mandato
                        </SecondaryButton>
                    </div>

                    <!-- Form -->
                    <form
                        v-if="showForm"
                        class="mt-4 space-y-3 rounded-md border border-gray-200 p-4"
                        @submit.prevent="submit"
                    >
                        <div class="grid gap-3 md:grid-cols-2">
                            <div>
                                <InputLabel for="scope" value="Tipo di mandato" />
                                <select
                                    id="scope"
                                    v-model="form.scope"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                >
                                    <option
                                        v-for="(label, value) in scopeOptions"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                                <p class="mt-1 text-xs text-gray-500">
                                    Il quadro si firma una volta e copre più
                                    bandi.
                                </p>
                            </div>
                            <div v-if="form.scope === 'single'">
                                <InputLabel for="program" value="Bando" />
                                <select
                                    id="program"
                                    v-model="form.grant_program_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                >
                                    <option value="">— scegli —</option>
                                    <option
                                        v-for="program in programs"
                                        :key="program.id"
                                        :value="program.id"
                                    >
                                        {{ program.name }}
                                    </option>
                                </select>
                                <p class="mt-1 text-xs text-gray-500">
                                    Obbligatorio: un mandato per singola misura
                                    senza bando non copre nessuna pratica.
                                </p>
                            </div>
                        </div>

                        <div class="grid gap-3 md:grid-cols-4">
                            <div>
                                <InputLabel for="setup_fee" value="Istruttoria (€)" />
                                <MoneyInput
                                    id="setup_fee"
                                    v-model="form.setup_fee"
                                    placeholder="dal listino"
                                    :error="form.errors.setup_fee"
                                />
                            </div>
                            <div>
                                <InputLabel
                                    for="success_fee_minimum"
                                    value="Minimo success fee (€)"
                                />
                                <MoneyInput
                                    id="success_fee_minimum"
                                    v-model="form.success_fee_minimum"
                                    placeholder="dal listino"
                                    :error="form.errors.success_fee_minimum"
                                />
                            </div>
                            <div>
                                <InputLabel for="valid_from" value="Dal" />
                                <TextInput
                                    id="valid_from"
                                    v-model="form.valid_from"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                />
                            </div>
                            <div>
                                <InputLabel for="valid_until" value="Fino al" />
                                <TextInput
                                    id="valid_until"
                                    v-model="form.valid_until"
                                    type="date"
                                    min="1900-01-01"
                                    max="9999-12-31"
                                    class="mt-1 block w-full"
                                />
                            </div>
                        </div>

                        <div class="grid gap-3 md:grid-cols-2">
                            <div>
                                <InputLabel
                                    for="reporting_included"
                                    value="Rendicontazione compresa?"
                                />
                                <select
                                    id="reporting_included"
                                    v-model="form.reporting_included"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                >
                                    <option value="">da decidere</option>
                                    <option value="si">sì, compresa</option>
                                    <option value="no">no, a parte</option>
                                </select>
                                <p class="mt-1 text-xs text-gray-500">
                                    «Da decidere» non è «no»: resta scritto che
                                    manca, e il mandato lo segnala.
                                </p>
                            </div>
                            <div v-if="form.reporting_included === 'no'">
                                <InputLabel for="reporting_fee" value="Importo rendicontazione (€)" />
                                <MoneyInput
                                    id="reporting_fee"
                                    v-model="form.reporting_fee"
                                    :error="form.errors.reporting_fee"
                                />
                            </div>
                        </div>

                        <div>
                            <InputLabel for="conditions_note" value="Condizioni particolari" />
                            <textarea
                                id="conditions_note"
                                v-model="form.conditions_note"
                                rows="2"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            ></textarea>
                        </div>

                        <div class="flex items-center gap-2">
                            <PrimaryButton :disabled="form.processing">
                                Crea bozza
                            </PrimaryButton>
                            <SecondaryButton type="button" @click="showForm = false">
                                Annulla
                            </SecondaryButton>
                        </div>
                    </form>

                    <!-- Elenco -->
                    <div v-if="mandates.length" class="mt-5 space-y-4">
                        <div
                            v-for="mandate in mandates"
                            :key="mandate.id"
                            class="rounded-md border border-gray-200 p-4"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-gray-900">
                                        {{ mandate.code }}
                                        <span class="ml-2 text-sm font-normal text-gray-500">
                                            {{ mandate.scope_label }}
                                            <template v-if="mandate.program_name">
                                                · {{ mandate.program_name }}
                                            </template>
                                        </span>
                                    </p>
                                    <p class="mt-1 text-sm" :class="statusClass(mandate)">
                                        {{ mandate.status_label }}
                                        <template v-if="mandate.signed_at">
                                            il {{ formatDate(mandate.signed_at) }}
                                        </template>
                                        <template v-if="mandate.status === 'signed' && !mandate.is_active">
                                            — fuori dal periodo di validità
                                        </template>
                                    </p>
                                    <p class="mt-1 text-xs text-gray-500">
                                        Valido dal {{ formatDate(mandate.valid_from) }}
                                        <template v-if="mandate.valid_until">
                                            al {{ formatDate(mandate.valid_until) }}
                                        </template>
                                    </p>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <a
                                        :href="route('clients.mandates.pdf', [client.id, mandate.id])"
                                    >
                                        <SecondaryButton type="button">PDF</SecondaryButton>
                                    </a>
                                    <SecondaryButton
                                        v-if="can.manage && mandate.status === 'draft'"
                                        type="button"
                                        @click="send(mandate)"
                                    >
                                        Segna inviato
                                    </SecondaryButton>
                                    <SecondaryButton
                                        v-if="can.manage && ['draft', 'sent'].includes(mandate.status)"
                                        type="button"
                                        @click="signingId = signingId === mandate.id ? null : mandate.id"
                                    >
                                        Firma
                                    </SecondaryButton>
                                </div>
                            </div>

                            <!-- Condizioni -->
                            <div class="mt-3 grid gap-2 text-sm md:grid-cols-3">
                                <div>
                                    <span class="text-gray-500">Istruttoria:</span>
                                    {{ mandate.economics.setup_fee_formatted }}
                                </div>
                                <div>
                                    <span class="text-gray-500">Success fee:</span>
                                    {{ mandate.economics.success.mode_label }}
                                </div>
                                <div>
                                    <span class="text-gray-500">Rendicontazione:</span>
                                    {{ mandate.economics.reporting.explanation }}
                                </div>
                            </div>

                            <p
                                v-if="mandate.applications.length"
                                class="mt-2 text-xs text-gray-500"
                            >
                                Pratiche collegate:
                                {{ mandate.applications.join(', ') }}
                            </p>

                            <!-- Firma -->
                            <form
                                v-if="signingId === mandate.id"
                                class="mt-3 grid gap-3 rounded-md bg-gray-50 p-3 md:grid-cols-3"
                                @submit.prevent="sign(mandate)"
                            >
                                <div>
                                    <InputLabel for="signed_at" value="Data di firma" />
                                    <TextInput
                                        id="signed_at"
                                        v-model="signForm.signed_at"
                                        type="date"
                                        min="1900-01-01"
                                        max="9999-12-31"
                                        class="mt-1 block w-full"
                                    />
                                    <p class="mt-1 text-xs text-gray-500">
                                        Vuoto = oggi. È la data da cui il mandato
                                        copre le pratiche.
                                    </p>
                                </div>
                                <div>
                                    <InputLabel for="signed_by_name" value="Firmato da" />
                                    <TextInput
                                        id="signed_by_name"
                                        v-model="signForm.signed_by_name"
                                        class="mt-1 block w-full"
                                    />
                                </div>
                                <div>
                                    <InputLabel for="signature_method" value="Modalità" />
                                    <select
                                        id="signature_method"
                                        v-model="signForm.signature_method"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option value="paper">Carta</option>
                                        <option value="digital">Firma digitale</option>
                                    </select>
                                </div>
                                <div class="md:col-span-3">
                                    <PrimaryButton :disabled="signForm.processing">
                                        Registra la firma
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>

                    <p v-else class="mt-5 text-sm text-gray-500">
                        Nessun mandato. Senza, non c'è un accordo scritto sulle
                        condizioni economiche.
                    </p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
