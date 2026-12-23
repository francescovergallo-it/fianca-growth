<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({
    copies: { type: Array, default: () => [] },
});

const sendingId = ref(null);

const retry = (id) => {
    sendingId.value = id;
    router.post(
        route('drive-copies.remove', id),
        {},
        { preserveScroll: true, onFinish: () => (sendingId.value = null) },
    );
};
</script>

<template>
    <section
        v-if="copies.length"
        class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900"
        aria-labelledby="copie-da-togliere"
    >
        <h3 id="copie-da-togliere" class="font-semibold">
            Eliminati in Growth, ma ancora sul Drive
        </h3>
        <ul class="mt-2 space-y-2">
            <li v-for="copy in copies" :key="copy.id" class="break-words">
                <span class="font-medium">{{ copy.title }}</span>
                ({{ copy.client }}){{ copy.error ? `: ${copy.error}` : '' }}
                <button
                    type="button"
                    :disabled="sendingId === copy.id"
                    class="ml-1 font-medium underline disabled:opacity-50"
                    @click="retry(copy.id)"
                >
                    Riprova
                </button>
            </li>
        </ul>
    </section>
</template>
