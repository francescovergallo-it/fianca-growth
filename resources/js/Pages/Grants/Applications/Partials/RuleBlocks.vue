<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    applicationId: { type: Number, required: true },
    blocks: { type: Object, required: true },
    canOverride: { type: Boolean, default: false },
});

const form = useForm({ reason: '' });
const openRule = ref(null);

const open = (ruleId) => {
    form.reset();
    form.clearErrors();
    openRule.value = ruleId;
};

const submit = (ruleId) =>
    form.post(route('grant-applications.rule-overrides.store', [props.applicationId, ruleId]), {
        preserveScroll: true,
        onSuccess: () => {
            openRule.value = null;
        },
    });

const revoke = (id) =>
    router.delete(route('grant-applications.rule-overrides.destroy', [props.applicationId, id]), {
        preserveScroll: true,
    });
</script>

<template>
    <div class="rounded-lg bg-white p-6 shadow-sm">
        <h3 class="text-base font-semibold text-gray-800">Blocchi del bando</h3>
        <p class="mt-1 text-sm text-gray-500">
            Regole non rispettate che fermano il passaggio alla rendicontazione finale. Le spese si registrano comunque.
            Un superamento vale per lo sforamento di quel momento: se cresce, o se il bando cambia la regola, il blocco torna.
        </p>

        <ul class="mt-4 space-y-3 text-sm">
            <li
                v-for="block in blocks.current"
                :key="block.rule_id"
                class="rounded-md border p-3"
                :class="block.override ? 'border-gray-200' : 'border-rose-200 bg-rose-50'"
            >
                <p class="text-gray-900">{{ block.text }}</p>

                <template v-if="block.override">
                    <p class="mt-2 text-gray-700">
                        <span class="font-medium">Superato</span> da {{ block.override.by || 'utente non più presente' }}
                        il {{ block.override.at }}. Motivo: {{ block.override.reason }}
                    </p>
                    <SecondaryButton v-if="canOverride" type="button" class="mt-2" @click="revoke(block.override.id)">
                        Rimetti il blocco
                    </SecondaryButton>
                </template>

                <template v-else-if="canOverride">
                    <SecondaryButton v-if="openRule !== block.rule_id" type="button" class="mt-2" @click="open(block.rule_id)">
                        Supera il blocco
                    </SecondaryButton>
                    <form v-else class="mt-3 space-y-2" @submit.prevent="submit(block.rule_id)">
                        <InputLabel :for="`override_${block.rule_id}`" value="Motivo (resta scritto sulla pratica)" />
                        <textarea
                            :id="`override_${block.rule_id}`"
                            v-model="form.reason"
                            rows="2"
                            class="block w-full max-w-xl rounded-md border-gray-300 text-sm shadow-sm"
                        ></textarea>
                        <InputError :message="form.errors.reason" />
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="form.processing">Supera il blocco</PrimaryButton>
                            <SecondaryButton type="button" @click="openRule = null">Annulla</SecondaryButton>
                        </div>
                    </form>
                </template>

                <p v-else class="mt-2 text-xs text-gray-600">Lo può superare solo un amministratore, con un motivo.</p>
            </li>
        </ul>

        <details v-if="blocks.history.length" class="mt-4 text-sm">
            <summary class="cursor-pointer font-medium text-indigo-700">Superamenti precedenti</summary>
            <ul class="mt-2 space-y-2 text-xs text-gray-600">
                <li v-for="row in blocks.history" :key="row.id">
                    {{ row.at }}, {{ row.by || 'utente non più presente' }}: {{ row.violation }} Motivo: {{ row.reason }}
                    ({{ row.revoked ? 'revocato' : 'non più attivo' }})
                </li>
            </ul>
        </details>
    </div>
</template>
