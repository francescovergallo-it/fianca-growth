<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    client: {
        type: Object,
        default: null,
    },
    mode: {
        type: String,
        required: true,
    },
    aiConsent: {
        type: Object,
        default: () => ({ granted: false, at: null, by: null }),
    },
});

const form = useForm({
    company_name: props.client?.company_name ?? '',
    company_size: props.client?.company_size ?? 'micro',

    // Chiusura dell'esercizio: serve al plafond de minimis della pesca, che
    // si conta a esercizi finanziari e non a mesi mobili. Vuoto = 31/12
    // assunto, e il calcolo lo dichiara.
    fiscal_year_end_day: props.client?.fiscal_year_end_day ?? '',
    fiscal_year_end_month: props.client?.fiscal_year_end_month ?? '',
    sector: props.client?.sector ?? '',
    vat_number: props.client?.vat_number ?? '',
    fiscal_code: props.client?.fiscal_code ?? '',
    legal_form: props.client?.legal_form ?? '',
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

const submit = () => {
    if (props.mode === 'edit') {
        form.put(route('clients.update', props.client.id));
        return;
    }

    form.post(route('clients.store'));
};
</script>

<template>
    <Head :title="mode === 'edit' ? 'Modifica Cliente' : 'Nuovo Cliente'" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ mode === 'edit' ? 'Modifica Cliente' : 'Nuovo Cliente' }}
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
                <form @submit.prevent="submit" class="space-y-4 rounded bg-white p-6 shadow">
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
                            <InputError class="mt-2" :message="form.errors.company_size" />
                        </div>
                        <div>
                            <InputLabel for="sector" value="Settore" />
                            <TextInput id="sector" v-model="form.sector" class="mt-1 block w-full" />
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

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <InputLabel for="address" value="Indirizzo" />
                            <TextInput id="address" v-model="form.address" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="form.errors.address" />
                        </div>
                        <div>
                            <InputLabel for="city" value="Citta" />
                            <TextInput id="city" v-model="form.city" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="form.errors.city" />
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
                                    Serve per inviare documenti interi (visura, bilanci, fatture in PDF)
                                    al servizio AI, perché un documento non si può mascherare. I testi
                                    delle richieste vengono comunque privati dei dati personali prima
                                    dell'invio, consenso o meno. Senza questo consenso l'estrazione
                                    automatica dei dati dalla visura non viene eseguita.
                                </span>
                            </span>
                        </label>
                        <p v-if="aiConsent.granted && aiConsent.at" class="mt-2 text-xs text-gray-500">
                            Registrato il {{ aiConsent.at }}<span v-if="aiConsent.by"> da {{ aiConsent.by }}</span>.
                        </p>
                        <InputError class="mt-2" :message="form.errors.ai_processing_consent" />
                    </div>

                    <div class="flex items-center gap-3">
                        <PrimaryButton :disabled="form.processing">
                            {{ mode === 'edit' ? 'Salva modifiche' : 'Crea cliente' }}
                        </PrimaryButton>
                        <Link :href="route('clients.index')" class="text-sm text-gray-600 hover:underline">Annulla</Link>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
