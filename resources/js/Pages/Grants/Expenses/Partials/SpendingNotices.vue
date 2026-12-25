<script setup>
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import NoticeList from '@/Components/NoticeList.vue';

defineProps({ notices: { type: Array, default: () => [] }, busy: { type: Boolean, default: false } });
defineEmits(['close', 'confirm']);
</script>

<template>
    <Modal :show="notices.length > 0" @close="$emit('close')">
        <div class="space-y-4 p-6">
            <div>
                <h3 class="text-lg font-semibold text-gray-900">Prima di salvare, controlla</h3>
                <p class="mt-1 text-sm text-gray-600">Non è ancora stato salvato niente.</p>
            </div>
            <NoticeList :notices="notices" />
            <div class="flex flex-wrap gap-3">
                <SecondaryButton type="button" @click="$emit('close')">Torna a correggere</SecondaryButton>
                <PrimaryButton type="button" :disabled="busy" @click="$emit('confirm')">Salva comunque</PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
