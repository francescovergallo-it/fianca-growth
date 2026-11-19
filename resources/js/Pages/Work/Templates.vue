<script setup>
import WorkItemTemplateEditor from '@/Components/WorkItemTemplateEditor.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    templates: { type: Array, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
</script>

<template>
    <Head title="Modelli di attività" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Modelli di attività dello studio
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashError"
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    {{ flashError }}
                </div>

                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <p class="text-sm text-gray-600">
                        Queste attività valgono per
                        <strong>i bandi che non hanno attività proprie</strong>.
                        Un bando con i suoi modelli non le aggiunge: le
                        sostituisce, perché descrive un processo suo.
                    </p>
                    <p class="mt-2 text-sm text-gray-600">
                        Pesi e giorni sono stime da calibrare su come lavorate
                        davvero. Sbagliati non producono conseguenze
                        normative: producono scadenze che non tornano con la
                        realtà — ed è quello che fa smettere di guardarle.
                    </p>

                    <div class="mt-5">
                        <WorkItemTemplateEditor
                            :templates="templates"
                            :store-url="route('work-item-templates.store')"
                            :can-manage="true"
                        />
                    </div>
                </div>

                <p class="text-sm text-gray-500">
                    Le attività di un singolo bando si configurano
                    <Link
                        :href="route('grant-programs.index')"
                        class="font-medium text-indigo-600 hover:text-indigo-500"
                        >dalla pagina del bando</Link
                    >.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
