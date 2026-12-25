<script setup>
import DuplicatePrograms from '@/Components/DuplicatePrograms.vue';
import FitCount from '@/Components/FitCount.vue';
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    item: { type: Object, required: true },
    stages: { type: Object, required: true },
    fit: { type: Object, default: null },
    draft: { type: Object, default: null },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const promoteForm = useForm({ confirm_duplicate: false });
const duplicates = computed(() => page.props.flash?.duplicates ?? []);
const discardForm = useForm({ reason: '' });
const actionForm = useForm({});

// «Segui» è solo un segno: niente bando, cartelle o file.
const following = ref(false);
const followStages = Object.entries(props.stages).filter(([key]) => key !== 'scartato');
const followForm = useForm({ stage: props.item.follow?.stage ?? 'interessante', note: props.item.follow?.note ?? '' });
const follow = () => followForm.post(route('radar.follow', props.item.id), { preserveScroll: true, onSuccess: () => { following.value = false; } });
const unfollow = () => actionForm.delete(route('radar.unfollow', props.item.id), { preserveScroll: true });
const askDiscard = ref(false);

const promote = () => {
    if (!confirm('Creare la bozza nel catalogo? Nasce da validare e spenta: non arriva ai clienti finché non la attivi.')) return;
    promoteForm.post(route('radar.promote', props.item.id));
};
const promoteAnyway = () => {
    promoteForm.confirm_duplicate = true;
    promoteForm.post(route('radar.promote', props.item.id));
};
const discard = () => discardForm.post(route('radar.discard', props.item.id));
const restore = () => actionForm.post(route('radar.restore', props.item.id), { preserveScroll: true });
const enrich = () => actionForm.post(route('radar.enrich', props.item.id), { preserveScroll: true });

const sheet = computed(() => (props.item.sheet && !props.item.sheet.errore ? props.item.sheet : null));
const isOpen = computed(() => ['nuovo', 'aggiornato', 'visto'].includes(props.item.status));

const sheetFields = [
    ['ente_erogatore', 'Ente erogatore'],
    ['oggetto', 'Oggetto'],
    ['beneficiari', 'Beneficiari'],
    ['dimensione_impresa', 'Dimensione impresa'],
    ['settori_ammessi', 'Settori ammessi'],
    ['territorio', 'Territorio'],
    ['dotazione_finanziaria', 'Dotazione'],
    ['contributo_min', 'Contributo minimo'],
    ['contributo_max', 'Contributo massimo'],
    ['intensita_aiuto', 'Intensità di aiuto'],
    ['forma_agevolazione', 'Forma di agevolazione'],
    ['regime_aiuto', 'Regime di aiuto'],
    ['apertura', 'Apertura'],
    ['scadenza', 'Scadenza'],
    ['modalita', 'Modalità'],
    ['piattaforma_presentazione', 'Piattaforma'],
    ['cumulabilita', 'Cumulabilità'],
    ['note_operative', 'Note operative'],
];
const sheetLists = [
    ['spese_ammissibili', 'Spese ammissibili'],
    ['spese_escluse', 'Spese escluse'],
    ['documenti_richiesti', 'Documenti richiesti'],
];

const statusLabel = {
    nuovo: 'Nuovo',
    aggiornato: 'Cambiato dopo l\'ultima lettura',
    visto: 'Visto',
    scartato: 'Scartato',
    promosso: 'Nel catalogo',
    scaduto: 'Scaduto',
};

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '—');
const formatDateTime = (value) =>
    value ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '—';
</script>

<template>
    <Head :title="item.title" />

    <AuthenticatedLayout>
        <template #header>
            <div class="space-y-1">
                <Link :href="route('radar.index')" class="text-sm text-gray-500 hover:underline">← Radar bandi</Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ item.title }}</h2>
                <p class="text-sm text-gray-500">
                    {{ item.source_name }} · {{ item.category }} · punteggio {{ item.score.toFixed(1) }}/10 ·
                    {{ statusLabel[item.status] || item.status }}
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200">
                    {{ flashSuccess }}
                </div>
                <div v-if="flashError" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200">
                    {{ flashError }}
                </div>

                <div
                    v-if="item.needs_deadline_check"
                    class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300"
                    role="status"
                >
                    <strong>Scadenza da verificare.</strong> La pagina non indica una data: cercala sull'Avviso ufficiale.
                    Quando porti il bando nel catalogo puoi scriverla con la fonte.
                </div>
                <div
                    v-if="item.notice_status === 'sospeso' || item.notice_status === 'chiuso'"
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    La pagina dice che l'avviso è <strong>{{ item.notice_status }}</strong>. Verificalo prima di preparare una pratica.
                </div>

                <div class="rounded-lg bg-white p-5 shadow-sm">
                    <dl class="grid gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Scadenza</dt>
                            <dd class="mt-1 font-medium text-gray-900">
                                <span v-if="item.needs_deadline_check" class="text-amber-800">Da verificare, non trovata</span>
                                <template v-else-if="item.until_exhausted">
                                    Fino a esaurimento delle risorse<template v-if="item.deadline_on">, al massimo il {{ formatDate(item.deadline_on) }}</template>
                                </template>
                                <template v-else>{{ formatDate(item.deadline_on) }}</template>
                                <span v-if="item.days_to_deadline !== null && item.days_to_deadline >= 0" class="font-normal text-gray-500">
                                    (fra {{ item.days_to_deadline }} giorni)
                                </span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Pubblicato</dt>
                            <dd class="mt-1 text-gray-900">{{ formatDate(item.published_on) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Visto la prima volta</dt>
                            <dd class="mt-1 text-gray-900">{{ formatDateTime(item.first_seen_at) }}</dd>
                        </div>
                        <div class="sm:col-span-3">
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Temi</dt>
                            <dd class="mt-1 text-gray-900">{{ item.themes.join(' · ') || '—' }}</dd>
                        </div>
                        <div class="sm:col-span-3">
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Pagina dell'avviso</dt>
                            <dd class="mt-1 break-all">
                                <a :href="item.url" target="_blank" rel="noopener noreferrer" class="text-sky-700 underline">{{ item.url }}</a>
                            </dd>
                        </div>
                    </dl>
                    <p v-if="item.summary" class="mt-4 whitespace-pre-line text-sm text-gray-700">{{ item.summary }}</p>
                </div>

                <DuplicatePrograms v-if="duplicates.length && isOpen" :duplicates="duplicates" @confirm="promoteAnyway" />

                <div class="rounded-lg bg-white p-5 text-sm shadow-sm">
                    <h3 class="text-base font-semibold text-gray-900">Quali aziende potrebbero partecipare</h3>
                    <p class="mt-1"><FitCount :fit="fit" :href="route('radar.fit', item.id)" /></p>
                    <p class="mt-1 text-gray-700">
                        Dotazione: {{ item.budget || 'non indicata' }}.
                        <template v-if="fit">Anteprima dai dati della pagina, ancora da controllare sull'Avviso.</template>
                    </p>
                </div>

                <!-- Azioni -->
                <div v-if="can.review || can.promote" class="flex flex-wrap items-center gap-3 rounded-lg bg-white p-4 shadow-sm">
                    <template v-if="item.status === 'promosso'">
                        <span class="text-sm text-gray-700">Già nel catalogo:</span>
                        <Link :href="route('grant-programs.show', item.grant_program_id)" class="text-sm font-medium text-emerald-700 underline">
                            {{ item.grant_program_name }}
                        </Link>
                    </template>
                    <template v-else-if="isOpen">
                        <PrimaryButton v-if="can.promote" :disabled="promoteForm.processing" @click="promote">
                            Metti a catalogo
                        </PrimaryButton>
                        <SecondaryButton v-if="can.review && !sheet" :disabled="actionForm.processing" @click="enrich">
                            Chiedi la scheda al modello
                        </SecondaryButton>
                        <SecondaryButton v-if="can.review && !following" type="button" @click="following = true">
                            {{ item.follow ? 'Cambia' : 'Segui' }}
                        </SecondaryButton>
                        <DangerButton v-if="can.review && !askDiscard" @click="askDiscard = true">Scarta</DangerButton>
                    </template>
                    <SecondaryButton v-else-if="item.status === 'scartato' && can.review" :disabled="actionForm.processing" @click="restore">
                        Rimetti in coda
                    </SecondaryButton>

                    <p v-if="item.status === 'scartato' && item.discard_reason" class="w-full text-sm text-gray-600">
                        Scartato da {{ item.reviewer || '—' }} il {{ formatDateTime(item.reviewed_at) }}: {{ item.discard_reason }}
                    </p>

                    <p v-if="isOpen && item.follow && !following" class="w-full text-sm text-gray-700">
                        Lo segui: <strong>{{ item.follow.label }}</strong><template v-if="item.follow.note">. {{ item.follow.note }}</template>
                        <button v-if="can.review" type="button" class="ml-2 underline" :disabled="actionForm.processing" @click="unfollow">Non seguire più</button>
                    </p>

                    <form v-if="following" class="flex w-full flex-wrap items-end gap-3" @submit.prevent="follow">
                        <label class="text-sm text-gray-800">
                            Per la riunione
                            <select v-model="followForm.stage" class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm">
                                <option v-for="[key, label] in followStages" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </label>
                        <label class="min-w-[14rem] flex-1 text-sm text-gray-800">
                            Appunto (facoltativo)
                            <input v-model="followForm.note" type="text" maxlength="1000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" />
                        </label>
                        <PrimaryButton :disabled="followForm.processing">Salva</PrimaryButton>
                        <SecondaryButton type="button" @click="following = false">Annulla</SecondaryButton>
                        <p class="w-full text-xs text-gray-600">Seguire un avviso non crea il bando, né cartelle, e non scarica niente.</p>
                    </form>

                    <form v-if="askDiscard" class="flex w-full flex-wrap items-center gap-2" @submit.prevent="discard">
                        <input
                            v-model="discardForm.reason"
                            type="text"
                            maxlength="1000"
                            class="flex-1 rounded-md border-gray-300 text-sm shadow-sm"
                            required
                            aria-label="Perché lo scarti"
                            placeholder="Perché: non è per imprese, fuori territorio, già nel catalogo…"
                        />
                        <DangerButton :disabled="discardForm.processing">Conferma scarto</DangerButton>
                        <SecondaryButton type="button" @click="askDiscard = false">Annulla</SecondaryButton>
                        <p v-if="discardForm.errors.reason" class="w-full text-sm text-rose-700">{{ discardForm.errors.reason }}</p>
                    </form>

                    <p v-if="isOpen && can.promote" class="w-full text-xs text-gray-500">
                        La bozza nasce <strong>da validare</strong> e <strong>spenta</strong>: non entra negli abbinamenti con i clienti
                        finché non la completi leggendo l'Avviso e la attivi dalla scheda del bando.
                    </p>
                </div>

                <!-- Scheda del modello -->
                <div class="rounded-lg bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-base font-semibold text-gray-900">Scheda operativa</h3>
                        <span v-if="sheet" class="text-xs text-gray-500">
                            estratta dal modello il {{ formatDateTime(item.sheet_generated_at) }} — confidenza {{ sheet.confidenza || '?' }}
                        </span>
                    </div>

                    <p v-if="!item.sheet" class="mt-2 text-sm text-gray-500">
                        Nessuna scheda. Si genera da sola per gli avvisi con punteggio alto; per gli altri si chiede a mano.
                    </p>
                    <p v-else-if="item.sheet.errore" class="mt-2 text-sm text-amber-800">
                        Scheda non generata: {{ item.sheet.errore }}.
                    </p>
                    <template v-else>
                        <div
                            v-if="sheet.e_un_bando === false"
                            class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200"
                        >
                            Il modello dice che questa pagina <strong>non è un avviso</strong> di finanza agevolata per imprese.
                        </div>
                        <p class="mt-3 text-xs text-gray-500">
                            Estratta dal testo della pagina: dove il testo tace il campo resta vuoto. Ogni dato va verificato sull'Avviso
                            prima di finire nel catalogo.
                        </p>
                        <dl class="mt-3 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            <template v-for="[key, label] in sheetFields" :key="key">
                                <div v-if="sheet[key]">
                                    <dt class="text-xs uppercase tracking-wide text-gray-500">{{ label }}</dt>
                                    <dd class="mt-0.5 text-gray-900">{{ sheet[key] }}</dd>
                                </div>
                            </template>
                            <template v-for="[key, label] in sheetLists" :key="key">
                                <div v-if="Array.isArray(sheet[key]) && sheet[key].length" class="sm:col-span-2">
                                    <dt class="text-xs uppercase tracking-wide text-gray-500">{{ label }}</dt>
                                    <dd class="mt-0.5 text-gray-900">
                                        <ul class="list-disc pl-5">
                                            <li v-for="(entry, i) in sheet[key]" :key="i">{{ entry }}</li>
                                        </ul>
                                    </dd>
                                </div>
                            </template>
                        </dl>
                    </template>
                </div>

                <!-- Cosa entrerebbe nella bozza -->
                <details v-if="draft && can.promote" class="rounded-lg bg-white p-5 shadow-sm">
                    <summary class="cursor-pointer text-sm font-medium text-gray-900">Cosa entra nella bozza del catalogo</summary>
                    <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                        <div><dt class="text-xs text-gray-500">Nome</dt><dd>{{ draft.name }}</dd></div>
                        <div><dt class="text-xs text-gray-500">Ente</dt><dd>{{ draft.funding_entity || '—' }}</dd></div>
                        <div><dt class="text-xs text-gray-500">Finestra</dt><dd>{{ formatDate(draft.window_opens_at) }} → {{ formatDate(draft.window_closes_at) }}</dd></div>
                        <div><dt class="text-xs text-gray-500">Stato</dt><dd>{{ draft.status }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs text-gray-500">Categorie di bisogno (per gli abbinamenti)</dt><dd>{{ draft.need_categories.join(', ') || '—' }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs text-gray-500">Note</dt><dd class="whitespace-pre-line text-xs text-gray-700">{{ draft.notes }}</dd></div>
                    </dl>
                </details>

                <details v-if="item.body_excerpt" class="rounded-lg bg-white p-5 shadow-sm">
                    <summary class="cursor-pointer text-sm font-medium text-gray-900">Testo letto dalla pagina</summary>
                    <p class="mt-3 whitespace-pre-line text-xs text-gray-600">{{ item.body_excerpt }}</p>
                </details>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
