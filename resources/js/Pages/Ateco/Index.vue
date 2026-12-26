<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    query: { type: String, default: '' },
    results: { type: Array, required: true },
    more: { type: Boolean, default: false },
});

const q = ref(props.query);
const search = () => router.get(route('ateco.index'), { q: q.value || undefined }, { preserveState: true });
const versionLabel = (versions) => (versions.length === 2 ? 'ATECO 2025 e 2022' : versions[0] === '2025' ? 'Solo ATECO 2025' : 'Solo ATECO 2022, non più in vigore');
</script>

<template>
    <Head title="Codici ATECO" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Codici ATECO</h2>
            <p class="mt-1 text-sm text-gray-600">Cerca un codice, o descrivi l'attività con una o due parole.</p>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-4 px-4 sm:px-6 lg:px-8">
                <form class="flex flex-wrap items-end gap-2 rounded-lg bg-white p-6 shadow-sm" role="search" @submit.prevent="search">
                    <div class="min-w-0 flex-1 basis-64">
                        <InputLabel for="q" value="Codice o attività" />
                        <TextInput id="q" v-model="q" class="mt-1 block w-full" placeholder="62.10 oppure programmazione informatica" autofocus />
                    </div>
                    <PrimaryButton>Cerca</PrimaryButton>
                </form>

                <p v-if="query && !results.length" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">
                    Nessun codice per «{{ query }}». Prova con una parola sola, o con le prime due cifre.
                </p>
                <p v-if="more" class="text-sm text-gray-600">Sono molti: qui ci sono i primi {{ results.length }}. Aggiungi una parola o una cifra per restringere.</p>

                <article v-for="r in results" :key="r.code" class="rounded-lg bg-white p-5 text-sm shadow-sm">
                    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                        <h3 class="text-base font-semibold text-gray-900">{{ r.code }} · {{ r.title }}</h3>
                        <span class="text-xs text-gray-600">{{ versionLabel(r.versions) }}</span>
                    </div>
                    <p v-if="r.old_title" class="mt-1 text-gray-600">Nel 2022 lo stesso codice era: {{ r.old_title }}</p>
                    <p v-if="r.entries.length" class="mt-1 text-gray-700">Comprende: {{ r.entries.join('; ') }}</p>
                    <div v-for="link in r.links" :key="link.version" class="mt-2">
                        <p class="text-gray-600">Codici collegati in ATECO {{ link.version }}:</p>
                        <ul class="mt-1 space-y-0.5">
                            <li v-for="c in link.codes" :key="c.code">
                                <Link :href="route('ateco.index', { q: c.code })" class="font-medium text-indigo-600 hover:underline">{{ c.code }}</Link>
                                {{ c.title }}
                            </li>
                        </ul>
                    </div>
                    <details v-if="r.notes" class="mt-2">
                        <summary class="cursor-pointer font-medium text-indigo-600">Che cosa comprende e che cosa no</summary>
                        <p class="mt-1 whitespace-pre-line text-gray-700">{{ r.notes }}</p>
                    </details>
                </article>

                <p class="text-xs text-gray-600">
                    Fonte: Istat. ATECO 2025 con note esplicative, ATECO 2022, tavola di raccordo e indice delle attività aggiornati al 2026. Due codici
                    collegati possono coincidere solo in parte: per un bando vale quello che dice l'avviso.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
