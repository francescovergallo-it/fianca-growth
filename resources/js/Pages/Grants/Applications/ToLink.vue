<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ProgramPicker from '@/Components/ProgramPicker.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    projects: { type: Object, required: true },
    programs: { type: Array, required: true },
});

const flash = computed(() => usePage().props.flash ?? {});
const form = useForm({ project_ids: [], grant_program_id: '' });

const allSelected = computed({
    get: () => props.projects.data.length > 0 && form.project_ids.length === props.projects.data.length,
    set: (on) => (form.project_ids = on ? props.projects.data.map((p) => p.id) : []),
});

const submit = () =>
    form.post(route('grant-applications.to-link.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });

const formatDate = (value) => (value ? value.split('-').reverse().join('/') : '—');
const formatMoney = (value) =>
    value === null ? '—' : Number(value).toLocaleString('it-IT', { style: 'currency', currency: 'EUR' });
</script>

<template>
    <Head title="Pratiche da collegare a un bando" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Pratiche da collegare a un bando</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Commesse senza bando. Scegli quelle di finanza agevolata e il loro bando: per ognuna si crea la pratica.
                    </p>
                </div>
                <Link :href="route('grant-applications.index')"><SecondaryButton>Torna alle pratiche</SecondaryButton></Link>
            </div>
        </template>

        <div class="py-8">
            <form class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8" @submit.prevent="submit">
                <p v-if="flash.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200">{{ flash.success }}</p>
                <p v-if="flash.error" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200">{{ flash.error }}</p>

                <p v-if="!projects.data.length" class="rounded-lg bg-white p-6 text-sm text-gray-600 shadow-sm">
                    Nessuna commessa da collegare.
                </p>

                <template v-else>
                    <div class="overflow-x-auto rounded-lg bg-white shadow-sm">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                <tr>
                                    <th class="px-4 py-3"><input v-model="allSelected" type="checkbox" aria-label="Seleziona tutte" class="rounded border-gray-300" /></th>
                                    <th class="px-4 py-3">Commessa</th>
                                    <th class="px-4 py-3">Azienda</th>
                                    <th class="px-4 py-3">Inizio</th>
                                    <th class="px-4 py-3 text-right">Investimento</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="project in projects.data" :key="project.id">
                                    <td class="px-4 py-3"><input :id="`p${project.id}`" v-model="form.project_ids" type="checkbox" :value="project.id" class="rounded border-gray-300" /></td>
                                    <td class="px-4 py-3">
                                        <label :for="`p${project.id}`" class="font-medium text-gray-900">{{ project.name }}</label>
                                        <Link :href="route('projects.show', project.id)" class="ml-2 text-xs text-emerald-700 underline">apri</Link>
                                    </td>
                                    <td class="px-4 py-3 text-gray-700">{{ project.client_name }}</td>
                                    <td class="px-4 py-3 text-gray-700">{{ formatDate(project.start_date) }}</td>
                                    <td class="px-4 py-3 text-right text-gray-700">{{ formatMoney(project.total_investment_amount) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="projects.last_page > 1" class="flex gap-3 text-sm">
                        <Link v-if="projects.prev_page_url" :href="projects.prev_page_url" class="underline">Precedenti</Link>
                        <span>Pagina {{ projects.current_page }} di {{ projects.last_page }}</span>
                        <Link v-if="projects.next_page_url" :href="projects.next_page_url" class="underline">Successive</Link>
                    </div>

                    <div class="space-y-3 rounded-lg bg-white p-6 shadow-sm">
                        <InputLabel for="grant_program_id" value="Bando" />
                        <ProgramPicker id="grant_program_id" v-model="form.grant_program_id" :programs="programs" />
                        <InputError :message="form.errors.grant_program_id || form.errors.project_ids" />
                        <PrimaryButton :disabled="form.processing || !form.project_ids.length || !form.grant_program_id">
                            {{ form.project_ids.length === 1 ? 'Collega 1 commessa' : `Collega ${form.project_ids.length} commesse` }}
                        </PrimaryButton>
                    </div>
                </template>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
