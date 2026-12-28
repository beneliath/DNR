<?php
declare(strict_types=1);
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/audience_store.php';
$givingRuleChecks = 0;
function givingRuleExpect(bool $condition, string $message): void
{
    global $givingRuleChecks;
    if (!$condition) throw new RuntimeException($message);
    $givingRuleChecks++;
}
function givingRuleReject(array $rule): void
{
    try { audienceCompileRules($rule, audienceRuleCatalog([], [], [])); }
    catch (InvalidArgumentException) { givingRuleExpect(true, 'Invalid giving rule rejected'); return; }
    throw new RuntimeException('Invalid giving rule accepted: '.json_encode($rule));
}
$givingCatalog = audienceRuleCatalog([], [], []);
$givingDateRule = ['field'=>'giving:date', 'operator'=>'between', 'value'=>'2026-03-08', 'end_date'=>'2026-03-08', 'timezone'=>'America/Chicago'];
[$givingSql, $givingParams] = audienceCompileRules($givingDateRule, $givingCatalog);
givingRuleExpect($givingParams === ['2026-03-08 06:00:00','2026-03-09 05:00:00'], 'A DST date window contains the entire local day');
givingRuleExpect(substr_count($givingSql, 'EXISTS') === 1 && !str_contains($givingSql, '2026'), 'Both date bounds constrain the same gift and remain bound values');
foreach (['between','not_between','before','not_before'] as $op) {
    [$activitySql,$bounds] = audienceCompileRules(['field'=>'giving:activity','operator'=>$op]+$givingDateRule,$givingCatalog);
    $range = str_ends_with($op,'before') ? [$givingParams[0]] : $givingParams;
    givingRuleExpect($bounds===[...$range,...$range] && str_contains($activitySql,'marketing_subsplash_gifts')
        && str_starts_with($activitySql,'NOT ')===str_starts_with($op,'not_'),'Dashboard activity covers posted and pending gifts in the same calendar window');
}
[$recurringSql, $recurringParams] = audienceCompileRules(['field'=>'giving:recurring_payment'] + $givingDateRule, $givingCatalog);
givingRuleExpect($recurringParams === $givingParams && substr_count($recurringSql, 'EXISTS') === 1
    && str_contains($recurringSql, "gd.frequency='recurring'") && !str_contains($recurringSql,'marketing_giving_schedules'),
    'Recurring payments use the same local days and do not require a current schedule');
$manualRule = ['field'=>'giving:manual_recurring','operator'=>'as_of','value'=>'2026-12-15','timezone'=>'America/Chicago'];
[$manualSql, $manualParams] = audienceCompileRules($manualRule, $givingCatalog);
givingRuleExpect(count($manualParams)===13 && array_slice($manualParams,0,2)===['2025-12-01 06:00:00','2026-12-01 06:00:00']
    && in_array('2026-04-01 05:00:00',$manualParams,true) && !str_contains($manualSql,'2026'),
    'Manual recurring membership uses the preceding 12 complete local months across DST');
givingRuleReject(['value'=>'2026-02-30'] + $manualRule);
givingRuleReject(['operator'=>'between'] + $manualRule);
givingRuleReject(['operator'=>'weekly'] + $manualRule);
foreach (['quarterly'=>5,'annually'=>7] as $frequency=>$expected) {
    [$sql,$params] = audienceCompileRules(['operator'=>$frequency]+$manualRule, $givingCatalog);
    givingRuleExpect(count($params)===$expected && substr_count($sql,'?')===$expected
        && ($frequency!=='annually' || $params[5]==='2024-12-01 06:00:00'), 'Local boundaries for '.$frequency);
}
[, $givingParams] = audienceCompileRules(array_replace($givingDateRule, ['value'=>'2018-11-04','end_date'=>'2018-11-04','timezone'=>'America/Sao_Paulo']), $givingCatalog);
givingRuleExpect($givingParams === ['2018-11-04 03:00:00','2018-11-05 02:00:00'], 'A midnight DST transition does not shift the following date boundary');
$givingChangeRule = ['field'=>'giving:change', 'operator'=>'decreased', 'period'=>'between', 'start_date'=>'2026-03-08', 'end_date'=>'2026-03-08', 'timezone'=>'America/Chicago'];
[, $givingParams] = audienceCompileRules($givingChangeRule, $givingCatalog);
givingRuleExpect($givingParams === ['2026-03-08 06:00:00','2026-03-09 05:00:00','2026-03-07 06:00:00','2026-03-08 06:00:00'], 'Previous calendar periods preserve local dates across DST');
[, $givingParams] = audienceCompileRules(array_replace($givingChangeRule, ['period'=>'last_days','days'=>'30']), $givingCatalog);
givingRuleExpect($givingParams === [30,60,30], 'Rolling comparisons use adjacent nonoverlapping periods');
[, $givingParams] = audienceCompileRules(['field'=>'giving:total','operator'=>'gt','value'=>'99999999999999999999.99'], $givingCatalog);
givingRuleExpect($givingParams === ['99999999999999999999.99'], 'Large aggregate thresholds retain exact cents');
foreach (['-1','1.001','1e3','NaN',"0 OR 1=1",''] as $bad) givingRuleReject(['field'=>'giving:total','operator'=>'gt','value'=>$bad]);
foreach (['1.5','-1','NaN'] as $bad) givingRuleReject(['field'=>'giving:count','operator'=>'gte','value'=>$bad]);
foreach ([['value'=>'2026-02-30'],['end_date'=>'2026-03-07'],['timezone'=>'Bogus/Zone'],['operator'=>'contains'],['value'=>['bad']],['end_date'=>'']] as $bad) givingRuleReject(array_replace($givingDateRule, $bad));
foreach ([['period'=>'all'],['days'=>'0','period'=>'last_days'],['days'=>'36501','period'=>'last_days'],['period'=>'sql'],['end_date'=>'2026-03-07']] as $bad) givingRuleReject(array_replace($givingChangeRule, $bad));
givingRuleReject(['field'=>'giving:date','operator'=>'older_days','value'=>'90']);
[$letterSql,$letterParams] = audienceCompileRules(['field'=>'giving:thank_you'] + $givingDateRule, $givingCatalog);
givingRuleExpect($letterParams === ['2026-03-08 06:00:00','2026-03-09 05:00:00']
    && str_contains($letterSql,'m.occurred_at') && !str_contains($letterSql,'marketing_donations'),
    'Thank-you recipients match the local sent date independently of their gift dates');
$noLetter = ['field'=>'giving:thank_you','operator'=>'not_between'] + $givingDateRule;
[$noLetterSql,$noLetterParams] = audienceCompileRules($noLetter, $givingCatalog);
givingRuleExpect($noLetterParams===$letterParams && str_contains($noLetterSql,'NOT EXISTS') && str_contains($noLetterSql,'t.contact_id=c.id'),
    'Exclude any recipient of a matching thank-you email in the same calendar window.');
givingRuleReject(['end_date'=>'2026-03-07'] + $noLetter);
givingRuleReject(['operator'=>'not_between'] + $givingDateRule);
$payment = ['field'=>'giving:payment_method','operator'=>'gross','value'=>'card','period'=>'between',
    'start_date'=>'2026-03-08','end_date'=>'2026-03-08','timezone'=>'America/Chicago'];
[$sql,$params] = audienceCompileRules($payment,$givingCatalog);
givingRuleExpect($params === ['card','2026-03-08 06:00:00','2026-03-09 05:00:00'] && str_contains($sql,'gd.fee_cents IS NOT NULL'), 'Gross method filters retain the selected local days and fee coverage');
[$sql,$params] = audienceCompileRules(['value'=>'any']+$payment,$givingCatalog);
givingRuleExpect(count($params)===4 && array_slice($params,0,2)===array_slice($params,2), 'Pending and posted gift dates use the same bounds');
givingRuleReject(['value'=>'wire']+$payment);
givingRuleReject(['operator'=>'all']+$payment);
$unthanked = ['field'=>'giving:unthanked','operator'=>'gross','period'=>'between',
    'start_date'=>'2026-03-08','end_date'=>'2026-03-08','timezone'=>'America/Chicago'];
[$sql,$params] = audienceCompileRules($unthanked,$givingCatalog);
givingRuleExpect($params === [null,$letterParams[0],null,...$letterParams] && str_contains($sql,'peer.sent_at>d.donated_at')
    && substr_count($sql,'?')===count($params) && str_contains($sql,'gd.fee_cents IS NOT NULL'),
    'Find outstanding posted gifts in the selected local days with the requested fee coverage.');
[$sql,$params] = audienceCompileRules(['period'=>'last_days','days'=>'7','operator'=>'net']+$unthanked,$givingCatalog);
givingRuleExpect($params===[null,7,null,7] && !str_contains($sql,'gd.fee_cents'), 'Rolling follow-up filters use the same lookback for matching and display.');
givingRuleReject(['period'=>'last_days','days'=>'7','timezone'=>'Invalid/Zone']+$unthanked);
givingRuleReject(['operator'=>'between'] + $unthanked);
givingRuleReject(['period'=>'all'] + $unthanked);
givingRuleExpect(count(array_filter($givingCatalog, fn($field)=>$field['section'] === 'Giving')) === 16, 'All requested giving filters are available');
echo "Giving rule validation checks passed: $givingRuleChecks\n";
