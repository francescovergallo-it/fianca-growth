<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    day: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';
</script>

<template>
    <Head title="Il mio lavoro" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Il mio lavoro
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Carico aperto: <strong>{{ day.weight }}</strong> punti
                        <template v-if="day.load_percent !== null">
                            — {{ day.load_percent }}% della capacità
                            settimanale
                        </template>
                        <template v-else>
                            — capacità settimanale non impostata, quindi niente
                            percentuale
                        </template>
                    </p>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200"
                >
                    {{ flashSuccess }}
                </div>

                <!--
                    Tre gruppi e non un elenco unico: «in ritardo» e «per oggi»
                    richiedono due reazioni diverse, e mescolarli fa sembrare
                    tutto ugualmente urgente.
                -->
                <section v-if="day.late.length">
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-rose-700">
                        In ritardo ({{ day.late.length }})
                    </h3>
                    <ul class="mt-2 space-y-2">
                        <li
                            v-for="item in day.late"
                            :key="item.id"
                            class="rounded-lg border border-rose-200 bg-rose-50 p-3"
                        >
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-medium text-gray-900">{{ item.title }}</span>
                                <span class="text-xs text-rose-700">
                                    scadeva il {{ formatDate(item.due_at) }}
                                </span>
                            </div>
                            <p class="mt-1 text-xs text-gray-600">
                                <Link
                                    :href="route('grant-applications.show', item.application_id)"
                                    class="text-indigo-700 underline"
                                >
                                    {{ item.application_code }}
                                </Link>
                                · {{ item.client_name }} · peso {{ item.weight }}
                            </p>
                            <p v-if="item.blocked_reason" class="mt-1 text-xs text-rose-800">
                                Bloccata: {{ item.blocked_reason }}
                            </p>
                        </li>
                    </ul>
                </section>

                <section v-if="day.today.length">
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-amber-700">
                        Per oggi ({{ day.today.length }})
                    </h3>
                    <ul class="mt-2 space-y-2">
                        <li
                            v-for="item in day.today"
                            :key="item.id"
                            class="rounded-lg border border-amber-200 bg-amber-50 p-3"
                        >
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-medium text-gray-900">{{ item.title }}</span>
                                <span class="text-xs text-amber-800">{{ item.status_label }}</span>
                            </div>
                            <p class="mt-1 text-xs text-gray-600">
                                <Link
                                    :href="route('grant-applications.show', item.application_id)"
                                    class="text-indigo-700 underline"
                                >
                                    {{ item.application_code }}
                                </Link>
                                · {{ item.client_name }} · peso {{ item.weight }}
                            </p>
                        </li>
                    </ul>
                </section>

                <section>
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-600">
                        Prossime ({{ day.next.length }})
                    </h3>
                    <ul v-if="day.next.length" class="mt-2 space-y-2">
                        <li
                            v-for="item in day.next"
                            :key="item.id"
                            class="rounded-lg bg-white p-3 shadow-sm"
                        >
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-medium text-gray-900">{{ item.title }}</span>
                                <span class="text-xs text-gray-500">
                                    {{ item.due_at ? `entro il ${formatDate(item.due_at)}` : 'senza scadenza' }}
                                </span>
                            </div>
                            <p class="mt-1 text-xs text-gray-600">
                                <Link
                                    :href="route('grant-applications.show', item.application_id)"
                                    class="text-indigo-700 underline"
                                >
                                    {{ item.application_code }}
                                </Link>
                                · {{ item.client_name }} · peso {{ item.weight }}
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-2 text-sm text-gray-500">
                        Niente altro in coda.
                    </p>
                </section>

                <p
                    v-if="!day.late.length && !day.today.length && !day.next.length"
                    class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm"
                >
                    Nessuna attività assegnata. Le attività nascono dalle
                    pratiche: si generano dalla scheda della pratica.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
