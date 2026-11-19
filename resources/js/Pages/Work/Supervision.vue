<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    board: { type: Object, required: true },
});

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const loadClass = (row) => {
    if (row.load_percent === null) return 'text-gray-500';
    if (row.load_percent >= 100) return 'text-rose-700 font-semibold';
    if (row.load_percent >= 80) return 'text-amber-700 font-semibold';
    return 'text-emerald-700';
};
</script>

<template>
    <Head title="Supervisione" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Supervisione
                </h2>
                <p class="mt-1 text-sm text-gray-500">
                    Dove il lavoro si è fermato, cosa aspetta un controllo, e
                    chi è pieno.
                </p>
                </div>
                <Link
                    :href="route('work-item-templates.index')"
                    class="text-sm font-medium text-indigo-600 hover:text-indigo-500"
                    >Modelli di attività</Link
                >
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <!-- Carico -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Carico di lavoro
                    </h3>
                    <p class="mt-1 text-sm text-gray-500">
                        In <strong>punti</strong>, non in pratiche: otto
                        pratiche possono essere due settimane o due mesi. La
                        percentuale compare solo per chi ha una capacità
                        settimanale impostata.
                    </p>

                    <table class="mt-3 min-w-full divide-y divide-gray-200 text-sm">
                        <thead>
                            <tr class="text-left text-xs uppercase text-gray-500">
                                <th class="py-2 pr-3">Persona</th>
                                <th class="py-2 pr-3 text-right">Attività aperte</th>
                                <th class="py-2 pr-3 text-right">Peso</th>
                                <th class="py-2 pr-3 text-right">Carico</th>
                                <th class="py-2 pr-3 text-right">In ritardo</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in board.workload" :key="row.id">
                                <td class="py-2 pr-3 font-medium text-gray-900">{{ row.name }}</td>
                                <td class="py-2 pr-3 text-right text-gray-700">{{ row.open_items }}</td>
                                <td class="py-2 pr-3 text-right text-gray-700">{{ row.weight }}</td>
                                <td class="py-2 pr-3 text-right" :class="loadClass(row)">
                                    {{ row.load_percent === null ? 'capacità non impostata' : `${row.load_percent}%` }}
                                </td>
                                <td
                                    class="py-2 pr-3 text-right"
                                    :class="row.late_items ? 'font-semibold text-rose-700' : 'text-gray-500'"
                                >
                                    {{ row.late_items }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <!-- Bloccate: il dato che il supervisore cerca -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Ferme, e perché ({{ board.blocked.length }})
                    </h3>
                    <ul v-if="board.blocked.length" class="mt-3 space-y-2">
                        <li
                            v-for="item in board.blocked"
                            :key="item.id"
                            class="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm"
                        >
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-medium text-gray-900">{{ item.title }}</span>
                                <span class="text-xs text-gray-600">
                                    {{ item.client_name }} · {{ item.application_code }}
                                </span>
                            </div>
                            <p class="mt-1 text-rose-800">{{ item.reason }}</p>
                            <p class="mt-1 text-xs text-gray-600">
                                {{ item.assignee || 'non assegnata' }} ·
                                scadenza {{ formatDate(item.due_at) }}
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-2 text-sm text-gray-500">
                        Niente di fermo.
                    </p>
                </section>

                <div class="grid gap-5 lg:grid-cols-2">
                    <!-- Da verificare -->
                    <section class="rounded-lg bg-white p-5 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">
                            Da controllare ({{ board.awaiting_verification.length }})
                        </h3>
                        <p class="mt-1 text-xs text-gray-500">
                            «Fatto» non vuol dire «controllato»: chi ha eseguito
                            non può verificare il proprio lavoro.
                        </p>
                        <ul v-if="board.awaiting_verification.length" class="mt-3 space-y-2 text-sm">
                            <li
                                v-for="item in board.awaiting_verification"
                                :key="item.id"
                                class="rounded-md bg-gray-50 p-3"
                            >
                                <span class="font-medium text-gray-900">{{ item.title }}</span>
                                <p class="mt-1 text-xs text-gray-600">
                                    {{ item.application_code }} ·
                                    chiusa il {{ formatDate(item.completed_at) }}
                                    <template v-if="item.assignee"> da {{ item.assignee }}</template>
                                </p>
                            </li>
                        </ul>
                        <p v-else class="mt-2 text-sm text-gray-500">
                            Niente in attesa di controllo.
                        </p>
                    </section>

                    <!-- Non assegnate -->
                    <section class="rounded-lg bg-white p-5 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">
                            Senza nessuno ({{ board.unassigned.length }})
                        </h3>
                        <p class="mt-1 text-xs text-gray-500">
                            Un'attività senza incaricato non la fa nessuno, e
                            alla scadenza non c'è a chi chiedere.
                        </p>
                        <ul v-if="board.unassigned.length" class="mt-3 space-y-2 text-sm">
                            <li
                                v-for="item in board.unassigned"
                                :key="item.id"
                                class="rounded-md p-3"
                                :class="item.is_late ? 'bg-rose-50' : 'bg-gray-50'"
                            >
                                <span class="font-medium text-gray-900">{{ item.title }}</span>
                                <p class="mt-1 text-xs text-gray-600">
                                    {{ item.application_code }} ·
                                    {{ item.due_at ? `entro il ${formatDate(item.due_at)}` : 'senza scadenza' }}
                                </p>
                            </li>
                        </ul>
                        <p v-else class="mt-2 text-sm text-gray-500">
                            Tutto assegnato.
                        </p>
                    </section>
                </div>

                <p class="text-xs text-gray-500">
                    Le attività si assegnano dalla scheda della pratica, dove si
                    vede anche il carico di chi la può prendere.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
