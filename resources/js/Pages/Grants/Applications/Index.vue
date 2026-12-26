<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    applications: { type: Object, required: true },
    filters: { type: Object, required: true },
    statusOptions: { type: Object, required: true },
    clients: { type: Array, required: true },
    programs: { type: Array, default: () => [] },
    owners: { type: Array, default: () => [] },
    hasPreset: { type: Boolean, default: false },
    /** Pratiche già avviate ancora da completare con i loro documenti. */
    toComplete: { type: Number, default: 0 },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const search = ref(props.filters.search || '');
const status = ref(props.filters.status || '');
const clientId = ref(props.filters.client_id || '');
const programId = ref(props.filters.program_id || '');
const ownerId = ref(props.filters.owner_id || '');
const dueWithin = ref(props.filters.due_within || '');
const onlyOpen = ref(Boolean(props.filters.only_open));

// I filtri correnti, in un posto solo: li usano sia «Filtra» sia il
// salvataggio del preset, e tenerne due copie significherebbe salvare un
// preset diverso da quello che si sta guardando.
const currentFilters = () => ({
    search: search.value || undefined,
    status: status.value || undefined,
    client_id: clientId.value || undefined,
    program_id: programId.value || undefined,
    owner_id: ownerId.value || undefined,
    due_within: dueWithin.value || undefined,
    only_open: onlyOpen.value ? 1 : undefined,
});

const applyFilters = () => {
    router.get(route('grant-applications.index'), currentFilters(), {
        preserveState: true,
        replace: true,
    });
};

const savePreset = () =>
    router.post(route('grant-applications.preset.save'), currentFilters(), {
        preserveScroll: true,
    });

const applyPreset = () => router.get(route('grant-applications.preset.apply'));

const forgetPreset = () =>
    router.delete(route('grant-applications.preset.forget'), { preserveScroll: true });

const resetFilters = () => {
    search.value = '';
    status.value = '';
    clientId.value = '';
    programId.value = '';
    ownerId.value = '';
    dueWithin.value = '';
    onlyOpen.value = false;
    applyFilters();
};

const hasActiveFilters = computed(() =>
    Object.values(currentFilters()).some((value) => value !== undefined)
);

const formatAmount = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
              maximumFractionDigits: 0,
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

// Una pratica ferma da troppo tempo nello stesso stato è una pratica
// dimenticata: la soglia qui è solo visiva, quella che genera avvisi sta in
// config/finanza.php.
const stale = (days) => days >= 45;
</script>

<template>
    <Head title="Pratiche" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Pratiche di finanza agevolata
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Un'azienda può averne più di una aperta insieme.
                    </p>
                </div>
                <div v-if="can.create" class="flex flex-wrap items-center gap-3">
                    <Link
                        :href="route('grant-applications.to-link')"
                        class="text-sm font-medium text-emerald-700 underline"
                    >
                        Pratiche da collegare a un bando
                    </Link>
                    <Link v-if="toComplete" :href="route('grant-applications.imports.overview')">
                        <SecondaryButton>Continua il caricamento ({{ toComplete }})</SecondaryButton>
                    </Link>
                    <Link :href="route('grant-applications.imports.register')">
                        <SecondaryButton>Registra pratiche già avviate</SecondaryButton>
                    </Link>
                    <Link :href="route('grant-applications.create')">
                        <PrimaryButton>Nuova pratica</PrimaryButton>
                    </Link>
                </div>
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

                <div class="rounded-lg bg-white p-4 shadow-sm">
                    <form
                        class="flex flex-wrap items-end gap-3"
                        @submit.prevent="applyFilters"
                    >
                        <div class="min-w-[200px] flex-1">
                            <label
                                for="search"
                                class="block text-sm font-medium text-gray-700"
                                >Cerca</label
                            >
                            <TextInput
                                id="search"
                                v-model="search"
                                class="mt-1 block w-full"
                                placeholder="Codice, CUP, protocollo"
                            />
                        </div>
                        <div>
                            <label
                                for="client_id"
                                class="block text-sm font-medium text-gray-700"
                                >Azienda</label
                            >
                            <select
                                id="client_id"
                                v-model="clientId"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Tutte</option>
                                <option
                                    v-for="client in clients"
                                    :key="client.id"
                                    :value="client.id"
                                >
                                    {{ client.company_name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <label
                                for="status"
                                class="block text-sm font-medium text-gray-700"
                                >Stato</label
                            >
                            <select
                                id="status"
                                v-model="status"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Tutti</option>
                                <option
                                    v-for="(label, value) in statusOptions"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <label
                                for="program_id"
                                class="block text-sm font-medium text-gray-700"
                                >Bando</label
                            >
                            <select
                                id="program_id"
                                v-model="programId"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Tutti</option>
                                <option
                                    v-for="program in programs"
                                    :key="program.id"
                                    :value="program.id"
                                >
                                    {{ program.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <label
                                for="owner_id"
                                class="block text-sm font-medium text-gray-700"
                                >Responsabile</label
                            >
                            <select
                                id="owner_id"
                                v-model="ownerId"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Tutti</option>
                                <!--
                                    «Senza responsabile» e' la domanda piu'
                                    utile delle due: a chi assegno queste?
                                -->
                                <option value="nessuno">Senza responsabile</option>
                                <option
                                    v-for="owner in owners"
                                    :key="owner.id"
                                    :value="owner.id"
                                >
                                    {{ owner.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <label
                                for="due_within"
                                class="block text-sm font-medium text-gray-700"
                                >Scadenza entro</label
                            >
                            <select
                                id="due_within"
                                v-model="dueWithin"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"
                            >
                                <option value="">Qualsiasi</option>
                                <option value="15">15 giorni</option>
                                <option value="30">30 giorni</option>
                                <option value="60">60 giorni</option>
                                <option value="90">90 giorni</option>
                            </select>
                        </div>
                        <label
                            class="flex items-center gap-2 pb-2 text-sm text-gray-700"
                        >
                            <Checkbox v-model:checked="onlyOpen" />
                            Solo pratiche aperte
                        </label>
                        <PrimaryButton type="submit">Filtra</PrimaryButton>
                    </form>

                    <!--
                        Preset dei filtri.

                        Stesso meccanismo della dashboard del Metodo 4A, su una
                        colonna propria: «le pratiche di cui sono responsabile,
                        aperte, con scadenza entro 30 giorni» e' una
                        combinazione che si rifa' ogni mattina.
                    -->
                    <div
                        class="mt-3 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-3 text-sm"
                    >
                        <button
                            type="button"
                            class="text-indigo-600 hover:underline disabled:text-gray-400 disabled:no-underline"
                            :disabled="!hasActiveFilters"
                            @click="savePreset"
                        >
                            Salva questi filtri
                        </button>

                        <button
                            v-if="hasPreset"
                            type="button"
                            class="text-indigo-600 hover:underline"
                            @click="applyPreset"
                        >
                            Applica i miei filtri
                        </button>

                        <button
                            v-if="hasPreset"
                            type="button"
                            class="text-gray-500 hover:underline"
                            @click="forgetPreset"
                        >
                            Dimentica
                        </button>

                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            class="ml-auto text-gray-500 hover:underline"
                            @click="resetFilters"
                        >
                            Azzera i filtri
                        </button>
                    </div>
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Pratica
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Azienda
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Bando
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Stato
                                    </th>
                                    <th
                                        class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Importi
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="application in applications.data"
                                    :key="application.id"
                                    class="hover:bg-gray-50"
                                >
                                    <td class="px-4 py-3">
                                        <Link
                                            :href="
                                                route(
                                                    'grant-applications.show',
                                                    application.id,
                                                )
                                            "
                                            class="font-medium text-indigo-600 hover:underline"
                                        >
                                            {{
                                                application.code ||
                                                `Pratica #${application.id}`
                                            }}
                                        </Link>
                                        <p
                                            v-if="application.owner_name"
                                            class="text-xs text-gray-500"
                                        >
                                            Resp. {{ application.owner_name }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-sm text-gray-700">
                                        {{ application.client_name || '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-sm text-gray-700">
                                        {{ application.program_name || '—' }}
                                        <p
                                            v-if="application.funding_entity"
                                            class="text-xs text-gray-500"
                                        >
                                            {{ application.funding_entity }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-sm">
                                        <span
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                            :class="application.status_classes"
                                        >
                                            {{ application.status_label }}
                                        </span>
                                        <p
                                            class="mt-1 text-xs"
                                            :class="
                                                stale(
                                                    application.days_in_status,
                                                )
                                                    ? 'font-medium text-amber-700'
                                                    : 'text-gray-500'
                                            "
                                        >
                                            da
                                            {{ application.days_in_status }}
                                            giorni
                                        </p>
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right text-sm text-gray-700"
                                    >
                                        <p>
                                            Investimento
                                            {{
                                                formatAmount(
                                                    application.planned_investment_amount,
                                                )
                                            }}
                                        </p>
                                        <p class="text-xs text-gray-500">
                                            Concesso
                                            {{
                                                formatAmount(
                                                    application.granted_aid_amount,
                                                )
                                            }}
                                        </p>
                                        <p
                                            v-if="
                                                application.final_reporting_due_date
                                            "
                                            class="mt-1 text-xs text-gray-500"
                                        >
                                            Rendiconto entro
                                            {{
                                                formatDate(
                                                    application.final_reporting_due_date,
                                                )
                                            }}
                                        </p>
                                    </td>
                                </tr>
                                <tr v-if="applications.data.length === 0">
                                    <td
                                        colspan="5"
                                        class="px-4 py-10 text-center text-sm text-gray-500"
                                    >
                                        Nessuna pratica trovata.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-if="applications.links && applications.links.length > 3"
                    class="flex flex-wrap gap-1"
                >
                    <Link
                        v-for="link in applications.links"
                        :key="link.label"
                        :href="link.url || '#'"
                        class="rounded-md px-3 py-1 text-sm"
                        :class="
                            link.active
                                ? 'bg-indigo-600 text-white'
                                : 'bg-white text-gray-700 ring-1 ring-gray-200'
                        "
                        v-html="link.label"
                    />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
