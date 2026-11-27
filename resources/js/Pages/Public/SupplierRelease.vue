<script setup>
/*
 * La pagina da cui il fornitore rimanda la liberatoria firmata.
 *
 * Mostra solo a chi è rivolta: niente importi, niente fatture. E se il link
 * non funziona dice perché, con le parole del server.
 */
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputError from '@/Components/InputError.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    token: { type: String, required: true },
    problem: { type: String, default: null },
    companyName: { type: String, default: null },
    procurementDescription: { type: String, default: null },
    maxKb: { type: Number, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({ file: null });
const submit = () =>
    form.post(route('supplier-release.upload.store', props.token), {
        forceFormData: true,
    });
</script>

<template>
    <GuestLayout>
        <Head title="Dichiarazione liberatoria" />

        <h1 class="text-lg font-semibold text-gray-900">Dichiarazione liberatoria</h1>

        <div
            v-if="flashSuccess"
            class="mt-4 rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800"
        >
            {{ flashSuccess }}
        </div>

        <template v-else>
            <p v-if="problem" class="mt-4 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900">
                {{ problem }}
            </p>

            <template v-else>
                <p class="mt-2 text-sm text-gray-600">
                    Per <strong>{{ companyName }}</strong> — {{ procurementDescription }}.
                </p>
                <p class="mt-2 text-sm text-gray-600">
                    Caricate qui la dichiarazione firmata, su vostra carta
                    intestata. Il link si può usare una sola volta.
                </p>

                <div
                    v-if="flashError"
                    class="mt-4 rounded-md bg-red-50 px-4 py-3 text-sm text-red-800"
                >
                    {{ flashError }}
                </div>

                <form class="mt-4 space-y-3" @submit.prevent="submit">
                    <input
                        type="file"
                        class="block w-full text-sm"
                        @input="form.file = $event.target.files[0]"
                    />
                    <p class="text-xs text-gray-500">
                        PDF o immagine, al massimo {{ Math.round(maxKb / 1024) }} MB.
                    </p>
                    <InputError :message="form.errors.file" />
                    <PrimaryButton :disabled="form.processing">
                        Invia la dichiarazione
                    </PrimaryButton>
                </form>
            </template>
        </template>
    </GuestLayout>
</template>
