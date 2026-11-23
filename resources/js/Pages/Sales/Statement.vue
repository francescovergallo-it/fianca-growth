<script setup>
/*
 * Le righe di un estratto conto, con i suggerimenti.
 *
 * Il suggerimento mostra sempre il PERCHÉ e, quando c'è ambiguità, le
 * alternative: una proposta senza motivo si conferma a occhi chiusi, ed è
 * esattamente ciò che questa pagina deve evitare.
 */
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    board: { type: Object, required: true },
    openItems: { type: Array, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const euro = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
          }).format(value);

// La voce scelta a mano, per riga: serve a correggere un suggerimento
// sbagliato senza uscire dalla pagina.
const scelte = ref({});

const conferma = (riga) => {
    router.post(
        route('statements.lines.confirm', riga.id),
        { billable_item_id: scelte.value[riga.id] || null },
        { preserveScroll: true },
    );
};

const daParte = (riga) => {
    router.post(
        route('statements.lines.ignore', riga.id),
        {},
        { preserveScroll: true },
    );
};

const ricontrolla = () => {
    router.post(
        route('statements.rematch', props.board.statement.id),
        {},
        { preserveScroll: true },
    );
};

const colore = (riga) => {
    if (riga.status === 'confirmed') return 'bg-emerald-50';
    if (riga.status === 'ignored') return 'bg-gray-50 opacity-60';
    if (riga.direction === 'outgoing') return 'bg-gray-50';
    return '';
};

const fiducia = (riga) => {
    if (riga.confidence === null) return 'text-gray-500';
    if (riga.confidence >= 85) return 'text-emerald-700';
    if (riga.confidence >= 60) return 'text-amber-700';
    return 'text-rose-700';
};
</script>

<template>
    <Head :title="board.statement.filename" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Estratto conto
                    </p>
                    <h2
                        class="truncate text-xl font-semibold leading-tight text-gray-800"
                    >
                        {{ board.statement.filename }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        {{ board.statement.period }} ·
                        {{ board.statement.status_label }} · importi confrontati
                        con IVA al {{ board.vat_rate }}%
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <a
                        :href="route('statements.download', board.statement.id)"
                        class="text-sm font-medium text-indigo-600 hover:text-indigo-500"
                        >Scarica il PDF</a
                    >
                    <Link
                        :href="route('statements.index')"
                        class="text-sm font-medium text-indigo-600 hover:text-indigo-500"
                        >Tutti gli estratti</Link
                    >
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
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

                <div
                    v-if="board.statement.error"
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    {{ board.statement.error }}
                </div>

                <!-- Riepilogo -->
                <div
                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-4 shadow-sm"
                >
                    <div class="flex flex-wrap gap-4 text-sm">
                        <span class="text-rose-700"
                            >{{ board.summary.to_decide }} da decidere</span
                        >
                        <span class="text-emerald-700"
                            >{{ board.summary.confirmed }} incassate</span
                        >
                        <span class="text-gray-500"
                            >{{ board.summary.ignored }} messe da parte</span
                        >
                    </div>
                    <SecondaryButton @click="ricontrolla">
                        Ricontrolla gli abbinamenti
                    </SecondaryButton>
                </div>

                <p class="text-xs text-gray-500">
                    «Ricontrolla» serve quando nel frattempo è stata emessa una
                    voce nuova: una riga rimasta senza corrispondenza può
                    diventare abbinabile, e senza rifare il giro resterebbe
                    così per sempre.
                </p>

                <!-- Le righe -->
                <ul class="space-y-2">
                    <li
                        v-for="riga in board.lines"
                        :key="riga.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                        :class="colore(riga)"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-800">
                                    {{
                                        riga.direction === 'incoming'
                                            ? '+'
                                            : '−'
                                    }}
                                    {{ euro(riga.amount) }}
                                    <span class="text-xs text-gray-500">
                                        · {{ riga.value_date || 'senza data' }}
                                    </span>
                                </p>
                                <p class="mt-0.5 text-xs text-gray-600">
                                    {{ riga.description }}
                                </p>
                            </div>

                            <span
                                v-if="riga.status === 'confirmed'"
                                class="inline-flex rounded-full bg-emerald-100 px-2 py-0.5 text-xs text-emerald-800"
                                >incassata</span
                            >
                            <span
                                v-else-if="riga.status === 'ignored'"
                                class="inline-flex rounded-full bg-gray-200 px-2 py-0.5 text-xs text-gray-700"
                                >messa da parte</span
                            >
                            <span
                                v-else-if="riga.direction === 'outgoing'"
                                class="inline-flex rounded-full bg-gray-200 px-2 py-0.5 text-xs text-gray-700"
                                >uscita</span
                            >
                        </div>

                        <!-- Il suggerimento -->
                        <div
                            v-if="
                                riga.direction === 'incoming' &&
                                riga.status !== 'confirmed' &&
                                riga.status !== 'ignored'
                            "
                            class="mt-3 border-t border-gray-100 pt-3"
                        >
                            <div v-if="riga.suggested">
                                <p class="text-sm text-gray-800">
                                    Proposta:
                                    <strong>{{
                                        riga.suggested.client_name
                                    }}</strong>
                                    — {{ riga.suggested.description }}
                                    <span class="text-xs text-gray-500">
                                        ({{ euro(riga.suggested.net) }} netti,
                                        {{ euro(riga.suggested.gross) }} lordi)
                                    </span>
                                </p>
                                <p
                                    class="mt-1 text-xs"
                                    :class="fiducia(riga)"
                                >
                                    {{ riga.confidence_label }} —
                                    {{ riga.reason }}
                                </p>

                                <!-- Le alternative, quando c'è ambiguità -->
                                <ul
                                    v-if="riga.others.length > 0"
                                    class="mt-2 space-y-1 text-xs text-gray-600"
                                >
                                    <li
                                        v-for="altro in riga.others"
                                        :key="altro.item_id"
                                    >
                                        Altro candidato:
                                        {{ altro.client_name }} —
                                        {{ altro.description }}
                                        ({{ euro(altro.gross) }})
                                    </li>
                                </ul>
                            </div>

                            <p v-else class="text-xs text-gray-600">
                                {{ riga.reason }}
                            </p>

                            <div
                                class="mt-3 flex flex-wrap items-center gap-2"
                            >
                                <select
                                    v-model="scelte[riga.id]"
                                    class="min-w-0 flex-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                >
                                    <option value="">
                                        {{
                                            riga.suggested
                                                ? 'Conferma la proposta'
                                                : 'Scegli la voce da incassare'
                                        }}
                                    </option>
                                    <option
                                        v-for="voce in openItems"
                                        :key="voce.value"
                                        :value="voce.value"
                                    >
                                        {{ voce.label }}
                                    </option>
                                </select>

                                <PrimaryButton
                                    :disabled="
                                        !riga.suggested && !scelte[riga.id]
                                    "
                                    @click="conferma(riga)"
                                >
                                    Registra l'incasso
                                </PrimaryButton>

                                <DangerButton @click="daParte(riga)">
                                    Da parte
                                </DangerButton>
                            </div>
                        </div>
                    </li>
                </ul>

                <p
                    v-if="board.lines.length === 0"
                    class="rounded-lg bg-white p-5 text-sm text-gray-600 shadow-sm"
                >
                    Nessun movimento letto da questo estratto conto.
                </p>

                <p class="text-xs text-gray-500">
                    Il modello trascrive le righe; l'abbinamento lo fa la
                    piattaforma confrontando importo con IVA, ragione sociale e
                    data; l'incasso lo registri tu. Finché non confermi, non
                    esiste nessun incasso.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
