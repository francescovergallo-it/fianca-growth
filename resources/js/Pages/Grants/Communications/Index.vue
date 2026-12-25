<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PracticeNav from '@/Components/PracticeNav.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    communications: { type: Array, required: true },
    integrations: { type: Array, required: true },
    directions: { type: Object, required: true },
    channels: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flash = computed(() => page.props.flash ?? {});
const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : '—');

const form = useForm({
    direction: 'ricevuta',
    channel: 'pec',
    communicated_at: '',
    counterpart: '',
    subject: '',
    protocol_number: '',
    notes: '',
    reply_due_at: '',
    files: [],
});
const FIELDS = ['direction', 'channel', 'communicated_at', 'counterpart', 'subject', 'protocol_number', 'notes', 'reply_due_at'];

/** null: chiuso; 'new': nuova; altrimenti la riga che si corregge. */
const editing = ref(null);

const open = (row = null) => {
    form.reset();
    form.clearErrors();
    if (row) {
        FIELDS.forEach((field) => (form[field] = row[field] ?? ''));
    }
    editing.value = row ?? 'new';
};

const save = () =>
    form.post(
        editing.value === 'new'
            ? route('grant-applications.communications.store', props.application.id)
            : route('grant-applications.communications.update', [props.application.id, editing.value.id]),
        { preserveScroll: true, forceFormData: true, onSuccess: () => (editing.value = null) },
    );

const replied = (row) => router.post(route('grant-applications.communications.replied', [props.application.id, row.id]), {}, { preserveScroll: true });
const remove = (row) => {
    if (confirm(`Eliminare «${row.subject}»${row.files.length ? ' e i suoi allegati' : ''}? Non si può recuperare.`)) {
        router.delete(route('grant-applications.communications.destroy', [props.application.id, row.id]), { preserveScroll: true });
    }
};
/** Gli allegati di quella aperta, sempre aggiornati dopo un'eliminazione. */
const currentFiles = computed(() => props.communications.find((row) => row.id === editing.value?.id)?.files ?? []);
const removeFile = (file) => {
    if (confirm(`Eliminare l'allegato «${file.name}»? Non si può recuperare.`)) {
        router.delete(route('grant-applications.communications.files.destroy', [props.application.id, editing.value.id, file.id]), { preserveScroll: true, preserveState: true });
    }
};
const fileErrors = computed(() => Object.entries(form.errors).filter(([key]) => key.startsWith('files')).map(([, message]) => message).join(' '));
</script>

<template>
    <Head title="Comunicazioni" />

    <AuthenticatedLayout>
        <template #header>
            <PracticeNav :application="application" current="grant-applications.communications.index" />
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <p v-if="flash.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200">{{ flash.success }}</p>
                <p v-if="flash.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200">{{ flash.error }}</p>

                <div class="flex flex-wrap items-start justify-between gap-3">
                    <p class="max-w-2xl text-sm text-gray-700">
                        PEC, email e protocolli scambiati con l'ente. È un registro dello studio: il cliente non lo vede e Growth non spedisce niente da qui.
                    </p>
                    <PrimaryButton v-if="can.manage && editing === null" type="button" @click="open()">Registra una comunicazione</PrimaryButton>
                </div>

                <form v-if="editing !== null" class="grid gap-4 rounded-lg bg-white p-6 shadow-sm sm:grid-cols-2" @submit.prevent="save">
                    <h3 class="text-base font-semibold text-gray-900 sm:col-span-2">{{ editing === 'new' ? 'Nuova comunicazione' : 'Modifica la comunicazione' }}</h3>
                    <div>
                        <InputLabel for="direction" value="Ricevuta o inviata" />
                        <select id="direction" v-model="form.direction" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option v-for="(label, value) in directions" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel for="channel" value="Come" />
                        <select id="channel" v-model="form.channel" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option v-for="(label, value) in channels" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel for="communicated_at" value="Data" />
                        <TextInput id="communicated_at" v-model="form.communicated_at" type="date" min="1900-01-01" max="9999-12-31" required class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.communicated_at" />
                    </div>
                    <div>
                        <InputLabel for="protocol_number" value="Protocollo (se c'è)" />
                        <TextInput id="protocol_number" v-model="form.protocol_number" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.protocol_number" />
                    </div>
                    <div class="sm:col-span-2">
                        <InputLabel for="subject" value="Oggetto" />
                        <TextInput id="subject" v-model="form.subject" required class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.subject" />
                    </div>
                    <div>
                        <InputLabel for="counterpart" :value="form.direction === 'ricevuta' ? 'Da chi' : 'A chi'" />
                        <TextInput id="counterpart" v-model="form.counterpart" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.counterpart" />
                    </div>
                    <div>
                        <InputLabel for="reply_due_at" value="Rispondere entro (facoltativo)" />
                        <TextInput id="reply_due_at" v-model="form.reply_due_at" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.reply_due_at" />
                    </div>
                    <div class="sm:col-span-2">
                        <InputLabel for="communication_notes" value="Note" />
                        <textarea id="communication_notes" v-model="form.notes" rows="3" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"></textarea>
                        <InputError class="mt-1" :message="form.errors.notes" />
                    </div>
                    <div v-if="currentFiles.length" class="text-sm sm:col-span-2">
                        <p class="font-medium text-gray-700">Allegati già caricati</p>
                        <ul class="mt-1 space-y-1">
                            <li v-for="file in currentFiles" :key="file.id" class="flex flex-wrap items-center justify-between gap-3">
                                <span class="min-w-0 break-all text-gray-900">{{ file.name }}</span>
                                <button type="button" class="font-medium text-rose-700 underline" :aria-label="`Elimina l'allegato ${file.name}`" @click="removeFile(file)">Elimina</button>
                            </li>
                        </ul>
                    </div>
                    <div class="sm:col-span-2">
                        <InputLabel for="communication_files" :value="editing === 'new' ? 'Allegati (fino a 10)' : 'Aggiungi allegati (fino a 10)'" />
                        <input id="communication_files" type="file" multiple class="mt-1 block w-full text-sm" @change="form.files = [...$event.target.files]" />
                        <InputError class="mt-1" :message="fileErrors" />
                    </div>
                    <div class="flex gap-3 sm:col-span-2">
                        <PrimaryButton :disabled="form.processing">Salva</PrimaryButton>
                        <SecondaryButton type="button" @click="editing = null">Annulla</SecondaryButton>
                    </div>
                </form>

                <p v-if="!communications.length" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">Nessuna comunicazione registrata.</p>
                <ul v-else class="divide-y divide-gray-200 rounded-lg bg-white shadow-sm">
                    <li v-for="row in communications" :key="row.id" class="flex flex-wrap items-start justify-between gap-4 p-5">
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="text-gray-600">
                                {{ formatDate(row.communicated_at) }} · {{ row.channel_label }} {{ row.direction_label.toLowerCase() }}
                                <template v-if="row.counterpart">{{ row.direction === 'ricevuta' ? 'da' : 'a' }} {{ row.counterpart }}</template>
                                <template v-if="row.protocol_number"> · prot. {{ row.protocol_number }}</template>
                            </p>
                            <p class="mt-1 text-base font-medium text-gray-900">{{ row.subject }}</p>
                            <p v-if="row.notes" class="mt-1 whitespace-pre-line text-gray-700">{{ row.notes }}</p>
                            <p v-if="row.reply_due_at" class="mt-1" :class="row.is_overdue ? 'font-semibold text-rose-700' : 'text-gray-700'">
                                <template v-if="row.replied_at">Risposta data il {{ formatDate(row.replied_at) }}</template>
                                <template v-else>{{ row.is_overdue ? 'Termine passato il' : 'Rispondere entro il' }} {{ formatDate(row.reply_due_at) }}</template>
                            </p>
                            <ul v-if="row.files.length" class="mt-2 flex flex-wrap gap-x-4 gap-y-1">
                                <li v-for="file in row.files" :key="file.id">
                                    <a :href="route('grant-applications.communications.download', [application.id, row.id, file.id])" class="break-all text-indigo-700 underline">{{ file.name }}</a>
                                </li>
                            </ul>
                        </div>
                        <div v-if="can.manage" class="flex flex-wrap gap-2">
                            <SecondaryButton v-if="row.reply_due_at" type="button" @click="replied(row)">{{ row.replied_at ? 'Riapri' : 'Ho risposto' }}</SecondaryButton>
                            <SecondaryButton type="button" @click="open(row)">Modifica</SecondaryButton>
                            <DangerButton type="button" @click="remove(row)">Elimina</DangerButton>
                        </div>
                    </li>
                </ul>

                <section v-if="integrations.length" class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-900">Richieste di integrazione</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Si lavorano in
                        <Link :href="route('grant-applications.dossier.index', { grantApplication: application.id, scheda: 'integrazioni' })" class="text-indigo-700 underline">Acquisti e variazioni</Link>.
                    </p>
                    <ul class="mt-3 space-y-1 text-sm text-gray-800">
                        <li v-for="row in integrations" :key="row.id">
                            {{ formatDate(row.received_at) }} · {{ row.subject || 'Integrazione' }} · {{ row.status_label }}
                            <template v-if="row.due_date"> · entro il {{ formatDate(row.due_date) }}</template>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
