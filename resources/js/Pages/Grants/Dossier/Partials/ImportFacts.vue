<script setup>
/*
 * I dati della pratica letti dalla domanda e dalla concessione. La lettura
 * propone; sulla pratica va solo quello che si sceglie e si riporta.
 */
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { readyChoices } from '@/utils/practiceRows';
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    application: { type: Object, required: true },
    facts: { type: Object, required: true },
    aiConsent: { type: Boolean, default: false },
});

const chosen = ref(props.facts.documents.filter((d) => d.tied && !d.read_at).map((d) => d.id));
const consent = ref(false);
const reading = ref('');
const problems = ref([]);

const read = async () => {
    problems.value = [];
    for (const document of props.facts.documents.filter((d) => chosen.value.includes(d.id))) {
        reading.value = document.title;
        try {
            const { data } = await window.axios.post(route('grant-applications.dossier.import.facts.read', props.application.id), {
                document_id: document.id,
                consent: true,
            });
            if (!data.found) problems.value.push(`${document.title}: non ho trovato nessuno dei dati che cerco.`);
        } catch (error) {
            problems.value.push(`${document.title}: ${error.response?.status === 422 ? error.response.data.message : 'la lettura si è interrotta, riprova.'}`);
        }
    }
    reading.value = '';
    chosen.value = [];
    router.reload({ only: ['importFacts'] });
};

const form = useForm({ choices: readyChoices(props.facts.fields) });
watch(
    () => props.facts.fields,
    (fields) => (form.choices = readyChoices(fields)),
);

const picked = computed(() => Object.values(form.choices).filter(Boolean).length);
// Quando la pratica ha già tutto quello che è stato letto, non c'è niente da decidere.
const open = computed(() => props.facts.fields.filter((f) => f.options.some((o) => !o.same)));

const apply = () =>
    form
        .transform((data) => ({ choices: Object.fromEntries(Object.entries(data.choices).filter(([, id]) => id)) }))
        .post(route('grant-applications.dossier.import.facts.apply', props.application.id), { preserveScroll: true });
</script>

<template>
    <div class="space-y-4 rounded-lg bg-white p-4 shadow-sm">
        <div>
            <h3 class="text-sm font-semibold text-gray-800">Dati della pratica, dalla domanda e dalla concessione</h3>
            <p class="mt-1 text-xs text-gray-600">Protocollo, CUP, date e importi. Growth li propone, tu scegli quali riportare.</p>
        </div>

        <p v-if="!facts.documents.length" class="text-sm text-gray-700">
            In archivio non c'è ancora la domanda presentata né la concessione di questa pratica: caricale qui sopra.
        </p>
        <p v-else-if="!aiConsent" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
            Per leggerle serve il consenso all'uso dell'AI dell'azienda, che si registra nella
            <Link :href="route('clients.show', application.client_id)" class="font-semibold underline">scheda dell'azienda</Link>.
        </p>
        <form v-else class="space-y-3" @submit.prevent="read">
            <label v-for="d in facts.documents" :key="d.id" class="flex items-start gap-2 text-sm text-gray-800">
                <input v-model="chosen" type="checkbox" :value="d.id" class="mt-0.5 rounded border-gray-300" :disabled="reading !== ''" />
                <span>
                    {{ d.type }}: {{ d.title }}
                    <span class="block text-xs text-gray-600">
                        {{ d.file }}<template v-if="d.read_at"> · già letta: rileggerla è un'altra lettura AI</template>
                    </span>
                    <span v-if="!d.tied" class="block text-xs text-amber-800">Non è legata a nessuna pratica: controlla che sia di questa.</span>
                </span>
            </label>
            <label class="flex items-start gap-2 text-xs text-gray-700">
                <input v-model="consent" type="checkbox" class="mt-0.5 rounded border-gray-300" />
                <span>È una lettura AI, a pagamento: so che i documenti scelti vengono letti da un modello AI.</span>
            </label>
            <SecondaryButton type="submit" :disabled="!consent || !chosen.length || reading !== ''">
                {{ reading ? `Leggo «${reading}»…` : chosen.length > 1 ? `Leggi ${chosen.length} documenti` : 'Leggi il documento' }}
            </SecondaryButton>
        </form>

        <ul v-if="problems.length" role="alert" class="space-y-1 rounded-md bg-red-50 px-3 py-2 text-sm text-red-800">
            <li v-for="text in problems" :key="text">{{ text }}</li>
        </ul>

        <form v-if="open.length" class="space-y-3 border-t border-gray-100 pt-4" @submit.prevent="apply">
            <fieldset v-for="field in open" :key="field.key" class="rounded-md border border-gray-200 p-3">
                <legend class="px-1 text-sm font-medium text-gray-800">{{ field.label }}</legend>
                <label class="flex items-start gap-2 text-sm text-gray-700">
                    <input v-model="form.choices[field.key]" type="radio" value="" :name="`fact-${field.key}`" class="mt-0.5 border-gray-300" />
                    <span>{{ field.current === null ? 'Lascia vuoto' : `Tieni quello della pratica: ${field.current}` }}</span>
                </label>
                <label v-for="o in field.options.filter((option) => !option.same)" :key="o.document_id" class="mt-2 flex items-start gap-2 text-sm text-gray-800">
                    <input v-model="form.choices[field.key]" type="radio" :value="o.document_id" :name="`fact-${field.key}`" class="mt-0.5 border-gray-300" />
                    <span class="min-w-0">
                        <span class="font-semibold">{{ o.text }}</span>
                        <span class="block break-words text-xs text-gray-600">
                            {{ o.document }}<template v-if="o.page">, pagina {{ o.page }}</template><template v-if="o.quote">: «{{ o.quote }}»</template>
                        </span>
                        <span v-if="o.found === false" class="block text-xs text-amber-800">La frase non si ritrova nel documento: controlla prima di sceglierlo.</span>
                        <span v-else-if="o.found === null" class="block text-xs text-amber-800">È una scansione: la frase non si può controllare da sola, guardala tu.</span>
                    </span>
                </label>
            </fieldset>
            <InputError :message="form.errors.choices" />
            <PrimaryButton :disabled="!picked || form.processing" :class="{ 'opacity-50': !picked || form.processing }">
                {{ !picked ? 'Scegli i dati da riportare' : picked === 1 ? 'Riporta un dato sulla pratica' : `Riporta ${picked} dati sulla pratica` }}
            </PrimaryButton>
        </form>
        <p v-else-if="facts.fields.length" class="text-sm text-emerald-800">I dati letti sono già tutti sulla pratica.</p>
    </div>
</template>
