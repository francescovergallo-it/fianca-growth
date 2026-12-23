<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    copy: { type: Object, default: null },
    retryUrl: { type: String, required: true },
    canRetry: { type: Boolean, default: false },
});

const sending = ref(false);

const retry = () => {
    sending.value = true;
    router.post(
        props.retryUrl,
        {},
        { preserveScroll: true, onFinish: () => (sending.value = false) },
    );
};
</script>

<template>
    <p
        v-if="copy"
        class="mt-1 text-xs"
        :class="
            copy.status === 'non_riuscito' ? 'text-rose-700' : 'text-gray-500'
        "
    >
        {{ copy.error ? `${copy.label}: ${copy.error}` : copy.label }}
        <a
            v-if="copy.url"
            :href="copy.url"
            target="_blank"
            rel="noopener"
            class="ml-1 text-indigo-600 hover:underline"
            >Apri sul Drive</a
        >
        <button
            v-if="canRetry && copy.can_retry"
            type="button"
            :disabled="sending"
            class="ml-1 font-medium text-indigo-600 hover:underline disabled:opacity-50"
            @click="retry"
        >
            {{ copy.status === 'assente' ? 'Copia adesso' : 'Riprova' }}
        </button>
    </p>
</template>
