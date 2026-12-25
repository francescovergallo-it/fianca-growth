<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { formatEuro } from '@/utils/number';
import { useForm } from '@inertiajs/vue3';

// Quanti progetti può finanziare il bando. Senza dati confermati, nessun numero.
const props = defineProps({
    programId: { type: Number, required: true },
    projects: { type: Object, required: true },
    canUpdate: { type: Boolean, default: false },
});

const form = useForm({ expected_aid_amount: props.projects.expected_input ?? '' });
const save = (value = form.expected_aid_amount) => {
    form.expected_aid_amount = value;
    form.post(route('grant-programs.expected-aid', props.programId), { preserveScroll: true });
};
</script>

<template>
    <section class="rounded-lg bg-white p-6 shadow-sm">
        <h3 class="text-base font-semibold text-gray-800">
            Quanti progetti può finanziare
            <span class="ml-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-800 ring-1 ring-sky-200">stima</span>
        </h3>

        <p v-if="projects.missing.length" class="mt-2 text-sm text-gray-700">Non si può stimare: manca {{ projects.missing.join(', ') }}.</p>
        <template v-else-if="projects.result">
            <p class="mt-2 text-lg font-semibold text-gray-900">Circa {{ projects.result.central }} {{ projects.result.central === 1 ? 'progetto' : 'progetti' }}</p>
            <p class="text-sm text-gray-700">
                Da {{ projects.result.min }}, se tutti chiedono il massimo, a {{ projects.result.max }}, se tutti chiedono il minimo.
                Dotazione: {{ formatEuro(projects.budget) }}.
            </p>
            <p class="mt-1 text-sm text-gray-700">
                Contributo medio usato: {{ formatEuro(projects.result.average) }},
                {{ projects.expected_is_manual ? 'scelto dallo studio.' : 'cioè la media fra minimo e massimo del bando.' }}
            </p>

            <div v-if="canUpdate" class="mt-4 flex flex-wrap items-end gap-3">
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="save()">
                    <div>
                        <InputLabel for="expected_aid_amount" value="Contributo medio atteso, in euro" />
                        <MoneyInput id="expected_aid_amount" v-model="form.expected_aid_amount" placeholder="Importo in euro" :error="form.errors.expected_aid_amount" />
                    </div>
                    <PrimaryButton :disabled="form.processing">Ricalcola</PrimaryButton>
                </form>
                <SecondaryButton v-if="projects.expected_is_manual" type="button" @click="save('')">Torna alla media</SecondaryButton>
            </div>
            <p v-if="projects.real" class="mt-3 text-sm text-gray-700">
                Dalle pratiche dello studio la media è {{ formatEuro(projects.real.average) }}
                ({{ projects.real.count }} {{ projects.real.count === 1 ? 'pratica' : 'pratiche' }}).
                <button v-if="canUpdate && projects.expected_input !== projects.real.average" type="button" class="font-medium text-growth-700 underline" @click="save(projects.real.average)">Usa questa media</button>
            </p>
        </template>

        <p class="mt-3 text-sm text-gray-700">
            Pratiche dello studio su questo bando: {{ projects.practices.in_progress }} in lavorazione, {{ projects.practices.submitted }} già
            {{ projects.practices.submitted === 1 ? 'presentata' : 'presentate' }}.
        </p>
        <p class="mt-1 text-xs text-gray-600">
            È una stima: non conosce le domande presentate da altri e non decide se accettare un cliente.
        </p>
    </section>
</template>
