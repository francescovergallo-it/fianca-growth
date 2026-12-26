<script setup>
import AtecoNames from '@/Components/AtecoNames.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SaveBar from '@/Components/SaveBar.vue';
import { useUnsavedChanges } from '@/Components/useUnsavedChanges';
import TextInput from '@/Components/TextInput.vue';
import VisuraOwners from '@/Components/VisuraOwners.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: {
        type: Object,
        default: null,
    },
    mode: {
        type: String,
        required: true,
    },
    secondaryAteco: { type: Array, default: () => [] },
    headcount: { type: Object, default: () => ({ count: null, on: null, source: null }) },
    sizeLimits: { type: Object, default: () => ({}) },
    aiConsent: {
        type: Object,
        default: () => ({ granted: false, at: null, by: null }),
    },
});

const form = useForm({
    company_name: props.client?.company_name ?? '',
    company_size: props.client?.company_size ?? 'micro',
    employees_count: props.headcount.count ?? '',
    employees_counted_on: props.headcount.on ?? '',
    employees_source: props.headcount.source ?? 'manuale',

    // Chiusura dell'esercizio: serve al plafond de minimis della pesca, che
    // si conta a esercizi finanziari e non a mesi mobili. Vuoto = 31/12
    // assunto, e il calcolo lo dichiara.
    fiscal_year_end_day: props.client?.fiscal_year_end_day ?? '',
    fiscal_year_end_month: props.client?.fiscal_year_end_month ?? '',
    sector: props.client?.sector ?? '',
    vat_number: props.client?.vat_number ?? '',
    fiscal_code: props.client?.fiscal_code ?? '',
    legal_form: props.client?.legal_form ?? '',
    rea_number: props.client?.rea_number ?? '',
    share_capital: props.client?.share_capital ?? '',
    ateco_code: props.client?.ateco_code ?? '',
    ateco_description: props.client?.ateco_description ?? '',
    secondary_ateco: props.secondaryAteco.map((c) => c.code).join(', '),
    activity_summary: props.client?.activity_summary ?? '',
    owners: [],
    registered_office_address: props.client?.registered_office_address ?? '',
    registered_office_city: props.client?.registered_office_city ?? '',
    registered_office_province: props.client?.registered_office_province ?? '',
    pec: props.client?.pec ?? '',
    visura: null,
    address: props.client?.address ?? '',
    city: props.client?.city ?? '',
    province: props.client?.province ?? '',
    google_drive_folder_id: props.client?.google_drive_folder_id ?? '',
    contact_name: props.client?.contact_name ?? '',
    contact_email: props.client?.contact_email ?? '',
    notification_email: props.client?.notification_email ?? '',
    sdi_code: props.client?.sdi_code ?? '',
    contact_phone: props.client?.contact_phone ?? '',
    notes: props.client?.notes ?? '',
    is_multi_site: props.client?.is_multi_site ?? false,
    sites_count: props.client?.sites_count ?? 1,
    ai_processing_consent: props.aiConsent?.granted ?? false,
});

/*
 * La visura: si legge, riempie il modulo e si ferma lì. Salva la persona,
 * dopo aver guardato. In modifica vale il consenso già registrato: la casella
 * appena spuntata non lo è finché non si salva.
 */
const canRead = computed(() =>
    props.mode === 'edit' ? props.aiConsent.granted : form.ai_processing_consent,
);
const reading = ref(false);
const readError = ref('');
const readDone = ref(null);

// Quello che è già scritto non si copre: la proposta resta accanto, da scegliere.
const suggested = ref({});
const absent = ref([]);
const atecoNames = ref(props.secondaryAteco);
const useSuggested = (field) => {
    form[field] = suggested.value[field];
    delete suggested.value[field];
};

const day = (value) => (value ? new Date(`${value}T00:00:00`).toLocaleDateString('it-IT') : '');
const readHeadcount = ref(null);
const useHeadcount = () => {
    form.employees_count = readHeadcount.value.count;
    form.employees_counted_on = readHeadcount.value.on ?? '';
    form.employees_source = 'visura';
    readHeadcount.value = null;
};
const applyHeadcount = (structure) => {
    readHeadcount.value = null;
    if (structure.employees_count === null) return 0;
    readHeadcount.value = { count: structure.employees_count, on: structure.employees_counted_on };
    // Un numero scritto a mano, o di una visura più recente, non si copre.
    const newer = (structure.employees_counted_on ?? '') > (form.employees_counted_on ?? '');
    if (form.employees_count === '' || (form.employees_source === 'visura' && newer)) useHeadcount();
    else if (Number(form.employees_count) === structure.employees_count && (form.employees_counted_on || null) === structure.employees_counted_on) readHeadcount.value = null;
    return 1;
};

const tooMany = computed(() => {
    const limit = props.sizeLimits[form.company_size];
    return limit && form.employees_count !== '' && Number(form.employees_count) >= limit ? limit : null;
});

const applyStructure = (structure) => {
    let count = applyHeadcount(structure);
    suggested.value = {};
    for (const field of ['sector', 'activity_summary']) {
        if (!structure[field]) continue;
        count++;
        if (!form[field]) form[field] = structure[field];
        else if (form[field] !== structure[field]) suggested.value[field] = structure[field];
    }
    const own = form.secondary_ateco.split(/[\s,;]+/).filter(Boolean);
    const codes = structure.ateco.map((c) => c.code);
    form.secondary_ateco = [...new Set([...own, ...codes])].filter((code) => code !== form.ateco_code).join(', ');
    atecoNames.value = [...atecoNames.value, ...structure.ateco].filter((c, i, all) => all.findIndex((o) => o.code === c.code) === i);
    form.owners = structure.owners.map((o) => ({
        ...o,
        percent: o.percent === null ? '' : String(o.percent).replace('.', ','),
        picked: o.kind === 'persona' || o.percent !== null,
    }));
    absent.value = structure.absent;
    return count + codes.length + structure.owners.length;
};

const readVisura = async (event) => {
    const file = event.target.files[0];
    if (!file) return;

    reading.value = true;
    readError.value = '';
    readDone.value = null;

    const body = new FormData();
    body.append('file', file);
    if (props.client) {
        body.append('client_id', props.client.id);
    } else {
        body.append('ai_processing_consent', '1');
    }

    try {
        const { data } = await window.axios.post(route('clients.visura.read'), body);

        // Quello che la visura cambia rispetto a ciò che c'era, si dice.
        const replaced = Object.keys(data.fields).filter(
            (field) => form[field] && form[field] !== data.fields[field],
        );
        Object.assign(form, data.fields);

        // La sede operativa parte uguale alla legale, se non è già scritta.
        if (!form.address && !form.city) {
            form.address = data.fields.registered_office_address ?? '';
            form.city = data.fields.registered_office_city ?? '';
            form.province = data.fields.registered_office_province ?? '';
        }

        form.visura = file;
        const extra = data.structure ? applyStructure(data.structure) : 0;
        const missing = [...data.missing];
        if (data.structure && !data.structure.owners.length) missing.push('Amministratori e soci');
        if (data.structure && !data.structure.activity_summary) missing.push('Di che cosa si occupa');
        if (data.structure && data.structure.employees_count === null) missing.push('Addetti');
        readDone.value = {
            count: Object.keys(data.fields).length + extra,
            missing,
            replaced: replaced.length,
            unknown: data.structure?.unknown_ateco ?? [],
        };
    } catch (error) {
        const status = error.response?.status;
        readError.value =
            status === 413
                ? 'Il file è troppo grande.'
                : (Object.values(error.response?.data?.errors ?? {})[0]?.[0] ??
                  (status && status < 500 ? error.response?.data?.message : null) ??
                  'La lettura non è riuscita. Riprova, o compila a mano.');
    } finally {
        reading.value = false;
        event.target.value = '';
    }
};

// Partono solo i soci spuntati.
const payload = (data) => ({ ...data, owners: data.owners.filter((o) => o.picked).map(({ picked, percent_computed, ...o }) => o) });

const { saving } = useUnsavedChanges(form);

const submit = () => {
    saving();
    if (props.mode !== 'edit') {
        form.transform(payload).post(route('clients.store'));
        return;
    }

    // Con un file allegato serve un invio multipart, che PHP legge solo in POST.
    if (form.visura) {
        form.transform((data) => ({ ...payload(data), _method: 'put' })).post(route('clients.update', props.client.id));
        return;
    }

    form.transform(payload).put(route('clients.update', props.client.id));
};
</script>

<template>
    <Head :title="mode === 'edit' ? 'Modifica Cliente' : 'Nuovo Cliente'" />

    <AuthenticatedLayout>
        <SaveBar
            form-id="client-form"
            :title="mode === 'edit' ? `Modifica ${client.company_name}` : 'Nuovo cliente'"
            :label="mode === 'edit' ? 'Salva modifiche' : 'Crea cliente'"
            :form="form"
            :disabled="reading"
        >
            <Link :href="route('clients.index')" class="text-sm text-gray-700 underline">Annulla</Link>
        </SaveBar>

        <div class="py-8">
            <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
                <form id="client-form" @submit.prevent="submit" class="space-y-4 rounded bg-white p-6 shadow">
                    <div class="rounded border border-gray-200 bg-gray-50 p-4">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input
                                v-model="form.ai_processing_consent"
                                type="checkbox"
                                class="mt-0.5 rounded border-gray-300"
                            />
                            <span>
                                <strong>Consenso al trattamento tramite intelligenza artificiale</strong>
                                <span class="mt-1 block text-gray-600">
                                    Senza l'autorizzazione dell'azienda l'intelligenza artificiale non
                                    lavora sulla sua pratica: né sui documenti (visura, bilanci, fatture
                                    in PDF) né sui testi. I dati si scrivono a mano. Spunta solo se
                                    l'azienda ha detto sì.
                                </span>
                            </span>
                        </label>
                        <p v-if="aiConsent.granted && aiConsent.at" class="mt-2 text-xs text-gray-500">
                            Registrato il {{ aiConsent.at }}<span v-if="aiConsent.by"> da {{ aiConsent.by }}</span>.
                        </p>
                        <InputError class="mt-2" :message="form.errors.ai_processing_consent" />
                    </div>

                    <div class="rounded border border-gray-200 p-4">
                        <p class="text-sm font-semibold text-gray-900">Compila dalla visura camerale</p>
                        <p class="mt-1 text-sm text-gray-600">
                            Carica il PDF: i dati si scrivono nel modulo, tu li controlli e salvi. Il file finisce fra i documenti del cliente.
                        </p>
                        <label
                            class="mt-3 inline-flex items-center rounded border px-4 py-2 text-sm font-medium focus-within:ring-2 focus-within:ring-blue-600 focus-within:ring-offset-2"
                            :class="canRead && !reading ? 'cursor-pointer border-blue-600 text-blue-700 hover:bg-blue-50' : 'cursor-not-allowed border-gray-300 text-gray-400'"
                        >
                            {{ reading ? 'Lettura in corso, può volerci un minuto…' : 'Scegli la visura (PDF o foto)' }}
                            <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" :disabled="!canRead || reading" @change="readVisura" />
                        </label>
                        <p v-if="!canRead" class="mt-2 text-xs text-gray-500">
                            {{ mode === 'edit' ? 'Prima registra il consenso qui sopra e salva.' : 'Prima serve il consenso dell\'azienda: la casella qui sopra.' }}
                        </p>
                        <div aria-live="polite">
                            <p v-if="readDone" class="mt-3 rounded bg-green-50 p-3 text-sm text-green-900">
                                {{ readDone.count }} dati letti da {{ form.visura?.name }}. Controllali prima di salvare.
                                <span v-if="readDone.replaced" class="block">{{ readDone.replaced === 1 ? 'Un dato che c\'era è stato sostituito.' : `${readDone.replaced} dati che c'erano sono stati sostituiti.` }}</span>
                                <span v-if="readDone.unknown.length" class="block">Codici ATECO letti ma non presenti nell'archivio Istat, da controllare: {{ readDone.unknown.join(', ') }}.</span>
                                <span v-if="readDone.missing.length" class="block">Non trovati, da scrivere a mano: {{ readDone.missing.join(', ') }}.</span>
                            </p>
                            <p v-if="readError" class="mt-3 rounded bg-amber-50 p-3 text-sm text-amber-900">{{ readError }}</p>
                        </div>
                        <InputError class="mt-2" :message="form.errors.visura" />
                    </div>

                    <div>
                        <InputLabel for="company_name" value="Ragione sociale" />
                        <TextInput id="company_name" v-model="form.company_name" class="mt-1 block w-full" required />
                        <InputError class="mt-2" :message="form.errors.company_name" />
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <InputLabel for="company_size" value="Dimensione" />
                            <select id="company_size" v-model="form.company_size" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                                <option value="micro">Micro</option>
                                <option value="piccola">Piccola</option>
                                <option value="media">Media</option>
                                <option value="startup">Startup</option>
                            </select>
                            <p v-if="tooMany" role="status" class="mt-2 rounded bg-amber-50 p-3 text-sm text-amber-900">
                                Una {{ form.company_size }} ha meno di {{ tooMany }} occupati, e qui gli addetti sono {{ form.employees_count }}. Verifica la dimensione: contano anche fatturato, totale di bilancio e imprese collegate.
                            </p>
                            <InputError class="mt-2" :message="form.errors.company_size" />
                        </div>
                        <div>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <InputLabel for="employees_count" value="Addetti" />
                                    <TextInput id="employees_count" v-model="form.employees_count" type="number" min="0" step="1" class="mt-1 block w-full" @input="form.employees_source = 'manuale'" />
                                </div>
                                <div>
                                    <InputLabel for="employees_counted_on" value="Alla data" />
                                    <TextInput id="employees_counted_on" v-model="form.employees_counted_on" type="date" max="9999-12-31" class="mt-1 block w-full" @input="form.employees_source = 'manuale'" />
                                </div>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">Il totale dell'impresa scritto in visura. Non sono le ULA, che stanno nei bilanci del profilo aziendale.</p>
                            <p v-if="readHeadcount" class="mt-1 text-sm text-gray-700">
                                Dalla visura: {{ readHeadcount.count }}<template v-if="readHeadcount.on"> al {{ day(readHeadcount.on) }}</template>.
                                <button type="button" class="font-medium text-blue-700 underline" @click="useHeadcount">Usa questo</button>
                            </p>
                            <InputError class="mt-2" :message="form.errors.employees_count || form.errors.employees_counted_on" />
                        </div>
                        <div>
                            <InputLabel for="sector" value="Settore" />
                            <TextInput id="sector" v-model="form.sector" class="mt-1 block w-full" />
                            <p v-if="suggested.sector" class="mt-1 text-sm text-gray-700">
                                Dalla visura: {{ suggested.sector }}.
                                <button type="button" class="font-medium text-blue-700 underline" @click="useSuggested('sector')">Usa questo</button>
                            </p>
                            <InputError class="mt-2" :message="form.errors.sector" />
                        </div>
                        <div>
                            <InputLabel value="Chiusura dell'esercizio" />
                            <div class="mt-1 flex items-center gap-2">
                                <TextInput
                                    id="fiscal_year_end_day"
                                    v-model="form.fiscal_year_end_day"
                                    type="number"
                                    min="1"
                                    max="31"
                                    placeholder="31"
                                    class="block w-20"
                                />
                                <span class="text-sm text-gray-500">/</span>
                                <TextInput
                                    id="fiscal_year_end_month"
                                    v-model="form.fiscal_year_end_month"
                                    type="number"
                                    min="1"
                                    max="12"
                                    placeholder="12"
                                    class="block w-20"
                                />
                            </div>
                            <p class="mt-1 text-xs text-gray-500">
                                Da compilare solo se l'esercizio non chiude il
                                31 dicembre. Cambia il periodo del plafond de
                                minimis per la pesca, che si conta su tre
                                esercizi finanziari e non su 36 mesi.
                            </p>
                            <InputError
                                class="mt-2"
                                :message="
                                    form.errors.fiscal_year_end_day ||
                                    form.errors.fiscal_year_end_month
                                "
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <InputLabel for="vat_number" value="Partita IVA" />
                                <TextInput id="vat_number" v-model="form.vat_number" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.vat_number" />
                            </div>
                            <div>
                                <InputLabel for="fiscal_code" value="Codice fiscale" />
                                <TextInput id="fiscal_code" v-model="form.fiscal_code" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.fiscal_code" />
                            </div>
                            <div>
                                <InputLabel for="legal_form" value="Forma giuridica" />
                                <TextInput id="legal_form" v-model="form.legal_form" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.legal_form" />
                            </div>
                            <div>
                                <InputLabel for="rea_number" value="Numero REA" />
                                <TextInput id="rea_number" v-model="form.rea_number" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.rea_number" />
                            </div>
                            <div>
                                <InputLabel for="share_capital" value="Capitale sociale" />
                                <TextInput id="share_capital" v-model="form.share_capital" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.share_capital" />
                            </div>
                            <div>
                                <InputLabel for="pec" value="PEC" />
                                <TextInput id="pec" v-model="form.pec" class="mt-1 block w-full" type="email" />
                                <InputError class="mt-2" :message="form.errors.pec" />
                            </div>
                            <div>
                                <InputLabel for="ateco_code" value="Codice ATECO" />
                                <TextInput id="ateco_code" v-model="form.ateco_code" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.ateco_code" />
                            </div>
                            <div>
                                <InputLabel for="ateco_description" value="Descrizione attività" />
                                <TextInput id="ateco_description" v-model="form.ateco_description" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.ateco_description" />
                            </div>
                    </div>

                    <div>
                        <InputLabel for="secondary_ateco" value="Altri codici ATECO" />
                        <TextInput id="secondary_ateco" v-model="form.secondary_ateco" class="mt-1 block w-full" placeholder="Per esempio 43.21.01, 43.22.01" />
                        <p class="mt-1 text-xs text-gray-500">Le attività secondarie, separate da una virgola. Contano anche loro quando si cercano i bandi adatti.</p>
                        <AtecoNames :codes="atecoNames.filter((c) => form.secondary_ateco.includes(c.code))" />
                        <InputError class="mt-2" :message="form.errors.secondary_ateco" />
                    </div>

                    <div>
                        <InputLabel for="activity_summary" value="Di che cosa si occupa" />
                        <textarea id="activity_summary" v-model="form.activity_summary" rows="4" maxlength="3000" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                        <p v-if="suggested.activity_summary" class="mt-1 text-sm text-gray-700">
                            Dalla visura: {{ suggested.activity_summary }}
                            <button type="button" class="font-medium text-blue-700 underline" @click="useSuggested('activity_summary')">Usa questo</button>
                        </p>
                        <InputError class="mt-2" :message="form.errors.activity_summary" />
                    </div>

                    <VisuraOwners v-if="form.owners.length" :owners="form.owners" :absent="absent" :errors="form.errors" />

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                            <div>
                                <InputLabel for="registered_office_address" value="Sede legale: indirizzo" />
                                <TextInput id="registered_office_address" v-model="form.registered_office_address" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.registered_office_address" />
                            </div>
                            <div>
                                <InputLabel for="registered_office_city" value="Città" />
                                <TextInput id="registered_office_city" v-model="form.registered_office_city" class="mt-1 block w-full" />
                                <InputError class="mt-2" :message="form.errors.registered_office_city" />
                            </div>
                            <div>
                                <InputLabel for="registered_office_province" value="Provincia" />
                                <TextInput id="registered_office_province" v-model="form.registered_office_province" class="mt-1 block w-full" maxlength="5" />
                                <InputError class="mt-2" :message="form.errors.registered_office_province" />
                            </div>
                    </div>

                    <div>
                        <InputLabel for="google_drive_folder_id" value="ID cartella Google Drive visura" />
                        <TextInput
                            id="google_drive_folder_id"
                            v-model="form.google_drive_folder_id"
                            class="mt-1 block w-full"
                            placeholder="Incolla ID cartella (es. 1AbCdEf...)"
                        />
                        <p class="mt-1 text-xs text-gray-500">
                            In creazione cliente, se valorizzato, il sistema prova a leggere la visura e precompilare automaticamente anagrafica (P.IVA, REA, PEC, sede, ecc.).
                        </p>
                        <InputError class="mt-2" :message="form.errors.google_drive_folder_id" />
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                        <div>
                            <InputLabel for="address" value="Sede operativa: indirizzo" />
                            <TextInput id="address" v-model="form.address" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="form.errors.address" />
                        </div>
                        <div>
                            <InputLabel for="city" value="Città" />
                            <TextInput id="city" v-model="form.city" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="form.errors.city" />
                        </div>
                        <div>
                            <InputLabel for="province" value="Provincia" />
                            <TextInput id="province" v-model="form.province" maxlength="5" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="form.errors.province" />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <InputLabel for="contact_name" value="Referente" />
                            <TextInput id="contact_name" v-model="form.contact_name" class="mt-1 block w-full" />
                        </div>
                        <div>
                            <InputLabel for="contact_email" value="Email referente" />
                            <TextInput id="contact_email" v-model="form.contact_email" type="email" class="mt-1 block w-full" />
                        </div>
                    </div>

                    <div>
                        <InputLabel for="notification_email" value="Email notifiche/report cliente" />
                        <TextInput id="notification_email" v-model="form.notification_email" type="email" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="form.errors.notification_email" />
                    </div>

                    <div>
                        <InputLabel for="sdi_code" value="Codice univoco SDI" />
                        <TextInput
                            id="sdi_code"
                            v-model="form.sdi_code"
                            class="mt-1 block w-full"
                            maxlength="20"
                            placeholder="7 caratteri, es. ABC1234"
                        />
                        <InputError class="mt-2" :message="form.errors.sdi_code" />
                    </div>


                    <div class="flex items-center gap-3">
                        <PrimaryButton :disabled="form.processing || reading">
                            {{ mode === 'edit' ? 'Salva modifiche' : 'Crea cliente' }}
                        </PrimaryButton>
                        <Link :href="route('clients.index')" class="text-sm text-gray-600 hover:underline">Annulla</Link>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
