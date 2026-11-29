<script setup>
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    items: { type: Object, required: true },
    filters: { type: Object, required: true },
    categories: { type: Object, required: true },
    counts: { type: Object, required: true },
    lastRun: { type: Object, default: null },
    sources: { type: Array, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const search = ref(props.filters.search || '');
const category = ref(props.filters.category || '');
const showSources = ref(false);

const views = [
    ['coda', 'Da guardare'],
    ['promossi', 'Nel catalogo'],
    ['scartati', 'Scartati'],
    ['scaduti', 'Scaduti'],
];

const go = (extra = {}) => {
    router.get(
        route('radar.index'),
        {
            view: props.filters.view,
            category: category.value || undefined,
            search: search.value || undefined,
            ...extra,
        },
        { preserveState: true, replace: true },
    );
};

const failing = computed(() => props.sources.filter((s) => s.active && s.failures >= 3));

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '—');
const formatDateTime = (value) =>
    value ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '—';

const scoreClass = (score) => {
    if (score >= 6) return 'bg-emerald-50 text-emerald-700 ring-emerald-200';
    if (score >= 4) return 'bg-sky-50 text-sky-700 ring-sky-200';
    return 'bg-gray-100 text-gray-600 ring-gray-200';
};

const deadlineClass = (days) => {
    if (days === null) return 'text-gray-500';
    if (days < 0) return 'text-gray-400 line-through';
    if (days <= 14) return 'font-medium text-rose-700';
    if (days <= 30) return 'font-medium text-amber-700';
    return 'text-gray-700';
};

const noticeLabel = {
    aperto: 'Aperto',
    sospeso: 'Sospeso',
    chiuso: 'Chiuso',
    prorogato: 'Prorogato',
};

const noticeClass = (value) => {
    if (value === 'sospeso' || value === 'chiuso') return 'bg-rose-50 text-rose-700 ring-rose-200';
    if (value === 'prorogato') return 'bg-amber-50 text-amber-800 ring-amber-200';
    return 'bg-emerald-50 text-emerald-700 ring-emerald-200';
};
</script>

<template>
    <Head title="Radar bandi" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Radar bandi</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Gli avvisi trovati ogni mattina sulle fonti pubbliche. Non sono ancora
                        bandi del catalogo: si guardano, e si portano nel catalogo o si scartano.
                    </p>
                </div>
                <div class="text-right text-xs text-gray-500">
                    <template v-if="lastRun">
                        Ultimo giro: {{ formatDateTime(lastRun.started_at) }} —
                        {{ lastRun.new_items }} nuovi, {{ lastRun.updated_items }} aggiornati,
                        {{ lastRun.sources_ok }} fonti ok<span v-if="lastRun.sources_failed">,
                            <span class="text-amber-700">{{ lastRun.sources_failed }} in errore</span></span>
                    </template>
                    <template v-else>Il radar non ha ancora fatto un giro.</template>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200">
                    {{ flashSuccess }}
                </div>
                <div v-if="flashError" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200">
                    {{ flashError }}
                </div>

                <div v-if="failing.length" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
                    {{ failing.length === 1 ? 'Una fonte non risponde' : `${failing.length} fonti non rispondono` }}
                    da tre giri o più: probabilmente il sito è cambiato.
                    <button type="button" class="ml-1 font-medium underline" @click="showSources = true">Vedi le fonti</button>
                </div>

                <div class="grid gap-3 sm:grid-cols-3">
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <div class="text-xs uppercase tracking-wide text-gray-500">Da guardare</div>
                        <div class="mt-1 text-2xl font-semibold text-gray-900">{{ counts.coda }}</div>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <div class="text-xs uppercase tracking-wide text-gray-500">Nuovi o cambiati</div>
                        <div class="mt-1 text-2xl font-semibold text-gray-900">{{ counts.nuovi }}</div>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <div class="text-xs uppercase tracking-wide text-gray-500">Scadono entro 30 giorni</div>
                        <div class="mt-1 text-2xl font-semibold text-gray-900">{{ counts.in_scadenza }}</div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3 rounded-lg bg-white p-4 shadow-sm">
                    <nav class="flex gap-1">
                        <button
                            v-for="[key, label] in views"
                            :key="key"
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm"
                            :class="filters.view === key ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100'"
                            @click="go({ view: key, page: undefined })"
                        >
                            {{ label }}
                        </button>
                    </nav>
                    <select
                        v-model="category"
                        class="rounded-md border-gray-300 text-sm shadow-sm"
                        @change="go({ page: undefined })"
                    >
                        <option value="">Tutte le categorie</option>
                        <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <TextInput
                        v-model="search"
                        type="search"
                        class="w-64 text-sm"
                        placeholder="Cerca nel titolo o nella fonte"
                        @keyup.enter="go({ page: undefined })"
                    />
                    <button type="button" class="ml-auto text-sm text-gray-600 underline" @click="showSources = !showSources">
                        {{ showSources ? 'Nascondi le fonti' : `Fonti (${sources.filter((s) => s.active).length} attive)` }}
                    </button>
                </div>

                <div v-if="showSources" class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="px-4 py-2">Fonte</th>
                                <th class="px-4 py-2">Tipo</th>
                                <th class="px-4 py-2">Ultimo successo</th>
                                <th class="px-4 py-2">Esito</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="source in sources" :key="source.key" :class="source.active ? '' : 'text-gray-400'">
                                <td class="px-4 py-2">
                                    {{ source.name }}
                                    <span class="ml-1 text-xs text-gray-400">{{ source.level }}</span>
                                    <span v-if="!source.active" class="ml-1 text-xs">(spenta)</span>
                                </td>
                                <td class="px-4 py-2 text-xs">{{ source.type }}</td>
                                <td class="px-4 py-2 text-xs">{{ formatDateTime(source.last_success_at) }}</td>
                                <td class="px-4 py-2 text-xs" :class="source.failures >= 3 ? 'text-amber-700' : ''">
                                    <span v-if="source.failures">{{ source.failures }} errori di fila — </span>{{ source.message || '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div v-if="!items.data.length" class="px-4 py-10 text-center text-sm text-gray-500">
                        Nessun avviso in questa vista.
                    </div>
                    <ul v-else class="divide-y divide-gray-100">
                        <li v-for="item in items.data" :key="item.id" class="flex gap-4 px-4 py-3 hover:bg-gray-50">
                            <div class="w-12 shrink-0 pt-0.5">
                                <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-semibold ring-1" :class="scoreClass(item.score)">
                                    {{ item.score.toFixed(1) }}
                                </span>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <Link :href="route('radar.show', item.id)" class="font-medium text-gray-900 hover:underline">
                                        {{ item.title }}
                                    </Link>
                                    <span v-if="item.status === 'nuovo'" class="rounded bg-sky-600 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">nuovo</span>
                                    <span v-if="item.status === 'aggiornato'" class="rounded bg-amber-500 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">cambiato</span>
                                    <span
                                        v-if="item.notice_status"
                                        class="rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase ring-1"
                                        :class="noticeClass(item.notice_status)"
                                    >{{ noticeLabel[item.notice_status] }}</span>
                                </div>
                                <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
                                    <span>{{ item.source_name }}</span>
                                    <span>{{ item.category }}</span>
                                    <span v-if="item.themes.length">{{ item.themes.join(' · ') }}</span>
                                    <span v-if="item.has_sheet" class="text-emerald-700">scheda pronta</span>
                                    <Link
                                        v-if="item.grant_program_id"
                                        :href="route('grant-programs.show', item.grant_program_id)"
                                        class="text-emerald-700 underline"
                                    >nel catalogo: {{ item.grant_program_name }}</Link>
                                </div>
                            </div>
                            <div class="w-28 shrink-0 text-right text-xs">
                                <div class="text-gray-400">Scadenza</div>
                                <div :class="deadlineClass(item.days_to_deadline)">
                                    {{ formatDate(item.deadline_on) }}
                                </div>
                                <div v-if="item.days_to_deadline !== null && item.days_to_deadline >= 0" class="text-gray-400">
                                    fra {{ item.days_to_deadline }} giorni
                                </div>
                            </div>
                        </li>
                    </ul>
                </div>

                <div v-if="items.last_page > 1" class="flex justify-center gap-1">
                    <template v-for="link in items.links" :key="link.label">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            class="rounded px-3 py-1 text-sm"
                            :class="link.active ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100'"
                            preserve-scroll
                        ><span v-html="link.label" /></Link>
                    </template>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
