<script setup>
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    file: { type: Object, required: true },
    intakeId: { type: Number, required: true },
    clients: { type: Array, required: true },
    types: { type: Array, required: true },
    selected: { type: Boolean, default: false },
    ai: { type: Object, required: true },
});
defineEmits(['toggle']);

const FLAGS = {
    altra_azienda: 'Altra azienda?',
    azienda_non_assegnata: 'Azienda non tua',
    illeggibile: 'Illeggibile',
    tipo_discorde: 'Tipo dubbio',
    doppione: 'Doppione',
    versione_vecchia: 'Più vecchio di quello in archivio',
    forse_riservato: 'Forse riservato',
    senza_testo: 'Scansione o foto',
};
const MISSING = { azienda: 'azienda', tipo: 'tipo', data: 'data del documento', scadenza: 'scadenza', anno: 'anno' };
const FIELDS = ['client_id', 'document_type_id', 'grant_application_document_id', 'document_date', 'expires_at', 'has_no_expiry', 'reference_year'];

const pick = () => Object.fromEntries(FIELDS.map((field) => [field, props.file[field]]));
const values = reactive(pick());
const errors = ref({});
const busy = ref(false);
watch(() => props.file, () => Object.assign(values, pick()));

const type = computed(() => props.types.find((item) => item.id === values.document_type_id));
const isOpen = computed(() => ['da_confermare', 'da_riconoscere'].includes(props.file.status));
const outcome = computed(() => {
    if (props.file.status !== 'confermato') return 'Scartato';
    const practice = props.file.practice_code ? `pratica ${props.file.practice_code}` : 'solo in archivio';
    return `Confermato: ${[props.file.type_name, props.file.client_name, practice].filter(Boolean).join(', ')}`;
});
// Una scansione non riconosciuta va intera all'AI: prima la si apre.
const asking = ref(false);
const opened = ref(false);
const canSend = computed(() => props.file.can_open && props.ai.single.includes(props.file.id));
const sendWhole = () => {
    asking.value = false;
    busy.value = true;
    router.post(route('document-intakes.read-one', [props.intakeId, props.file.id]), {}, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => (busy.value = false),
    });
};
const id = (name) => `${name}_${props.file.id}`;

const send = (data) => {
    busy.value = true;
    router.patch(route('document-intakes.update', [props.intakeId, props.file.id]), data, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (errors.value = {}),
        onError: (found) => (errors.value = found),
        onFinish: () => (busy.value = false),
    });
};
const save = (field) => {
    if ((values[field] || null) !== (props.file[field] || null)) send({ [field]: values[field] === '' ? null : values[field] });
};
const confirm = () => {
    const dates = { document_date: values.document_date || null, expires_at: values.expires_at || null, has_no_expiry: values.has_no_expiry, reference_year: values.reference_year || null };
    const changed = Object.fromEntries(Object.entries(dates).filter(([field, value]) => value !== (props.file[field] || (field === 'has_no_expiry' ? false : null))));
    send({ ...changed, confirm: true });
};
</script>

<template>
    <li class="p-4 text-sm" :aria-busy="busy">
        <div class="flex items-start gap-3">
            <input
                v-if="isOpen"
                type="checkbox"
                :checked="selected"
                :aria-label="`Scegli ${file.filename}`"
                class="mt-1 rounded border-gray-300"
                @change="$emit('toggle')"
            />
            <div class="min-w-0 flex-1">
                <p class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <a
                        v-if="file.can_open"
                        :href="route('document-intakes.view', [intakeId, file.id])"
                        target="_blank"
                        rel="noopener"
                        class="break-all font-medium text-indigo-700 hover:underline"
                        >{{ file.filename }}</a
                    >
                    <span v-else class="break-all font-medium text-gray-900">{{ file.filename }}</span>
                    <span v-for="flag in file.flags" :key="flag" class="rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900">{{ FLAGS[flag] ?? flag }}</span>
                    <span v-if="file.reading" class="text-xs text-gray-600" role="status">Lettura AI in corso…</span>
                </p>
                <p v-if="file.folder_path" class="break-words text-xs text-gray-600">{{ file.folder_path }}</p>
                <p v-if="file.error" class="mt-1 text-gray-700">{{ file.error }}</p>

                <p v-if="!isOpen && file.status !== 'non_scaricato' && file.status !== 'non_ammesso'" class="mt-1 text-gray-700">
                    {{ outcome }}
                </p>

                <template v-if="isOpen">
                    <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label :for="id('client')" class="text-xs font-medium text-gray-700">Azienda</label>
                            <select :id="id('client')" v-model="values.client_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm" @change="save('client_id')">
                                <option :value="null">Scegli…</option>
                                <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                            </select>
                        </div>
                        <div>
                            <label :for="id('type')" class="text-xs font-medium text-gray-700">Tipo di documento</label>
                            <select :id="id('type')" v-model="values.document_type_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm" @change="save('document_type_id')">
                                <option :value="null">Scegli…</option>
                                <option v-for="item in types" :key="item.id" :value="item.id">{{ item.name }}</option>
                            </select>
                        </div>
                        <div>
                            <label :for="id('row')" class="text-xs font-medium text-gray-700">Pratica</label>
                            <select
                                :id="id('row')"
                                v-model="values.grant_application_document_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                @change="save('grant_application_document_id')"
                            >
                                <option :value="null">Solo in archivio</option>
                                <option v-for="row in file.rows" :key="row.id" :value="row.id">{{ row.label }}</option>
                            </select>
                        </div>
                        <div v-if="type?.requires_year">
                            <label :for="id('year')" class="text-xs font-medium text-gray-700">Anno a cui si riferisce</label>
                            <input
                                :id="id('year')"
                                v-model.number="values.reference_year"
                                type="number"
                                min="1900"
                                max="2100"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                @blur="save('reference_year')"
                            />
                            <InputError :message="errors.reference_year" />
                        </div>
                        <div v-if="type?.date_needed === 'expires_at'">
                            <label :for="id('expires')" class="text-xs font-medium text-gray-700">Scadenza scritta sul documento</label>
                            <input
                                :id="id('expires')"
                                v-model="values.expires_at"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                :disabled="values.has_no_expiry"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm disabled:bg-gray-100"
                                @blur="save('expires_at')"
                            />
                            <label class="mt-1 flex items-center gap-2 text-xs text-gray-700">
                                <input v-model="values.has_no_expiry" type="checkbox" class="rounded border-gray-300" @change="send({ has_no_expiry: values.has_no_expiry })" />
                                Non scade
                            </label>
                            <InputError :message="errors.expires_at" />
                        </div>
                        <div v-else>
                            <label :for="id('date')" class="text-xs font-medium text-gray-700">
                                Data del documento<template v-if="type && type.date_needed !== 'document_date'"> (se c'è)</template>
                            </label>
                            <input
                                :id="id('date')"
                                v-model="values.document_date"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                @blur="save('document_date')"
                            />
                            <InputError :message="errors.document_date" />
                        </div>
                    </div>
                    <InputError :message="errors.client_id || errors.document_type_id" />

                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                        <p class="min-w-0 flex-1 text-xs text-gray-600">
                            <strong v-if="file.missing.length" class="text-amber-800">Manca: {{ file.missing.map((item) => MISSING[item]).join(', ') }}. </strong>
                            {{ file.reasons.join(' ') }}
                        </p>
                        <SecondaryButton v-if="canSend" type="button" :disabled="busy" @click="asking = true">Leggi con l'AI</SecondaryButton>
                        <PrimaryButton type="button" class="disabled:cursor-not-allowed disabled:opacity-40" :disabled="busy || file.missing.some((item) => ['azienda', 'tipo'].includes(item))" @click="confirm">Conferma</PrimaryButton>
                    </div>
                </template>
            </div>
        </div>

        <Modal :show="asking" max-width="md" @close="asking = false">
            <div class="p-6 text-sm text-gray-800">
                <h3 class="break-words text-lg font-semibold text-gray-900">Mandare «{{ file.filename }}» a {{ ai.service }}?</h3>
                <p class="mt-2 font-medium">Verrà inviata intera: non mandare documenti d'identità, centrale rischi o estratti conto.</p>
                <p v-if="ai.max_eur" class="mt-2">Costa al massimo {{ ai.max_eur }} €.</p>
                <p class="mt-3">
                    <a :href="route('document-intakes.view', [intakeId, file.id])" target="_blank" rel="noopener" class="font-medium text-indigo-700 underline" @click="opened = true">Apri il file e controlla</a>
                </p>
                <div class="mt-5 flex justify-end gap-2">
                    <SecondaryButton @click="asking = false">Annulla</SecondaryButton>
                    <PrimaryButton type="button" class="disabled:cursor-not-allowed disabled:opacity-40" :disabled="!opened" @click="sendWhole">Invia</PrimaryButton>
                </div>
            </div>
        </Modal>
    </li>
</template>
