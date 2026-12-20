<script setup>
/*
 * «Chiedi a FIANCA Growth».
 *
 * Tre scelte di interfaccia che non sono estetiche:
 *
 * 1. le **domande di esempio** sono in evidenza finché non si è chiesto
 *    niente. Un campo di testo vuoto davanti a uno strumento nuovo non viene
 *    usato, perché nessuno sa cosa può chiedere;
 * 2. il pannello **«dati usati»** è su ogni risposta, aperto di default la
 *    prima volta. Una risposta dell'assistente senza la traccia di come è
 *    stata ottenuta non si può controllare, e un numero che non si può
 *    controllare non si usa per decidere;
 * 3. i **link ai record** nella risposta si aprono nella piattaforma: la
 *    risposta è il punto di partenza, non la destinazione.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    conversations: { type: Array, default: () => [] },
    conversation: { type: Object, default: null },
    suggestions: { type: Array, default: () => [] },
    tools: { type: Array, default: () => [] },
    aiConfigured: { type: Boolean, default: false },
});

const page = usePage();
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({
    question: '',
    conversation_id: props.conversation?.id ?? null,
});

const bottom = ref(null);

watch(
    () => props.conversation?.messages?.length,
    async () => {
        await nextTick();
        bottom.value?.scrollIntoView({ behavior: 'smooth' });
    }
);

const submit = () => {
    form.conversation_id = props.conversation?.id ?? null;

    form.post(route('assistant.ask'), {
        preserveScroll: false,
        onSuccess: () => form.reset('question'),
    });
};

const askSuggestion = (question) => {
    form.question = question;
    submit();
};

const newConversation = () => router.get(route('assistant.index'));

const rate = (messageId, feedback) =>
    router.post(
        route('assistant.feedback', messageId),
        { feedback },
        { preserveScroll: true }
    );

const destroy = (id) =>
    router.delete(route('assistant.destroy', id), { preserveScroll: true });

const copied = ref(null);

const copy = async (message) => {
    try {
        await navigator.clipboard.writeText(message.content);
        copied.value = message.id;
        setTimeout(() => (copied.value = null), 2000);
    } catch {
        // Clipboard negata dal browser: l'export resta disponibile.
        copied.value = null;
    }
};

const formatDateTime = (value) =>
    value
        ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT', {
              day: '2-digit',
              month: '2-digit',
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';

/*
 * Markdown minimo: grassetto, elenchi e link.
 *
 * Non si usa una libreria e non si inietta HTML dal modello: il testo viene
 * prima neutralizzato, poi si riconoscono solo tre costrutti. Una risposta
 * AI renderizzata come HTML arbitrario è un vettore di XSS che non vale la
 * formattazione in più.
 */
const render = (text) => {
    const escaped = String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        // Anche le virgolette: senza, un link markdown con " nell'URL
        // uscirebbe dall'attributo href e inietterebbe un gestore di evento.
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

    return escaped
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        .replace(
            /\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/g,
            '<a href="$2" class="text-indigo-600 underline">$1</a>'
        )
        .replace(/^[-*]\s+(.*)$/gm, '<li>$1</li>')
        .replace(/(<li>[\s\S]*<\/li>)/, '<ul class="list-disc pl-5 space-y-1">$1</ul>')
        .replace(/\n{2,}/g, '</p><p class="mt-2">')
        .replace(/\n/g, '<br>');
};

const toolLabel = (tool) => {
    const parts = [tool.tool];

    if (tool.rows !== null && tool.rows !== undefined) {
        parts.push(`${tool.rows} righe`);
    }

    if (tool.truncated) {
        parts.push('elenco parziale');
    }

    if (tool.error) {
        parts.push(tool.error);
    }

    const args = Object.entries(tool.arguments || {})
        .filter(([, value]) => value !== null && value !== '' && value !== false)
        .map(([key, value]) => `${key}=${value}`);

    if (args.length) {
        parts.push(args.join(', '));
    }

    return parts.join(' · ');
};

const showTools = ref(true);
</script>

<template>
    <Head title="Assistente" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Chiedi a FIANCA Growth
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Risponde sui dati che vedi tu: pratiche, scadenze, avvisi, documenti,
                        opportunità, ritardi e ore.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <!--
                        Il canale Telegram si raggiunge da qui.

                        E' lo stesso assistente su un altro canale: metterlo
                        fra le configurazioni lo renderebbe una voce di
                        sistema invece di un modo di usare questa pagina.
                    -->
                    <Link
                        :href="route('telegram.index')"
                        class="text-sm text-indigo-600 hover:underline"
                    >
                        Su Telegram &rarr;
                    </Link>
                    <button
                        type="button"
                        class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                        @click="newConversation"
                    >
                        Nuova domanda
                    </button>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto grid max-w-7xl gap-6 px-4 sm:px-6 lg:grid-cols-4 lg:px-8">
                <!-- Cronologia -->
                <aside class="lg:col-span-1">
                    <div class="rounded-lg bg-white p-3 shadow-sm">
                        <h3 class="px-1 text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Le tue domande
                        </h3>

                        <p
                            v-if="conversations.length === 0"
                            class="mt-2 px-1 text-sm text-gray-500"
                        >
                            Nessuna conversazione.
                        </p>

                        <ul v-else class="mt-2 space-y-1">
                            <li
                                v-for="item in conversations"
                                :key="item.id"
                                class="group flex items-start gap-1"
                            >
                                <Link
                                    :href="route('assistant.index', { conversazione: item.id })"
                                    class="flex-1 rounded px-2 py-1.5 text-sm"
                                    :class="
                                        conversation && conversation.id === item.id
                                            ? 'bg-indigo-50 font-medium text-indigo-800'
                                            : 'text-gray-700 hover:bg-gray-50'
                                    "
                                >
                                    {{ item.title }}
                                    <span class="block text-xs text-gray-400">
                                        {{ formatDateTime(item.last_message_at) }}
                                    </span>
                                </Link>
                                <button
                                    type="button"
                                    class="mt-1 px-1 text-xs text-gray-300 hover:text-red-600 group-hover:text-gray-500"
                                    title="Elimina"
                                    @click="destroy(item.id)"
                                >
                                    &times;
                                </button>
                            </li>
                        </ul>
                    </div>

                    <!-- Cosa si può chiedere -->
                    <details class="mt-4 rounded-lg bg-white p-3 shadow-sm">
                        <summary class="cursor-pointer text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Cosa posso chiedere
                        </summary>
                        <ul class="mt-2 space-y-2 text-xs text-gray-600">
                            <li v-for="tool in tools" :key="tool.name">
                                <span class="font-mono text-gray-800">{{ tool.name }}</span>
                                <span class="block">{{ tool.description }}</span>
                            </li>
                        </ul>
                    </details>
                </aside>

                <!-- Conversazione -->
                <div class="space-y-4 lg:col-span-3">
                    <div
                        v-if="!aiConfigured"
                        class="rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"
                    >
                        Il provider AI non è configurato: serve la chiave API nell'Area
                        Configurazioni. Fino a quel momento l'assistente non può rispondere.
                    </div>

                    <div
                        v-if="flashError"
                        class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                    >
                        {{ flashError }}
                    </div>

                    <!-- Domande di esempio: solo quando non c'è una conversazione aperta. -->
                    <div v-if="!conversation" class="rounded-lg bg-white p-4 shadow-sm">
                        <h3 class="text-sm font-semibold text-gray-900">
                            Prova con una di queste
                        </h3>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <button
                                v-for="suggestion in suggestions"
                                :key="suggestion"
                                type="button"
                                :disabled="form.processing"
                                class="rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-sm text-indigo-800 transition hover:border-indigo-400 disabled:opacity-50"
                                @click="askSuggestion(suggestion)"
                            >
                                {{ suggestion }}
                            </button>
                        </div>
                    </div>

                    <!-- Messaggi -->
                    <div v-if="conversation" class="space-y-4">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="font-semibold text-gray-900">{{ conversation.title }}</h3>
                            <a
                                :href="route('assistant.export', conversation.id)"
                                class="text-sm text-indigo-600 hover:underline"
                            >
                                Esporta la conversazione
                            </a>
                        </div>

                        <article
                            v-for="message in conversation.messages"
                            :key="message.id"
                            class="rounded-lg p-4 shadow-sm"
                            :class="
                                message.role === 'user'
                                    ? 'border border-gray-200 bg-gray-50'
                                    : 'bg-white'
                            "
                        >
                            <p class="text-xs uppercase tracking-wide text-gray-500">
                                {{ message.role === 'user' ? 'La tua domanda' : 'Assistente' }}
                                · {{ formatDateTime(message.created_at) }}
                            </p>

                            <div
                                class="prose prose-sm mt-2 max-w-none text-gray-800"
                                v-html="`<p>${render(message.content)}</p>`"
                            />

                            <template v-if="message.role === 'assistant'">
                                <!-- Dati usati: la risposta deve essere verificabile. -->
                                <div
                                    v-if="message.tools_used.length"
                                    class="mt-3 rounded border border-gray-200 bg-gray-50 p-3"
                                >
                                    <button
                                        type="button"
                                        class="text-xs font-semibold uppercase tracking-wide text-gray-500"
                                        @click="showTools = !showTools"
                                    >
                                        Dati usati ({{ message.tools_used.length }})
                                    </button>
                                    <ul v-if="showTools" class="mt-2 space-y-1 text-xs text-gray-600">
                                        <li
                                            v-for="(tool, index) in message.tools_used"
                                            :key="index"
                                            class="font-mono"
                                            :class="tool.error ? 'text-amber-700' : ''"
                                        >
                                            {{ toolLabel(tool) }}
                                        </li>
                                    </ul>
                                </div>

                                <div class="mt-3 flex flex-wrap items-center gap-3 text-xs">
                                    <button
                                        type="button"
                                        class="text-gray-500 hover:underline"
                                        @click="copy(message)"
                                    >
                                        {{ copied === message.id ? 'Copiata' : 'Copia' }}
                                    </button>

                                    <template v-if="message.can_rate">
                                        <span class="text-gray-300">|</span>
                                        <button
                                            type="button"
                                            class="hover:underline"
                                            :class="
                                                message.feedback === 'useful'
                                                    ? 'font-semibold text-emerald-700'
                                                    : 'text-gray-500'
                                            "
                                            @click="rate(message.id, 'useful')"
                                        >
                                            Utile
                                        </button>
                                        <button
                                            type="button"
                                            class="hover:underline"
                                            :class="
                                                message.feedback === 'not_useful'
                                                    ? 'font-semibold text-rose-700'
                                                    : 'text-gray-500'
                                            "
                                            @click="rate(message.id, 'not_useful')"
                                        >
                                            Non utile
                                        </button>
                                    </template>

                                    <span v-if="message.error" class="text-amber-700">
                                        Dettaglio tecnico registrato nel registro azioni.
                                    </span>
                                </div>
                            </template>
                        </article>

                        <div ref="bottom" />
                    </div>

                    <!-- Campo domanda -->
                    <form class="rounded-lg bg-white p-4 shadow-sm" @submit.prevent="submit">
                        <label for="question" class="sr-only">La tua domanda</label>
                        <textarea
                            id="question"
                            v-model="form.question"
                            rows="3"
                            class="block w-full rounded border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            :placeholder="
                                conversation
                                    ? 'Fai un\'altra domanda su questo…'
                                    : 'Scrivi la tua domanda…'
                            "
                            :disabled="form.processing"
                            @keydown.enter.exact.prevent="submit"
                        />
                        <p v-if="form.errors.question" class="mt-1 text-sm text-red-600">
                            {{ form.errors.question }}
                        </p>

                        <div class="mt-3 flex items-center justify-between gap-3">
                            <p class="text-xs text-gray-500">
                                Invio per inviare. L'assistente legge solo i dati che vedi tu.
                            </p>
                            <button
                                type="submit"
                                :disabled="form.processing || form.question.trim().length < 3"
                                class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                {{ form.processing ? 'Sto leggendo i dati…' : 'Chiedi' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
