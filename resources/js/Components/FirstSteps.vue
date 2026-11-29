<script setup>
/*
 * I primi passi dello studio (FirstStepsService): una lista che si spunta da
 * sola guardando lo stato vero della piattaforma.
 *
 * Il prossimo passo da fare è evidenziato; gli altri restano visibili per
 * far capire dove porta il percorso. Si può chiudere (ricordato nel browser),
 * e sparisce da sola quando è tutta fatta.
 */
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    steps: { type: Array, required: true },
});

const STORAGE_KEY = 'fianca_first_steps_hidden';
const hidden = ref(localStorage.getItem(STORAGE_KEY) === '1');
const toggle = () => {
    hidden.value = !hidden.value;
    localStorage.setItem(STORAGE_KEY, hidden.value ? '1' : '0');
};

const doneCount = computed(() => props.steps.filter((s) => s.done).length);
const nextKey = computed(() => props.steps.find((s) => !s.done)?.key);

const isExternal = (url) => /^https?:\/\//.test(url) && !url.startsWith(window.location.origin);
</script>

<template>
    <section class="overflow-hidden rounded-lg border border-fianca-bordo border-t-[3px] border-t-growth-700 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
            <div>
                <h3 class="font-display text-base font-extrabold uppercase tracking-wide text-fianca-blu">
                    Da dove partire
                </h3>
                <p class="mt-0.5 text-sm text-gray-600">
                    {{ doneCount }} di {{ steps.length }} fatti. Ogni passo si spunta da solo quando è fatto.
                </p>
            </div>
            <div class="flex items-center gap-3">
                <div class="h-2 w-40 overflow-hidden rounded-full bg-growth-100">
                    <div class="h-full bg-growth-700" :style="{ width: `${(doneCount / steps.length) * 100}%` }" />
                </div>
                <button type="button" class="text-sm text-gray-600 underline" @click="toggle">
                    {{ hidden ? 'Mostra i passi' : 'Nascondi' }}
                </button>
            </div>
        </div>

        <ol v-if="!hidden" class="divide-y divide-gray-100 border-t border-gray-100">
            <li
                v-for="(step, index) in steps"
                :key="step.key"
                class="flex items-start gap-4 px-5 py-3"
                :class="step.key === nextKey ? 'bg-growth-50' : ''"
            >
                <span
                    class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full font-mono text-xs font-semibold"
                    :class="step.done ? 'bg-emerald-700 text-white' : step.key === nextKey ? 'bg-growth-700 text-white' : 'bg-gray-100 text-gray-500'"
                    :aria-label="step.done ? 'Fatto' : 'Da fare'"
                >
                    <template v-if="step.done">✓</template>
                    <template v-else>{{ index + 1 }}</template>
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold" :class="step.done ? 'text-gray-500 line-through decoration-gray-300' : 'text-fianca-blu'">
                        {{ step.label }}
                    </p>
                    <p v-if="!step.done" class="mt-0.5 text-sm text-gray-600">{{ step.hint }}</p>
                </div>
                <!-- Un passo può portare fuori, sul cruscotto FIANCA: lì serve un collegamento vero, non una visita Inertia. -->
                <component
                    :is="isExternal(step.route) ? 'a' : Link"
                    v-if="!step.done"
                    :href="step.route"
                    class="shrink-0 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-semibold"
                    :class="step.key === nextKey ? 'bg-fianca-blu text-white hover:bg-[#0E1C30]' : 'text-growth-700 hover:underline'"
                >
                    {{ step.action }}
                </component>
            </li>
        </ol>
    </section>
</template>
