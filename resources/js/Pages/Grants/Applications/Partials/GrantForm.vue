<script setup>
import ClientNoticeFields from '@/Components/ClientNoticeFields.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps({
    application: { type: Object, required: true },
    note: { type: String, default: '' },
    clientText: { type: String, default: null },
});
const emit = defineEmits(['close']);

const form = useForm({
    status: 'ammessa',
    granted_at: props.application.granted_at ?? '',
    granted_aid_amount: props.application.granted_aid_amount ?? '',
    admitted_investment_amount: props.application.admitted_investment_amount ?? '',
    grant_document: null,
    client_text: props.clientText,
    client_notice: 'platform_email',
});

const submit = () =>
    form
        .transform((data) => ({ ...data, note: props.note || null }))
        .post(route('grant-applications.transition', props.application.id), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => emit('close'),
        });
</script>

<template>
    <form class="mt-4 space-y-4 rounded-md border border-gray-300 p-4" novalidate @submit.prevent="submit">
        <div>
            <h4 class="text-sm font-semibold text-gray-900">Registra la concessione</h4>
            <p class="mt-1 text-sm text-gray-600">
                La pratica passa ad «Ammessa» e si apre la fase successiva dei documenti, solo per questa pratica.
            </p>
        </div>
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <InputLabel for="grant_date" value="Data di concessione" />
                <TextInput id="grant_date" v-model="form.granted_at" type="date" min="1900-01-01" max="2100-12-31" class="mt-1 block w-full" />
                <InputError class="mt-1" :message="form.errors.granted_at" />
            </div>
            <div>
                <InputLabel for="grant_amount" value="Agevolazione concessa (€)" />
                <MoneyInput id="grant_amount" v-model="form.granted_aid_amount" />
                <InputError class="mt-1" :message="form.errors.granted_aid_amount" />
            </div>
            <div>
                <InputLabel for="grant_investment" value="Investimento ammesso (€, facoltativo)" />
                <MoneyInput id="grant_investment" v-model="form.admitted_investment_amount" />
                <InputError class="mt-1" :message="form.errors.admitted_investment_amount" />
            </div>
        </div>
        <div>
            <InputLabel for="grant_file" value="Provvedimento di concessione (facoltativo)" />
            <input
                id="grant_file"
                type="file"
                class="mt-1 block w-full text-sm text-gray-700"
                @change="form.grant_document = $event.target.files[0] ?? null"
            />
            <InputError class="mt-1" :message="form.errors.grant_document" />
        </div>
        <ClientNoticeFields
            v-if="clientText"
            v-model:notice="form.client_notice"
            v-model:text="form.client_text"
            :text-error="form.errors.client_text"
        />
        <div class="flex items-center gap-4">
            <PrimaryButton :disabled="form.processing || !form.granted_at || form.granted_aid_amount === ''">
                Registra la concessione
            </PrimaryButton>
            <button type="button" class="text-sm text-gray-700 underline" @click="$emit('close')">Annulla</button>
        </div>
    </form>
</template>
