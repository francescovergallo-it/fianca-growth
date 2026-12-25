<script setup>
// La validazione del bando: stato per tutti, comando solo per chi ha il permesso.
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    program: { type: Object, required: true },
    validation: { type: Object, required: true },
    canValidate: { type: Boolean, default: false },
});

const state = computed(() => props.program.validation_state);
// Validato, ma con righe aggiunte quando le modifiche non toglievano la validazione.
const leftovers = computed(() => state.value === 'validata' && props.program.has_unvalidated_rules);
// Validato quando il riepilogo non mostrava i campi vuoti.
const empty = computed(() => props.validation.empty_to_confirm ?? []);
const quiet = computed(() => state.value === 'validata' && !leftovers.value && !empty.value.length);

const open = ref(false);
const form = useForm({ token: '', note: '' });
const show = () => {
    form.reset();
    form.clearErrors();
    open.value = true;
};
const confirm = () => {
    form.token = props.validation.summary.token;
    form.post(route('grant-programs.validate', props.program.id), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
};

const moment = (value) => new Date(value).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <section
        class="rounded-lg border p-4 text-sm"
        :class="quiet ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-200 bg-amber-50 text-amber-900'"
        aria-labelledby="stato-validazione"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 flex-1">
                <h3 id="stato-validazione" class="font-semibold">{{ program.validation_label }}</h3>
                <p v-if="state === 'validata' && program.validated_at" class="mt-1">
                    Dati controllati<template v-if="program.validated_by_name"> da {{ program.validated_by_name }}</template> il {{ moment(program.validated_at) }}.
                </p>
                <p v-if="leftovers" class="mt-1">Alcune regole sono state aggiunte dopo la validazione e non risultano controllate.</p>
                <p v-if="empty.length" class="mt-1">
                    Il bando resta validato. Da confermare che questi campi vuoti sono giusti così: {{ empty.join(', ') }}. Fino ad allora le aziende risultano «Da verificare».
                </p>
                <p v-if="state === 'da_validare'" class="mt-1">
                    Nessuno ha ancora controllato questi dati sul bando ufficiale.
                </p>
                <p v-if="state === 'da_rivalidare'" class="mt-1">Era validato, poi sono cambiati dei dati rilevanti.</p>
                <p v-if="validation.blocks" class="mt-1 font-medium">Finché non è validato non si possono associare clienti.</p>
                <p v-if="(state !== 'validata' || empty.length) && !canValidate" class="mt-1">Lo conferma chi ha il permesso «Valida bandi».</p>
            </div>
            <PrimaryButton v-if="canValidate && !quiet" type="button" @click="show">{{ state === 'validata' && !leftovers ? 'Conferma i campi vuoti' : 'Valida bando' }}</PrimaryButton>
        </div>

        <div v-if="state === 'da_rivalidare' && validation.changes.length" class="mt-3">
            <h4 class="font-medium">Che cosa è cambiato</h4>
            <ul class="mt-1 space-y-1">
                <li v-for="change in validation.changes" :key="change.key" class="break-words">
                    <span class="font-medium">{{ change.label }}</span>: da «{{ change.before ?? 'non indicato' }}» a «{{ change.after ?? 'non indicato' }}»
                </li>
            </ul>
        </div>

        <details v-if="validation.history.length" class="mt-3">
            <summary class="cursor-pointer font-medium">Storico della validazione ({{ validation.history.length }})</summary>
            <ol class="mt-2 space-y-3">
                <li v-for="step in validation.history" :key="step.id" class="border-l-2 border-current/20 pl-3">
                    <p>
                        <span class="font-medium">{{ step.validated ? 'Validato' : 'Dati cambiati' }}</span>, {{ moment(step.at) }}<template v-if="step.user_name">, {{ step.user_name }}</template>
                    </p>
                    <p v-if="step.note" class="whitespace-pre-line break-words">Nota: {{ step.note }}</p>
                    <ul v-if="step.changes.length" class="text-xs">
                        <li v-for="change in step.changes" :key="change.key" class="break-words">
                            {{ change.label }}: da «{{ change.before ?? 'non indicato' }}» a «{{ change.after ?? 'non indicato' }}»
                        </li>
                    </ul>
                    <details v-if="step.snapshot.length" class="text-xs">
                        <summary class="cursor-pointer underline">Dati validati</summary>
                        <ul class="mt-1">
                            <li v-for="(row, index) in step.snapshot" :key="index" class="break-words">{{ row.label }}: {{ row.value }}</li>
                        </ul>
                    </details>
                </li>
            </ol>
        </details>

        <Modal v-if="canValidate" :show="open" max-width="2xl" @close="open = false">
            <form class="max-h-[85vh] overflow-y-auto p-6 text-sm text-gray-800" @submit.prevent="confirm">
                <h2 class="text-lg font-semibold text-gray-900">Valida bando</h2>
                <p class="mt-1 text-gray-600">Confronta questi dati con il bando ufficiale. Restano salvati con il tuo nome e la data.</p>

                <div v-if="validation.summary.missing.length" class="mt-4 rounded-md bg-amber-50 p-3 text-amber-900">
                    <h3 class="font-semibold">Dati mancanti o da rivedere</h3>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        <li v-for="item in validation.summary.missing" :key="item">{{ item }}</li>
                    </ul>
                    <p class="mt-1">Puoi validare lo stesso.</p>
                </div>

                <div v-for="group in validation.summary.groups" :key="group.label" class="mt-4">
                    <h3 class="font-semibold text-gray-900">{{ group.label }}</h3>
                    <dl v-if="group.rows.length" class="mt-1 divide-y divide-gray-100">
                        <div v-for="(row, index) in group.rows" :key="index" class="gap-3 py-1 sm:grid sm:grid-cols-3">
                            <dt class="text-gray-600">{{ row.label }}</dt>
                            <dd class="whitespace-pre-line break-words sm:col-span-2">{{ row.value }}</dd>
                        </div>
                    </dl>
                    <p v-else class="mt-1 text-amber-800">Non indicato</p>
                </div>

                <label for="nota_validazione" class="mt-4 block font-medium text-gray-700">Nota (facoltativa)</label>
                <textarea id="nota_validazione" v-model="form.note" rows="2" maxlength="2000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" />
                <InputError class="mt-1" :message="form.errors.note" />
                <InputError class="mt-2" :message="form.errors.token" />

                <div class="mt-6 flex flex-wrap justify-end gap-3">
                    <SecondaryButton type="button" @click="open = false">Annulla</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">Conferma la validazione</PrimaryButton>
                </div>
            </form>
        </Modal>
    </section>
</template>
