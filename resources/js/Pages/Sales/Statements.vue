<script setup>
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    statements: { type: Array, required: true },
    aiEnabled: { type: Boolean, required: true },
    vatRate: { type: Number, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({
    file: null,
    period_from: '',
    period_to: '',
});

const carica = () => {
    form.post(route('statements.store'), {
        forceFormData: true,
        onSuccess: () => form.reset(),
    });
};
</script>

<template>
    <Head title="Estratti conto" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Estratti conto
                </h2>
                <p class="mt-1 text-sm text-gray-500">
                    Si carica il PDF, la piattaforma propone gli abbinamenti, tu
                    confermi.
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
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

                <!-- Caricamento -->
                <form
                    class="space-y-3 rounded-lg bg-white p-5 shadow-sm"
                    @submit.prevent="carica"
                >
                    <p class="text-sm font-medium text-gray-800">
                        Carica l'estratto conto della settimana
                    </p>

                    <input
                        type="file"
                        accept="application/pdf"
                        class="block w-full text-sm text-gray-700"
                        @input="form.file = $event.target.files[0]"
                    />
                    <p v-if="form.errors.file" class="text-xs text-rose-600">
                        {{ form.errors.file }}
                    </p>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="block text-xs text-gray-600">
                            Dal
                            <input
                                v-model="form.period_from"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            />
                            <InputError class="mt-2" :message="form.errors.period_from" />
                        </label>
                        <label class="block text-xs text-gray-600">
                            Al
                            <input
                                v-model="form.period_to"
                                type="date"
                                min="1900-01-01"
                                max="9999-12-31"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            />
                            <InputError class="mt-2" :message="form.errors.period_to" />
                        </label>
                    </div>

                    <PrimaryButton :disabled="form.processing || !form.file">
                        {{ form.processing ? 'Carico…' : 'Carica e leggi' }}
                    </PrimaryButton>

                    <!--
                        Due cose che chi carica deve sapere, e che non si
                        scoprono per tentativi.
                    -->
                    <p class="text-xs text-gray-500">
                        Gli importi si confrontano <strong>con l'IVA</strong>,
                        ricostruita al {{ vatRate }}%: se l'aliquota non è
                        quella giusta non combacia niente e la pagina sembra
                        rotta. Il file resta in archivio: una riga contestata
                        si verifica sul documento.
                    </p>
                    <p
                        v-if="!aiEnabled"
                        class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900"
                    >
                        La lettura automatica è disattivata: il PDF viene
                        conservato ma i movimenti vanno inseriti a mano.
                        L'abbinamento funziona comunque — non lo fa l'AI.
                    </p>
                </form>

                <!-- Elenco -->
                <ul v-if="statements.length > 0" class="space-y-2">
                    <li
                        v-for="estratto in statements"
                        :key="estratto.id"
                        class="rounded-lg bg-white p-4 shadow-sm"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link
                                    :href="route('statements.show', estratto.id)"
                                    class="text-sm font-semibold text-indigo-700 hover:text-indigo-600"
                                >
                                    {{ estratto.filename }}
                                </Link>
                                <p class="text-xs text-gray-500">
                                    {{ estratto.period }} ·
                                    {{ estratto.lines_count }} movimenti
                                    <span v-if="estratto.uploaded_by">
                                        · caricato da
                                        {{ estratto.uploaded_by }}</span
                                    >
                                </p>
                            </div>

                            <div class="flex items-center gap-2">
                                <span
                                    v-if="estratto.to_decide > 0"
                                    class="inline-flex rounded-full bg-rose-50 px-2 py-0.5 text-xs text-rose-700 ring-1 ring-rose-200"
                                >
                                    {{ estratto.to_decide }} da decidere
                                </span>
                                <span
                                    class="inline-flex rounded-full px-2 py-0.5 text-xs"
                                    :class="
                                        estratto.status === 'failed'
                                            ? 'bg-rose-50 text-rose-700 ring-1 ring-rose-200'
                                            : 'bg-gray-100 text-gray-600'
                                    "
                                >
                                    {{ estratto.status_label }}
                                </span>
                            </div>
                        </div>
                    </li>
                </ul>

                <p v-else class="rounded-lg bg-white p-5 text-sm text-gray-600 shadow-sm">
                    Nessun estratto conto caricato.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
