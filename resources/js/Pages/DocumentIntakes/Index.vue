<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FileUploader from '@/Pages/DocumentIntakes/Partials/FileUploader.vue';
import { useReadingRefresh } from '@/Pages/Grants/Programs/Partials/useReadingRefresh';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    intakes: { type: Array, required: true },
    clients: { type: Array, required: true },
    application: { type: Object, default: null },
    upload: { type: Object, required: true },
});

const flash = computed(() => usePage().props.flash ?? {});
const form = useForm({ folder: '', client_id: null, grant_application_id: props.application?.id ?? null });
const destination = computed(() => ({ client_id: form.client_id, grant_application_id: form.grant_application_id }));

useReadingRefresh(() => props.intakes.some((intake) => intake.running), ['intakes']);

const formatDate = (value) => new Date(value.replace(' ', 'T') + 'Z').toLocaleDateString('it-IT');
</script>

<template>
    <Head title="Documenti da riconoscere" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Documenti da riconoscere</h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <p v-if="flash.success" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">{{ flash.success }}</p>

                <section class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="font-semibold text-gray-900">Porta molti file insieme</h3>
                    <p class="mt-1 text-sm text-gray-700">
                        Growth propone azienda, tipo e pratica di ogni file. In archivio entra solo quello che confermi.
                    </p>

                    <p v-if="application" class="mt-4 text-sm text-gray-900">
                        Per la pratica <strong>{{ application.code }}</strong> di {{ application.client_name }}.
                    </p>
                    <div v-else class="mt-4 max-w-md">
                        <label for="client" class="block text-sm font-medium text-gray-800">Di che azienda sono?</label>
                        <select id="client" v-model="form.client_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                            <option :value="null">Di aziende diverse, o non so</option>
                            <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                        </select>
                    </div>

                    <div class="mt-6 grid gap-6 md:grid-cols-2">
                        <div>
                            <h4 class="mb-2 text-sm font-medium text-gray-800">Dal computer</h4>
                            <FileUploader :destination="destination" :limits="upload" />
                        </div>
                        <form @submit.prevent="form.post(route('document-intakes.store'))">
                            <label for="folder" class="mb-2 block text-sm font-medium text-gray-800">Da una cartella del Drive dello studio</label>
                            <div class="flex gap-2">
                                <input
                                    id="folder"
                                    v-model="form.folder"
                                    type="text"
                                    placeholder="Link della cartella"
                                    class="min-w-0 flex-1 rounded-md border-gray-300 text-sm shadow-sm"
                                />
                                <PrimaryButton class="disabled:cursor-not-allowed disabled:opacity-40" :disabled="form.processing || !form.folder.trim()">Leggi</PrimaryButton>
                            </div>
                            <InputError class="mt-1" :message="form.errors.folder" />
                            <p class="mt-1 text-xs text-gray-600">Comprese le sottocartelle. Sul Drive non si sposta né si cancella niente.</p>
                        </form>
                    </div>
                </section>

                <section v-if="intakes.length" class="rounded-lg bg-white shadow-sm">
                    <ul class="divide-y divide-gray-200">
                        <li v-for="intake in intakes" :key="intake.id" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 p-4 text-sm">
                            <div class="min-w-0">
                                <Link :href="route('document-intakes.show', intake.id)" class="break-words font-medium text-indigo-700 hover:underline">
                                    {{ intake.label }}
                                </Link>
                                <p class="text-gray-600">
                                    {{ [intake.application?.code, intake.client_name, intake.created_by, formatDate(intake.created_at)].filter(Boolean).join(' · ') }}
                                </p>
                            </div>
                            <p class="flex flex-wrap gap-x-4 text-gray-700">
                                <span v-if="intake.running">In corso, {{ intake.counts.in_coda }} da leggere</span>
                                <span v-else-if="intake.can_resume" class="font-medium text-amber-800">Da riprendere</span>
                                <span v-if="intake.counts.da_riconoscere" class="font-medium text-amber-800">{{ intake.counts.da_riconoscere }} da riconoscere</span>
                                <span v-if="intake.counts.pronti">{{ intake.counts.pronti }} da confermare</span>
                                <span v-if="!intake.running && !intake.can_resume && !intake.counts.da_riconoscere && !intake.counts.pronti">Finito</span>
                            </p>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
