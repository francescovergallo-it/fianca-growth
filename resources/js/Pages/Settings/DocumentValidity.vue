<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    types: { type: Array, required: true },
    others: { type: Array, required: true },
    reminderDays: { type: Array, required: true },
});

const flashSuccess = computed(() => usePage().props.flash?.success || '');

const form = useForm({ days: Object.fromEntries(props.types.map((type) => [type.id, type.days ?? ''])) });

const search = ref('');
const shown = computed(() => props.types.filter((type) => type.name.toLowerCase().includes(search.value.trim().toLowerCase())));

const usual = (type) => (type.default_days ? `di solito ${type.default_days}` : 'di solito non scade');
const isChanged = (type) => String(form.days[type.id] ?? '') !== String(type.default_days ?? '');

const save = () => form.put(route('settings.document-validity.update'), { preserveScroll: true });
</script>

<template>
    <Head title="Validità dei documenti" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Validità dei documenti</h2>
                <Link :href="route('settings.index')"><SecondaryButton>Configurazioni</SecondaryButton></Link>
            </div>
        </template>

        <div class="py-8">
            <form class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8" @submit.prevent="save">
                <p v-if="flashSuccess" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">
                    {{ flashSuccess }}
                </p>

                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <p class="text-sm text-gray-700">
                        Per quanti giorni vale un documento, dalla data che porta scritta. Vuoto = non scade. Le modifiche
                        valgono per i documenti caricati da adesso; un singolo bando può chiederne uno più recente, dalla sua
                        scheda.
                    </p>
                    <p class="mt-2 text-sm text-gray-700">
                        Il cliente riceve un promemoria {{ reminderDays.join(' e ') }} giorni prima della scadenza, e uno quando
                        il documento è scaduto. I giorni si cambiano in Configurazioni, alla voce «Studio».
                    </p>

                    <label for="search" class="mt-5 block text-sm font-medium text-gray-800">Cerca un documento</label>
                    <input
                        id="search"
                        v-model="search"
                        type="search"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                        @keydown.enter.prevent
                    />

                    <ul class="mt-4 divide-y divide-gray-200 border-y border-gray-200">
                        <li v-for="type in shown" :key="type.id" class="py-2 text-sm">
                            <div class="flex items-center justify-between gap-4">
                                <label :for="`days_${type.id}`" class="min-w-0">
                                    <span class="block text-gray-900">{{ type.name }}</span>
                                    <span class="text-xs" :class="isChanged(type) ? 'font-medium text-growth-700' : 'text-gray-600'">{{
                                        usual(type)
                                    }}</span>
                                </label>
                                <span class="flex shrink-0 items-center gap-2 text-gray-700">
                                    <input
                                        :id="`days_${type.id}`"
                                        v-model="form.days[type.id]"
                                        type="number"
                                        min="1"
                                        max="3650"
                                        class="w-24 rounded-md border-gray-300 py-1.5 text-right text-sm shadow-sm"
                                    />
                                    giorni
                                </span>
                            </div>
                            <InputError class="mt-1" :message="form.errors[`days.${type.id}`]" />
                        </li>
                    </ul>
                    <p v-if="!shown.length" class="mt-3 text-sm text-gray-600">Nessun documento con questo nome.</p>

                    <PrimaryButton class="mt-5" :disabled="form.processing">Salva</PrimaryButton>
                </div>

                <details v-if="others.length" class="rounded-lg bg-white p-6 shadow-sm">
                    <summary class="cursor-pointer text-sm font-medium text-gray-800">
                        Documenti senza una validità in giorni ({{ others.length }})
                    </summary>
                    <ul class="mt-3 space-y-2 text-sm text-gray-700">
                        <li v-for="type in others" :key="type.id">{{ type.name }}: {{ type.reason.toLowerCase() }}</li>
                    </ul>
                </details>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
