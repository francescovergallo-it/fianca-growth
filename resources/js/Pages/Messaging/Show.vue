<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ClientNoticeFields from '@/Components/ClientNoticeFields.vue';
import InputError from '@/Components/InputError.vue';
import OpinionPanel from './Partials/OpinionPanel.vue';

const props = defineProps({
    thread: { type: Object, required: true },
    messages: { type: Array, required: true },
    assignable: { type: Array, required: true },
    // La domanda su una spesa, con bozza e fonti: null nelle altre conversazioni.
    opinion: { type: Object, default: null },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({
    body: '',
    source: 'platform',
    notice: 'platform_email',
    confirmed: false,
});

// Finché non si è risposto, serve dire di aver controllato bozza e fonti.
const needsConfirm = computed(() => props.opinion !== null && !props.opinion.answered_at);

const useDraft = (draft) => {
    form.body = draft;
    form.confirmed = false;
    document.getElementById('reply_body')?.focus();
};

const rispondi = () => {
    form.post(route('threads.reply', props.thread.id), {
        preserveScroll: true,
        onSuccess: () => form.reset('body', 'confirmed'),
    });
};

const assegna = (event) => {
    router.post(
        route('threads.assign', props.thread.id),
        { assigned_to: event.target.value || null },
        { preserveScroll: true },
    );
};

const chiudi = () => {
    router.post(route('threads.close', props.thread.id), {}, { preserveScroll: true });
};

const riapri = () => {
    router.post(route('threads.reopen', props.thread.id), {}, { preserveScroll: true });
};

const quando = (valore) =>
    valore ? new Date(valore.replace(' ', 'T')).toLocaleString('it-IT') : '';
</script>

<template>
    <Head :title="thread.subject" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs uppercase tracking-wide text-gray-500">
                        Conversazione
                    </p>
                    <h2 class="truncate text-xl font-semibold leading-tight text-gray-800">
                        {{ thread.subject }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        <Link
                            :href="route('clients.show', thread.client_id)"
                            class="font-medium text-indigo-600 hover:text-indigo-500"
                        >
                            {{ thread.client_name }}
                        </Link>
                        <span v-if="thread.application_code">
                            · pratica {{ thread.application_code }}
                        </span>
                    </p>
                </div>
                <Link
                    :href="route('threads.index')"
                    class="text-sm font-medium text-indigo-600 hover:text-indigo-500"
                    >Tutte le conversazioni</Link
                >
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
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

                <!-- Stato e presa in carico -->
                <div
                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-4 shadow-sm"
                >
                    <div class="flex items-center gap-3">
                        <span
                            class="inline-flex rounded-full px-2.5 py-0.5 text-xs"
                            :class="
                                thread.status === 'waiting_studio'
                                    ? 'bg-rose-50 text-rose-700 ring-1 ring-rose-200'
                                    : 'bg-gray-100 text-gray-600'
                            "
                        >
                            {{ thread.status_label }}
                        </span>

                        <label v-if="can.reply" class="text-sm text-gray-600">
                            La segue
                            <select
                                class="ml-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                :value="thread.assignee_id || ''"
                                @change="assegna"
                            >
                                <option value="">nessuno</option>
                                <option
                                    v-for="persona in assignable"
                                    :key="persona.value"
                                    :value="persona.value"
                                >
                                    {{ persona.label }}
                                </option>
                            </select>
                        </label>
                    </div>

                    <div v-if="can.reply">
                        <SecondaryButton v-if="thread.is_closed" @click="riapri">
                            Riapri
                        </SecondaryButton>
                        <DangerButton v-else @click="chiudi">Chiudi</DangerButton>
                    </div>
                </div>

                <!-- I messaggi -->
                <div class="space-y-3">
                    <div
                        v-for="messaggio in messages"
                        :key="messaggio.id"
                        class="flex"
                        :class="
                            messaggio.side === 'studio'
                                ? 'justify-end'
                                : 'justify-start'
                        "
                    >
                        <div class="max-w-[85%]">
                            <div
                                class="whitespace-pre-line rounded-2xl px-4 py-2.5 text-sm"
                                :class="
                                    messaggio.side === 'studio'
                                        ? 'bg-indigo-600 text-white'
                                        : 'bg-white text-gray-800 ring-1 ring-gray-200'
                                "
                            >
                                {{ messaggio.body }}
                            </div>
                            <p
                                class="mt-1 text-xs text-gray-500"
                                :class="
                                    messaggio.side === 'studio'
                                        ? 'text-right'
                                        : ''
                                "
                            >
                                {{ messaggio.author }} ·
                                {{ quando(messaggio.created_at) }}
                                <!-- «L'ho scritto io» e «me l'ha detto al
                                     telefono» hanno un valore diverso quando
                                     tre mesi dopo si discute. -->
                                <span v-if="messaggio.source_label">
                                    · {{ messaggio.source_label }}
                                </span>
                            </p>
                        </div>
                    </div>
                </div>

                <OpinionPanel
                    v-if="opinion"
                    :thread-id="thread.id"
                    :opinion="opinion"
                    :can-reply="can.reply && !thread.is_closed"
                    @use="useDraft"
                />

                <!-- La risposta -->
                <form
                    v-if="can.reply && !thread.is_closed"
                    class="space-y-2 rounded-lg bg-white p-4 shadow-sm"
                    @submit.prevent="rispondi"
                >
                    <textarea
                        id="reply_body"
                        v-model="form.body"
                        aria-label="Risposta al cliente"
                        :rows="opinion ? 10 : 4"
                        maxlength="5000"
                        placeholder="Scrivi la risposta al cliente…"
                        class="block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    ></textarea>
                    <p v-if="form.errors.body" class="text-xs text-rose-600">
                        {{ form.errors.body }}
                    </p>

                    <ClientNoticeFields v-model:notice="form.notice" />

                    <div v-if="needsConfirm">
                        <label class="flex items-start gap-2 text-sm text-gray-800">
                            <input v-model="form.confirmed" type="checkbox" class="mt-0.5 rounded border-gray-300 text-growth-700" />
                            Ho controllato la risposta e le fonti: si può inviare al cliente.
                        </label>
                        <InputError class="mt-1" :message="form.errors.confirmed" />
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <label class="text-sm text-gray-600">
                            <select
                                v-model="form.source"
                                class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            >
                                <option value="platform">
                                    Scrivo io adesso
                                </option>
                                <option value="phone">
                                    Trascrivo una telefonata
                                </option>
                            </select>
                        </label>

                        <PrimaryButton :disabled="form.processing || (needsConfirm && !form.confirmed)">
                            Invia al cliente
                        </PrimaryButton>
                    </div>

                    <p class="text-xs text-gray-500">
                        Il cliente lo legge nella sua area. Qui dentro non ci sono messaggi interni: per
                        gli appunti usa le note dell'azienda.
                    </p>
                </form>

                <p
                    v-else-if="thread.is_closed"
                    class="rounded-md bg-gray-50 px-4 py-3 text-sm text-gray-600"
                >
                    Conversazione chiusa. Riaprila se la cosa torna, oppure
                    apri una conversazione nuova se si tratta di altro: così
                    resta leggibile che sono due cose diverse.
                </p>
                <p
                    v-else
                    class="rounded-md bg-gray-50 px-4 py-3 text-sm text-gray-600"
                >
                    Puoi leggere ma non rispondere.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
