<script setup>
// I dati del bando che servono a capire se conviene, letti sull'Avviso.
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';

defineProps({
    form: { type: Object, required: true },
    options: { type: Object, required: true },
});

const selects = [
    { key: 'territory_level', label: 'Ambito territoriale', options: 'territory_levels' },
    { key: 'selection_mode', label: 'Modalità di selezione', options: 'selection_modes' },
];
const amounts = [
    { key: 'total_budget', label: 'Dotazione del bando, in euro' },
    { key: 'min_investment_amount', label: 'Investimento minimo, in euro' },
    { key: 'max_investment_amount', label: 'Investimento massimo, in euro' },
];
const texts = [
    { key: 'amount_notes', label: 'Importi diversi per tipo d\'impresa' },
    { key: 'beneficiaries', label: 'Beneficiari' },
    { key: 'excluded_expenses', label: 'Spese non ammesse' },
    { key: 'reporting_rules', label: 'Regole di rendicontazione, in breve' },
];
const box = 'mt-1 block w-full rounded-md border-gray-300 shadow-sm';
</script>

<template>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div v-for="field in selects" :key="field.key">
            <InputLabel :for="field.key" :value="field.label" />
            <select :id="field.key" v-model="form[field.key]" :class="box">
                <option value="">Non letto</option>
                <option v-for="(label, value) in options[field.options]" :key="value" :value="value">{{ label }}</option>
            </select>
            <InputError class="mt-2" :message="form.errors[field.key]" />
        </div>
        <div v-for="field in amounts" :key="field.key">
            <InputLabel :for="field.key" :value="field.label" />
            <MoneyInput :id="field.key" v-model="form[field.key]" class="mt-1" :error="form.errors[field.key]" />
        </div>
        <div>
            <InputLabel for="requires_cig" value="CIG richiesto" />
            <select id="requires_cig" v-model="form.requires_cig" :class="box">
                <option value="">Non letto</option>
                <option value="1">Sì</option>
                <option value="0">No</option>
            </select>
            <InputError class="mt-2" :message="form.errors.requires_cig" />
        </div>
        <div v-for="field in texts" :key="field.key" class="sm:col-span-2">
            <InputLabel :for="field.key" :value="field.label" />
            <textarea :id="field.key" v-model="form[field.key]" rows="3" :class="box" />
            <InputError class="mt-2" :message="form.errors[field.key]" />
        </div>
    </div>
</template>
