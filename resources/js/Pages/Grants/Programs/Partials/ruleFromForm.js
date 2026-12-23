import { parseItalianNumber } from '@/utils/number';

// Dai campi del modulo alla forma con cui la regola è salvata.
export const ruleFromForm = (rule) => {
    const params = {};
    if (rule.param_percent !== '') params.percent = rule.param_percent;
    if (rule.param_amount !== '') {
        params.amount =
            typeof rule.param_amount === 'number'
                ? rule.param_amount
                : (parseItalianNumber(rule.param_amount) ?? rule.param_amount);
    }
    if (rule.param_months !== '') params.months = rule.param_months;
    if (rule.param_days !== '') params.days = rule.param_days;
    if (rule.param_event !== '') params.event = rule.param_event;

    const scope = {};
    if (rule.scope_category_codes.length) scope.category_codes = rule.scope_category_codes;
    if (rule.scope_threshold_group) scope.threshold_group = rule.scope_threshold_group;

    return { type: rule.type, params, scope };
};
