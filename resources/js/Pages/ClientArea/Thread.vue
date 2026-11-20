<script setup>
import ClientLayout from '@/Layouts/ClientLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    thread: { type: Object, required: true },
    messages: { type: Array, required: true },
});

const page = usePage();
const companyName = computed(() => page.props.auth?.user?.client_name ?? null);
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({ body: '' });

const invia = () => {
    form.post(route('client-area.threads.reply', props.thread.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const quando = (valore) =>
    valore ? new Date(valore.replace(' ', 'T')).toLocaleString('it-IT') : '';
</script>

<template>
    <Head :title="thread.subject" />

    <ClientLayout :title="thread.subject" :company-name="companyName">
        <div class="space-y-4">
            <div
                v-if="flashError"
                class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
            >
                {{ flashError }}
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm text-gray-600">
                    {{ thread.status_label }}
                    <span v-if="thread.application_code">
                        · pratica {{ thread.application_code }}
                    </span>
                </p>
                <Link
                    :href="route('client-area.threads.index')"
                    class="text-sm font-medium text-indigo-600 hover:text-indigo-500"
                    >Tutte le conversazioni</Link
                >
            </div>

            <div class="space-y-3">
                <div
                    v-for="messaggio in messages"
                    :key="messaggio.id"
                    class="flex"
                    :class="
                        messaggio.side === 'client'
                            ? 'justify-end'
                            : 'justify-start'
                    "
                >
                    <div class="max-w-[85%]">
                        <div
                            class="whitespace-pre-line rounded-2xl px-4 py-2.5 text-sm"
                            :class="
                                messaggio.side === 'client'
                                    ? 'bg-indigo-600 text-white'
                                    : 'bg-white text-gray-800 ring-1 ring-gray-200'
                            "
                        >
                            {{ messaggio.body }}
                        </div>
                        <p
                            class="mt-1 text-xs text-gray-500"
                            :class="
                                messaggio.side === 'client' ? 'text-right' : ''
                            "
                        >
                            {{ messaggio.author }} ·
                            {{ quando(messaggio.created_at) }}
                        </p>
                    </div>
                </div>
            </div>

            <form
                v-if="!thread.is_closed"
                class="sticky bottom-20 space-y-2 rounded-lg bg-white p-3 shadow-sm sm:bottom-4"
                @submit.prevent="invia"
            >
                <textarea
                    v-model="form.body"
                    rows="3"
                    maxlength="2000"
                    placeholder="Scrivi un messaggio…"
                    class="block w-full resize-none rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                ></textarea>
                <p v-if="form.errors.body" class="text-xs text-rose-600">
                    {{ form.errors.body }}
                </p>
                <button
                    type="submit"
                    :disabled="form.processing || form.body.trim().length < 2"
                    class="w-full rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50 sm:w-auto"
                >
                    Invia
                </button>
            </form>

            <p
                v-else
                class="rounded-md bg-gray-50 px-4 py-3 text-sm text-gray-600"
            >
                Questa conversazione è chiusa. Se la cosa torna, scriveteci una
                conversazione nuova dalla pagina delle conversazioni.
            </p>
        </div>
    </ClientLayout>
</template>
