<script setup>
/*
 * Integrazioni.
 *
 * La pagina esiste per una ragione sola: una sincronizzazione che fallisce in
 * silenzio è peggio di una che non esiste, perché si continua a guardare un
 * Notion fermo credendolo aggiornato.
 *
 * Quindi l'ordine è: cosa sta succedendo (stato ed errori), poi gli strumenti
 * per capire perché (prove di connessione), poi i comandi.
 */
import { computed } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    notion: { type: Object, required: true },
    syncedClients: { type: Array, default: () => [] },
    stats: { type: Object, required: true },
    errors: { type: Array, default: () => [] },
    // `inbound` e non `import`: `import` e' una parola riservata di
    // JavaScript, e nel template `import.attention` non compila.
    inbound: {
        type: Object,
        default: () => ({ last_run_at: null, attention: [], counts: {} }),
    },
    testResult: { type: Object, default: null },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatDateTime = (value) =>
    value ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT') : '—';

const test = () => router.post(route('settings.integrations.test'), {}, { preserveScroll: true });

const testDatabase = (target) =>
    router.post(
        route('settings.integrations.test-database'),
        { target },
        { preserveScroll: true }
    );

const retry = () => router.post(route('settings.integrations.retry'), {}, { preserveScroll: true });

const syncNow = () => router.post(route('settings.integrations.sync'), {}, { preserveScroll: true });

const importNow = () =>
    router.post(route('settings.integrations.import'), {}, { preserveScroll: true });

// Almeno una delle due direzioni in entrata e' configurata.
const inboundReady = computed(() =>
    props.notion.databases.some(
        (database) =>
            database.configured && ['meeting_notes', 'crm'].includes(database.key)
    )
);

// Pronta a funzionare: attiva, token presente e almeno una destinazione.
const ready = computed(
    () =>
        props.notion.enabled &&
        props.notion.configured &&
        props.notion.databases.some((database) => database.configured)
);
</script>

<template>
    <Head title="Integrazioni" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Integrazioni</h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashError"
                    class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                >
                    {{ flashError }}
                </div>

                <!-- Stato -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-gray-900">Notion</h3>
                            <p class="mt-1 text-sm text-gray-600">
                                FIANCA Growth resta la fonte di verità. Su Notion escono
                                <strong>metadati operativi e link</strong>: mai documenti, fatture,
                                bilanci, dati personali o analisi AI.
                            </p>
                        </div>
                        <span
                            class="rounded-full px-3 py-1 text-xs font-medium"
                            :class="
                                ready
                                    ? 'bg-emerald-50 text-emerald-700'
                                    : 'bg-gray-100 text-gray-600'
                            "
                        >
                            {{ ready ? 'Attiva' : 'Non operativa' }}
                        </span>
                    </div>

                    <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Interruttore
                            </dt>
                            <dd class="mt-1 font-medium text-gray-900">
                                {{ notion.enabled ? 'Acceso' : 'Spento' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">Token</dt>
                            <dd class="mt-1 font-medium text-gray-900">
                                {{ notion.configured ? 'Configurato' : 'Mancante' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Versione API
                            </dt>
                            <dd class="mt-1 font-mono text-gray-900">{{ notion.version }}</dd>
                        </div>
                    </dl>

                    <p class="mt-4 text-sm text-gray-600">
                        Token e ID dei database si impostano in
                        <Link :href="route('settings.index')" class="text-indigo-600 hover:underline">
                            Configurazioni</Link
                        >, sezione «Notion».
                    </p>

                    <div class="mt-4 flex flex-wrap gap-3">
                        <button
                            type="button"
                            class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                            @click="test"
                        >
                            Prova la connessione
                        </button>
                        <button
                            type="button"
                            :disabled="!ready"
                            class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                            @click="syncNow"
                        >
                            Sincronizza adesso
                        </button>
                    </div>

                    <div
                        v-if="testResult"
                        class="mt-4 rounded border px-4 py-3 text-sm"
                        :class="
                            testResult.ok
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                : 'border-amber-300 bg-amber-50 text-amber-900'
                        "
                    >
                        {{ testResult.message }}
                    </div>
                </section>

                <!-- Destinazioni -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">Database di destinazione</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Un ID vuoto non è un errore: è il modo di sincronizzare solo ciò che
                        serve.
                    </p>

                    <!--
                        Il promemoria sulla condivisione è in evidenza perché è
                        l'errore più comune in assoluto: in Notion
                        un'integrazione vede solo le pagine che le sono state
                        condivise esplicitamente.
                    -->
                    <p class="mt-3 rounded border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs text-indigo-900">
                        Ogni database va <strong>condiviso con l'integrazione</strong>: in Notion
                        aprilo, menu «…» → «Connections» → aggiungi l'integrazione. Senza, non lo
                        vede e la prova restituisce «non trovato».
                    </p>

                    <ul class="mt-4 divide-y divide-gray-100">
                        <li
                            v-for="database in notion.databases"
                            :key="database.key"
                            class="flex items-center justify-between gap-3 py-2.5 text-sm"
                        >
                            <span class="text-gray-800">{{ database.label }}</span>
                            <span class="flex items-center gap-3">
                                <span
                                    class="text-xs"
                                    :class="database.configured ? 'text-emerald-700' : 'text-gray-400'"
                                >
                                    {{ database.configured ? 'configurato' : 'non impostato' }}
                                </span>
                                <button
                                    v-if="database.configured"
                                    type="button"
                                    class="text-xs text-indigo-600 hover:underline"
                                    @click="testDatabase(database.key)"
                                >
                                    prova
                                </button>
                            </span>
                        </li>
                    </ul>
                </section>

                <!-- Chi sta uscendo -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">
                        Aziende con la sincronizzazione attiva
                    </h3>
                    <p class="mt-1 text-sm text-gray-600">
                        La sincronizzazione si attiva <strong>per singola azienda</strong>, dalla
                        sua scheda. È spenta per default: i dati di un'azienda non escono verso un
                        servizio esterno perché l'integrazione è attiva, ma perché per
                        quell'azienda si è deciso di farlo.
                    </p>

                    <p v-if="syncedClients.length === 0" class="mt-3 text-sm text-gray-500">
                        Nessuna azienda: niente sta uscendo verso Notion.
                    </p>

                    <ul v-else class="mt-3 flex flex-wrap gap-2">
                        <li v-for="client in syncedClients" :key="client.id">
                            <Link
                                :href="route('clients.show', client.id)"
                                class="rounded-full bg-gray-100 px-3 py-1 text-sm text-gray-800 hover:bg-gray-200"
                            >
                                {{ client.company_name }}
                            </Link>
                        </li>
                    </ul>
                </section>

                <!-- Stato della sincronizzazione -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">Stato</h3>

                    <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Pagine collegate
                            </dt>
                            <dd class="mt-1 text-lg font-semibold text-gray-900">
                                {{ stats.linked }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                In errore
                            </dt>
                            <dd
                                class="mt-1 text-lg font-semibold"
                                :class="stats.failing > 0 ? 'text-rose-700' : 'text-gray-900'"
                            >
                                {{ stats.failing }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Ultima scrittura
                            </dt>
                            <dd class="mt-1 text-sm text-gray-900">
                                {{ formatDateTime(stats.last_synced_at) }}
                            </dd>
                        </div>
                    </dl>

                    <p class="mt-4 text-xs text-gray-500">
                        Il riallineamento completo gira ogni notte alle 02:30. Gli aggiornamenti
                        singoli partono quando cambia qualcosa.
                    </p>
                </section>

                <!-- In entrata -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">In entrata, da Notion</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Le <strong>note di riunione</strong> scritte in Notion diventano note
                        interne sulla scheda dell&rsquo;azienda. Le <strong>anagrafiche</strong>
                        creano le schede che non esistono e
                        <strong>non modificano mai quelle esistenti</strong>: dove i dati
                        divergono, le differenze si leggono qui e si decide a mano.
                    </p>

                    <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Note importate
                            </dt>
                            <dd class="mt-1 text-lg font-semibold text-gray-900">
                                {{ inbound.counts.notes_imported ?? 0 }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Da decidere
                            </dt>
                            <dd
                                class="mt-1 text-lg font-semibold"
                                :class="
                                    (inbound.counts.attention ?? 0) > 0
                                        ? 'text-amber-700'
                                        : 'text-gray-900'
                                "
                            >
                                {{ inbound.counts.attention ?? 0 }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-gray-500">
                                Ultimo import
                            </dt>
                            <dd class="mt-1 text-sm text-gray-900">
                                {{ formatDateTime(inbound.last_run_at) }}
                            </dd>
                        </div>
                    </dl>

                    <button
                        type="button"
                        :disabled="!ready || !inboundReady"
                        class="mt-4 rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                        @click="importNow"
                    >
                        Importa adesso
                    </button>

                    <p class="mt-3 text-xs text-gray-500">
                        L&rsquo;import automatico gira ogni notte alle 02:50, dopo il
                        riallineamento in uscita.
                    </p>
                </section>

                <!--
                    Le righe che chiedono una decisione.

                    Separate dal resto perche' «gia' allineato» non chiede
                    niente a nessuno: mescolarle nasconderebbe le tre che
                    contano fra duecento che non contano.
                -->
                <section
                    v-if="inbound.attention.length"
                    class="rounded-lg border-2 border-amber-300 bg-white p-5 shadow-sm"
                >
                    <h3 class="font-semibold text-amber-900">
                        Da decidere ({{ inbound.attention.length }})
                    </h3>

                    <p class="mt-2 text-sm text-gray-700">
                        Niente di tutto questo e&rsquo; stato applicato. Le differenze
                        sull&rsquo;anagrafica si valutano e si scrivono a mano sulla scheda, se
                        vanno recepite; le righe non importate dicono cosa sistemare in Notion.
                    </p>

                    <ul class="mt-4 divide-y divide-gray-100">
                        <li v-for="row in inbound.attention" :key="row.id" class="py-3 text-sm">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-medium text-gray-900">
                                    {{ row.subject || 'Riga senza titolo' }}
                                </span>
                                <span class="text-xs text-gray-500">
                                    {{ row.target }} ·
                                    <span
                                        :class="
                                            row.is_difference
                                                ? 'font-medium text-amber-700'
                                                : 'text-gray-500'
                                        "
                                        >{{ row.outcome }}</span
                                    >
                                    · {{ formatDateTime(row.imported_at) }}
                                </span>
                            </div>

                            <p class="mt-1 whitespace-pre-line text-gray-700">{{ row.detail }}</p>

                            <Link
                                v-if="row.client_id"
                                :href="route('clients.show', row.client_id)"
                                class="mt-1 inline-block text-xs text-indigo-600 hover:underline"
                            >
                                Apri {{ row.client_name || 'la scheda azienda' }} &rarr;
                            </Link>
                        </li>
                    </ul>
                </section>

                <!-- Errori -->
                <section
                    v-if="errors.length"
                    class="rounded-lg border-2 border-rose-300 bg-white p-5 shadow-sm"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-semibold text-rose-900">
                            Collegamenti in errore ({{ errors.length }})
                        </h3>
                        <button
                            type="button"
                            class="rounded border border-rose-300 px-3 py-1.5 text-sm font-medium text-rose-800 hover:bg-rose-50"
                            @click="retry"
                        >
                            Riprova tutti
                        </button>
                    </div>

                    <p class="mt-2 text-sm text-gray-700">
                        Dopo cinque errori di fila la sincronizzazione automatica si ferma su quel
                        record: serve a non ripartire ogni notte su un problema che non si risolve
                        da sé. Risolto il motivo, «Riprova tutti» la riattiva.
                    </p>

                    <ul class="mt-4 divide-y divide-gray-100">
                        <li v-for="item in errors" :key="item.id" class="py-3 text-sm">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-medium text-gray-900">{{ item.subject }}</span>
                                <span class="text-xs text-gray-500">
                                    {{ item.target }} · {{ item.failures }} tentativi
                                    <span v-if="item.blocked" class="font-medium text-rose-700">
                                        · bloccato</span
                                    >
                                </span>
                            </div>
                            <p class="mt-1 text-gray-700">{{ item.error }}</p>
                        </li>
                    </ul>
                </section>

                <Link
                    :href="route('settings.index')"
                    class="inline-block text-sm text-indigo-600 hover:underline"
                >
                    &larr; Torna alle configurazioni
                </Link>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
