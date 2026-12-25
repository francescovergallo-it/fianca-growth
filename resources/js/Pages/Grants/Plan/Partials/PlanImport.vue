<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { formatEuro } from '@/utils/money';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref } from 'vue';

const props = defineProps({ applicationId: { type: Number, required: true } });

const input = ref(null);
const file = ref(null);
const preview = ref(null);
const mapping = ref({});
const excluded = ref([]);
const busy = ref(false);
const error = ref('');

const data = () => {
    const form = new FormData();
    form.append('file', file.value);
    Object.entries(mapping.value).forEach(([field, column]) => {
        if (column !== '' && column !== null && column !== undefined) {
            form.append(`mapping[${field}]`, column);
        }
    });
    excluded.value.forEach((row) => form.append('excluded[]', row));

    return form;
};

const check = async () => {
    busy.value = true;
    error.value = '';
    try {
        const response = await axios.post(route('grant-applications.plan.import.preview', props.applicationId), data());
        preview.value = response.data;
        mapping.value = { ...response.data.mapping };
    } catch (failure) {
        preview.value = null;
        error.value = failure.response?.data?.errors?.file?.[0] || failure.response?.data?.message || 'Il foglio non si è potuto leggere: riprova.';
    } finally {
        busy.value = false;
    }
};

const reset = () => {
    file.value = null;
    preview.value = null;
    mapping.value = {};
    excluded.value = [];
    error.value = '';
    if (input.value) {
        input.value.value = '';
    }
};

const choose = (event) => {
    const chosen = event.target.files[0] ?? null;
    preview.value = null;
    mapping.value = {};
    excluded.value = [];
    file.value = chosen;
    if (chosen) {
        check();
    }
};

const remap = () => {
    excluded.value = [];
    check();
};

const save = () => {
    busy.value = true;
    router.post(route('grant-applications.plan.import', props.applicationId), data(), {
        preserveScroll: true,
        onSuccess: (page) => !page.props.flash?.error && reset(),
        onFinish: () => (busy.value = false),
    });
};

const wrong = computed(() => (preview.value?.rows ?? []).filter((row) => row.error));
const ready = computed(() => preview.value && !preview.value.missing.length && !wrong.value.length && preview.value.rows.some((row) => !row.excluded));
</script>

<template>
    <section class="rounded-lg bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="max-w-3xl">
                <h3 class="text-base font-semibold text-gray-800">Importa il piano da Excel</h3>
                <p class="mt-1 text-sm text-gray-600">
                    Prima vedi l'anteprima con gli eventuali errori. Si salva solo quando confermi, e come bozza: il piano vigente non cambia.
                </p>
            </div>
            <a :href="route('grant-applications.plan.template', applicationId)"><SecondaryButton type="button">Scarica il modello</SecondaryButton></a>
        </div>

        <label for="plan_file" class="mt-4 block text-sm font-medium text-gray-700">Foglio di calcolo (Excel, ODS o CSV)</label>
        <input
            id="plan_file"
            ref="input"
            type="file"
            accept=".xlsx,.xls,.ods,.csv"
            :disabled="busy"
            class="mt-1 block w-full text-sm text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700"
            @change="choose"
        />
        <p v-if="busy" class="mt-3 text-sm text-gray-600" role="status">Leggo il foglio…</p>
        <p v-if="error" class="mt-3 rounded-md bg-rose-50 p-3 text-sm text-rose-800" role="alert">{{ error }}</p>

        <div v-if="preview" class="mt-5 space-y-5">
            <fieldset>
                <legend class="text-sm font-semibold text-gray-800">Le colonne del foglio</legend>
                <p v-if="preview.missing.length" class="mt-1 text-sm text-rose-700">
                    Indica dove si trovano: {{ preview.missing.map((field) => preview.fields[field].toLowerCase()).join(', ') }}.
                </p>
                <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label v-for="(label, field) in preview.fields" :key="field" class="text-sm text-gray-700">
                        {{ label }}
                        <select
                            v-model="mapping[field]"
                            :disabled="busy"
                            class="mt-1 block w-full rounded-md text-sm shadow-sm"
                            :class="preview.missing.includes(field) ? 'border-rose-400' : 'border-gray-300'"
                            @change="remap"
                        >
                            <option :value="undefined">Non c'è</option>
                            <option v-for="column in preview.columns" :key="column.index" :value="column.index">
                                {{ column.label }}{{ column.sample ? ` (es. ${column.sample})` : '' }}
                            </option>
                        </select>
                    </label>
                </div>
            </fieldset>

            <template v-if="!preview.missing.length">
                <p class="rounded-md p-3 text-sm" :class="wrong.length ? 'bg-amber-50 text-amber-900' : 'bg-emerald-50 text-emerald-900'" role="status">
                    <template v-if="wrong.length">
                        {{ wrong.length === 1 ? 'Una riga ha un errore' : `${wrong.length} righe hanno un errore` }}: correggi il foglio e ricaricalo, oppure escludi le righe
                        una per una. Finché restano errori non si salva niente.
                    </template>
                    <template v-else>Il foglio è a posto. Totale: <strong>{{ formatEuro(preview.total) }}</strong>.</template>
                </p>

                <div class="max-h-96 overflow-auto rounded-md border border-gray-200">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="sticky top-0 bg-gray-50 text-left text-xs uppercase text-gray-600">
                            <tr>
                                <th class="px-3 py-2">Riga</th>
                                <th class="px-3 py-2">Capitolo</th>
                                <th class="px-3 py-2">Descrizione</th>
                                <th class="px-3 py-2 text-right">Importo nel foglio</th>
                                <th class="px-3 py-2">Esito</th>
                                <th class="px-3 py-2">Escludi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in preview.rows" :key="row.row" :class="row.error ? 'bg-rose-50' : row.excluded ? 'text-gray-500 line-through' : ''">
                                <td class="px-3 py-2">{{ row.row }}</td>
                                <td class="px-3 py-2">{{ row.raw.category }}</td>
                                <td class="px-3 py-2">{{ row.raw.description }}</td>
                                <td class="px-3 py-2 text-right">{{ row.raw.amount }}</td>
                                <td class="px-3 py-2" :class="row.error ? 'text-rose-800' : ''">{{ row.error || (row.excluded ? 'esclusa' : 'ok') }}</td>
                                <td class="px-3 py-2">
                                    <input
                                        v-model="excluded"
                                        type="checkbox"
                                        :value="row.row"
                                        :disabled="busy"
                                        :aria-label="`Escludi la riga ${row.row}`"
                                        class="rounded border-gray-400 text-indigo-600"
                                        @change="check"
                                    />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <div class="flex flex-wrap gap-3">
                <PrimaryButton type="button" :disabled="!ready || busy" @click="save">Salva come bozza</PrimaryButton>
                <SecondaryButton type="button" :disabled="busy" @click="reset">Annulla</SecondaryButton>
            </div>
        </div>
    </section>
</template>
