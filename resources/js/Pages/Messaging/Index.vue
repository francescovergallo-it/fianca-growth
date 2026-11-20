<script setup>
/*
 * Le conversazioni con i clienti, lato studio.
 *
 * In testa quelle che aspettano NOI, dalla più ferma: è l'unico ordine che
 * risponde alla domanda per cui si apre questa pagina. Per data decrescente
 * metterebbe in cima quella appena arrivata e in fondo quella che aspetta da
 * una settimana.
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    board: { type: Object, required: true },
});

const attesa = (giorni) => {
    if (giorni === null || giorni === undefined) return '—';
    if (giorni === 0) return 'oggi';
    return `${giorni} ${giorni === 1 ? 'giorno' : 'giorni'}`;
};
</script>

<template>
    <Head title="Conversazioni" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Conversazioni con i clienti
                </h2>
                <p class="mt-1 text-sm text-gray-500">
                    Quello che aspetta una risposta nostra, e da quanto.
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Da rispondere
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-rose-700">
                            {{ board.waiting_studio }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            In attesa del cliente
                        </p>
                        <p class="mt-1 text-2xl font-semibold text-gray-700">
                            {{ board.waiting_client }}
                        </p>
                    </div>
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Conversazione
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Stato
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Ferma da
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500"
                                >
                                    Chi la segue
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr
                                v-for="filo in board.threads"
                                :key="filo.id"
                                :class="filo.unread ? 'bg-indigo-50/40' : ''"
                            >
                                <td class="px-4 py-3">
                                    <Link
                                        :href="route('threads.show', filo.id)"
                                        class="text-sm font-medium text-indigo-700 hover:text-indigo-600"
                                    >
                                        {{ filo.subject }}
                                    </Link>
                                    <p class="text-xs text-gray-500">
                                        {{ filo.client_name }}
                                        <span v-if="filo.application_code">
                                            · {{ filo.application_code }}
                                        </span>
                                    </p>
                                </td>
                                <td class="px-4 py-3">
                                    <span
                                        class="inline-flex rounded-full px-2 py-0.5 text-xs"
                                        :class="
                                            filo.status === 'waiting_studio'
                                                ? 'bg-rose-50 text-rose-700 ring-1 ring-rose-200'
                                                : 'bg-gray-100 text-gray-600'
                                        "
                                    >
                                        {{ filo.status_label }}
                                    </span>
                                </td>
                                <td
                                    class="px-4 py-3 text-sm"
                                    :class="
                                        filo.status === 'waiting_studio' &&
                                        filo.waiting_days >= 3
                                            ? 'font-semibold text-rose-700'
                                            : 'text-gray-700'
                                    "
                                >
                                    {{ attesa(filo.waiting_days) }}
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    {{ filo.assignee_name || '— nessuno' }}
                                </td>
                            </tr>
                            <tr v-if="board.threads.length === 0">
                                <td
                                    colspan="4"
                                    class="px-4 py-8 text-center text-sm text-gray-500"
                                >
                                    Nessuna conversazione aperta.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p class="text-xs text-gray-500">
                    Tutto quello che si scrive in una conversazione
                    <strong>il cliente lo vede</strong>: non ci sono messaggi
                    interni qui dentro. Gli appunti fra colleghi stanno nelle
                    note dell'azienda.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
