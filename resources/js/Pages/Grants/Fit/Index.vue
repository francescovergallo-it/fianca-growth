<script setup>
import ClientNoticeFields from '@/Components/ClientNoticeFields.vue';
import FitBadge from '@/Components/FitBadge.vue';
import SizeDoubt from '@/Components/SizeDoubt.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatEuro } from '@/utils/number';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    source: { type: Object, required: true },
    rows: { type: Array, required: true },
    notice: { type: Object, default: null },
    can_fix: { type: Boolean, default: false },
});

const page = usePage();
const isRadar = computed(() => props.source.kind === 'radar');

const outcomes = [
    ['compatibile', 'Compatibili'],
    ['da_verificare', 'Da verificare'],
    ['non_compatibile', 'Non compatibili'],
];
const countOf = (outcome) => props.rows.filter((row) => row.outcome === outcome).length;
const possible = computed(() => props.rows.length - countOf('non_compatibile'));

const filter = ref('');
const shown = computed(() => (filter.value ? props.rows.filter((row) => row.outcome === filter.value) : props.rows));

const writing = ref(false);
const form = useForm({ client_ids: [], message: props.notice?.draft ?? '', notice: 'platform_email', confirmed: false });
const canNotify = computed(() => props.notice && !props.notice.blocked);
const selectable = computed(() => shown.value.filter((row) => row.recipient?.selectable));
const chosen = computed(() => props.rows.filter((row) => form.client_ids.includes(row.id)));

const selectShown = () => {
    form.client_ids = [...new Set([...form.client_ids, ...selectable.value.map((row) => row.id)])];
};
const send = () =>
    form.post(route('grant-programs.fit.notify', props.source.id), {
        preserveScroll: true,
        onSuccess: () => {
            form.client_ids = [];
            form.confirmed = false;
            writing.value = false;
        },
    });
</script>

<template>
    <Head :title="`Aziende per ${source.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <Link
                        :href="isRadar ? route('radar.show', source.id) : route('grant-programs.show', source.id)"
                        class="text-sm text-gray-600 hover:underline"
                    >← {{ isRadar ? 'Avviso del radar' : 'Scheda del bando' }}</Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Quali aziende per questo bando</h2>
                    <p class="mt-1 text-sm text-gray-600">{{ source.name }}</p>
                </div>
                <Link v-if="!isRadar" :href="route('grant-programs.compare', { bandi: [source.id] })">
                    <SecondaryButton>Confronta con altri bandi</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div v-if="page.props.flash?.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">
                    {{ page.props.flash.success }}
                </div>
                <div v-if="page.props.flash?.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">
                    {{ page.props.flash.error }}
                </div>

                <section class="rounded-lg bg-white p-6 shadow-sm">
                    <template v-if="isRadar && !source.readable">
                        <h3 class="text-base font-semibold text-gray-800">I requisiti non sono ancora stati letti</h3>
                        <p class="mt-1 text-sm text-gray-700">
                            Dalla pagina dell'avviso non si ricavano territorio, settori o dimensioni ammesse.
                            Chiedi la scheda dall'avviso, oppure mettilo a catalogo.
                        </p>
                    </template>
                    <template v-else>
                        <h3 class="text-base font-semibold text-gray-800">
                            {{ possible }} {{ possible === 1 ? 'azienda' : 'aziende' }} su {{ rows.length }}
                            {{ possible === 1 ? 'potrebbe' : 'potrebbero' }} partecipare
                        </h3>
                        <p class="mt-1 text-sm text-gray-700">
                            Dotazione del bando:
                            <strong>{{ isRadar ? source.budget_text || 'non indicata' : source.budget ? formatEuro(source.budget) : 'non indicata' }}</strong>.
                            Anche un bando adatto a una sola azienda può valere la pena.
                        </p>
                        <p v-if="source.beneficiaries" class="mt-2 text-sm text-gray-700">
                            <strong>Beneficiari:</strong> <span class="whitespace-pre-line">{{ source.beneficiaries }}</span>
                        </p>
                        <p v-if="isRadar || !source.validated" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">
                            {{ isRadar
                                ? 'Anteprima: i requisiti vengono dalla pagina dell\'avviso e nessuno li ha ancora controllati.'
                                : 'Il bando non è ancora validato: i risultati possono cambiare.' }}
                        </p>
                        <p v-if="source.empty_to_confirm?.length" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">
                            Campi vuoti su cui nessuno ha confermato che il bando non mette limiti: {{ source.empty_to_confirm.join(', ') }}.
                            <Link :href="route('grant-programs.show', source.id)" class="font-medium underline">Vai alla scheda</Link>
                        </p>
                        <p v-if="source.unconfirmed" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">
                            Alcuni requisiti sono stati letti dai PDF e nessuno li ha ancora confermati.
                            <Link :href="route('grant-programs.reading', source.id)" class="font-medium underline">Controllali</Link>
                        </p>
                        <p class="mt-3 text-sm text-gray-700">
                            Il confronto guarda territorio, settore, dimensione e regime di aiuto. «Compatibile» vale solo per questi quattro: gli altri requisiti si leggono sull'Avviso.
                            Se un dato manca, l'azienda risulta «Da verificare».
                        </p>
                    </template>
                </section>

                <template v-if="rows.length">
                    <nav class="flex flex-wrap gap-2" aria-label="Filtra per risultato">
                        <button
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm ring-1 ring-gray-300"
                            :class="filter === '' ? 'bg-gray-900 text-white' : 'bg-white text-gray-700'"
                            :aria-pressed="filter === ''"
                            @click="filter = ''"
                        >Tutte ({{ rows.length }})</button>
                        <button
                            v-for="[key, label] in outcomes"
                            :key="key"
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm ring-1 ring-gray-300"
                            :class="filter === key ? 'bg-gray-900 text-white' : 'bg-white text-gray-700'"
                            :aria-pressed="filter === key"
                            @click="filter = key"
                        >{{ label }} ({{ countOf(key) }})</button>
                    </nav>

                    <p v-if="notice?.blocked" class="rounded-md bg-gray-100 px-4 py-3 text-sm text-gray-800">{{ notice.blocked }}</p>
                    <div v-if="canNotify" class="flex flex-wrap items-center gap-3 rounded-lg bg-white p-4 shadow-sm">
                        <SecondaryButton type="button" :disabled="!selectable.length" @click="selectShown">
                            Seleziona quelle avvisabili ({{ selectable.length }})
                        </SecondaryButton>
                        <button v-if="form.client_ids.length" type="button" class="text-sm text-gray-700 underline" @click="form.client_ids = []">Togli la selezione</button>
                        <PrimaryButton v-if="form.client_ids.length && !writing" type="button" @click="writing = true">
                            Prepara l'avviso per {{ form.client_ids.length }} {{ form.client_ids.length === 1 ? 'azienda' : 'aziende' }}
                        </PrimaryButton>
                        <span v-if="!form.client_ids.length" class="text-sm text-gray-600">Scegli le aziende a cui segnalare il bando.</span>
                    </div>

                    <form v-if="canNotify && writing && form.client_ids.length" class="space-y-4 rounded-lg bg-white p-6 shadow-sm" @submit.prevent="send">
                        <h3 class="text-base font-semibold text-gray-800">Avviso alle aziende</h3>
                        <p class="text-sm text-gray-700"><strong>Destinatari:</strong> {{ chosen.map((row) => row.company_name).join(', ') }}</p>
                        <InputError :message="form.errors.client_ids" />
                        <div>
                            <label for="notice_message" class="text-sm font-medium text-gray-800">Messaggio, uguale per tutte</label>
                            <textarea id="notice_message" v-model="form.message" rows="9" maxlength="5000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" />
                            <InputError class="mt-1" :message="form.errors.message" />
                            <p class="mt-1 text-xs text-gray-600">
                                Sotto il messaggio il cliente legge sempre: «Questa segnalazione non garantisce il contributo: decide l'ente».
                            </p>
                        </div>
                        <ClientNoticeFields v-model:notice="form.notice" />
                        <label class="flex items-start gap-2 text-sm text-gray-800">
                            <input v-model="form.confirmed" type="checkbox" class="mt-0.5 rounded border-gray-300 text-growth-700" />
                            Ho riletto il messaggio e controllato i destinatari.
                        </label>
                        <InputError :message="form.errors.confirmed" />
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="!form.confirmed || form.processing" :class="{ 'opacity-50': !form.confirmed }">Invia l'avviso</PrimaryButton>
                            <SecondaryButton type="button" @click="writing = false">Annulla</SecondaryButton>
                        </div>
                    </form>

                    <ul class="divide-y divide-gray-200 overflow-hidden rounded-lg bg-white shadow-sm">
                        <li v-for="row in shown" :key="row.id" class="flex gap-3 px-4 py-4">
                            <div v-if="canNotify" class="w-5 shrink-0 pt-0.5">
                                <input
                                    v-if="row.recipient?.selectable"
                                    v-model="form.client_ids"
                                    type="checkbox"
                                    :value="row.id"
                                    class="rounded border-gray-300 text-growth-700"
                                    :aria-label="`Avvisa ${row.company_name}`"
                                />
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <Link :href="route('clients.show', row.id)" class="font-medium text-gray-900 hover:underline">{{ row.company_name }}</Link>
                                    <FitBadge :outcome="row.outcome" :label="row.outcome_label" />
                                </div>
                                <SizeDoubt v-if="row.size_doubt" class="mt-2" :doubt="row.size_doubt" :can-fix="can_fix" />
                                <div class="mt-2 grid gap-4 text-sm md:grid-cols-2">
                                    <div>
                                        <p class="font-medium text-gray-800">Requisiti obbligatori</p>
                                        <ul class="mt-1 space-y-1">
                                            <li v-for="check in row.required" :key="check.key" class="text-gray-700">
                                                <span aria-hidden="true">{{ { compatibile: '✓', da_verificare: '?', non_compatibile: '✗' }[check.outcome] }}</span>
                                                <span class="sr-only">{{ { compatibile: 'Sì.', da_verificare: 'Da verificare.', non_compatibile: 'No.' }[check.outcome] }}</span>
                                                {{ check.label }}: {{ check.text }}
                                            </li>
                                            <li v-if="source.other_requirements" class="text-gray-700"><span aria-hidden="true">?</span> Altri requisiti: da leggere sull'Avviso.</li>
                                        </ul>
                                    </div>
                                    <div>
                                        <p class="font-medium text-gray-800">Elementi preferenziali</p>
                                        <ul class="mt-1 space-y-1 text-gray-700">
                                            <li v-for="item in row.preferred" :key="item.text">{{ item.text }}</li>
                                        </ul>
                                        <p v-if="row.recipient?.news" class="mt-2 text-gray-700">Novità dopo l'ultimo avviso: {{ row.recipient.news.text }}</p>
                                        <p v-if="canNotify && row.recipient?.reason" class="mt-2 text-gray-700">Non avvisabile: {{ row.recipient.reason }}</p>
                                    </div>
                                </div>
                            </div>
                        </li>
                        <li v-if="!shown.length" class="px-4 py-8 text-center text-sm text-gray-600">Nessuna azienda con questo risultato.</li>
                    </ul>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
