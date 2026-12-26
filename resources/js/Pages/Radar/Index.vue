<script setup>
import AreaFilter from '@/Components/AreaFilter.vue';
import FitCount from '@/Components/FitCount.vue';
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    items: { type: Object, required: true },
    filters: { type: Object, required: true },
    categories: { type: Object, required: true },
    stages: { type: Object, required: true },
    stageCounts: { type: Object, required: true },
    counts: { type: Object, required: true },
    areas: { type: Object, required: true },
    lastRun: { type: Object, default: null },
    runningSince: { type: String, default: null },
    sources: { type: Array, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const search = ref(props.filters.search || '');
const category = ref(props.filters.category || '');
const toCheck = ref(props.filters.deadline_to_check);
const showSources = ref(false);

// --- Il giro a mano -------------------------------------------------------
const startRun = () => {
    if (!confirm('Fare adesso il giro del radar su tutte le fonti? Dura qualche minuto.')) return;
    router.post(route('radar.run'), {}, { preserveScroll: true });
};

// Mentre un giro è in corso, la pagina si aggiorna da sola ogni 15 secondi:
// quando finisce, gli avvisi nuovi compaiono senza dover ricaricare.
let timer = null;
const poll = () => {
    clearInterval(timer);
    timer = props.runningSince
        ? setInterval(() => router.reload({ only: ['items', 'counts', 'areas', 'lastRun', 'runningSince', 'sources'] }), 15000)
        : null;
};
onMounted(poll);
watch(() => props.runningSince, poll);
onBeforeUnmount(() => clearInterval(timer));

// --- La selezione ---------------------------------------------------------
// Si sceglie solo nella coda: un avviso già nel catalogo o scartato non ha
// più una decisione da prendere.
const selectable = computed(
    () => props.filters.view === 'coda' && (props.can.promote || props.can.review),
);
const selected = ref([]);
watch(() => props.items.data, () => {
    selected.value = selected.value.filter((id) => props.items.data.some((i) => i.id === id));
});
const allSelected = computed(
    () => props.items.data.length > 0 && selected.value.length === props.items.data.length,
);
const toggleAll = () => {
    selected.value = allSelected.value ? [] : props.items.data.map((i) => i.id);
};
const discardReason = ref('');
const askDiscard = ref(false);

const bulk = (action) => {
    const n = selected.value.length;
    if (action === 'promote'
        && !confirm(`Mettere a catalogo ${n === 1 ? 'questo avviso' : `questi ${n} avvisi`}? Ognuno diventa una bozza da validare e spenta.`)) {
        return;
    }
    router.post(
        route('radar.bulk'),
        { action, ids: selected.value, reason: action === 'discard' ? discardReason.value : null },
        {
            preserveScroll: true,
            onSuccess: () => {
                selected.value = [];
                askDiscard.value = false;
                discardReason.value = '';
            },
        },
    );
};

const views = [
    ['coda', 'Da guardare'],
    ['riunione', 'Per la riunione'],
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
            deadline_to_check: toCheck.value ? 1 : undefined,
            stage: props.filters.stage || undefined,
            scope: props.filters.scope || undefined,
            region: props.filters.region || undefined,
            ...extra,
        },
        { preserveState: true, replace: true },
    );
};

// In riunione si cambia posto a un avviso senza aprirlo.
const move = (item, stage) =>
    router.post(route('radar.follow', item.id), { stage, note: item.follow?.note }, { preserveScroll: true });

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
                        bandi del catalogo: si guardano, e si mettono a catalogo o si scartano.
                    </p>
                </div>
                <div class="flex flex-col items-end gap-2 text-right text-xs text-gray-500">
                    <PrimaryButton v-if="can.promote && !runningSince" @click="startRun">
                        Fai il giro adesso
                    </PrimaryButton>
                    <span
                        v-if="runningSince"
                        class="inline-flex items-center gap-2 rounded-md bg-growth-50 px-3 py-2 text-sm font-medium text-growth-800 ring-1 ring-growth-200"
                    >
                        <span class="h-2 w-2 animate-pulse rounded-full bg-growth-600" />
                        Giro in corso dalle {{ formatDateTime(runningSince).split(', ').pop() }}
                    </span>
                    <div>
                    <template v-if="lastRun">
                        Ultimo giro: {{ formatDateTime(lastRun.started_at) }} —
                        {{ lastRun.new_items }} nuovi, {{ lastRun.updated_items }} aggiornati,
                        {{ lastRun.sources_ok }} fonti ok<span v-if="lastRun.sources_failed">,
                            <span class="text-amber-700">{{ lastRun.sources_failed }} in errore</span></span>
                    </template>
                    <template v-else>Il radar non ha ancora fatto un giro.</template>
                    </div>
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
                    <nav class="flex flex-wrap gap-1">
                        <button
                            v-for="[key, label] in views"
                            :key="key"
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm"
                            :class="filters.view === key ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100'"
                            @click="go({ view: key, stage: undefined, page: undefined })"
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
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input
                            v-model="toCheck"
                            type="checkbox"
                            class="rounded border-gray-300 text-growth-700"
                            @change="go({ page: undefined })"
                        />
                        Scadenza da verificare ({{ counts.da_verificare }})
                    </label>
                    <button type="button" class="ml-auto text-sm text-gray-600 underline" @click="showSources = !showSources">
                        {{ showSources ? 'Nascondi le fonti' : `Fonti (${sources.filter((s) => s.active).length} attive)` }}
                    </button>
                    <AreaFilter
                        class="w-full border-t border-gray-100 pt-3"
                        :areas="areas"
                        :scope="filters.scope"
                        :region="filters.region"
                        @change="(area) => go({ scope: area.scope || undefined, region: area.region || undefined, page: undefined })"
                    />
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

                <nav v-if="filters.view === 'riunione'" class="flex flex-wrap gap-2" aria-label="Scelte della riunione">
                    <button
                        v-for="[key, label] in [['', 'Tutti quelli seguiti'], ...Object.entries(stages)]"
                        :key="key"
                        type="button"
                        class="rounded-md px-3 py-1.5 text-sm ring-1 ring-gray-300"
                        :class="filters.stage === key ? 'bg-gray-900 text-white' : 'bg-white text-gray-700'"
                        :aria-pressed="filters.stage === key"
                        @click="go({ stage: key || undefined, page: undefined })"
                    >{{ label }}<template v-if="key"> ({{ stageCounts[key] || 0 }})</template></button>
                </nav>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <!-- La barra delle scelte: compare nella coda, per chi decide. -->
                    <div
                        v-if="selectable && items.data.length"
                        class="flex flex-wrap items-center gap-3 border-b border-gray-200 bg-gray-50 px-4 py-2 text-sm"
                    >
                        <label class="flex items-center gap-2 text-gray-700">
                            <input type="checkbox" class="rounded border-gray-300 text-growth-700" :checked="allSelected" @change="toggleAll">
                            Seleziona tutti
                        </label>
                        <span class="text-gray-500">{{ selected.length }} selezionati</span>
                        <template v-if="selected.length">
                            <PrimaryButton v-if="can.promote" @click="bulk('promote')">
                                Metti a catalogo i selezionati
                            </PrimaryButton>
                            <DangerButton v-if="can.review && !askDiscard" @click="askDiscard = true">
                                Scarta i selezionati
                            </DangerButton>
                            <form v-if="askDiscard" class="flex flex-1 flex-wrap items-center gap-2" @submit.prevent="bulk('discard')">
                                <input
                                    v-model="discardReason"
                                    type="text"
                                    maxlength="1000"
                                    class="min-w-[16rem] flex-1 rounded-md border-gray-300 text-sm shadow-sm"
                                    required
                                    aria-label="Perché li scarti"
                                    placeholder="Perché: vale per tutti i selezionati"
                                >
                                <DangerButton>Conferma lo scarto</DangerButton>
                                <button type="button" class="text-gray-600 underline" @click="askDiscard = false">Annulla</button>
                            </form>
                        </template>
                    </div>

                    <div v-if="!items.data.length" class="px-4 py-10 text-center text-sm text-gray-500">
                        <template v-if="filters.view === 'coda' && !lastRun && !runningSince">
                            Il radar non ha ancora fatto un giro.
                            <template v-if="can.promote">Premi «Fai il giro adesso» in alto per cercare gli avvisi sulle fonti.</template>
                            <template v-else>Il primo giro automatico è alle 06:40 (ora italiana).</template>
                        </template>
                        <template v-else-if="runningSince">Giro in corso: gli avvisi compaiono qui quando ha finito.</template>
                        <template v-else-if="filters.view === 'riunione'">Nessun avviso qui. Apri un avviso e premi «Segui» per portarlo in riunione.</template>
                        <template v-else-if="filters.scope || filters.region">Nessun avviso con questi filtri: premi «Tutti» o cambia regione.</template>
                        <template v-else>Nessun avviso in questa vista.</template>
                    </div>
                    <ul v-else class="divide-y divide-gray-100">
                        <li
                            v-for="item in items.data"
                            :key="item.id"
                            class="flex gap-4 px-4 py-3 hover:bg-gray-50"
                            :class="selected.includes(item.id) ? 'bg-growth-50' : ''"
                        >
                            <div v-if="selectable" class="shrink-0 pt-1">
                                <input
                                    v-model="selected"
                                    type="checkbox"
                                    :value="item.id"
                                    class="rounded border-gray-300 text-growth-700"
                                    :aria-label="`Seleziona ${item.title}`"
                                >
                            </div>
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
                                    <span class="font-medium text-gray-700">{{ item.area }}</span>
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
                                <div v-if="filters.view === 'riunione'" class="mt-2 space-y-1 text-sm">
                                    <p><FitCount :fit="item.fit" :href="route('radar.fit', item.id)" /></p>
                                    <p class="text-gray-700">Dotazione: {{ item.budget || 'non indicata' }}</p>
                                    <p class="text-gray-700">
                                        <strong>{{ item.follow.label }}</strong><template v-if="item.follow.by">, {{ item.follow.by }} il {{ formatDate(item.follow.at) }}</template>.
                                        <template v-if="item.follow.note">{{ item.follow.stage === 'scartato' ? 'Motivo: ' : '' }}{{ item.follow.note }}</template>
                                        <template v-else-if="item.follow.stage === 'scartato'">Motivo non scritto.</template>
                                    </p>
                                    <label v-if="can.review && item.follow.stage !== 'scartato'" class="flex items-center gap-2 text-gray-700">
                                        Sposta in
                                        <select
                                            :value="item.follow.stage"
                                            class="rounded-md border-gray-300 py-1 text-sm shadow-sm"
                                            :aria-label="`Sposta ${item.title}`"
                                            @change="move(item, $event.target.value)"
                                        >
                                            <option v-for="[key, label] in Object.entries(stages).filter(([key]) => key !== 'scartato')" :key="key" :value="key">{{ label }}</option>
                                        </select>
                                    </label>
                                </div>
                            </div>
                            <div class="w-28 shrink-0 text-right text-xs">
                                <div class="text-gray-600">Scadenza</div>
                                <div v-if="item.needs_deadline_check" class="font-semibold text-amber-800">Da verificare, non trovata</div>
                                <div v-else :class="deadlineClass(item.days_to_deadline)">
                                    {{ item.deadline_on || !item.until_exhausted ? formatDate(item.deadline_on) : '' }}
                                </div>
                                <div v-if="item.until_exhausted" class="text-gray-600">fino a esaurimento</div>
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
