<script setup>
import AreaFilter from '@/Components/AreaFilter.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    programs: { type: Object, required: true },
    filters: { type: Object, required: true },
    statusOptions: { type: Object, required: true },
    areas: { type: Object, required: true },
    deadlineToCheckCount: { type: Number, default: 0 },
    toValidateCount: { type: Number, default: 0 },
    phasesToConvert: { type: Boolean, default: false },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const search = ref(props.filters.search || '');
const status = ref(props.filters.status || '');
const toCheck = ref(props.filters.deadline_to_check);
const toValidate = ref(props.filters.to_validate);

const applyFilters = (area = {}) => {
    const { scope, region } = { ...props.filters, ...area };
    router.get(
        route('grant-programs.index'),
        {
            search: search.value || undefined,
            status: status.value || undefined,
            deadline_to_check: toCheck.value ? 1 : undefined,
            to_validate: toValidate.value ? 1 : undefined,
            scope: scope || undefined,
            region: region || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const statusClasses = (value) => {
    if (value === 'suspended') return 'bg-rose-50 text-rose-700 ring-rose-200';
    if (value === 'to_verify') return 'bg-amber-50 text-amber-800 ring-amber-200';
    if (value === 'open') return 'bg-emerald-50 text-emerald-700 ring-emerald-200';
    if (value === 'upcoming') return 'bg-sky-50 text-sky-700 ring-sky-200';
    return 'bg-gray-100 text-gray-600 ring-gray-200';
};

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';
</script>

<template>
    <Head title="Catalogo bandi" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Catalogo bandi
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Capitoli di spesa, intensità e regole di ogni misura.
                        Tutto ciò che la piattaforma verifica sulle pratiche
                        viene da qui.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Link :href="route('grant-programs.compare')"><SecondaryButton>Confronta bandi</SecondaryButton></Link>
                    <Link v-if="can.create" :href="route('grant-programs.create')"><PrimaryButton>Nuovo bando</PrimaryButton></Link>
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

                <p v-if="phasesToConvert" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
                    I documenti dei bandi ora si dividono per fase. Quelli già scritti vanno convertiti una volta:
                    <Link :href="route('grant-programs.phases.preview')" class="font-medium underline">guarda l'anteprima</Link>.
                </p>

                <div class="rounded-lg bg-white p-4 shadow-sm">
                    <form
                        class="flex flex-wrap items-end gap-3"
                        @submit.prevent="applyFilters()"
                    >
                        <div class="min-w-[220px] flex-1">
                            <label
                                for="search"
                                class="block text-sm font-medium text-gray-700"
                                >Cerca</label
                            >
                            <TextInput
                                id="search"
                                v-model="search"
                                class="mt-1 block w-full"
                                placeholder="Nome, edizione, codice, ente, misura"
                            />
                        </div>
                        <div>
                            <label
                                for="status"
                                class="block text-sm font-medium text-gray-700"
                                >Sportello</label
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
                        <label class="flex items-center gap-2 pb-2 text-sm text-gray-700">
                            <input
                                v-model="toCheck"
                                type="checkbox"
                                class="rounded border-gray-300 text-growth-700"
                                @change="applyFilters()"
                            />
                            Scadenza da verificare ({{ deadlineToCheckCount }})
                        </label>
                        <label class="flex items-center gap-2 pb-2 text-sm text-gray-700">
                            <input
                                v-model="toValidate"
                                type="checkbox"
                                class="rounded border-gray-300 text-growth-700"
                                @change="applyFilters()"
                            />
                            Bandi da validare ({{ toValidateCount }})
                        </label>
                        <PrimaryButton type="submit">Filtra</PrimaryButton>
                    </form>
                    <AreaFilter class="mt-4 border-t border-gray-100 pt-3" :areas="areas" :scope="filters.scope" :region="filters.region" @change="applyFilters" />
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Bando
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Ente
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Sportello
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Configurazione
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
                                    >
                                        Stato dati
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="program in programs.data"
                                    :key="program.id"
                                    class="hover:bg-gray-50"
                                >
                                    <td class="px-4 py-3">
                                        <Link
                                            :href="
                                                route(
                                                    'grant-programs.show',
                                                    program.id,
                                                )
                                            "
                                            class="font-medium text-indigo-600 hover:underline"
                                        >
                                            {{ program.name }}
                                        </Link>
                                        <p
                                            v-if="program.measure || program.edition"
                                            class="text-xs text-gray-500"
                                        >
                                            {{ [program.measure, program.edition].filter(Boolean).join(' · ') }}
                                        </p>
                                        <p
                                            v-if="!program.is_active"
                                            class="mt-1 text-xs font-medium text-gray-500"
                                        >
                                            Disattivato
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-sm text-gray-700">
                                        {{ program.funding_entity || '—' }}
                                        <p class="text-xs font-medium text-gray-600">{{ program.area }}</p>
                                        <p
                                            v-if="program.territory"
                                            class="text-xs text-gray-500"
                                        >
                                            {{ program.territory }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-sm">
                                        <span
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                                            :class="
                                                statusClasses(program.status)
                                            "
                                        >
                                            {{ program.status_label }}
                                        </span>
                                        <p v-if="program.window_opens_at" class="mt-1 text-xs text-gray-500">
                                            Apre il {{ formatDate(program.window_opens_at) }}
                                        </p>
                                        <p
                                            class="mt-1 text-xs"
                                            :class="program.needs_deadline_check ? 'font-semibold text-amber-800' : 'text-gray-500'"
                                        >
                                            Scadenza: {{ program.deadline_text }}
                                        </p>
                                        <p v-if="program.sources_conflict" class="mt-1 text-xs font-semibold text-amber-800">
                                            Fonti discordanti
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-600">
                                        <p>
                                            {{
                                                program.expense_categories_count
                                            }}
                                            capitoli ·
                                            {{ program.rules_count }} regole
                                        </p>
                                        <p>
                                            {{
                                                program.document_requirements_count
                                            }}
                                            documenti richiesti
                                        </p>
                                        <p
                                            v-if="program.projects_count > 0"
                                            class="mt-1 text-gray-500"
                                        >
                                            {{ program.projects_count }}
                                            commesse collegate
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-sm">
                                        <span
                                            v-if="
                                                program.validation_state ===
                                                'validata'
                                            "
                                            class="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200"
                                        >
                                            Validato
                                        </span>
                                        <span
                                            v-else
                                            class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                                        >
                                            {{ program.validation_label }}
                                        </span>
                                    </td>
                                </tr>
                                <tr v-if="programs.data.length === 0">
                                    <td
                                        colspan="5"
                                        class="px-4 py-10 text-center text-sm text-gray-500"
                                    >
                                        <template v-if="filters.to_validate">Nessun bando da validare.</template>
                                        <template v-else>Nessun bando in catalogo. Arrivano dal
                                        <Link :href="route('radar.index')" class="font-semibold text-growth-700 underline">radar</Link>,
                                        che li cerca ogni mattina sulle fonti pubbliche,
                                        <template v-if="can.create">
                                            oppure si inseriscono a mano con
                                            <Link :href="route('grant-programs.create')" class="font-semibold text-growth-700 underline">Nuovo bando</Link>.
                                        </template>
                                        Un bando nuovo nasce spento: si attiva quando è stato letto sull'Avviso.</template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-if="programs.links && programs.links.length > 3"
                    class="flex flex-wrap gap-1"
                >
                    <Link
                        v-for="link in programs.links"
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
