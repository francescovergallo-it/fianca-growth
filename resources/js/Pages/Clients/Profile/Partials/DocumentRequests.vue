<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    clientId: { type: Number, required: true },
    register: { type: Object, required: true },
    documentTypes: { type: Array, default: () => [] },
    applications: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
});

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const showForm = ref(false);
const showClosed = ref(false);

const form = useForm({
    document_type_id: '',
    title: '',
    grant_application_id: '',
    instructions: '',
    due_at: '',
});

const submit = () => {
    form.post(route('clients.profile.requests.store', props.clientId), {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false;
            form.reset();
        },
    });
};

const waiveForm = useForm({ reason: '' });
const waivingId = ref(null);

const waive = (request) => {
    waiveForm.post(
        route('clients.profile.requests.waive', [props.clientId, request.id]),
        {
            preserveScroll: true,
            onSuccess: () => {
                waivingId.value = null;
                waiveForm.reset();
            },
        },
    );
};

const pending = computed(() =>
    props.register.requests.filter((item) => item.status === 'pending'),
);

const closed = computed(() =>
    props.register.requests.filter((item) => item.status !== 'pending'),
);
</script>

<template>
    <div class="rounded-lg bg-white p-4 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h3 class="text-base font-semibold text-gray-900">
                    Documenti richiesti al cliente
                </h3>
                <p class="mt-1 text-sm text-gray-600">
                    Cosa è stato chiesto, quando, con quale scadenza e quanti
                    solleciti. Una richiesta si chiude <strong>da sola</strong>
                    quando il documento entra in archivio.
                </p>
            </div>
            <SecondaryButton v-if="canManage" type="button" @click="showForm = !showForm">
                Chiedi un documento
            </SecondaryButton>
        </div>

        <!-- Contatori -->
        <div class="mt-3 flex flex-wrap gap-4 text-sm">
            <span class="text-gray-700">
                In attesa:
                <strong>{{ register.counts.pending }}</strong>
            </span>
            <span :class="register.counts.overdue ? 'text-rose-700' : 'text-gray-700'">
                Scaduti:
                <strong>{{ register.counts.overdue }}</strong>
            </span>
            <span class="text-gray-500">
                Ricevuti: {{ register.counts.received }}
            </span>
        </div>

        <!-- Form -->
        <form
            v-if="showForm"
            class="mt-4 space-y-3 rounded-md border border-gray-200 p-4"
            @submit.prevent="submit"
        >
            <div class="grid gap-3 md:grid-cols-2">
                <div>
                    <InputLabel for="request_type" value="Tipo di documento" />
                    <select
                        id="request_type"
                        v-model="form.document_type_id"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    >
                        <option value="">— altro (scrivi sotto) —</option>
                        <option
                            v-for="type in documentTypes"
                            :key="type.id"
                            :value="type.id"
                        >
                            {{ type.name }}
                        </option>
                    </select>
                </div>
                <div>
                    <InputLabel
                        for="request_title"
                        value="Oppure: che cosa serve"
                    />
                    <TextInput
                        id="request_title"
                        v-model="form.title"
                        class="mt-1 block w-full"
                        placeholder="Planimetria del capannone"
                    />
                    <p v-if="form.errors.title" class="mt-1 text-xs text-rose-700">
                        {{ form.errors.title }}
                    </p>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-2">
                <div>
                    <InputLabel for="request_application" value="Per la pratica (facoltativo)" />
                    <select
                        id="request_application"
                        v-model="form.grant_application_id"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    >
                        <option value="">— nessuna pratica —</option>
                        <option
                            v-for="application in applications"
                            :key="application.id"
                            :value="application.id"
                        >
                            {{ application.code }}
                        </option>
                    </select>
                </div>
                <div>
                    <InputLabel for="request_due" value="Entro il" />
                    <TextInput
                        id="request_due"
                        v-model="form.due_at"
                        type="date"
                        min="1900-01-01"
                        max="9999-12-31"
                        class="mt-1 block w-full"
                    />
                    <InputError class="mt-2" :message="form.errors.due_at" />
                    <p class="mt-1 text-xs text-gray-500">
                        Vuoto = 15 giorni. La scadenza è ciò che fa partire il
                        sollecito.
                    </p>
                </div>
            </div>

            <div>
                <InputLabel for="request_instructions" value="Istruzioni per il cliente" />
                <textarea
                    id="request_instructions"
                    v-model="form.instructions"
                    rows="2"
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    placeholder="In PDF, fronte e retro, in corso di validità"
                ></textarea>
            </div>

            <div class="flex items-center gap-2">
                <PrimaryButton :disabled="form.processing">Registra la richiesta</PrimaryButton>
                <SecondaryButton type="button" @click="showForm = false">Annulla</SecondaryButton>
            </div>
        </form>

        <!-- In attesa -->
        <div v-if="pending.length" class="mt-4 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead>
                    <tr class="text-left text-xs uppercase text-gray-500">
                        <th class="py-2 pr-3">Documento</th>
                        <th class="py-2 pr-3">Chiesto il</th>
                        <th class="py-2 pr-3">Entro il</th>
                        <th class="py-2 pr-3">Solleciti</th>
                        <th v-if="canManage" class="py-2 text-right">Azioni</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr v-for="request in pending" :key="request.id">
                        <td class="py-2 pr-3">
                            <div class="font-medium text-gray-900">{{ request.title }}</div>
                            <div v-if="request.instructions" class="text-xs text-gray-500">
                                {{ request.instructions }}
                            </div>
                            <div v-if="request.application_code" class="text-xs text-gray-500">
                                Pratica {{ request.application_code }}
                            </div>
                        </td>
                        <td class="py-2 pr-3 text-gray-700">
                            {{ formatDate(request.requested_at) }}
                            <div v-if="request.requested_by" class="text-xs text-gray-500">
                                {{ request.requested_by }}
                            </div>
                        </td>
                        <td class="py-2 pr-3">
                            <span :class="request.is_overdue ? 'font-semibold text-rose-700' : 'text-gray-700'">
                                {{ formatDate(request.due_at) }}
                            </span>
                            <div v-if="request.is_overdue" class="text-xs text-rose-700">
                                in ritardo di {{ request.days_overdue }} giorni
                            </div>
                        </td>
                        <td class="py-2 pr-3 text-gray-700">
                            {{ request.reminder_count }}
                            <div v-if="request.last_reminder_at" class="text-xs text-gray-500">
                                ultimo: {{ formatDate(request.last_reminder_at) }}
                            </div>
                        </td>
                        <td v-if="canManage" class="py-2 text-right">
                            <button
                                type="button"
                                class="text-xs text-indigo-700 underline"
                                @click="waivingId = waivingId === request.id ? null : request.id"
                            >
                                non serve più
                            </button>

                            <div v-if="waivingId === request.id" class="mt-2 text-left">
                                <TextInput
                                    v-model="waiveForm.reason"
                                    class="block w-full text-xs"
                                    placeholder="Perché non serve più"
                                />
                                <p v-if="waiveForm.errors.reason" class="mt-1 text-xs text-rose-700">
                                    {{ waiveForm.errors.reason }}
                                </p>
                                <button
                                    type="button"
                                    class="mt-1 text-xs text-indigo-700 underline"
                                    @click="waive(request)"
                                >
                                    conferma
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-else class="mt-4 text-sm text-gray-500">
            Nessun documento in attesa.
        </p>

        <!-- Storico: è la parte che serve quando qualcuno dice «non me
             l'avete mai chiesto» -->
        <div v-if="closed.length" class="mt-4">
            <button
                type="button"
                class="text-sm text-indigo-700 underline"
                @click="showClosed = !showClosed"
            >
                {{ showClosed ? 'Nascondi' : 'Mostra' }} lo storico
                ({{ closed.length }})
            </button>

            <table v-if="showClosed" class="mt-2 min-w-full divide-y divide-gray-200 text-sm">
                <tbody class="divide-y divide-gray-100">
                    <tr v-for="request in closed" :key="request.id" class="text-gray-600">
                        <td class="py-2 pr-3">{{ request.title }}</td>
                        <td class="py-2 pr-3 text-xs">
                            chiesto il {{ formatDate(request.requested_at) }}
                        </td>
                        <td class="py-2 pr-3 text-xs">{{ request.status_label }}</td>
                        <td class="py-2 pr-3 text-xs">
                            <span v-if="request.fulfilled_at">
                                arrivato il {{ formatDate(request.fulfilled_at) }}
                            </span>
                            <span v-else-if="request.resolution_note">
                                {{ request.resolution_note }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
