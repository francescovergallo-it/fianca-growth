<script setup>
/*
 * Il proprio canale Telegram.
 *
 * La pagina deve rendere evidenti due cose, perche' sono quelle che una volta
 * fraintese fanno danno:
 *
 * 1. il codice si vede UNA volta sola. Non e' una scelta estetica: a database
 *    resta solo l'hash, quindi ricaricando la pagina non si puo' rileggere;
 * 2. su questo canale NON escono importi in euro ne' documenti. Chi non lo sa
 *    chiede un valore, legge «apri FIANCA» e lo prende per un guasto.
 */
import { computed } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    channel: { type: Object, required: true },
    link: { type: Object, default: null },
    code: { type: String, default: null },
    testResult: { type: Object, default: null },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const formatDate = (value) =>
    value ? new Date(`${value}T00:00:00`).toLocaleDateString('it-IT') : '—';

const formatDateTime = (value) =>
    value ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT') : '—';

const generate = () => router.post(route('telegram.code'), {}, { preserveScroll: true });

const reconfirm = () => router.post(route('telegram.reconfirm'), {}, { preserveScroll: true });

const test = () => router.post(route('telegram.test'), {}, { preserveScroll: true });

const unlink = () => {
    if (confirm('Scollegare il canale? Per riaprirlo servirà un codice nuovo.')) {
        router.delete(route('telegram.destroy'), { preserveScroll: true });
    }
};

// La riconferma si avvicina: si avvisa prima che smetta di rispondere, non
// dopo. Un canale che tace senza spiegazione sembra rotto.
const expiringSoon = computed(
    () => props.link?.linked && props.link.days_left !== null && props.link.days_left <= 14
);
</script>

<template>
    <Head title="Telegram" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Assistente su Telegram
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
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

                <!-- Il codice, mostrato una volta sola -->
                <section
                    v-if="code"
                    class="rounded-lg border-2 border-indigo-300 bg-indigo-50 p-5"
                >
                    <h3 class="font-semibold text-indigo-900">Il tuo codice</h3>

                    <p class="mt-3 select-all font-mono text-3xl tracking-widest text-indigo-900">
                        {{ code }}
                    </p>

                    <p class="mt-3 text-sm text-indigo-900">
                        Manda al bot <strong>/collega {{ code }}</strong>. Vale
                        {{ channel.code_ttl_minutes }} minuti e si usa una volta sola.
                    </p>

                    <p class="mt-2 text-xs text-indigo-800">
                        Questo codice <strong>non si può rivedere</strong>: ricaricando la pagina
                        sparisce. Se lo perdi, generane un altro.
                    </p>
                </section>

                <!-- Cosa è e cosa non fa -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">Che cosa fa</h3>

                    <p class="mt-2 text-sm text-gray-600">
                        Risponde alle stesse domande dell&rsquo;
                        <Link :href="route('assistant.index')" class="text-indigo-600 hover:underline"
                            >assistente</Link
                        >, sulle sole aziende che vedi: a che punto è una pratica, quali documenti
                        mancano, cosa scade, cosa è in ritardo.
                    </p>

                    <div class="mt-4 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <p class="font-medium">Su Telegram non escono:</p>
                        <ul class="mt-1 list-inside list-disc">
                            <li>importi in euro — le <strong>percentuali</strong> sì</li>
                            <li>documenti, né il loro contenuto</li>
                            <li>dati personali di soci o dipendenti</li>
                        </ul>
                        <p class="mt-2">
                            Le chat dei bot non sono cifrate end-to-end e passano per i server di
                            Telegram. Per i valori apri FIANCA Growth.
                        </p>
                    </div>

                    <p class="mt-3 text-sm text-gray-600">
                        Il bot è di <strong>sola lettura</strong>: nessun comando cambia uno stato,
                        carica un documento o manda qualcosa a un cliente.
                    </p>
                </section>

                <!-- Stato del collegamento -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <h3 class="font-semibold text-gray-900">Il tuo canale</h3>
                        <span
                            class="rounded-full px-3 py-1 text-xs font-medium"
                            :class="
                                link?.linked
                                    ? 'bg-emerald-50 text-emerald-700'
                                    : 'bg-gray-100 text-gray-600'
                            "
                        >
                            {{ link?.linked ? 'Collegato' : 'Non collegato' }}
                        </span>
                    </div>

                    <!-- Non ammesso: il motivo, non «non disponibile» -->
                    <p
                        v-if="channel.reason"
                        class="mt-3 rounded border border-gray-300 bg-gray-50 px-4 py-3 text-sm text-gray-700"
                    >
                        {{ channel.reason }}
                    </p>

                    <template v-else>
                        <dl v-if="link?.linked" class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                            <div>
                                <dt class="text-xs uppercase tracking-wide text-gray-500">Chat</dt>
                                <dd class="mt-1 font-medium text-gray-900">
                                    {{ link.chat_username || 'senza nome utente' }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs uppercase tracking-wide text-gray-500">
                                    Collegato il
                                </dt>
                                <dd class="mt-1 text-gray-900">
                                    {{ formatDateTime(link.linked_at) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs uppercase tracking-wide text-gray-500">
                                    Da riconfermare entro
                                </dt>
                                <dd
                                    class="mt-1 font-medium"
                                    :class="expiringSoon ? 'text-amber-700' : 'text-gray-900'"
                                >
                                    {{ formatDate(link.confirmed_until) }}
                                    <span v-if="link.days_left !== null" class="text-xs">
                                        ({{ link.days_left }} giorni)
                                    </span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs uppercase tracking-wide text-gray-500">
                                    Domande fatte
                                </dt>
                                <dd class="mt-1 text-gray-900">{{ link.messages_count }}</dd>
                            </div>
                        </dl>

                        <p
                            v-if="link?.expired"
                            class="mt-3 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"
                        >
                            Il collegamento è scaduto e il canale non risponde. Genera un codice
                            nuovo e rimandalo al bot.
                        </p>

                        <p
                            v-else-if="expiringSoon"
                            class="mt-3 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"
                        >
                            La riconferma scade fra {{ link.days_left }} giorni. Serve a chiudere i
                            canali dimenticati: un telefono cambiato e non revocato resterebbe un
                            accesso aperto.
                        </p>

                        <p v-if="!link?.linked" class="mt-3 text-sm text-gray-600">
                            Genera un codice, poi mandalo al bot con
                            <strong>/collega CODICE</strong>. Il collegamento vale
                            {{ channel.reconfirm_days }} giorni, poi va riconfermato da qui.
                        </p>

                        <div class="mt-4 flex flex-wrap gap-3">
                            <button
                                type="button"
                                class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700"
                                @click="generate"
                            >
                                {{ link?.linked ? 'Genera un codice nuovo' : 'Genera il codice' }}
                            </button>

                            <button
                                v-if="link?.linked"
                                type="button"
                                class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                @click="reconfirm"
                            >
                                Riconferma per altri {{ channel.reconfirm_days }} giorni
                            </button>

                            <button
                                v-if="link"
                                type="button"
                                class="rounded border border-rose-300 px-4 py-2 text-sm font-medium text-rose-800 hover:bg-rose-50"
                                @click="unlink"
                            >
                                Scollega
                            </button>

                            <button
                                type="button"
                                class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                @click="test"
                            >
                                Prova il bot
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
                    </template>
                </section>

                <!-- Comandi -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-gray-900">Comandi del bot</h3>

                    <dl class="mt-3 space-y-2 text-sm">
                        <div class="flex gap-3">
                            <dt class="w-32 shrink-0 font-mono text-gray-900">/collega</dt>
                            <dd class="text-gray-600">collega questa chat con un codice</dd>
                        </div>
                        <div class="flex gap-3">
                            <dt class="w-32 shrink-0 font-mono text-gray-900">/aiuto</dt>
                            <dd class="text-gray-600">esempi di domande</dd>
                        </div>
                        <div class="flex gap-3">
                            <dt class="w-32 shrink-0 font-mono text-gray-900">/stato</dt>
                            <dd class="text-gray-600">stato del collegamento</dd>
                        </div>
                        <div class="flex gap-3">
                            <dt class="w-32 shrink-0 font-mono text-gray-900">/nuovo</dt>
                            <dd class="text-gray-600">
                                ricomincia la conversazione (il bot ricorda le ultime ore, per
                                capire «e su quella pratica?»)
                            </dd>
                        </div>
                        <div class="flex gap-3">
                            <dt class="w-32 shrink-0 font-mono text-gray-900">/scollega</dt>
                            <dd class="text-gray-600">chiude il canale dalla chat</dd>
                        </div>
                    </dl>

                    <p class="mt-4 text-xs text-gray-500">
                        Ogni domanda resta nel registro delle interazioni AI con l&rsquo;indicazione
                        del canale, come quelle fatte dal sito.
                    </p>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
