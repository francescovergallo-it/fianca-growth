<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import SpaceTabs from '../Partials/SpaceTabs.vue';

const props = defineProps({
    program: { type: Object, required: true },
    drafts: { type: Array, required: true },
    kinds: { type: Object, required: true },
    applications: { type: Array, required: true },
    projects: { type: Array, required: true },
    /** Da dove si arriva: la pratica o la commessa già scelta. */
    preset: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();

const start = () => {
    if (props.applications.some((item) => item.id === props.preset.application)) return `a${props.preset.application}`;
    if (props.projects.some((item) => item.id === props.preset.project)) return `p${props.preset.project}`;
    return '';
};
const form = useForm({ kind: 'progetto', title: props.kinds.progetto, instructions: '', linked: start() });
const creating = ref(form.linked !== '' || props.drafts.length === 0);

// Il titolo segue il tipo finché nessuno lo ha scritto a mano.
const pick = (kind) => {
    if (form.title === '' || Object.values(props.kinds).includes(form.title)) form.title = props.kinds[kind];
};
const create = () =>
    form
        .transform(({ linked, ...data }) => ({
            ...data,
            application_id: linked.startsWith('a') ? Number(linked.slice(1)) : null,
            project_id: linked.startsWith('p') ? Number(linked.slice(1)) : null,
        }))
        .post(route('grant-programs.drafts.store', props.program.id));

const hasLinks = computed(() => props.applications.length || props.projects.length);
const when = (date) => new Date(date).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <Head :title="`Documenti di progetto · ${program.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <Link :href="route('grant-programs.show', program.id)" class="text-sm text-gray-600 hover:underline">← Scheda del bando</Link>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Spazio AI</h2>
            <p class="mt-1 text-sm text-gray-600">{{ program.name }}</p>
            <SpaceTabs :program-id="program.id" current="grant-programs.drafts" />
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div v-if="page.props.flash?.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">{{ page.props.flash.success }}</div>
                <div v-if="page.props.flash?.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">{{ page.props.flash.error }}</div>

                <PrimaryButton v-if="can.write && !creating" type="button" @click="creating = true">Nuovo documento</PrimaryButton>

                <form v-if="can.write && creating" class="space-y-4 rounded-lg bg-white p-6 shadow-sm" @submit.prevent="create">
                    <h3 class="text-base font-semibold text-gray-800">Nuovo documento</h3>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm font-medium text-gray-800">
                            Che documento è
                            <select v-model="form.kind" class="mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm" @change="pick(form.kind)">
                                <option v-for="(label, key) in kinds" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.kind" />
                        </label>
                        <label class="block text-sm font-medium text-gray-800">
                            Titolo
                            <input v-model="form.title" type="text" maxlength="200" class="mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm" />
                            <InputError class="mt-1" :message="form.errors.title" />
                        </label>
                    </div>
                    <label class="block text-sm font-medium text-gray-800">
                        Per quale azienda
                        <select v-model="form.linked" class="mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm">
                            <option value="">Nessuna: un modello generale per il bando</option>
                            <optgroup v-if="applications.length" label="Pratiche">
                                <option v-for="item in applications" :key="item.id" :value="`a${item.id}`">{{ item.label }}</option>
                            </optgroup>
                            <optgroup v-if="projects.length" label="Progetti">
                                <option v-for="item in projects" :key="item.id" :value="`p${item.id}`">{{ item.label }}</option>
                            </optgroup>
                        </select>
                        <span class="mt-1 block text-sm font-normal text-gray-600">
                            {{ form.linked ? 'Usa i dati di azienda e piano già in Growth. La vede solo chi lavora su questa azienda.' : hasLinks ? 'La vede tutto lo studio: non scriverci dati di un\'azienda.' : 'Su questo bando non ci sono pratiche o progetti. La bozza la vede tutto lo studio.' }}
                        </span>
                    </label>
                    <label class="block text-sm font-medium text-gray-800">
                        Indicazioni per l'AI (facoltative)
                        <textarea v-model="form.instructions" rows="4" maxlength="5000" placeholder="Per esempio: l'idea del progetto, che cosa si vuole comprare, che cosa mettere in evidenza" class="mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm" />
                        <InputError class="mt-1" :message="form.errors.instructions" />
                    </label>
                    <div class="flex flex-wrap items-center gap-3">
                        <PrimaryButton :disabled="form.processing || !form.title.trim()">Crea la bozza</PrimaryButton>
                        <SecondaryButton v-if="drafts.length" type="button" @click="creating = false">Annulla</SecondaryButton>
                        <span class="text-sm text-gray-600">Non costa niente: l'AI parte solo quando glielo chiedi.</span>
                    </div>
                </form>

                <div v-for="draft in drafts" :key="draft.id" class="rounded-lg bg-white p-5 shadow-sm">
                    <Link :href="route('grant-programs.drafts.show', [program.id, draft.id])" class="break-words font-semibold text-growth-700 underline">{{ draft.title }}</Link>
                    <p class="mt-1 text-sm text-gray-700">{{ draft.kind }}, {{ draft.client || 'modello generale' }}</p>
                    <p class="mt-1 text-sm text-gray-600">
                        {{ draft.working ? 'L\'AI sta scrivendo' : `Sezioni scritte: ${draft.written} su ${draft.sections}` }}<template v-if="draft.open_points">. Punti da completare o verificare: {{ draft.open_points }}</template>
                    </p>
                    <p class="mt-1 text-xs text-gray-600">{{ draft.by || 'Persona non più presente' }}, ultima modifica {{ when(draft.updated_at) }}</p>
                </div>
                <p v-if="!drafts.length && !can.write" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">Non c'è ancora nessun documento.</p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
