<script setup>
import TextInput from '@/Components/TextInput.vue';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    id: { type: String, default: 'program' },
    modelValue: { type: [Number, String], default: '' },
    programs: { type: Array, required: true },
});
const emit = defineEmits(['update:modelValue']);

const search = ref('');
const open = ref(false);
const LIMIT = 30;

// La scelta può arrivare anche da fuori: il bando appena aggiunto al catalogo.
watch(
    () => props.modelValue,
    () => (open.value = false),
);

const plain = (value) =>
    String(value ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();

const selected = computed(() => props.programs.find((p) => p.id === Number(props.modelValue)) ?? null);

// Ogni parola cercata deve comparire: «misura jtf» trova solo quella JTF.
const found = computed(() => {
    const words = plain(search.value).split(/\s+/).filter(Boolean);

    return props.programs.filter((p) => {
        const text = plain([p.name, p.code, p.edition, p.measure, p.funding_entity, p.territory].join(' '));

        return words.every((word) => text.includes(word));
    });
});

const formatDate = (value) => value.split('-').reverse().join('/');
const details = (p) =>
    [
        p.edition,
        p.measure,
        p.funding_entity,
        p.territory || 'territorio non indicato',
        p.status_label,
        p.window_closes_at ? `scade il ${formatDate(p.window_closes_at)}` : 'scadenza non indicata',
    ]
        .filter(Boolean)
        .join(' · ');

const pick = (program) => {
    emit('update:modelValue', program.id);
    search.value = '';
    open.value = false;
};
</script>

<template>
    <div class="mt-1">
        <div v-if="selected && !open" class="rounded-md border border-gray-300 px-3 py-2 text-sm shadow-sm">
            <p class="font-medium text-gray-900">{{ selected.name }}</p>
            <p class="text-xs text-gray-600">{{ details(selected) }}</p>
            <p v-if="selected.to_validate" class="text-xs text-amber-800">Da validare: dati non ancora controllati.</p>
            <button :id="id" type="button" class="mt-1 text-xs font-medium text-emerald-700 underline" @click="open = true">
                Scegli un altro bando
            </button>
        </div>

        <template v-else>
            <TextInput
                :id="id"
                v-model="search"
                type="search"
                class="block w-full"
                placeholder="Cerca per nome, anno, ente, territorio"
                autocomplete="off"
                @keydown.enter.prevent
            />
            <ul class="mt-1 max-h-72 divide-y divide-gray-100 overflow-y-auto rounded-md border border-gray-200">
                <li v-for="p in found.slice(0, LIMIT)" :key="p.id">
                    <button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-emerald-50 focus:bg-emerald-50" @click="pick(p)">
                        <span class="block font-medium text-gray-900">{{ p.name }}</span>
                        <span class="block text-xs text-gray-600">{{ details(p) }}</span>
                        <span v-if="p.to_validate" class="block text-xs text-amber-800">Da validare</span>
                    </button>
                </li>
                <li v-if="!found.length" class="px-3 py-2 text-sm text-gray-600">
                    {{ programs.length ? 'Nessun bando trovato con queste parole.' : 'Il catalogo è vuoto.' }}
                </li>
                <li v-if="found.length > LIMIT" class="px-3 py-2 text-xs text-gray-600">
                    Altri {{ found.length - LIMIT }} bandi: scrivi qualche parola in più.
                </li>
            </ul>
            <button v-if="selected" type="button" class="mt-1 text-xs text-gray-600 underline" @click="open = false">
                Tieni il bando di prima
            </button>
        </template>
    </div>
</template>
