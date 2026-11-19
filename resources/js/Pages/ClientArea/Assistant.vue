<script setup>
/*
 * L'assistente dell'azienda.
 *
 * La pagina si apre anche quando l'assistente non è utilizzabile, e dice
 * perché: con l'interruttore spento o il consenso mancante, una pagina che non
 * c'è fa pensare a un guasto, mentre un motivo scritto porta dove si deve
 * andare.
 */
import ClientLayout from '@/Layouts/ClientLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';

const props = defineProps({
    ready: { type: Boolean, required: true },
    reason: { type: String, default: null },
    needsConsent: { type: Boolean, default: false },
    conversations: { type: Array, required: true },
    conversation: { type: Object, default: null },
    suggestions: { type: Array, required: true },
    canAnswer: { type: Array, required: true },
});

const page = usePage();
const companyName = computed(() => page.props.auth?.user?.client_name ?? null);

const form = useForm({
    question: '',
    conversation_id: props.conversation?.id ?? null,
});

const fondo = ref(null);

const messaggi = computed(() => props.conversation?.messages ?? []);

watch(messaggi, async () => {
    await nextTick();
    fondo.value?.scrollIntoView({ behavior: 'smooth' });
});

const invia = () => {
    if (form.question.trim().length < 3) {
        return;
    }

    form.post(route('client-area.assistant.ask'), {
        preserveScroll: true,
        onSuccess: () => form.reset('question'),
    });
};

const chiedi = (testo) => {
    form.question = testo;
    invia();
};
</script>

<template>
    <Head title="Assistente" />

    <ClientLayout title="Assistente" :company-name="companyName">
        <!-- Non utilizzabile: si dice perché, e dove andare. -->
        <div v-if="!ready" class="space-y-4">
            <div
                class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
            >
                {{ reason }}
            </div>

            <Link
                v-if="needsConsent"
                :href="route('client-area.privacy.show')"
                class="inline-flex items-center rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500"
            >
                Vai alla pagina Privacy
            </Link>
        </div>

        <div v-else class="space-y-4">
            <!-- Cosa sa fare: si impara leggendo, non provando. -->
            <div
                v-if="messaggi.length === 0"
                class="rounded-lg border border-gray-200 bg-white p-4"
            >
                <p class="text-sm text-gray-700">
                    Posso risponderti su quello che riguarda la tua azienda:
                </p>
                <ul class="mt-2 space-y-1 text-sm text-gray-600">
                    <li v-for="voce in canAnswer" :key="voce.name">
                        — {{ voce.description }}
                    </li>
                </ul>
                <p class="mt-3 text-xs text-gray-500">
                    Per pareri su ammissibilità, tempi dell'ente o cosa
                    conviene fare, risponde chi segue la tua pratica: scrivici
                    dalla pagina della pratica.
                </p>
            </div>

            <!-- La conversazione -->
            <div v-if="messaggi.length > 0" class="space-y-3">
                <div
                    v-for="messaggio in messaggi"
                    :key="messaggio.id"
                    class="flex"
                    :class="
                        messaggio.role === 'user'
                            ? 'justify-end'
                            : 'justify-start'
                    "
                >
                    <div
                        class="max-w-[85%] whitespace-pre-line rounded-2xl px-4 py-2.5 text-sm"
                        :class="
                            messaggio.role === 'user'
                                ? 'bg-indigo-600 text-white'
                                : 'bg-white text-gray-800 ring-1 ring-gray-200'
                        "
                    >
                        {{ messaggio.content }}
                    </div>
                </div>
                <div ref="fondo"></div>
            </div>

            <!-- Domande di esempio: solo all'inizio, poi ingombrano. -->
            <div v-if="messaggi.length === 0" class="flex flex-wrap gap-2">
                <button
                    v-for="esempio in suggestions"
                    :key="esempio"
                    type="button"
                    class="rounded-full bg-white px-3 py-1.5 text-xs text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50"
                    @click="chiedi(esempio)"
                >
                    {{ esempio }}
                </button>
            </div>

            <!-- La domanda. Sticky in basso: su telefono è dove sta il pollice. -->
            <form
                class="sticky bottom-20 sm:bottom-4"
                @submit.prevent="invia"
            >
                <div
                    class="flex items-end gap-2 rounded-xl border border-gray-200 bg-white p-2 shadow-sm"
                >
                    <textarea
                        v-model="form.question"
                        rows="2"
                        maxlength="1000"
                        placeholder="Scrivi la tua domanda…"
                        class="min-w-0 flex-1 resize-none border-0 text-sm focus:ring-0"
                        @keydown.enter.exact.prevent="invia"
                    ></textarea>
                    <button
                        type="submit"
                        :disabled="form.processing || form.question.trim().length < 3"
                        class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                    >
                        {{ form.processing ? '…' : 'Invia' }}
                    </button>
                </div>
                <p v-if="form.errors.question" class="mt-1 text-xs text-rose-600">
                    {{ form.errors.question }}
                </p>
            </form>

            <!-- Le conversazioni precedenti, se ce ne sono. -->
            <div v-if="conversations.length > 1" class="pt-2">
                <p class="text-xs font-medium uppercase tracking-wide text-gray-500">
                    Le tue domande precedenti
                </p>
                <ul class="mt-2 space-y-1">
                    <li v-for="riga in conversations" :key="riga.id">
                        <Link
                            :href="
                                route('client-area.assistant.index', {
                                    conversazione: riga.id,
                                })
                            "
                            class="text-sm text-indigo-600 hover:text-indigo-500"
                            :class="
                                conversation && conversation.id === riga.id
                                    ? 'font-semibold'
                                    : ''
                            "
                        >
                            {{ riga.title }}
                        </Link>
                    </li>
                </ul>
            </div>
        </div>
    </ClientLayout>
</template>
