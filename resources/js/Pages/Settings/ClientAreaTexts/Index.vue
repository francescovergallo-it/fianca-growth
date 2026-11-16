<script setup>
/*
 * Testi dell'Area Cliente, lato amministratore.
 *
 * Il flusso è bozza → pubblica → (se cambia) versione nuova → pubblica.
 * L'interfaccia lo rende visibile: una versione pubblicata non ha il
 * pulsante «Modifica», ha «Nuova versione».
 *
 * In cima lo stato dei due documenti che contano, perché la domanda a cui
 * questa pagina deve rispondere a vista è «il gate dell'Area Cliente è
 * attivo?». Senza informativa pubblicata non lo è, e non saperlo porterebbe
 * a credere che i clienti l'abbiano accettata.
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    texts: { type: Array, default: () => [] },
    kinds: { type: Object, default: () => ({}) },
    status: { type: Object, required: true },
});

const grouped = computed(() => {
    const groups = {};

    for (const key of Object.keys(props.kinds)) {
        groups[key] = props.texts.filter((text) => text.kind === key);
    }

    return groups;
});

const showCreate = ref(false);
const editing = ref(null);

const createForm = useForm({
    kind: 'guida',
    title: '',
    body: '',
    slug: '',
    sort_order: 0,
});

const editForm = useForm({ title: '', body: '', sort_order: 0 });

const startEdit = (text) => {
    editing.value = text.id;
    editForm.title = text.title;
    // `body` arriva pieno solo per le bozze, che sono le uniche modificabili.
    editForm.body = text.body ?? '';
    editForm.sort_order = text.sort_order;
};

const submitCreate = () =>
    createForm.post(route('settings.client-area-texts.store'), {
        preserveScroll: true,
        onSuccess: () => {
            showCreate.value = false;
            createForm.reset();
        },
    });

const submitEdit = (id) =>
    editForm.put(route('settings.client-area-texts.update', id), {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = null;
        },
    });

const publish = (id) =>
    router.post(route('settings.client-area-texts.publish', id), {}, { preserveScroll: true });

const unpublish = (id) =>
    router.post(route('settings.client-area-texts.unpublish', id), {}, { preserveScroll: true });

const newVersion = (id) =>
    router.post(route('settings.client-area-texts.new-version', id), {}, { preserveScroll: true });

const destroy = (id) =>
    router.delete(route('settings.client-area-texts.destroy', id), { preserveScroll: true });
</script>

<template>
    <Head title="Testi dell'Area Cliente" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Testi dell'Area Cliente
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <!-- Stato -->
                <div class="grid gap-3 sm:grid-cols-3">
                    <div
                        class="rounded-lg border p-4"
                        :class="
                            status.privacy_published
                                ? 'border-green-200 bg-green-50'
                                : 'border-amber-300 bg-amber-50'
                        "
                    >
                        <p class="text-xs uppercase tracking-wide text-gray-600">
                            Informativa privacy
                        </p>
                        <p class="mt-1 font-semibold text-gray-900">
                            {{ status.privacy_published ? 'Pubblicata' : 'Non pubblicata' }}
                        </p>
                        <p class="mt-1 text-xs text-gray-700">
                            {{
                                status.privacy_published
                                    ? 'I clienti devono prenderne atto al primo accesso.'
                                    : 'Nessuna presa d\'atto richiesta ai clienti.'
                            }}
                        </p>
                    </div>

                    <div
                        class="rounded-lg border p-4"
                        :class="
                            status.ai_consent_published
                                ? 'border-green-200 bg-green-50'
                                : 'border-gray-200 bg-white'
                        "
                    >
                        <p class="text-xs uppercase tracking-wide text-gray-600">Consenso AI</p>
                        <p class="mt-1 font-semibold text-gray-900">
                            {{ status.ai_consent_published ? 'Pubblicato' : 'Non pubblicato' }}
                        </p>
                        <p class="mt-1 text-xs text-gray-700">
                            Non blocca mai l'accesso: un consenso obbligatorio non è un consenso.
                        </p>
                    </div>

                    <div class="rounded-lg border border-gray-200 bg-white p-4">
                        <p class="text-xs uppercase tracking-wide text-gray-600">Guida</p>
                        <p class="mt-1 font-semibold text-gray-900">
                            {{ status.guide_sections }} sezioni pubblicate
                        </p>
                    </div>
                </div>

                <!-- Nuova bozza -->
                <div class="rounded-lg bg-white p-4 shadow">
                    <button
                        v-if="!showCreate"
                        type="button"
                        class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700"
                        @click="showCreate = true"
                    >
                        Nuovo testo
                    </button>

                    <form v-else class="space-y-4" @submit.prevent="submitCreate">
                        <div>
                            <label for="kind" class="block text-sm font-medium text-gray-700">
                                Tipo
                            </label>
                            <select
                                id="kind"
                                v-model="createForm.kind"
                                class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                            >
                                <option v-for="(label, value) in kinds" :key="value" :value="value">
                                    {{ label }}
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-gray-500">
                                Informativa e consenso hanno una sola versione pubblicata alla
                                volta. La guida può avere più sezioni.
                            </p>
                        </div>

                        <div>
                            <label for="title" class="block text-sm font-medium text-gray-700">
                                Titolo
                            </label>
                            <input
                                id="title"
                                v-model="createForm.title"
                                type="text"
                                class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                                required
                            />
                            <p v-if="createForm.errors.title" class="mt-1 text-sm text-red-600">
                                {{ createForm.errors.title }}
                            </p>
                        </div>

                        <div>
                            <label for="body" class="block text-sm font-medium text-gray-700">
                                Testo
                            </label>
                            <textarea
                                id="body"
                                v-model="createForm.body"
                                rows="12"
                                class="mt-1 block w-full rounded border-gray-300 font-mono text-sm shadow-sm"
                                required
                            />
                            <p v-if="createForm.errors.body" class="mt-1 text-sm text-red-600">
                                {{ createForm.errors.body }}
                            </p>
                        </div>

                        <div v-if="createForm.kind === 'guida'">
                            <label for="sort" class="block text-sm font-medium text-gray-700">
                                Ordine
                            </label>
                            <input
                                id="sort"
                                v-model="createForm.sort_order"
                                type="number"
                                min="0"
                                class="mt-1 block w-32 rounded border-gray-300 shadow-sm"
                            />
                        </div>

                        <div class="flex gap-2">
                            <button
                                type="submit"
                                :disabled="createForm.processing"
                                class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                Salva come bozza
                            </button>
                            <button
                                type="button"
                                class="rounded border border-gray-300 px-4 py-2 text-sm text-gray-700"
                                @click="showCreate = false"
                            >
                                Annulla
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Elenco per tipo -->
                <section v-for="(label, kind) in kinds" :key="kind" class="space-y-3">
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">
                        {{ label }}
                    </h3>

                    <p
                        v-if="grouped[kind].length === 0"
                        class="rounded bg-white p-4 text-sm text-gray-500 shadow"
                    >
                        Nessun testo.
                    </p>

                    <article
                        v-for="text in grouped[kind]"
                        :key="text.id"
                        class="rounded-lg bg-white p-4 shadow"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-semibold text-gray-900">{{ text.title }}</p>
                                <p class="text-xs text-gray-500">
                                    {{ text.slug }} · versione {{ text.version }}
                                    <span v-if="text.is_published">
                                        · pubblicata il {{ text.published_at }}</span
                                    >
                                </p>
                            </div>
                            <span
                                class="rounded-full px-3 py-1 text-xs font-medium"
                                :class="
                                    text.is_published
                                        ? 'bg-green-50 text-green-700'
                                        : 'bg-gray-100 text-gray-600'
                                "
                            >
                                {{ text.is_published ? 'Pubblicata' : 'Bozza' }}
                            </span>
                        </div>

                        <p class="mt-2 whitespace-pre-line text-sm text-gray-600">
                            {{ text.excerpt }}<span v-if="text.excerpt.length >= 160">…</span>
                        </p>

                        <p
                            v-if="text.requires_acceptance && text.is_published"
                            class="mt-2 text-xs text-gray-600"
                        >
                            Accettata da {{ text.accepted_count }}
                            <span v-if="text.declined_count > 0">
                                · rifiutata da {{ text.declined_count }}</span
                            >
                        </p>

                        <div class="mt-3 flex flex-wrap gap-2">
                            <template v-if="text.is_editable">
                                <button
                                    type="button"
                                    class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                                    @click="editing === text.id ? (editing = null) : startEdit(text)"
                                >
                                    {{ editing === text.id ? 'Chiudi' : 'Modifica' }}
                                </button>
                                <button
                                    type="button"
                                    class="rounded bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-indigo-700"
                                    @click="publish(text.id)"
                                >
                                    Pubblica
                                </button>
                                <button
                                    type="button"
                                    class="rounded border border-red-300 px-3 py-1.5 text-sm text-red-700 hover:bg-red-50"
                                    @click="destroy(text.id)"
                                >
                                    Elimina bozza
                                </button>
                            </template>

                            <template v-else>
                                <!-- Pubblicata: non si modifica, si versiona. -->
                                <button
                                    type="button"
                                    class="rounded bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-indigo-700"
                                    @click="newVersion(text.id)"
                                >
                                    Nuova versione
                                </button>
                                <button
                                    type="button"
                                    class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                                    @click="unpublish(text.id)"
                                >
                                    Ritira
                                </button>
                            </template>
                        </div>

                        <form
                            v-if="editing === text.id"
                            class="mt-4 space-y-3 border-t border-gray-100 pt-4"
                            @submit.prevent="submitEdit(text.id)"
                        >
                            <input
                                v-model="editForm.title"
                                type="text"
                                class="block w-full rounded border-gray-300 shadow-sm"
                                required
                            />
                            <textarea
                                v-model="editForm.body"
                                rows="14"
                                class="block w-full rounded border-gray-300 font-mono text-sm shadow-sm"
                                required
                            />
                            <button
                                type="submit"
                                :disabled="editForm.processing"
                                class="rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                Salva
                            </button>
                        </form>
                    </article>
                </section>

                <Link
                    :href="route('settings.index')"
                    class="inline-block text-sm text-indigo-600 hover:underline"
                >
                    &larr; Torna alle configurazioni
                </Link>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
