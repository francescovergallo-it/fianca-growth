<script setup>
// Chi amministra e chi possiede, letto dalla visura: si spunta e si corregge prima di salvare.
import { computed } from 'vue';

const props = defineProps({
    owners: { type: Array, required: true },
    absent: { type: Array, default: () => [] },
    errors: { type: Object, default: () => ({}) },
});

const number = (value) => Number(String(value ?? '').replace('%', '').replace(',', '.')) || 0;
const picked = computed(() => props.owners.filter((o) => o.picked));
const shareholders = computed(() => picked.value.filter((o) => o.is_shareholder));
const total = computed(() => shareholders.value.reduce((sum, o) => sum + number(o.percent), 0));
const format = (value) => value.toLocaleString('it-IT', { maximumFractionDigits: 2 });
const messages = computed(() => [...new Set(Object.entries(props.errors).filter(([key]) => key.startsWith('owners')).map(([, text]) => text))]);
</script>

<template>
    <fieldset class="rounded border border-gray-200 p-4">
        <legend class="px-1 text-sm font-semibold text-gray-900">Amministratori e soci letti dalla visura</legend>
        <p class="text-sm text-gray-600">Quelli spuntati si salvano nella scheda dell'azienda. Togli la spunta a chi non c'entra.</p>
        <ul class="mt-3 divide-y divide-gray-100">
            <li v-for="(o, i) in owners" :key="i" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 text-sm">
                <label class="flex min-w-0 flex-1 basis-60 items-start gap-2">
                    <input v-model="o.picked" type="checkbox" class="mt-0.5 rounded border-gray-300" />
                    <span class="min-w-0">
                        <span class="block break-words font-medium text-gray-900">{{ o.name }}</span>
                        <span class="block text-gray-600">
                            {{ [o.role_title || (o.is_administrator && 'Amministratore') || (o.is_legal_representative && 'Legale rappresentante'), o.is_shareholder && (o.kind === 'societa' ? 'Società socia' : 'Socio')].filter(Boolean).join(' · ') || 'Ruolo non indicato' }}
                        </span>
                        <span v-if="o.kind === 'persona'" class="block text-xs" :class="o.fiscal_code ? 'text-gray-500' : 'text-amber-800'">
                            {{ o.fiscal_code ? `Codice fiscale ${o.fiscal_code}` : 'Codice fiscale non trovato: serve per capire se l\'impresa è giovanile o femminile.' }}
                        </span>
                    </span>
                </label>
                <label v-if="o.is_shareholder" class="flex items-center gap-2 text-gray-700">
                    Quota
                    <input v-model="o.percent" type="text" inputmode="decimal" class="w-24 rounded-md border-gray-300 text-right text-sm shadow-sm" :aria-label="`Quota di ${o.name} in percentuale`" @input="((o.percent_computed = false), (o.picked = o.picked || number(o.percent) > 0))" />
                    %
                </label>
                <p v-if="o.is_shareholder && o.percent_computed" class="basis-full text-xs text-gray-500">Calcolata dal valore della quota sul capitale sociale.</p>
                <p v-else-if="o.is_shareholder && !number(o.percent)" class="basis-full text-xs text-amber-800">
                    {{ o.kind === 'societa' ? 'Quota non trovata: scrivila, altrimenti questa società non si può salvare.' : 'Quota non trovata: scrivila se la conosci.' }}
                </p>
            </li>
        </ul>
        <p v-if="shareholders.length" class="mt-2 text-sm" :class="Math.abs(total - 100) > 0.1 ? 'font-medium text-amber-800' : 'text-gray-700'">
            Totale delle quote: {{ format(total) }}%<template v-if="Math.abs(total - 100) > 0.1">. Non fa 100%: controlla la visura.</template>
        </p>
        <p v-if="absent.length" class="mt-2 text-sm text-amber-800">
            In scheda c'è anche {{ absent.join(', ') }}, che non ho trovato in questa visura. Non tolgo nessuno: se non c'è più, toglilo dal Profilo aziendale.
        </p>
        <p v-for="text in messages" :key="text" data-field-error class="mt-2 text-sm text-red-600">{{ text }}</p>
    </fieldset>
</template>
