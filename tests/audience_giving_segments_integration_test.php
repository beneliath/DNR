<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') exit("Giving segment tests require a disposable database.\n");
require_once __DIR__.'/audience_giving_rules_test.php';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/bootstrap.php';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/audience_giving_dashboard.php';
$db = applicationDatabaseConnection();
$store = new AudienceStore($db, 1, 1, 'Giving segments test');
$suffix = bin2hex(random_bytes(5));
$people = [];
$fixtures = [
    'alpha'=>[['2026-02-01 12:00:00','150'],['2026-03-01 06:00:00','20'],['2026-04-01 04:59:59.999999','40']],
    'beta'=>[['2026-03-15 12:00:00','100'],['2026-04-01 05:00:00','5']],
    'outside'=>[['2026-03-01 05:59:59.999999','10'],['2026-04-01 05:00:00','10']],
    'never'=>[],
    'steady'=>[['2026-02-15 12:00:00','10'],['2026-03-10 12:00:00','10']],
];
foreach ($fixtures as $name=>$gifts) {
    $people[$name] = $store->savePerson(['email'=>'giving-segment-'.$suffix.'-'.$name.'@example.invalid', 'email_status'=>'non-subscribed']);
    foreach ($gifts as [$at,$amount]) $store->saveDonation($people[$name], ['donated_at'=>$at, 'amount'=>$amount]);
}
$match = static function(array $rule, array $expected, ?AudienceStore $scope = null) use ($store,$people): void {
    $scope ??= $store;
    [$where,$params] = $scope->where([], $rule);
    $found = array_map('intval', array_column($scope->all('SELECT c.id FROM marketing_contacts c WHERE '.$where.' AND c.id IN ('.implode(',', $people).') ORDER BY c.id', $params), 'id'));
    $wanted = array_map(fn($name)=>$people[$name], $expected); sort($wanted);
    givingRuleExpect($found === $wanted, 'Giving members differ for '.json_encode($rule).': '.json_encode($found));
};
$dateRule = ['field'=>'giving:date','operator'=>'between','value'=>'2026-03-01','end_date'=>'2026-03-31','timezone'=>'America/Chicago'];
$period = ['period'=>'between','start_date'=>'2026-03-01','end_date'=>'2026-03-31','timezone'=>'America/Chicago'];
$match($dateRule, ['alpha','beta','steady']);
$recurringRule = ['field'=>'giving:recurring_payment'] + $dateRule;
$march = givingWindow(['range'=>'custom','scope'=>'audience','start'=>$dateRule['value'],'end'=>$dateRule['end_date']],
    new DateTimeImmutable('2026-04-03', new DateTimeZone($dateRule['timezone'])));
$db->begin_transaction();
try {
    $priorRecurring = givingDashboard($store,$march)['recurringDonors'];
    $store->write("UPDATE marketing_donations SET frequency='recurring'
        WHERE contact_id IN (?,?) OR (contact_id=? AND amount=5)", [$people['alpha'],$people['outside'],$people['beta']]);
    $store->write("INSERT INTO marketing_giving_schedules (audience_id,run_key,remote_id,contact_id,status,cadence,published)
        VALUES (1,?,UUID(),?,'canceled','FREQ=MONTHLY',1),(1,?,UUID(),?,'active','FREQ=MONTHLY',1)",
        [$suffix,$people['alpha'],$suffix,$people['never']]);
    $match($recurringRule, ['alpha']);
    $match(['end_date'=>'2026-03-01'] + $recurringRule, ['alpha']);
    $match(['value'=>'2026-03-31'] + $recurringRule, ['alpha']);
    $match(['value'=>'2026-03-02','end_date'=>'2026-03-30'] + $recurringRule, []);
    givingRuleExpect(givingDashboard($store,$march)['recurringDonors']===$priorRecurring+1,
        'The card counts a canceled donor with two posted payments once and excludes schedules without a payment in March');
} finally {
    $db->rollback();
}
$store->write("UPDATE marketing_donations SET payment_method='card' WHERE contact_id=? AND amount=150",[$people['alpha']]);
$store->write("UPDATE marketing_donations SET payment_method='check',gross_cents=amount*100,fee_cents=0 WHERE contact_id=? AND amount<150",[$people['alpha']]);
$store->write("UPDATE marketing_donations SET payment_method='card' WHERE contact_id=?",[$people['beta']]);
$methodRule=['field'=>'giving:payment_method','operator'=>'net','value'=>'any']+$period;
$match($methodRule, ['alpha','beta','steady']);
$match(['value'=>'check','operator'=>'gross']+$methodRule, ['alpha']);
$match(['value'=>'card']+$methodRule, ['beta']);
$match(['value'=>'card','operator'=>'gross']+$methodRule, []);
$match(['value'=>'unknown']+$methodRule, ['steady']);
$match(['field'=>'giving:total','operator'=>'gt','value'=>'100'], ['alpha','beta']);
$match(['field'=>'giving:total','operator'=>'gt','value'=>'210'], []);
$match(['field'=>'giving:total','operator'=>'gte','value'=>'210'], ['alpha']);
$match(['field'=>'giving:total','operator'=>'is','value'=>'0'], ['never']);
$match(['field'=>'giving:period_total','operator'=>'gte','value'=>'60'] + $period, ['alpha','beta']);
$match(['field'=>'giving:period_total','operator'=>'is','value'=>'0'] + $period, ['outside','never']);
$match(['field'=>'giving:count','operator'=>'is','value'=>'3'], ['alpha']);
$match(['field'=>'giving:count','operator'=>'is','value'=>'2'] + $period, ['alpha']);
$match(['field'=>'giving:count','operator'=>'is','value'=>'0'] + $period, ['outside','never']);
$match(array_replace($dateRule, ['field'=>'giving:first']), ['beta']);
$match(array_replace($dateRule, ['field'=>'giving:last']), ['alpha','steady']);
$match(['field'=>'giving:largest','operator'=>'gt','value'=>'100'], ['alpha']);
$match(['field'=>'giving:change','operator'=>'increased'] + $period, ['beta']);
$match(['field'=>'giving:change','operator'=>'decreased'] + $period, ['alpha','outside']);
$match(['field'=>'giving:change','operator'=>'unchanged'] + $period, ['never','steady']);
$match(['field'=>'giving:history','operator'=>'never'], ['never']);
$match(['field'=>'giving:history','operator'=>'ever'], ['alpha','beta','outside','steady']);
$tree = ['match'=>'all','rules'=>[$dateRule,['field'=>'giving:total','operator'=>'gt','value'=>'200']]];
$match($tree, ['alpha']);
$segment = $store->saveSegment('Giving segment '.$suffix, $tree, 0, 0);
$savedTree = audienceJson($store->one('SELECT filters_json FROM marketing_segments WHERE id=?', [$segment])['filters_json']);
givingRuleExpect($savedTree == $tree, 'Saved segments retain giving windows, timezone and thresholds');
$match($savedTree, ['alpha']);
$store->write("UPDATE marketing_contacts SET email_status='subscribed' WHERE id=?", [$people['alpha']]);
[$recipientWhere,$recipientParams] = $store->campaignTarget(['include'=>['segment:'.$segment]]);
givingRuleExpect(array_column($store->all('SELECT c.email FROM marketing_contacts c WHERE '.$recipientWhere, $recipientParams), 'email') === [$store->person($people['alpha'])['email']], 'Campaign recipients honor a saved giving segment and subscription eligibility');
$store->write("UPDATE marketing_contacts SET email_status='unsubscribed' WHERE id=?", [$people['alpha']]);
givingRuleExpect($store->all('SELECT c.id FROM marketing_contacts c WHERE '.$recipientWhere, $recipientParams) === [], 'A giving segment never makes an unsubscribed donor eligible for email');
$store->write("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Giving segment isolation',JSON_OBJECT())");
$other = new AudienceStore($db, (int)$db->insert_id, 1, 'Other audience');
$match(['field'=>'giving:total','operator'=>'gte','value'=>'0'], [], $other);
$match($methodRule, [], $other);
$store->saveDonation($people['never'], ['donated_at'=>'2026-03-05 12:00:00','amount'=>'300.01']);
$match($savedTree, ['alpha','never']);
$added = $store->one('SELECT id,version FROM marketing_donations WHERE contact_id=?', [$people['never']]);
$store->deleteDonation($people['never'], (int)$added['id'], (int)$added['version']);
$match($savedTree, ['alpha']);
// Rolling windows use query time, and a lapsed-donor rule excludes people who never gave.
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$store->saveDonation($people['beta'], ['donated_at'=>$now->modify('-2 days')->format('Y-m-d H:i:s'),'amount'=>'0.10']);
$store->saveDonation($people['beta'], ['donated_at'=>$now->modify('-9 days')->format('Y-m-d H:i:s'),'amount'=>'0.20']);
$match(['field'=>'giving:last','operator'=>'last_days','value'=>'7'], ['beta']);
$match(['field'=>'giving:last','operator'=>'older_days','value'=>'90'], ['alpha','outside','steady']);
$rolling = ['period'=>'last_days','days'=>'7'];
$match(['field'=>'giving:period_total','operator'=>'is','value'=>'0.10'] + $rolling, ['beta']);
$match(['field'=>'giving:count','operator'=>'is','value'=>'1'] + $rolling, ['beta']);
$match(['field'=>'giving:change','operator'=>'decreased'] + $rolling, ['beta']);
echo "Giving segment database checks passed: $givingRuleChecks\n";
