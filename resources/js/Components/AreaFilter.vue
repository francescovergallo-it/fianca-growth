<script setup>
// Dove vale una misura: Europa, Italia, quale regione. Uguale nel radar e nel catalogo.
import { computed } from 'vue';

const props = defineProps({
    areas: { type: Object, required: true },
    scope: { type: String, default: '' },
    region: { type: String, default: '' },
});
const emit = defineEmits(['change']);

const total = computed(() => Object.values(props.areas.scopes).reduce((sum, n) => sum + n, 0));
// «Da indicare» compare solo se c'è qualcosa da indicare.
const options = computed(() => [
    ['', 'Tutti', total.value],
    ...Object.entries(props.areas.labels)
        .map(([key, label]) => [key, label, props.areas.scopes[key] ?? 0])
        .filter(([key, , n]) => key !== 'da_indicare' || n > 0 || key === props.scope),
]);
// Una misura nazionale o europea non ha una regione.
const pick = (scope) => emit('change', { scope, region: ['europeo', 'nazionale', 'da_indicare'].includes(scope) ? '' : props.region });
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
        <div class="flex flex-wrap items-center gap-1" role="group" aria-label="Dove vale la misura">
            <span class="mr-1 text-sm font-medium text-gray-700">Dove vale</span>
            <button
                v-for="[key, label, n] in options"
                :key="key"
                type="button"
                class="rounded-md px-3 py-1.5 text-sm ring-1 ring-gray-300"
                :class="scope === key ? 'bg-gray-900 text-white' : 'bg-white text-gray-700 hover:bg-gray-100'"
                :aria-pressed="scope === key"
                @click="pick(key)"
            >
                {{ label }} ({{ n }})
            </button>
        </div>
        <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
            Regione
            <select
                :value="region"
                class="rounded-md border-gray-300 text-sm font-normal shadow-sm disabled:opacity-50"
                :disabled="!Object.keys(areas.regions).length"
                @change="emit('change', { scope, region: $event.target.value })"
            >
                <option value="">Tutte</option>
                <option v-for="(n, name) in areas.regions" :key="name" :value="name">{{ name }} ({{ n }})</option>
            </select>
        </label>
    </div>
</template>
