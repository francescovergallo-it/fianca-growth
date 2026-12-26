<script setup>
defineProps({
    message: {
        type: String,
    },
});
</script>

<template>
    <div v-show="message" data-field-error>
        <p class="text-sm text-red-600">
            {{ message }}
        </p>
    </div>
</template>
