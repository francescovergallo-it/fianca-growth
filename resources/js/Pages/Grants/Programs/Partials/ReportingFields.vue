<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import SourceNote from './SourceNote.vue';

const props = defineProps({
    form: { type: Object, required: true },
    options: { type: Object, required: true },
    program: { type: Object, default: null },
});

const form = props.form;

const selectClasses = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm';

/*
 * Due domande indipendenti al posto di una scelta unica: «si può variare nella
 * stessa categoria?» e «resta il vincolo al preventivo?» possono valere insieme.
 */
const SAME = 'vincolo_categoria';
const QUOTE = 'vincolo_dettaglio_preventivo';
const BOTH = 'vincolo_categoria_preventivo';
const OTHER = 'altro';

const toConstraint = (same, quote) => {
    if (same && quote) return BOTH;
    if (same) return SAME;

    return quote ? QUOTE : OTHER;
};

const sameCategory = computed({
    get: () => [SAME, BOTH].includes(form.spending_constraint),
    set: (value) => {
        form.spending_constraint = toConstraint(value, quoteBound.value);
    },
});

const quoteBound = computed({
    get: () => [QUOTE, BOTH].includes(form.spending_constraint),
    set: (value) => {
        form.spending_constraint = toConstraint(sameCategory.value, value);
    },
});

const variationText = computed(
    () =>
        ({
            [SAME]: 'Dentro la stessa categoria si può cambiare acquisto senza chiederlo.',
            [QUOTE]: 'Ogni cambio rispetto al preventivo va chiesto.',
            [BOTH]: 'Si può variare nella stessa categoria, ma il cambio va chiesto con il nuovo preventivo.',
            [OTHER]: 'Nessuna delle due: spiega sotto la regola. Intanto Growth chiede una variazione per ogni cambio.',
        })[form.spending_constraint],
);

// ------------------------------------------------- modello di liberatoria

const fileInput = ref(null);
const fileError = ref('');
const uploading = ref(false);

// preserveState: le modifiche non ancora salvate nel resto del modulo restano.
const send = (method, data = {}) => {
    fileError.value = '';
    uploading.value = true;
    router.visit(
        route(
            method === 'post' ? 'grant-programs.release-model.store' : 'grant-programs.release-model.destroy',
            props.program.id,
        ),
        {
            method,
            data,
            forceFormData: method === 'post',
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => {
                fileError.value = errors.file ?? 'Il file non è stato caricato.';
            },
            onFinish: () => {
                uploading.value = false;
                if (fileInput.value) fileInput.value.value = '';
            },
        },
    );
};

const upload = (event) => {
    const file = event.target.files[0];
    if (file) send('post', { file });
};
</script>

<template>
    <div class="space-y-5 rounded-lg bg-white p-6 shadow-sm">
        <div>
            <h3 class="text-base font-semibold text-gray-800">Regole di rendicontazione</h3>
            <p class="text-sm text-gray-500">
                Valgono per tutte le pratiche di questo bando. «Non letto» non è «no»: finché un campo resta
                così, il controllo che lo usa dice «non verificato».
            </p>
        </div>

        <fieldset>
            <legend class="text-sm font-medium text-gray-700">Spese pagate in parte</legend>
            <label class="mt-2 flex items-start gap-2 text-sm">
                <input v-model="form.partial_payment_reporting" type="radio" value="pro_quota" class="mt-0.5 border-gray-300 text-indigo-600" />
                Si rendiconta la quota pagata
            </label>
            <label class="mt-1 flex items-start gap-2 text-sm">
                <input v-model="form.partial_payment_reporting" type="radio" value="none" class="mt-0.5 border-gray-300 text-indigo-600" />
                Non si rendiconta finché non è pagata per intero
            </label>
            <InputError class="mt-1" :message="form.errors.partial_payment_reporting" />
            <SourceNote
                id="partial_payment"
                v-model:source="form.reporting_sources.partial_payment.source"
                v-model:note="form.reporting_sources.partial_payment.note"
                :errors="form.errors"
                error-key="reporting_sources.partial_payment"
            />
        </fieldset>

        <fieldset class="border-t pt-4">
            <legend class="float-left mb-2 w-full text-sm font-medium text-gray-700">Variazioni</legend>
            <label class="clear-both flex items-center gap-2 text-sm">
                <Checkbox v-model:checked="sameCategory" />
                Sono ammesse nella stessa categoria
            </label>
            <label class="mt-1 flex items-center gap-2 text-sm">
                <Checkbox v-model:checked="quoteBound" />
                Resta il vincolo al preventivo
            </label>
            <p class="mt-2 text-xs text-gray-600">{{ variationText }}</p>
            <InputError class="mt-1" :message="form.errors.spending_constraint" />
            <div class="mt-2">
                <InputLabel for="spending_constraint_note" value="Spiegazione (se serve)" />
                <textarea id="spending_constraint_note" v-model="form.spending_constraint_note" rows="2" :class="selectClasses"></textarea>
            </div>
            <SourceNote
                id="variations"
                v-model:source="form.reporting_sources.variations.source"
                v-model:note="form.reporting_sources.variations.note"
                :errors="form.errors"
                error-key="reporting_sources.variations"
            />
        </fieldset>

        <div class="border-t pt-4">
            <InputLabel for="incentive_reference_event" value="Le spese possono partire da" />
            <select id="incentive_reference_event" v-model="form.incentive_reference_event" :class="selectClasses" class="sm:max-w-md">
                <option value="">Presentazione della domanda (predefinito)</option>
                <option v-for="(label, value) in options.incentive_events" :key="value" :value="value">{{ label }}</option>
            </select>
            <TextInput
                v-if="form.incentive_reference_event === 'data_fissa'"
                v-model="form.incentive_reference_date"
                type="date"
                min="1900-01-01"
                max="9999-12-31"
                aria-label="Data stabilita dal bando"
                class="mt-2 block"
            />
            <InputError class="mt-1" :message="form.errors.incentive_reference_date" />
            <SourceNote
                id="spending_start"
                v-model:source="form.reporting_sources.spending_start.source"
                v-model:note="form.reporting_sources.spending_start.note"
                :errors="form.errors"
                error-key="reporting_sources.spending_start"
            />
        </div>

        <div class="border-t pt-4">
            <p class="text-sm font-medium text-gray-700">CUP obbligatorio: dove</p>
            <div class="mt-2 grid gap-4 sm:grid-cols-3">
                <div v-for="campo in [
                    ['requires_cup_in_invoice', 'In fattura'],
                    ['requires_cup_in_payment_reason', 'Nella causale del bonifico'],
                    ['requires_invoice_in_payment_reason', 'Numero di fattura nella causale'],
                ]" :key="campo[0]">
                    <InputLabel :for="campo[0]" :value="campo[1]" />
                    <select :id="campo[0]" v-model="form[campo[0]]" :class="selectClasses">
                        <option value="">Non letto</option>
                        <option value="1">Sì, obbligatorio</option>
                        <option value="0">No</option>
                    </select>
                    <InputError class="mt-1" :message="form.errors[campo[0]]" />
                </div>
            </div>
            <SourceNote
                id="cup"
                v-model:source="form.reporting_sources.cup.source"
                v-model:note="form.reporting_sources.cup.note"
                :errors="form.errors"
                error-key="reporting_sources.cup"
            />
        </div>

        <div class="border-t pt-4">
            <p class="text-sm font-medium text-gray-700">Perizia giurata</p>
            <div class="mt-2 grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel for="sworn_appraisal" value="In generale" />
                    <select id="sworn_appraisal" v-model="form.sworn_appraisal" :class="selectClasses">
                        <option value="">Non letto</option>
                        <option v-for="(label, value) in options.appraisals" :key="value" :value="value">{{ label }}</option>
                    </select>
                    <InputError class="mt-1" :message="form.errors.sworn_appraisal" />
                </div>
                <div>
                    <InputLabel for="requires_sworn_appraisal_related" value="Acquisti da imprese collegate" />
                    <select id="requires_sworn_appraisal_related" v-model="form.requires_sworn_appraisal_related" :class="selectClasses">
                        <option value="">Non letto</option>
                        <option value="1">Richiesta</option>
                        <option value="0">Non richiesta</option>
                    </select>
                </div>
                <div v-if="['conditional', 'required'].includes(form.sworn_appraisal)" class="sm:col-span-2">
                    <InputLabel for="sworn_appraisal_condition" value="Per che cosa serve" />
                    <textarea id="sworn_appraisal_condition" v-model="form.sworn_appraisal_condition" rows="2" :class="selectClasses"></textarea>
                    <InputError class="mt-1" :message="form.errors.sworn_appraisal_condition" />
                </div>
            </div>
            <SourceNote
                id="sworn_appraisal"
                v-model:source="form.reporting_sources.sworn_appraisal.source"
                v-model:note="form.reporting_sources.sworn_appraisal.note"
                :errors="form.errors"
                error-key="reporting_sources.sworn_appraisal"
            />
        </div>

        <div class="border-t pt-4">
            <p class="text-sm font-medium text-gray-700">Liberatoria del fornitore</p>
            <div class="mt-2 grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel for="requires_supplier_release" value="Obbligatoria" />
                    <select id="requires_supplier_release" v-model="form.requires_supplier_release" :class="selectClasses">
                        <option value="">Non letto</option>
                        <option value="1">Sì</option>
                        <option value="0">No</option>
                    </select>
                </div>
                <div>
                    <InputLabel for="supplier_release_url" value="Link al modello ufficiale" />
                    <TextInput id="supplier_release_url" v-model="form.supplier_release_url" type="url" class="mt-1 block w-full" placeholder="https://" />
                    <InputError class="mt-1" :message="form.errors.supplier_release_url" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="release_file" value="File del modello ufficiale (PDF, Word o ODT)" />
                    <p v-if="!program" class="mt-1 text-xs text-gray-500">
                        Potrai caricare il file dopo aver salvato il bando.
                    </p>
                    <template v-else>
                        <p v-if="program.supplier_release_file_name" class="mt-1 flex flex-wrap items-center gap-3 text-sm">
                            <a :href="route('grant-programs.release-model.download', program.id)" class="break-all font-medium text-indigo-700 underline">
                                {{ program.supplier_release_file_name }}
                            </a>
                            <SecondaryButton type="button" :disabled="uploading" @click="send('delete')">Togli il file</SecondaryButton>
                        </p>
                        <input
                            id="release_file"
                            ref="fileInput"
                            type="file"
                            accept=".pdf,.doc,.docx,.odt"
                            :disabled="uploading"
                            class="mt-2 block w-full text-sm"
                            @change="upload"
                        />
                        <p class="mt-1 text-xs text-gray-500">Il file si salva subito, senza premere Salva.</p>
                    </template>
                    <InputError class="mt-1" :message="fileError" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="supplier_release_template" value="Testo per il facsimile precompilato" />
                    <textarea id="supplier_release_template" v-model="form.supplier_release_template" rows="4" :class="selectClasses"></textarea>
                    <p class="mt-1 text-xs text-gray-500">
                        Growth lo usa per preparare il facsimile da mandare al fornitore. Vuoto, usa il testo standard.
                    </p>
                </div>
            </div>
            <SourceNote
                id="supplier_release"
                v-model:source="form.reporting_sources.supplier_release.source"
                v-model:note="form.reporting_sources.supplier_release.note"
                :errors="form.errors"
                error-key="reporting_sources.supplier_release"
            />
        </div>

        <div class="border-t pt-4">
            <InputLabel for="integration_response_days" value="Giorni per rispondere a un'integrazione" />
            <TextInput id="integration_response_days" v-model="form.integration_response_days" type="number" min="1" class="mt-1 block w-40" />
            <p class="mt-1 text-xs text-gray-500">
                Il termine si propone dalla data di ricezione della PEC. Vuoto, non si propone niente.
            </p>
            <InputError class="mt-1" :message="form.errors.integration_response_days" />
        </div>
    </div>
</template>
