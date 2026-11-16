<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    applications: { type: Object, required: true },
    filters: { type: Object, required: true },
    statusOptions: { type: Object, required: true },
    clients: { type: Array, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const search = ref(props.filters.search || '');
const status = ref(props.filters.status || '');
const clientId = ref(props.filters.client_id || '');
const onlyOpen = ref(Boolean(props.filters.only_open));

const applyFilters = () => {
    router.get(
        route('grant-applications.index'),
        {
            search: search.value || undefined,
            status: status.value || undefined,
            client_id: clientId.value || undefined,
            only_open: onlyOpen.value ? 1 : undefined,
        },
        { preserveState: true, replace: true },
    );
};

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
                <Link
                    v-if="can.create"
                    :href="route('grant-applications.create')"
                >
                    <PrimaryButton>Nuova pratica</PrimaryButton>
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
                        <label
                            class="flex items-center gap-2 pb-2 text-sm text-gray-700"
                        >
                            <Checkbox v-model:checked="onlyOpen" />
                            Solo pratiche aperte
                        </label>
                        <PrimaryButton type="submit">Filtra</PrimaryButton>
                    </form>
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
