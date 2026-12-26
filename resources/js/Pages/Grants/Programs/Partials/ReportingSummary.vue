<script setup>
// Le regole di rendicontazione in lettura: le vede tutto lo studio, non solo
// chi può modificare il bando.
import { computed } from 'vue';

const props = defineProps({
    program: { type: Object, required: true },
    labels: { type: Object, required: true },
});

const yesNo = (value) => (value === null || value === undefined ? 'non letto' : value ? 'sì' : 'no');

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('it-IT') : 'data non indicata');

const rows = computed(() => {
    const p = props.program;
    const start =
        p.incentive_reference_event === 'data_fissa'
            ? formatDate(p.incentive_reference_date)
            : (props.labels.spending_starts[p.incentive_reference_event] ??
              'Presentazione della domanda (predefinito)');

    const text = {
        partial_payment:
            p.partial_payment_reporting === 'pro_quota'
                ? 'Si rendiconta la quota pagata.'
                : 'Non si rendiconta finché non è pagata per intero.',
        variations: [props.labels.constraints[p.spending_constraint], p.spending_constraint_note].filter(Boolean).join('. '),
        spending_start: start,
        cup: `In fattura: ${yesNo(p.requires_cup_in_invoice)}. Nella causale del bonifico: ${yesNo(p.requires_cup_in_payment_reason)}.`,
        sworn_appraisal: [
            props.labels.appraisals[p.sworn_appraisal] ?? 'Non letto',
            ['conditional', 'required'].includes(p.sworn_appraisal) && p.sworn_appraisal_condition ? `Per che cosa: ${p.sworn_appraisal_condition}` : null,
            `Acquisti da imprese collegate: ${yesNo(p.requires_sworn_appraisal_related)}`,
        ]
            .filter(Boolean)
            .join('. '),
        supplier_release: `Obbligatoria: ${yesNo(p.requires_supplier_release)}.`,
    };

    return Object.entries(props.labels.rules).map(([key, label]) => ({
        key,
        label,
        text: text[key],
        source: p.reporting_sources?.[key]?.source,
        note: p.reporting_sources?.[key]?.note,
    }));
});
</script>

<template>
    <div class="rounded-lg bg-white p-6 shadow-sm">
        <h3 class="text-base font-semibold text-gray-800">Regole di rendicontazione</h3>
        <dl class="mt-4 divide-y divide-gray-100 text-sm">
            <div v-for="row in rows" :key="row.key" class="grid gap-1 py-3 sm:grid-cols-3">
                <dt class="text-gray-500">{{ row.label }}</dt>
                <dd class="text-gray-800 sm:col-span-2">
                    {{ row.text }}
                    <template v-if="row.key === 'supplier_release'">
                        <a
                            v-if="program.supplier_release_file_name"
                            :href="route('grant-programs.release-model.download', program.id)"
                            class="break-all font-medium text-indigo-700 underline"
                            >{{ program.supplier_release_file_name }}</a
                        >
                        <a
                            v-if="program.supplier_release_url"
                            :href="program.supplier_release_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="ml-1 font-medium text-indigo-700 underline"
                            >Apri il modello</a
                        >
                    </template>
                    <p v-if="row.source || row.note" class="mt-1 text-xs text-gray-500">
                        <span v-if="row.source">Fonte: {{ row.source }}</span>
                        <span v-if="row.source && row.note"> · </span>
                        <span v-if="row.note">{{ row.note }}</span>
                    </p>
                </dd>
            </div>
        </dl>
    </div>
</template>
