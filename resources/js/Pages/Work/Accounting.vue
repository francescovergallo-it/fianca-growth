<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    accounting: { type: Object, required: true },
    performance: { type: Object, required: true },
    methods: { type: Object, default: () => ({}) },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const receivingId = ref(null);
const receivedForm = useForm({ received_at: '' });

const markReceived = (row) => {
    receivedForm.post(route('collections.received', row.id), {
        preserveScroll: true,
        onSuccess: () => {
            receivingId.value = null;
            receivedForm.reset();
        },
    });
};

const removePayment = (row) =>
    router.delete(route('collections.destroy', row.id), { preserveScroll: true });
</script>

<template>
    <Head title="Contabilità e performance" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Contabilità e performance
                </h2>
                <p class="mt-1 text-sm text-gray-500">
                    Cosa è maturato, cosa è entrato, cosa deve entrare — e come
                    sta andando il lavoro.
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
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

                <!-- I numeri -->
                <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">Maturato</p>
                        <p class="mt-1 text-xl font-semibold text-gray-900">
                            {{ accounting.accrued_formatted }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">Incassato</p>
                        <p class="mt-1 text-xl font-semibold text-emerald-700">
                            {{ accounting.collected_formatted }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">Da incassare</p>
                        <p class="mt-1 text-xl font-semibold text-gray-900">
                            {{ accounting.expected_formatted }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">Scaduto</p>
                        <p class="mt-1 text-xl font-semibold text-rose-700">
                            {{ accounting.overdue_formatted }}
                        </p>
                    </div>
                    <!--
                        «Mai pianificato» è il buco che si vede solo qui: denaro
                        maturato di cui nessuno si è ancora occupato, che senza
                        questa casella si confonderebbe con quello che ha una
                        scadenza.
                    -->
                    <div class="rounded-lg bg-white p-4 shadow-sm">
                        <p class="text-xs uppercase tracking-wide text-gray-500">
                            Senza scadenza di incasso
                        </p>
                        <p class="mt-1 text-xl font-semibold text-amber-700">
                            {{ accounting.unscheduled_formatted }}
                        </p>
                    </div>
                </section>

                <p class="text-xs text-gray-500">{{ accounting.note }}</p>

                <!-- Scadenzario -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-800">
                        Scadenzario incassi
                    </h3>

                    <table
                        v-if="accounting.schedule.length"
                        class="mt-3 min-w-full divide-y divide-gray-200 text-sm"
                    >
                        <thead>
                            <tr class="text-left text-xs uppercase text-gray-500">
                                <th class="py-2 pr-3">Azienda</th>
                                <th class="py-2 pr-3">Voce</th>
                                <th class="py-2 pr-3">Scadenza</th>
                                <th class="py-2 pr-3 text-right">Importo</th>
                                <th class="py-2 text-right">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in accounting.schedule" :key="row.id">
                                <td class="py-2 pr-3 text-gray-900">{{ row.client_name }}</td>
                                <td class="py-2 pr-3 text-gray-700">{{ row.description }}</td>
                                <td class="py-2 pr-3">
                                    <span :class="row.is_overdue ? 'font-semibold text-rose-700' : 'text-gray-700'">
                                        {{ formatDate(row.due_at) }}
                                    </span>
                                </td>
                                <td class="py-2 pr-3 text-right text-gray-900">
                                    {{ row.amount_formatted }}
                                </td>
                                <td class="py-2 text-right">
                                    <button
                                        type="button"
                                        class="text-xs text-indigo-700 underline"
                                        @click="receivingId = receivingId === row.id ? null : row.id"
                                    >
                                        incassato
                                    </button>
                                    <button
                                        type="button"
                                        class="ml-3 text-xs text-rose-700 underline"
                                        @click="removePayment(row)"
                                    >
                                        elimina
                                    </button>

                                    <form
                                        v-if="receivingId === row.id"
                                        class="mt-2 flex items-center justify-end gap-2"
                                        @submit.prevent="markReceived(row)"
                                    >
                                        <TextInput
                                            v-model="receivedForm.received_at"
                                            type="date"
                                            min="1900-01-01"
                                            max="9999-12-31"
                                            class="text-xs"
                                        />
                                        <InputError class="mt-2" :message="receivedForm.errors.received_at" />
                                        <PrimaryButton :disabled="receivedForm.processing">
                                            Conferma
                                        </PrimaryButton>
                                    </form>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <p v-else class="mt-2 text-sm text-gray-500">
                        Nessun incasso programmato. Gli incassi si registrano
                        dalla pagina dei mandati di ogni cliente.
                    </p>
                </section>

                <!-- Performance -->
                <section class="rounded-lg bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-base font-semibold text-gray-800">
                            Lavoro concluso
                        </h3>
                        <span class="text-xs text-gray-500">
                            dal {{ formatDate(performance.from) }} al
                            {{ formatDate(performance.to) }}
                        </span>
                    </div>

                    <div class="mt-2 flex flex-wrap gap-5 text-sm">
                        <span class="text-gray-700">
                            Attività: <strong>{{ performance.totals.done }}</strong>
                        </span>
                        <span class="text-gray-700">
                            Peso: <strong>{{ performance.totals.weight }}</strong>
                        </span>
                        <span :class="performance.totals.late ? 'text-rose-700' : 'text-gray-700'">
                            Chiuse in ritardo:
                            <strong>{{ performance.totals.late }}</strong>
                        </span>
                        <span v-if="performance.totals.on_time_percent !== null" class="text-gray-700">
                            Nei tempi:
                            <strong>{{ performance.totals.on_time_percent }}%</strong>
                        </span>
                    </div>

                    <table
                        v-if="performance.people.length"
                        class="mt-3 min-w-full divide-y divide-gray-200 text-sm"
                    >
                        <thead>
                            <tr class="text-left text-xs uppercase text-gray-500">
                                <th class="py-2 pr-3">Persona</th>
                                <th class="py-2 pr-3 text-right">Concluse</th>
                                <th class="py-2 pr-3 text-right">Peso</th>
                                <th class="py-2 pr-3 text-right">In ritardo</th>
                                <th class="py-2 pr-3 text-right">Nei tempi</th>
                                <th class="py-2 pr-3 text-right">Durata media</th>
                                <th class="py-2 text-right">Verificate</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in performance.people" :key="row.id">
                                <td class="py-2 pr-3 font-medium text-gray-900">{{ row.name }}</td>
                                <td class="py-2 pr-3 text-right text-gray-700">{{ row.done }}</td>
                                <td class="py-2 pr-3 text-right text-gray-700">{{ row.weight }}</td>
                                <td
                                    class="py-2 pr-3 text-right"
                                    :class="row.late ? 'text-rose-700' : 'text-gray-500'"
                                >
                                    {{ row.late }}
                                </td>
                                <td class="py-2 pr-3 text-right text-gray-700">
                                    {{ row.on_time_percent === null ? '—' : `${row.on_time_percent}%` }}
                                </td>
                                <td class="py-2 pr-3 text-right text-gray-700">
                                    {{ row.average_hours === null ? '—' : `${row.average_hours} h` }}
                                </td>
                                <td class="py-2 text-right text-gray-700">{{ row.verified }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <p v-else class="mt-2 text-sm text-gray-500">
                        Nessuna attività conclusa nel periodo.
                    </p>

                    <p class="mt-3 text-xs text-gray-500">{{ performance.note }}</p>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
