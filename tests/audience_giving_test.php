<?php
declare(strict_types=1);
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/audience_store.php';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/audience_giving_dashboard.php';

function givingExpect(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function givingReject(callable $operation): void
{
    try { $operation(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Expected donation validation to reject this input.');
}
foreach (['$1,234.50'=>'1234.50', '00020'=>'20.00', '0.1'=>'0.10', '  $206.47  '=>'206.47', '9999999999.99'=>'9999999999.99'] as $input=>$expected) {
    givingExpect(audienceDonationAmount((string)$input) === $expected, 'Money must normalize without losing cents.');
}
foreach (['0', '-1', '1.001', '1e3', '$1,00', '10000000000', 'NaN', '€10', ''] as $input) givingReject(fn()=>audienceDonationAmount($input));
givingExpect(givingGoalAmounts(['monthly'=>'$1,000.01','annual'=>''])===['monthly'=>100001], 'Store exact goal cents and accept a cleared target');
foreach (['0','1e3','-1','1.009'] as $invalid) givingReject(fn()=>givingGoalAmounts(['annual'=>$invalid]));
$leapDay = new DateTimeImmutable('2024-02-29',new DateTimeZone('America/Chicago'));
givingExpect(givingGoalProgress(11000,10000,$leapDay,false)['projected']===11000, 'Month-end projection includes the leap day and can exceed target');
givingExpect(givingGoalProgress(6000,36600,$leapDay,true)['projected']===36600, 'Annual pace uses 366 days in a leap year');
$leapCompare = givingWindow(['range'=>'custom','start'=>'2025-02-27','end'=>'2025-03-01','compare'=>'year'],$leapDay->modify('+2 years'));
[$calendarMap] = givingComparisonDays($leapCompare,'Y-m-d');
givingExpect(count($calendarMap)===4 && $calendarMap['2024-02-29']==='2025-02-28' && $calendarMap['2024-03-01']==='2025-03-01',
    'Prior leap-day gifts appear once without moving March');
$at = audienceDonationTimestamp('2026-12-03', '16:33:42 -0600 CST', 'UTC');
givingExpect($at === '2026-12-03 22:33:42.000000', 'Split exported timestamps must use their numeric offset.');
givingExpect(audienceDonationTimestamp('2026-12-03T22:33:42Z', '', 'America/Chicago') === $at, 'Equivalent instants must deduplicate.');
givingExpect(audienceDonationTimestamp('12/03/2026 16:33:42', '', 'America/Chicago') === $at, 'Explicit import zone must apply to local timestamps.');
givingExpect(audienceDonationTimestamp('2026-12-03T16:33-06:00', '', 'UTC') === '2026-12-03 22:33:00.000000', 'Minutes and offsets are supported.');
givingExpect(audienceDonationTimestamp('2026-12-03', '', 'America/Chicago') === '2026-12-03 06:00:00.000000', 'Date-only gifts use midnight in the selected zone.');
givingExpect(audienceDonationTimestamp('2026-12-03T22:33:42.123Z', '', 'UTC') === '2026-12-03 22:33:42.123000', 'Fractional seconds retain precision.');
foreach (['2026-02-30', 'tomorrow', '16:33:42', '2026-12-03 25:01', '2026-12-03T00:00:00+14:30', '2026-12-03T00:00:00-06:99'] as $input) givingReject(fn()=>audienceDonationTimestamp($input, '', 'UTC'));
givingReject(fn()=>audienceDonationTimestamp('2026-03-08 02:30:00', '', 'America/Chicago'));
givingReject(fn()=>audienceDonationTimestamp('2026-12-03', '', 'Imaginary/Place'));
$mapped = ['donation_date'=>'2026-12-03', 'donation_time'=>'16:33:42 -0600 CST', 'donation_amount'=>'$206.47'];
foreach (['paid', 'batched', ' PAID ', ' Transfer Pending ', 'transfer_pending'] as $status) givingExpect(audienceImportDonation($mapped + ['donation_status'=>$status], ['donation_timezone'=>'UTC'])['amount'] === '206.47', 'Processed gifts must import.');
foreach (['pending', 'failed', 'refunded', 'disputed', '', 'complete'] as $status) givingExpect(audienceImportDonation($mapped + ['donation_status'=>$status], ['donation_timezone'=>'UTC']) === null, 'Other statuses must never enter giving history.');
givingExpect(audienceImportDonation([], []) === null, 'Existing contact-only imports remain supported.');
givingExpect(audienceImportDonation(['donation_amount'=>'','donation_date'=>''], ['donation_timezone'=>'UTC']) === null, 'Rows without giving remain valid contact imports.');
givingReject(fn()=>audienceImportDonation(['donation_amount'=>'10','donation_date'=>''], ['donation_timezone'=>'UTC']));
$localNow = new DateTimeImmutable('2026-11-01 11:30:00', new DateTimeZone('America/Chicago'));
foreach ([
    7=>['2026-10-26','2026-10-19','2026-10-25'],
    60=>['2026-09-03','2026-07-05','2026-09-02'],
    180=>['2026-05-06','2025-11-07','2026-05-05'],
] as $days=>[$start,$from,$to]) {
    $rolling = givingWindow(['range'=>(string)$days], $localNow);
    givingExpect($rolling['days']===$days && $rolling['start']->format('Y-m-d')===$start && $rolling['end']->format('Y-m-d')==='2026-11-01'
        && $rolling['from']->format('Y-m-d')===$from && $rolling['to']->format('Y-m-d')===$to
        && givingDashboardParams($rolling)['range']===(string)$days, "Last $days Days includes today and compares with the preceding $days calendar days.");
}
$daily = givingWindow(['range'=>'30'], $localNow);
givingExpect(givingTrendBounds($daily,'2026-11-01')===['2026-11-01 05:00:00','2026-11-01 17:30:01'],
    'A daily bin follows local midnight across the clock change and stops at the dashboard cutoff.');
$months = givingWindow(['range'=>'custom','start'=>'2026-03-08','end'=>'2026-09-13'], $localNow);
givingExpect(givingTrendBounds($months,'2026-03')===['2026-03-08 06:00:00','2026-04-01 05:00:00']
    && givingTrendBounds($months,'2026-09')===['2026-09-01 05:00:00','2026-09-14 05:00:00'],
    'Monthly bins respect partial first and last months and local time changes.');
givingReject(fn()=>givingTrendBounds($daily,'2026-11'));
givingReject(fn()=>givingTrendBounds($daily,'2026-10-32'));
givingReject(fn()=>givingTrendBounds($months,'2026-10'));
givingReject(fn()=>givingTrendBounds($months,'2026-03-08'));
$asOf = new DateTimeImmutable('2026-12-20 12:00:00 UTC');
$monthly = ['status'=>'active','amount_cents'=>2500,'started_at'=>'2024-03-07 12:00:00',
    'next_at'=>'2027-03-10 12:00:00','cadence'=>"DTSTART:20270310T120000Z\nRRULE:FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=10"];
$future = ['next_at'=>'2455-03-10 12:00:00','cadence'=>"DTSTART:24550310T120000Z\nRRULE:FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=10"] + $monthly;
$projection = givingScheduleProjections([$monthly,$future,['status'=>'paused']+$monthly,['amount_cents'=>null]+$monthly],$asOf);
givingExpect($projection['active']===3 && $projection['excludedDates']===1 && $projection['unknown']===1
    && $projection['forecast']===30000, 'Exclude each schedule only once and keep the provider active count.');
$flagged = $projection['rows'][0];
givingExpect($flagged['status']==='active' && $flagged['next_at']===$future['next_at'] && $flagged['amount_cents']===2500
    && $flagged['annual']===null && $flagged['date_warnings']===['next_at'=>'2455-03-10','recurrence_start'=>'2455-03-10'],
    'Put suspect schedules first with their original details and no projected amount.');
foreach ([
    'next_at'=>['next_at'=>'2031-12-21 00:00:00'],
    'started_at'=>['started_at'=>'2455-01-01 00:00:00'],
    'recurrence_start'=>['cadence'=>"DTSTART;VALUE=DATE:24550310\r\nRRULE:FREQ=MONTHLY",'next_at'=>null],
] as $field=>$change) {
    $suspect = givingScheduleProjections([$change+$monthly],$asOf);
    givingExpect(isset($suspect['rows'][0]['date_warnings'][$field]) && $suspect['forecast']===0 && $suspect['excludedDates']===1,
        'Each implausible date independently prevents a projection.');
}
$corrected = givingScheduleProjections([$monthly,['next_at'=>'2031-12-20 23:59:59']+$monthly,
    ['next_at'=>null,'started_at'=>null,'cadence'=>'FREQ=MONTHLY']+$monthly],$asOf);
givingExpect($corrected['excludedDates']===0 && $corrected['forecast']===90000 && $corrected['rows'][0]['date_warnings']===[],
    'Recompute after correction and allow the cutoff day and omitted dates.');
$payments = [];
for ($month=1; $month<=12; ++$month) {
    $gift = ['frequency'=>'one_time','donated_at'=>sprintf('2025-%02d-15 12:00:00',$month),'gross_cents'=>1000];
    foreach ([1,2,3] as $id) $payments[] = ['id'=>$id]+$gift;
    $payments[] = ['id'=>null,'unmatched_profile'=>'steady']+$gift;
    $payments[] = ['id'=>null,'unmatched_profile'=>'automatic']+$gift;
    $payments[] = ['id'=>null,'unmatched_profile'=>null]+$gift;
    $payments[] = ['id'=>4,'frequency'=>null]+$gift;
    if ($month!==6) $payments[] = ['id'=>5]+$gift;
}
$payments[] = ['id'=>1,'frequency'=>'recurring']+$gift;
$payments[] = ['id'=>3,'gross_cents'=>null]+$gift;
$payments[] = ['id'=>5]+$gift;
$payments[] = ['id'=>null,'unmatched_profile'=>'steady','gross_cents'=>501]+$gift;
$schedules = [
    ['contact_id'=>2,'status'=>'active'],
    ['contact_id'=>3,'status'=>'canceled'],
    ['profile_id'=>'automatic','status'=>'active'],
];
$asOf = new DateTimeImmutable('2026-01-18',new DateTimeZone('America/Chicago'));
$totals = givingManualRecurringTotals($payments,$schedules,$asOf);
givingExpect(givingManualBadgeFrequencies($totals)===[3=>'monthly','profile:steady'=>'monthly',5=>'quarterly'],
    'The most frequent badge stays visible for donors without recorded gross amounts.');
givingExpect($totals['monthly']===[3=>null,'profile:steady'=>12501],
    'Use identifiable, exclusively one-time donors in all 12 months. Preserve incomplete donors without estimating gross.');
givingExpect(givingManualRecurringTotals(array_reverse($payments),$schedules,$asOf)==$totals,
    'A recurring payment excludes the donor regardless of payment order');
givingExpect($totals['quarterly']===[3=>null,'profile:steady'=>12501,5=>12000]
    && $totals['annually']===$totals['quarterly'],'More frequent qualifying donors count once even without an older history');
$history = [];
foreach ([10=>[0,3,6,9],11=>[1,11],12=>[-12,0],13=>[0,1,2,3],14=>[-12,1],15=>[-13,0],16=>[0,12]] as $id=>$months) {
    foreach ($months as $offset) {
        $date = (new DateTimeImmutable('2025-01-01',$asOf->getTimezone()))->modify("$offset months");
        $history[] = ['id'=>$id,'frequency'=>'one_time','donated_at'=>audienceGivingRuleInstant($date),'gross_cents'=>$offset<0 ? 9900 : 1234];
    }
}
$history[] = ['id'=>14,'frequency'=>'recurring','donated_at'=>'2024-05-10 06:00:00','gross_cents'=>100];
$groups = givingManualRecurringTotals($history,[],$asOf);
givingExpect($groups===['monthly'=>[], 'quarterly'=>[10=>4936], 'annually'=>[10=>4936,12=>1234]],'Check each interval and both annual periods without projecting older gifts or counting a single period twice');
echo "Donation validation and recurring schedule projections passed.\n";
