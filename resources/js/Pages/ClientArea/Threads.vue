<script setup>
import ClientLayout from '@/Layouts/ClientLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    threads: { type: Array, required: true },
    applications: { type: Array, required: true },
});

const page = usePage();
const companyName = computed(() => page.props.auth?.user?.client_name ?? null);
const flashError = computed(() => page.props.flash?.error || '');

const apri = ref(props.threads.length === 0);

const form = useForm({
    subject: '',
    body: '',
    application_id: '',
});

const invia = () => {
    form.post(route('client-area.threads.store'), {
        onSuccess: () => form.reset(),
    });
};
</script>

<template>
    <Head title="Conversazioni" />

    <ClientLayout title="Conversazioni" :company-name="companyName">
        <div class="space-y-4">
            <div
                v-if="flashError"
                class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
            >
                {{ flashError }}
            </div>

            <!-- Le conversazioni in corso -->
            <ul v-if="threads.length > 0" class="space-y-2">
                <li
                    v-for="filo in threads"
                    :key="filo.id"
                    class="rounded-lg bg-white p-4 shadow-sm"
                >
                    <Link
                        :href="route('client-area.threads.show', filo.id)"
                        class="block"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-sm font-semibold text-gray-900">
                                {{ filo.subject }}
                            </p>
                            <span
                                v-if="filo.unread"
                                class="mt-0.5 inline-flex h-2.5 w-2.5 shrink-0 rounded-full bg-indigo-600"
                                title="Ci sono messaggi nuovi"
                            ></span>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ filo.status_label }}
                            <span v-if="filo.application_code">
                                · pratica {{ filo.application_code }}
                            </span>
                            <span v-if="filo.last_message_at">
                                · {{ filo.last_message_at }}
                            </span>
                        </p>
                    </Link>
                </li>
            </ul>

            <div v-else class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow-sm">
                Non ci sono conversazioni. Se vi serve qualcosa, scriveteci qui
                sotto: vi rispondiamo in questa pagina e vi arriva una
                notifica.
            </div>

            <!-- Scrivere allo studio -->
            <div class="rounded-lg bg-white p-4 shadow-sm">
                <button
                    v-if="!apri"
                    type="button"
                    class="text-sm font-semibold text-indigo-600 hover:text-indigo-500"
                    @click="apri = true"
                >
                    Scrivici una cosa nuova
                </button>

                <form v-else class="space-y-3" @submit.prevent="invia">
                    <p class="text-sm font-medium text-gray-800">
                        Scrivici
                    </p>

                    <div>
                        <label
                            for="oggetto"
                            class="block text-xs font-medium text-gray-600"
                            >Di cosa si tratta (facoltativo)</label
                        >
                        <input
                            id="oggetto"
                            v-model="form.subject"
                            type="text"
                            maxlength="120"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            placeholder="Es. Fattura del fornitore"
                        />
                    </div>

                    <div v-if="applications.length > 0">
                        <label
                            for="pratica"
                            class="block text-xs font-medium text-gray-600"
                            >Riguarda una pratica? (facoltativo)</label
                        >
                        <select
                            id="pratica"
                            v-model="form.application_id"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        >
                            <option value="">Nessuna in particolare</option>
                            <option
                                v-for="pratica in applications"
                                :key="pratica.value"
                                :value="pratica.value"
                            >
                                {{ pratica.label }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label
                            for="messaggio"
                            class="block text-xs font-medium text-gray-600"
                            >Il messaggio</label
                        >
                        <textarea
                            id="messaggio"
                            v-model="form.body"
                            rows="4"
                            maxlength="2000"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        ></textarea>
                        <p v-if="form.errors.body" class="mt-1 text-xs text-rose-600">
                            {{ form.errors.body }}
                        </p>
                    </div>

                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                    >
                        Invia
                    </button>
                </form>
            </div>
        </div>
    </ClientLayout>
</template>
