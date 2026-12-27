import {el} from './dom.mjs';

export function initializeGivingRule(rule, definition) {
    for (const key of ['period', 'start_date', 'end_date', 'days', 'timezone']) delete rule[key];
    if (!definition.kind.startsWith('giving_')) return;
    rule.timezone = definition.default_timezone || 'UTC';
    if (definition.kind === 'giving_payment_method') rule.value = 'any';
    if (definition.giving_period) {
        rule.period = definition.giving_period === 'optional' ? 'all' : 'between';
        rule.days = '30';
    }
}

export function givingRuleInputs(definition, rule) {
    const controls = [];
    const date = (property, label) => controls.push({property, label, type:'text', 'data-date-picker':'date', placeholder:'YYYY-MM-DD'});
    const days = property => controls.push({property, label:'Number of Days', type:'number', min:1, max:36500, step:1});
    let calendar = false;
    if (definition.kind === 'giving_payment_method') {
        controls.push({property:'value', label:'Payment Method', options:definition.options});
    }
    if (['giving_money', 'giving_count'].includes(definition.kind)) {
        controls.push({property:'value', label:definition.kind === 'giving_money' ? 'Amount (USD)' : 'Number of Gifts', type:'number', min:0, step:definition.kind === 'giving_money' ? '0.01' : 1});
    }
    if (definition.kind === 'giving_manual_recurring') {
        date('value', 'As of Date');
        calendar = true;
    }
    if (['giving_date', 'giving_activity', 'giving_recency', 'giving_thank_you_date'].includes(definition.kind)) {
        if (['last_days', 'older_days'].includes(rule.operator)) days('value');
        else {
            const dateLabel = rule.field === 'giving:thank_you' ? 'Sent Date' : 'Gift Date';
            const range = ['between', 'not_between'].includes(rule.operator);
            date('value', range ? 'Start Date' : dateLabel);
            if (range) date('end_date', 'End Date');
            calendar = true;
        }
    }
    if (definition.giving_period) {
        const options = {...(definition.giving_period === 'optional' ? {all:'All Time'} : {}), between:'Date Range', last_days:'Last Number of Days'};
        controls.push({property:'period', label:'Giving Period', options, value:definition.giving_period === 'optional' ? 'all' : 'between', redraw:true});
        const period = rule.period || (definition.giving_period === 'optional' ? 'all' : 'between');
        if (period === 'between') { date('start_date', 'Start Date'); date('end_date', 'End Date'); calendar = true; }
        else if (period === 'last_days') days('days');
    }
    if (calendar || definition.kind === 'giving_unthanked') controls.push({property:'timezone', label:'Time Zone', options:'timezones', value:'UTC'});
    return controls;
}

/** Shared by saved Segments and automation conditions so saved rules remain editable. */
export function givingRuleControls(definition, rule, onChange, timezones) {
    const wrapper = el('div', {class:'giving-rule-values'});
    for (const {property, label, options, value, redraw, ...attributes} of givingRuleInputs(definition, rule)) {
        const control = el(options ? 'select' : 'input', {...attributes, 'aria-label':label, required:true});
        if (options) for (const [key, text] of Object.entries(options === 'timezones' ? timezones : options)) control.append(el('option', {value:key}, text));
        control.value = rule[property] ?? value ?? '';
        control.addEventListener(options ? 'change' : 'input', () => onChange(property, control.value, !!redraw));
        const field = el('label', {}, label); field.append(control); wrapper.append(field);
    }
    if (definition.kind === 'giving_change') wrapper.append(el('p', {class:'giving-rule-help'}, 'Compares the total with the immediately preceding period of the same length'));
    else if (definition.kind === 'giving_manual_recurring') wrapper.append(el('p', {class:'giving-rule-help'}, 'Counts posted one-time gifts in consecutive periods ending before the selected month. Monthly and quarterly patterns use the last 12 complete months. Annually also includes donors who gave in both of the last two 12-month periods. Active schedules and automatic gifts in the qualifying period are excluded.'));
    else if (definition.kind === 'giving_payment_method') wrapper.append(el('p', {class:'giving-rule-help'}, 'Includes matching pending ACH gifts, subject to bank clearance.'));
    else if (definition.kind === 'giving_unthanked') wrapper.append(el('p', {class:'giving-rule-help'}, 'Find donors with a posted gift still awaiting thanks. Each email covers the donor’s most recent unthanked gift before it was sent and earlier gifts on that day in the selected time zone. Emails sent after the date range count.'));
    else if (givingRuleInputs(definition, rule).some(control => control.property === 'timezone')) wrapper.append(el('p', {class:'giving-rule-help'}, 'Date ranges include the full start and end dates'));
    return wrapper;
}
