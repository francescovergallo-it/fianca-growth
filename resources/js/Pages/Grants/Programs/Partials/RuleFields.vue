<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { canBlock, chapterLabel, ruleConsequence, ruleStatement, usesChapters } from '@/utils/grantRules';
import { computed } from 'vue';
import SourceNote from './SourceNote.vue';
import { ruleFromForm } from './ruleFromForm';

const props = defineProps({
    form: { type: Object, required: true },
    options: { type: Object, required: true },
});

const form = props.form;

const requires = (rule, param) => (props.options.rule_required_params[rule.type] ?? []).includes(param);

const groups = computed(() => [
    ...new Set(form.expense_categories.map((c) => c.threshold_group).filter(Boolean)),
]);

// I codici che la regola cita e che non sono fra i capitoli: vanno visti per toglierli.
const chapterChoices = (rule) => {
    const known = form.expense_categories.filter((c) => c.code);
    const unknown = rule.scope_category_codes.filter((code) => !known.some((c) => c.code === code));

    return [
        ...known.map((c) => ({ code: c.code, label: chapterLabel(c) })),
        ...unknown.map((code) => ({ code, label: `${code}: capitolo non trovato` })),
    ];
};

const severities = (rule) => {
    const choices = { warning: 'Avviso' };
    if (canBlock(rule.type) || rule.severity === 'blocking') choices.blocking = 'Blocco';
    if (rule.severity === 'info') choices.info = 'Informativa';

    return choices;
};

const onType = (rule) => {
    if (!canBlock(rule.type) && rule.severity === 'blocking') rule.severity = 'warning';
};

const add = () => {
    form.rules.push({
        type: 'min_total',
        message: '',
        source: '',
        note: '',
        severity: 'warning',
        param_percent: '',
        param_amount: '',
        param_months: '',
        param_days: '',
        param_event: '',
        scope_category_codes: [],
        scope_threshold_group: '',
        is_active: true,
    });
};

const selectClasses = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm';
</script>

<template>
    <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="max-w-3xl">
                <h3 class="text-base font-semibold text-gray-800">Regole sul totale e sui gruppi di capitoli</h3>
                <p class="text-sm text-gray-500">
                    Investimento minimo e massimo del progetto, limiti su più capitoli insieme, termini. I limiti di
                    un capitolo solo si scrivono nel capitolo.
                </p>
            </div>
            <SecondaryButton type="button" @click="add">Aggiungi regola</SecondaryButton>
        </div>

        <div v-for="(rule, index) in form.rules" :key="index" class="space-y-3 rounded-md border border-gray-200 p-4">
            <div class="rounded-md bg-indigo-50 p-3 text-sm text-indigo-950" aria-live="polite">
                <p class="font-medium">{{ ruleStatement(ruleFromForm(rule), form.expense_categories) }}</p>
                <p class="mt-1 text-xs">{{ ruleConsequence(rule) }}</p>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <InputLabel :for="`rule_type_${index}`" value="Che cosa si controlla" />
                    <select :id="`rule_type_${index}`" v-model="rule.type" :class="selectClasses" @change="onType(rule)">
                        <option v-for="(label, value) in options.rule_types" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
                <div>
                    <InputLabel :for="`rule_sev_${index}`" value="Se non è rispettata" />
                    <select :id="`rule_sev_${index}`" v-model="rule.severity" :class="selectClasses">
                        <option v-for="(label, value) in severities(rule)" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
                <div v-if="requires(rule, 'percent')">
                    <InputLabel :for="`rule_pct_${index}`" value="% dell'investimento totale" />
                    <TextInput :id="`rule_pct_${index}`" v-model="rule.param_percent" type="number" min="0" max="100" step="0.01" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="form.errors[`rules.${index}.params.percent`]" />
                </div>
                <div v-if="requires(rule, 'amount')">
                    <InputLabel :for="`rule_amt_${index}`" value="Importo in euro" />
                    <MoneyInput :id="`rule_amt_${index}`" v-model="rule.param_amount" :error="form.errors[`rules.${index}.params.amount`]" />
                </div>
                <div v-if="requires(rule, 'months')">
                    <InputLabel :for="`rule_mon_${index}`" value="Mesi" />
                    <TextInput :id="`rule_mon_${index}`" v-model="rule.param_months" type="number" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="form.errors[`rules.${index}.params.months`]" />
                </div>
                <div v-if="requires(rule, 'days')">
                    <InputLabel :for="`rule_day_${index}`" value="Giorni" />
                    <TextInput :id="`rule_day_${index}`" v-model="rule.param_days" type="number" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="form.errors[`rules.${index}.params.days`]" />
                </div>
                <div v-if="requires(rule, 'event')">
                    <InputLabel :for="`rule_evt_${index}`" value="A partire da" />
                    <select :id="`rule_evt_${index}`" v-model="rule.param_event" :class="selectClasses">
                        <option value="">Scegli</option>
                        <option value="granted_at">Concessione</option>
                        <option value="submitted_at">Presentazione</option>
                        <option value="investment_start_date">Inizio investimento</option>
                    </select>
                    <InputError class="mt-1" :message="form.errors[`rules.${index}.params.event`]" />
                </div>
            </div>

            <div v-if="usesChapters(rule.type)" class="space-y-2">
                <div v-if="groups.length || rule.scope_threshold_group">
                    <InputLabel :for="`rule_group_${index}`" value="Su quali capitoli" />
                    <select :id="`rule_group_${index}`" v-model="rule.scope_threshold_group" :class="selectClasses" class="sm:max-w-md">
                        <option value="">Li scelgo uno per uno</option>
                        <option v-for="group in new Set([...groups, rule.scope_threshold_group].filter(Boolean))" :key="group" :value="group">
                            Gruppo «{{ group }}»
                        </option>
                    </select>
                </div>
                <fieldset v-if="!rule.scope_threshold_group">
                    <legend class="text-sm font-medium text-gray-700">Capitoli sommati</legend>
                    <p v-if="chapterChoices(rule).length === 0" class="mt-1 text-xs text-gray-500">
                        Aggiungi prima i capitoli di spesa.
                    </p>
                    <div class="mt-1 grid gap-1 sm:grid-cols-2">
                        <label v-for="choice in chapterChoices(rule)" :key="choice.code" class="flex items-center gap-2 text-sm">
                            <input v-model="rule.scope_category_codes" type="checkbox" :value="choice.code" class="rounded border-gray-300 text-indigo-600" />
                            {{ choice.label }}
                        </label>
                    </div>
                </fieldset>
                <InputError :message="form.errors[`rules.${index}.scope`]" />
            </div>

            <div>
                <InputLabel :for="`rule_msg_${index}`" value="Testo da mostrare (facoltativo)" />
                <textarea
                    :id="`rule_msg_${index}`"
                    v-model="rule.message"
                    rows="2"
                    :class="selectClasses"
                    placeholder="Se lo lasci vuoto si usa la frase qui sopra"
                ></textarea>
                <InputError class="mt-1" :message="form.errors[`rules.${index}.message`]" />
            </div>

            <SourceNote
                :id="`rule_${index}`"
                v-model:source="rule.source"
                v-model:note="rule.note"
                :errors="form.errors"
                :error-key="`rules.${index}`"
            />

            <div class="flex flex-wrap items-center justify-between gap-3">
                <label class="flex items-center gap-2 text-sm">
                    <Checkbox v-model:checked="rule.is_active" />
                    Attiva
                </label>
                <DangerButton type="button" @click="form.rules.splice(index, 1)">Rimuovi regola</DangerButton>
            </div>
        </div>
    </div>
</template>
