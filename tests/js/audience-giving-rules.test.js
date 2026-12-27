import test from 'node:test';
import assert from 'node:assert/strict';
import {givingRuleInputs, initializeGivingRule} from '../../src/assets/js/message-monkey/giving-rules.mjs';

test('giving rules save the selected timezone and clear stale fields when switching metrics', () => {
    const rule = {end_date:'2026-12-31', period:'all', timezone:'UTC'};
    initializeGivingRule(rule, {kind:'giving_money', giving_period:'required', default_timezone:'America/Chicago'});
    assert.deepEqual(rule, {period:'between', days:'30', timezone:'America/Chicago'});
    initializeGivingRule(rule, {kind:'text'});
    assert.deepEqual(rule, {});
});

test('fixed and rolling giving windows expose distinct inputs without losing the amount', () => {
    const definition = {kind:'giving_money', giving_period:'required'};
    assert.deepEqual(givingRuleInputs(definition, {period:'between'}).map(c => c.property), ['value','period','start_date','end_date','timezone']);
    assert.deepEqual(givingRuleInputs(definition, {period:'last_days'}).map(c => c.property), ['value','period','days']);
    assert.equal(givingRuleInputs(definition, {period:'last_days'})[0].step, '0.01');
    assert.equal(givingRuleInputs({kind:'giving_count',giving_period:'optional'}, {})[0].step, 1);
    const followUp = {kind:'giving_unthanked', giving_period:'required'};
    assert.deepEqual(givingRuleInputs(followUp, {period:'last_days'}).map(c => c.property), ['period','days','timezone']);
    assert.deepEqual(givingRuleInputs(followUp, {period:'between'}).map(c => c.property), ['period','start_date','end_date','timezone']);
});

test('gift dates support bounded ranges, rolling recency and no-history conditions', () => {
    assert.deepEqual(givingRuleInputs({kind:'giving_date'}, {operator:'between'}).map(c => c.property), ['value','end_date','timezone']);
    assert.deepEqual(givingRuleInputs({kind:'giving_manual_recurring'}, {operator:'as_of'}).map(c => c.property), ['value','timezone']);
    for (const operator of ['between','not_between']) {
        const inputs = givingRuleInputs({kind:'giving_thank_you_date'}, {field:'giving:thank_you', operator});
        assert.deepEqual(inputs.map(c => c.property), ['value','end_date','timezone']);
    }
    assert.equal(givingRuleInputs({kind:'giving_recency'}, {operator:'older_days'})[0].type, 'number');
    assert.deepEqual(givingRuleInputs({kind:'giving_history'}, {operator:'never'}), []);
    assert.deepEqual(givingRuleInputs({kind:'giving_change',giving_period:'required'}, {}).map(c => c.property), ['period','start_date','end_date','timezone']);
});
