<script setup>
import PracticeTabs from '@/Components/PracticeTabs.vue';
import { PRACTICE_SECTIONS as SECTIONS } from '@/utils/practice';
import { Link } from '@inertiajs/vue3';

/** Dove sono e dove posso andare, uguale in tutte le pagine della pratica. */
defineProps({
    /** `id` obbligatorio; `code`, `client_name` e `program_name` se ci sono. */
    application: { type: Object, required: true },
    /** Nome della rotta della sezione aperta. */
    current: { type: String, required: true },
    /** Pagina dentro la sezione, per esempio «Confronto». */
    page: { type: String, default: '' },
});

</script>

<template>
    <div>
        <nav aria-label="Percorso" class="text-sm text-gray-600">
            <ol class="flex flex-wrap items-center gap-x-2">
                <li><Link :href="route('grant-applications.index')" class="text-indigo-700 hover:underline">Pratiche</Link></li>
                <li aria-hidden="true">›</li>
                <li>
                    <Link :href="route('grant-applications.show', application.id)" class="text-indigo-700 hover:underline">
                        {{ application.code || `Pratica #${application.id}` }}
                    </Link>
                </li>
                <template v-if="current !== 'grant-applications.show'">
                    <li aria-hidden="true">›</li>
                    <li>
                        <Link v-if="page" :href="route(current, application.id)" class="text-indigo-700 hover:underline">{{ SECTIONS[current] }}</Link>
                        <span v-else aria-current="page">{{ SECTIONS[current] }}</span>
                    </li>
                    <template v-if="page">
                        <li aria-hidden="true">›</li>
                        <li aria-current="page">{{ page }}</li>
                    </template>
                </template>
            </ol>
        </nav>

        <h2 class="mt-2 text-xl font-semibold leading-tight text-gray-800">
            {{ page || SECTIONS[current] }}
        </h2>
        <p class="mt-1 text-sm text-gray-600">
            {{ [application.client_name, application.program_name, application.status_label].filter(Boolean).join(' · ') }}
        </p>

        <PracticeTabs :application-id="application.id" :current="current" />
    </div>
</template>
