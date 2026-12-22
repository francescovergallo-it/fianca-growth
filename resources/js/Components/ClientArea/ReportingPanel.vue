<script setup>
/*
 * La rendicontazione, per l'impresa.
 *
 * Una cosa per riquadro, scritta come la direbbe lo studio al telefono:
 * «manca la contabile del bonifico della fattura 12», non «passo pagamento:
 * da verificare». Le frasi arrivano già scritte dal server: la pagina non
 * traduce stati, perché una traduzione fatta in due posti finisce per dire
 * due cose diverse.
 */
import MoneyInput from '@/Components/MoneyInput.vue';
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps({
    applicationId: { type: Number, required: true },
    reporting: { type: Object, required: true },
});

const formatMoney = (value) =>
    new Intl.NumberFormat('it-IT', {
        style: 'currency',
        currency: 'EUR',
    }).format(value || 0);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

// --- Ho ricevuto una PEC ---
const showPec = ref(false);
const pecForm = useForm({ received_at: '', subject: '', file: null });
const submitPec = () =>
    pecForm.post(
        route('client-area.applications.pec.store', props.applicationId),
        {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                pecForm.reset();
                showPec.value = false;
            },
        },
    );

// --- Posso cambiare questo acquisto? ---
const asking = ref(null);
const variationForm = useForm({ change: '', estimated_amount: '' });
const submitVariation = () =>
    variationForm.post(
        route('client-area.applications.variation.ask', [
            props.applicationId,
            asking.value,
        ]),
        {
            preserveScroll: true,
            onSuccess: () => {
                variationForm.reset();
                asking.value = null;
            },
        },
    );
</script>

<template>
    <!-- Pagamenti da fare -->
    <section
        v-if="reporting.payment_reminders.length"
        class="rounded-xl border border-amber-200 bg-amber-50 p-4 sm:p-5"
    >
        <h2 class="text-base font-semibold text-amber-900">Pagamenti da fare</h2>
        <ul class="mt-2 space-y-2 text-sm text-amber-900">
            <li v-for="r in reporting.payment_reminders" :key="r.procurement_id">
                <strong>{{ r.description }}</strong>: {{ r.message }}
            </li>
        </ul>
    </section>

    <!-- Integrazioni richieste dall'ente -->
    <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-base font-semibold text-gray-900">
                Richieste dell'ente
            </h2>
            <button
                type="button"
                class="rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                @click="showPec = !showPec"
            >
                Ho ricevuto una PEC
            </button>
        </div>

        <form
            v-if="showPec"
            class="mt-3 space-y-3 rounded-lg bg-gray-50 p-3"
            @submit.prevent="submitPec"
        >
            <p class="text-xs text-gray-600">
                Il termine per rispondere decorre dal giorno in cui la PEC è
                arrivata: segnalatecela subito, anche senza allegarla.
            </p>
            <div>
                <label class="block text-sm font-medium text-gray-700"
                    >Arrivata il</label
                >
                <input
                    v-model="pecForm.received_at"
                    type="date"
                    min="1900-01-01"
                    max="9999-12-31"
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                />
                <p v-if="pecForm.errors.received_at" class="mt-1 text-xs text-red-700">
                    {{ pecForm.errors.received_at }}
                </p>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700"
                    >Oggetto (facoltativo)</label
                >
                <input
                    v-model="pecForm.subject"
                    type="text"
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                />
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700"
                    >La PEC (facoltativo)</label
                >
                <input
                    type="file"
                    class="mt-1 block w-full text-sm"
                    @input="pecForm.file = $event.target.files[0]"
                />
                <p v-if="pecForm.errors.file" class="mt-1 text-xs text-red-700">
                    {{ pecForm.errors.file }}
                </p>
            </div>
            <button
                type="submit"
                :disabled="pecForm.processing"
                class="rounded-md bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700"
            >
                Segnala allo studio
            </button>
        </form>

        <p
            v-if="!reporting.integrations.length"
            class="mt-2 text-sm text-gray-500"
        >
            Nessuna richiesta aperta.
        </p>
        <div
            v-for="r in reporting.integrations"
            :key="r.id"
            class="mt-3 rounded-lg border border-gray-100 p-3"
        >
            <p class="text-sm font-medium text-gray-900">
                {{ r.subject || "Richiesta d'integrazione" }}
            </p>
            <p
                class="text-xs"
                :class="r.is_overdue ? 'font-medium text-red-700' : 'text-gray-500'"
            >
                Ricevuta il {{ formatDate(r.received_at) }}
                <span v-if="r.due_date">
                    · da rispondere entro il {{ formatDate(r.due_date) }}</span
                >
            </p>
            <ul v-if="r.items.length" class="mt-2 space-y-1 text-sm">
                <li v-for="i in r.items" :key="i.id" class="flex gap-2">
                    <span :class="i.is_done ? 'text-emerald-600' : 'text-amber-600'">
                        {{ i.is_done ? '✓' : '•' }}
                    </span>
                    <span :class="i.is_done ? 'text-gray-500 line-through' : 'text-gray-800'">
                        {{ i.description }}
                    </span>
                </li>
            </ul>
            <p v-else class="mt-2 text-xs text-gray-500">
                Lo studio sta preparando l'elenco di che cosa serve.
            </p>
            <p
                v-if="r.studio_items_pending"
                class="mt-1 text-xs text-gray-500"
            >
                Al resto pensa lo studio.
            </p>
        </div>
    </section>

    <!-- Acquisti -->
    <section
        v-if="reporting.procurements.length"
        class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5"
    >
        <h2 class="text-base font-semibold text-gray-900">I vostri acquisti</h2>
        <div
            v-for="a in reporting.procurements"
            :key="a.id"
            class="mt-3 rounded-lg border border-gray-100 p-3"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <p class="text-sm font-medium text-gray-900">{{ a.description }}</p>
                <span
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="
                        a.is_complete
                            ? 'bg-emerald-50 text-emerald-800'
                            : 'bg-amber-50 text-amber-800'
                    "
                >
                    {{ a.status_label }}
                </span>
            </div>
            <ul v-if="a.to_do.length" class="mt-2 space-y-1 text-sm text-gray-700">
                <li v-for="(t, i) in a.to_do" :key="i">• {{ t }}</li>
            </ul>
            <p v-else class="mt-2 text-sm text-emerald-700">
                Per questo acquisto non vi serve altro.
            </p>

            <button
                v-if="asking !== a.id"
                type="button"
                class="mt-2 text-xs font-medium text-indigo-700 hover:underline"
                @click="asking = a.id"
            >
                Posso cambiare questo acquisto?
            </button>
            <form
                v-else
                class="mt-2 space-y-2 rounded-lg bg-gray-50 p-3"
                @submit.prevent="submitVariation"
            >
                <p class="text-xs text-gray-600">
                    Chiedetecelo prima di acquistare: un acquisto diverso dal
                    previsto può richiedere un'autorizzazione dell'ente.
                </p>
                <textarea
                    v-model="variationForm.change"
                    rows="3"
                    placeholder="Che cosa vorreste acquistare al posto di questo, e perché"
                    class="block w-full rounded-md border-gray-300 text-sm"
                ></textarea>
                <p v-if="variationForm.errors.change" class="text-xs text-red-700">
                    {{ variationForm.errors.change }}
                </p>
                <MoneyInput
                    v-model="variationForm.estimated_amount"
                    placeholder="Importo stimato (facoltativo)"
                    :error="variationForm.errors.estimated_amount"
                />
                <div class="flex gap-2">
                    <button
                        type="submit"
                        :disabled="variationForm.processing"
                        class="rounded-md bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700"
                    >
                        Chiedi allo studio
                    </button>
                    <button
                        type="button"
                        class="rounded-md px-3 py-1.5 text-sm text-gray-600"
                        @click="asking = null"
                    >
                        Annulla
                    </button>
                </div>
            </form>
        </div>
    </section>

    <!-- Titoli tecnici -->
    <section
        v-if="reporting.technical.length"
        class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5"
    >
        <h2 class="text-base font-semibold text-gray-900">
            Autorizzazioni e certificazioni
        </h2>
        <ul class="mt-2 divide-y divide-gray-100 text-sm">
            <li v-for="t in reporting.technical" :key="t.id" class="py-2">
                <div class="flex flex-wrap justify-between gap-2">
                    <span class="font-medium text-gray-900">{{ t.name }}</span>
                    <span :class="t.is_done ? 'text-emerald-700' : 'text-amber-700'">
                        {{ t.status_label }}
                    </span>
                </div>
                <p v-if="t.explanation" class="text-xs text-gray-500">
                    {{ t.explanation }}
                </p>
            </li>
        </ul>
    </section>
</template>
