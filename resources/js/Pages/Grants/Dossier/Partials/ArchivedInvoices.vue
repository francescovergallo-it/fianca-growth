<script setup>
/*
 * Le fatture già in archivio che non sono ancora spese. Una per volta: se ci
 * si ferma, quelle fatte escono dall'elenco e si riprende con le altre.
 */
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    invoices: { type: Array, required: true },
    aiConsent: { type: Boolean, default: false },
});

const canPick = (invoice) => invoice.readable && (invoice.electronic || props.aiConsent);
const chosen = ref(props.invoices.filter((i) => i.tied && canPick(i)).map((i) => i.id));
const consent = ref(false);
const working = ref(false);
const stopping = ref(false);
const done = ref(0);
const total = ref(0);
const notes = ref([]);

const needAi = computed(() => props.invoices.filter((i) => chosen.value.includes(i.id) && !i.electronic).length);
const blockedByConsent = computed(() => !props.aiConsent && props.invoices.some((i) => i.readable && !i.electronic));
const date = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : null);

const keepPage = (event) => event.preventDefault();
onBeforeUnmount(() => {
    stopping.value = true;
    window.removeEventListener('beforeunload', keepPage);
});

const register = async () => {
    const list = props.invoices.filter((i) => chosen.value.includes(i.id));
    [notes.value, done.value, total.value, working.value, stopping.value] = [[], 0, list.length, true, false];
    window.addEventListener('beforeunload', keepPage);

    for (const invoice of list) {
        if (stopping.value) break;
        try {
            const { data } = await window.axios.post(route('grant-applications.dossier.import.invoice', [props.application.id, invoice.id]), {
                consent: consent.value,
            });
            done.value++;
            data.warnings.forEach((text) => notes.value.push(`${invoice.file}: ${text}`));
        } catch (error) {
            const status = error.response?.status;
            notes.value.push(`${invoice.file}: ${status === 422 ? error.response.data.message : 'non registrata, riprova.'}`);
            // Senza rete, o con la sessione scaduta, anche le altre non passerebbero.
            if (status !== 422) break;
        }
    }

    window.removeEventListener('beforeunload', keepPage);
    working.value = false;
    chosen.value = [];
    router.reload({ only: ['archivedInvoices', 'importProgress'] });
};
</script>

<template>
    <div v-if="invoices.length || total" class="space-y-4 rounded-lg bg-white p-4 shadow-sm">
        <div>
            <h3 class="text-sm font-semibold text-gray-800">Fatture in archivio da registrare come spese</h3>
            <p class="mt-1 text-xs text-gray-600">
                Sono già fra i documenti, ma non contano ancora per il rendiconto. Diventano spese da controllare: capitolo e conferma
                restano a te, nella pagina delle spese.
            </p>
        </div>

        <p v-if="blockedByConsent" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
            Le fatture in PDF si leggono con l'AI, e manca il consenso dell'azienda: si registra nella
            <Link :href="route('clients.show', application.client_id)" class="font-semibold underline">scheda dell'azienda</Link>. Quelle
            elettroniche si leggono senza.
        </p>

        <form v-if="invoices.length" class="space-y-3" @submit.prevent="register">
            <ul class="max-h-80 divide-y divide-gray-100 overflow-y-auto rounded-md border border-gray-200">
                <li v-for="i in invoices" :key="i.id">
                    <label class="flex items-start gap-2 px-3 py-2 text-sm text-gray-800">
                        <input v-model="chosen" type="checkbox" :value="i.id" class="mt-0.5 rounded border-gray-300" :disabled="working || !canPick(i)" />
                        <span class="min-w-0">
                            <span class="block break-words">{{ i.file || i.title }}</span>
                            <span class="block text-xs text-gray-600">
                                {{ !i.readable ? 'Formato che non si legge: registra la spesa a mano' : i.electronic ? 'Fattura elettronica: dati esatti' : 'Si legge con l\'AI: ricontrolla gli importi' }}<template v-if="date(i.date)"> · {{ date(i.date) }}</template>
                            </span>
                            <span v-if="!i.tied" class="block text-xs text-amber-800">Non è legata a nessuna pratica: controlla che sia di questa.</span>
                        </span>
                    </label>
                </li>
            </ul>
            <label v-if="needAi" class="flex items-start gap-2 text-xs text-gray-700">
                <input v-model="consent" type="checkbox" class="mt-0.5 rounded border-gray-300" />
                <span>So che {{ needAi === 1 ? 'una fattura viene letta' : `${needAi} fatture vengono lette` }} da un modello AI, a pagamento.</span>
            </label>
            <div class="flex flex-wrap items-center gap-3">
                <SecondaryButton type="submit" :disabled="working || !chosen.length || (needAi > 0 && !consent)">
                    {{ working ? `Registrate ${done} di ${total}…` : !chosen.length ? 'Scegli le fatture da registrare' : chosen.length === 1 ? 'Registra una spesa' : `Registra ${chosen.length} spese` }}
                </SecondaryButton>
                <button v-if="working" type="button" class="text-sm text-gray-700 underline" @click="stopping = true">
                    {{ stopping ? 'Finisco questa e mi fermo…' : 'Fermati' }}
                </button>
            </div>
        </form>

        <p v-if="!working && total" role="status" class="text-sm text-emerald-800">
            {{ done === 1 ? 'Una spesa registrata' : `${done} spese registrate` }} su {{ total }}.
            <Link :href="route('grant-applications.expenses.index', application.id)" class="font-medium underline">Vai alle spese</Link>
        </p>
        <ul v-if="notes.length" class="space-y-1 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
            <li v-for="(text, index) in notes" :key="index">{{ text }}</li>
        </ul>
    </div>
</template>
