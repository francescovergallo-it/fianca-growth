<script setup>
/*
 * «La mia azienda».
 *
 * Il cliente carica la visura, controlla quello che è stato letto, completa
 * il resto e invia. È una proposta: la pagina lo dice prima del bottone, così
 * nessuno si aspetta che i dati cambino subito.
 */
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import ClientLayout from '@/Layouts/ClientLayout.vue';

const props = defineProps({
    companyName: { type: String, default: null },
    labels: { type: Object, required: true },
    current: { type: Object, required: true },
    values: { type: Object, required: true },
    pending: { type: Object, default: null },
    lastReview: { type: Object, default: null },
    reading: { type: Object, required: true },
});

const groups = [
    { title: 'Identità', fields: ['company_name', 'legal_form', 'vat_number', 'fiscal_code', 'rea_number', 'share_capital'] },
    { title: 'Attività', fields: ['ateco_code', 'ateco_description'] },
    { title: 'Sede legale', fields: ['registered_office_address', 'registered_office_city', 'registered_office_province'] },
    { title: 'Sede operativa', hint: 'Dove lavorate davvero, se è diversa dalla sede legale.', fields: ['address', 'city', 'province'] },
    { title: 'Contatti', fields: ['pec', 'sdi_code', 'contact_name', 'contact_email', 'contact_phone'] },
];

const wide = ['company_name', 'ateco_description', 'registered_office_address', 'address'];
const types = { pec: 'email', contact_email: 'email', contact_phone: 'tel' };
// Nei gruppi «Sede» il titolo dice già quale: qui basta «Indirizzo».
const label = (field) => {
    const text = props.labels[field];
    const short = text.includes(': ') ? text.split(': ')[1] : text;
    return short.charAt(0).toUpperCase() + short.slice(1);
};

const start = () => Object.fromEntries(Object.keys(props.labels).map((f) => [f, props.values[f] ?? '']));
const form = useForm(start());

const isChanged = (field) => (form[field] ?? '') !== (props.current[field] ?? '');
const changed = computed(() => Object.keys(props.labels).filter(isChanged));

const readFields = ref([]);
const missing = ref([]);
const message = ref('');
const failed = ref(false);
const busy = ref(false);
const fileInput = ref(null);

const willRead = computed(() => props.reading.enabled && props.reading.consent);

const upload = async (event) => {
    const file = event.target.files[0];
    if (!file) return;

    busy.value = true;
    message.value = '';
    missing.value = [];

    const body = new FormData();
    body.append('file', file);

    try {
        const { data } = await window.axios.post(route('client-area.profile.visura'), body, {
            headers: { 'X-Azienda': String(usePage().props.auth.user.client_id) },
        });
        failed.value = false;
        message.value = data.message;
        missing.value = data.missing;
        readFields.value = Object.keys(data.fields);
        Object.assign(form, data.fields);
    } catch (error) {
        failed.value = true;
        const status = error.response?.status;
        message.value =
            status === 413
                ? 'Il file è troppo grande.'
                : (error.response?.data?.errors?.file?.[0] ??
                  (status && status < 500 ? error.response?.data?.message : null) ??
                  'Il caricamento non è riuscito. Riprovate fra poco.');
    } finally {
        busy.value = false;
        fileInput.value.value = '';
    }
};

const submit = () =>
    form.post(route('client-area.profile.update'), {
        preserveScroll: 'errors',
        onSuccess: () => {
            readFields.value = [];
            missing.value = [];
            message.value = '';
            // La pagina torna con i valori ripuliti dal server.
            Object.assign(form, start());
            form.defaults();
        },
    });

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '');
</script>

<template>
    <Head title="La mia azienda" />

    <ClientLayout title="La mia azienda" :company-name="companyName">
        <form class="space-y-6" @submit.prevent="submit">
            <p v-if="pending" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                <strong class="font-semibold">In attesa di conferma.</strong>
                Avete inviato {{ pending.fields.length === 1 ? 'una modifica' : `${pending.fields.length} modifiche` }}
                il {{ formatDate(pending.submitted_at) }}. Potete ancora correggerle e inviarle di nuovo.
            </p>
            <div
                v-else-if="lastReview && lastReview.refused.length"
                class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
            >
                <p>
                    <strong class="font-semibold">Da rivedere:</strong>
                    {{ lastReview.refused.map((f) => labels[f]).join(', ') }}.
                </p>
                <p class="mt-1 whitespace-pre-line">{{ lastReview.note }}</p>
            </div>

            <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">Partite dalla visura</h2>
                <p class="mt-1 text-sm text-gray-700">
                    <template v-if="willRead">
                        Caricate la visura camerale: i dati si compilano da soli e voi li controllate.
                    </template>
                    <template v-else>
                        Caricate la visura camerale: la mettiamo tra i vostri documenti. I dati qui sotto si compilano a mano.
                    </template>
                </p>
                <p v-if="reading.enabled && !reading.consent && reading.can_consent" class="mt-1 text-sm text-gray-700">
                    Se volete che i dati si compilino da soli, serve il vostro consenso all'uso dell'intelligenza artificiale:
                    <Link :href="route('client-area.privacy.show')" class="font-medium text-indigo-700 underline">leggete e decidete qui</Link>.
                </p>

                <label
                    class="mt-4 inline-flex w-full cursor-pointer items-center justify-center rounded-lg border border-indigo-600 px-4 py-3 font-semibold text-indigo-700 transition focus-within:ring-2 focus-within:ring-indigo-600 focus-within:ring-offset-2 hover:bg-indigo-50 sm:w-auto"
                    :class="{ 'pointer-events-none opacity-60': busy }"
                >
                    {{ busy ? (willRead ? 'Lettura in corso, può volerci un minuto…' : 'Caricamento…') : 'Scegli la visura (PDF o foto)' }}
                    <input ref="fileInput" type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" :disabled="busy" @change="upload" />
                </label>

                <div aria-live="polite">
                    <p
                        v-if="message"
                        class="mt-3 rounded-lg p-3 text-sm"
                        :class="failed ? 'bg-amber-50 text-amber-900' : 'bg-green-50 text-green-900'"
                    >
                        {{ message }}
                        <span v-if="missing.length" class="mt-1 block">
                            Non trovati nella visura, da scrivere a mano: {{ missing.join(', ') }}.
                        </span>
                    </p>
                </div>
            </section>

            <fieldset
                v-for="group in groups"
                :key="group.title"
                class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5"
                :disabled="busy"
            >
                <legend class="sr-only">{{ group.title }}</legend>
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg" aria-hidden="true">{{ group.title }}</h2>
                <p v-if="group.hint" class="text-sm text-gray-600">{{ group.hint }}</p>

                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div v-for="field in group.fields" :key="field" :class="{ 'sm:col-span-2': wide.includes(field) }">
                        <label :for="field" class="block text-sm font-medium text-gray-700">
                            {{ label(field) }}
                            <span v-if="readFields.includes(field)" class="ml-1 text-xs font-medium text-indigo-700">letto dalla visura</span>
                            <span v-else-if="isChanged(field)" class="ml-1 text-xs font-medium text-amber-700">modificato</span>
                        </label>
                        <input
                            :id="field"
                            v-model="form[field]"
                            :type="types[field] ?? 'text'"
                            :inputmode="field === 'share_capital' ? 'decimal' : undefined"
                            :aria-invalid="form.errors[field] ? 'true' : undefined"
                            :aria-describedby="`${field}-aiuto`"
                            class="mt-1 block w-full rounded-lg border-gray-300 py-3 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        />
                        <div :id="`${field}-aiuto`">
                            <p v-if="form.errors[field]" class="mt-1 text-sm text-red-600">{{ form.errors[field] }}</p>
                            <p v-else-if="isChanged(field) && current[field]" class="mt-1 text-xs text-gray-500">
                                Oggi in scheda: {{ current[field] }}
                            </p>
                        </div>
                    </div>
                </div>
            </fieldset>

            <div class="space-y-3 rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <p class="text-sm text-gray-700">
                    Prima di usarli li controlliamo noi. Vi avvisiamo quando sono confermati.
                </p>
                <button
                    type="submit"
                    class="w-full rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50 sm:w-auto"
                    :disabled="form.processing || busy || (!changed.length && !pending)"
                >
                    Invia i dati
                </button>
            </div>
        </form>
    </ClientLayout>
</template>
