<script setup>
/*
 * Una voce di menu che apre un gruppo di pagine.
 *
 * Il menu principale aveva superato le venti voci su una riga: andavano a
 * capo («Capitoli / di / spesa») e le ultime uscivano dallo schermo. Ora le
 * voci si raggruppano per area di lavoro; la voce del gruppo si sottolinea
 * quando una delle sue pagine è aperta, come una voce semplice.
 */
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import { computed } from 'vue';

const props = defineProps({
    label: { type: String, required: true },
    // [{ label, route, active }] — `active` è il pattern per route().current
    items: { type: Array, required: true },
});

const active = computed(() => props.items.some((item) => route().current(item.active)));
</script>

<template>
    <Dropdown align="left" width="56">
        <template #trigger>
            <button
                type="button"
                class="inline-flex h-16 items-center gap-1 whitespace-nowrap border-b-2 px-1 pt-1 text-sm leading-5 transition duration-150 ease-in-out focus:outline-none"
                :class="
                    active
                        ? 'border-growth-700 font-semibold text-fianca-blu'
                        : 'border-transparent font-medium text-gray-500 hover:border-gray-300 hover:text-gray-700'
                "
            >
                {{ label }}
                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path
                        fill-rule="evenodd"
                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                        clip-rule="evenodd"
                    />
                </svg>
            </button>
        </template>

        <template #content>
            <DropdownLink
                v-for="item in items"
                :key="item.route"
                :href="route(item.route)"
                :class="route().current(item.active) ? 'bg-growth-50 font-semibold text-fianca-blu' : ''"
            >
                {{ item.label }}
            </DropdownLink>
        </template>
    </Dropdown>
</template>
