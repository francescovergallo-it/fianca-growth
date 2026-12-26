<script setup>
/*
 * La testata di un modulo lungo: resta in vista mentre si scorre, con il
 * titolo, «Salva» e che cosa manca perché sia salvato.
 */
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { errorMessages, errorSummary } from '@/utils/unsavedChanges';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    title: { type: String, required: true },
    form: { type: Object, required: true },
    // L'id del modulo: il pulsante sta fuori, ma invia quello.
    formId: { type: String, required: true },
    label: { type: String, required: true },
    disabled: { type: Boolean, default: false },
});

const bar = ref(null);
const problems = computed(() => errorMessages(props.form.errors));
const hidden = ref(false);

const firstError = () =>
    [...document.querySelectorAll('[data-field-error]')].find((element) => element.offsetParent !== null && element.textContent.trim() !== '');

const goToFirst = () => {
    const element = firstError();
    hidden.value = element === undefined;
    if (element === undefined) return;
    element.scrollIntoView({ block: 'center' });
    element.parentElement?.querySelector('input:not([type=hidden]), select, textarea')?.focus({ preventScroll: true });
};

// Dopo che Inertia ha rimesso la pagina in cima.
watch(
    () => props.form.errors,
    async () => {
        if (!problems.value.length) return;
        await nextTick();
        requestAnimationFrame(goToFirst);
    },
);

// Un campo raggiunto con Tab o da un collegamento non finisce sotto la barra, etichetta compresa.
let observer = null;
onMounted(() => {
    observer = new ResizeObserver(() => {
        document.documentElement.style.scrollPaddingTop = `${bar.value.offsetHeight + 40}px`;
    });
    observer.observe(bar.value);
});
onBeforeUnmount(() => {
    observer?.disconnect();
    document.documentElement.style.scrollPaddingTop = '';
});
</script>

<template>
    <div ref="bar" class="sticky top-0 z-30 bg-white shadow">
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-3 sm:px-6 sm:py-4 lg:px-8">
            <div class="min-w-0">
                <h2 class="truncate text-lg font-semibold leading-tight text-gray-800 sm:text-xl">{{ title }}</h2>
                <p role="status" class="text-sm">
                    <span v-if="form.processing" class="text-gray-700">Salvataggio in corso…</span>
                    <template v-else-if="problems.length">
                        <span class="font-medium text-red-700">{{ errorSummary(problems.length) }}</span>
                        <span v-if="hidden" class="block text-red-700">{{ problems[0] }}</span>
                        <button v-else type="button" class="ml-1 text-red-700 underline" @click="goToFirst">Vai al primo</button>
                    </template>
                    <span v-else-if="form.isDirty" class="font-medium text-amber-800">Modifiche non salvate</span>
                </p>
            </div>
            <div class="flex shrink-0 items-center gap-3">
                <slot />
                <PrimaryButton type="submit" :form="formId" :disabled="disabled || form.processing" :class="{ 'opacity-50': disabled || form.processing }">
                    <span class="sm:hidden" aria-hidden="true">{{ label.split(' ')[0] }}</span>
                    <span class="sr-only sm:not-sr-only">{{ label }}</span>
                </PrimaryButton>
            </div>
        </div>
    </div>
</template>
