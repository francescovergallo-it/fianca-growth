<script setup>
defineProps({
    type: {
        type: String,
        default: 'button',
    },
});
</script>

<template>
    <button
        :type="type"
        class="inline-flex items-center rounded-md border border-fianca-blu bg-white px-4 py-2 text-sm font-semibold text-fianca-blu transition duration-150 ease-in-out hover:bg-[#EEF0F4] focus:outline-none focus-visible:ring-2 focus-visible:ring-fianca-ottone focus-visible:ring-offset-2 disabled:opacity-25"
    >
        <slot />
    </button>
</template>
