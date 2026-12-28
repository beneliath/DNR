<?php
declare(strict_types=1);

require_once __DIR__.'/audience_subsplash.php';
require_once __DIR__.'/audience_giving_rules.php';
require_once __DIR__.'/audience_giving_goals.php';
require_once __DIR__.'/shared/addresses.php';

const GIVING_SCHEDULE_REVIEW_YEARS = 5;
const GIVING_ROLLING_PERIODS = [
    7=>'Last 7 Days', 30=>'Last 30 Days', 60=>'Last 60 Days', 90=>'Last 90 Days', 180=>'Last 180 Days', 365=>'Last 365 Days',
];

function givingWindow(array $input, DateTimeImmutable $now): array
{
    $today = $now->setTime(0,0);
    $range = audienceText($input,'range',12) ?: '90';
    $compare = audienceText($input,'compare',12) ?: 'previous';
    $scope = audienceText($input,'scope',16) ?: 'subsplash';
    // Only an in-page filter refresh opts out. Fresh dashboard links hide both statuses.
    $hideNoEmail = ($input['hide_no_email'] ?? '1') !== '0';
    $hideCleaned = ($input['hide_cleaned'] ?? '1') !== '0';
    if (!in_array($scope,['audience','subsplash'],true)) throw new InvalidArgumentException('Choose a giving scope.');
    if (!in_array($compare,['previous','year'],true)) throw new InvalidArgumentException('Choose a comparison period.');
    $end = $today;
    if ($range === 'custom') {
        $tz = ['timezone'=>$today->getTimezone()->getName()];
        $start = audienceGivingRuleDay(audienceText($input,'start',10),$tz);
        $end = audienceGivingRuleDay(audienceText($input,'end',10),$tz);
        if ($start > $end || $end > $today || $start->diff($end)->days > 365) throw new InvalidArgumentException('Select up to 366 days ending today or earlier.');
    } elseif (isset(GIVING_ROLLING_PERIODS[$range])) {
        $start = $today->modify('-'.((int)$range-1).' days');
    } else $start = match ($range) {
        'today'=>$today,
        'mtd'=>$today->modify('first day of this month'), 'ytd'=>$today->modify('first day of January this year'),
        default=>throw new InvalidArgumentException('Choose a giving period.'),
    };
    $days = $start->diff($end)->days + 1;
    $priorYear = static fn(DateTimeImmutable $d) => $d->format('m-d')==='02-29' ? $d->modify('-1 day -1 year') : $d->modify('-1 year');
    $from = $compare==='year' ? $priorYear($start) : $start->modify("-$days days");
    $to = $compare==='year' ? $priorYear($end) : $start->modify('-1 day');
    if ($to >= $start) $to = $start->modify('-1 day');
    return compact('start','end','from','to','range','compare','scope','hideNoEmail','hideCleaned','days','today','now');
}

function givingConnectionsUrl(array $rules): string
{
    return 'audience.php?'.http_build_query(['view'=>'contacts','archived'=>'all',
        'rules'=>json_encode(['match'=>'all','rules'=>$rules],JSON_THROW_ON_ERROR)]);
}

function givingPaymentRule(string $method, string $basis, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    return ['field'=>'giving:payment_method','operator'=>$basis,'value'=>$method,'period'=>'between',
        'start_date'=>$start->format('Y-m-d'),'end_date'=>$end->format('Y-m-d'),
        'timezone'=>$start->getTimezone()->getName()];
}

function givingThankYouRule(array $w, string $operator): array
{
    return ['field'=>'giving:thank_you','operator'=>$operator,'value'=>$w['start']->format('Y-m-d'),
        'end_date'=>$w['end']->format('Y-m-d'),'timezone'=>$w['today']->getTimezone()->getName()];
}

function givingUnthankedRule(array $w, string $basis = 'net'): array
{
    return ['field'=>'giving:unthanked','operator'=>$basis,'period'=>'between',
        'start_date'=>$w['start']->format('Y-m-d'),'end_date'=>$w['end']->format('Y-m-d'),
        'timezone'=>$w['today']->getTimezone()->getName()];
}

/** Keep the follow-up card, its donor list and the linked Connections segment in sync. */
function givingHiddenFollowUpStatuses(array $w): array
{
    $statuses = [];
    if ($w['hideNoEmail']) $statuses[] = 'no_email_address';
    if ($w['hideCleaned']) $statuses[] = 'cleaned';
    return $statuses;
}

function givingFollowUpRules(array $w, string $basis, array $hiddenStatuses): array
{
    $rules = [givingUnthankedRule($w, $basis)];
    foreach ($hiddenStatuses as $status) {
        $rules[] = ['field'=>'email_status','operator'=>'is_not','value'=>$status];
    }
    return $rules;
}

/** Connection filters use the same calendar and pending ACH eligibility as the dashboard. */
function givingCohortRules(array $w): array
{
    $dates = static fn(string $from,string $to)=>['operator'=>'between','value'=>$w[$from]->format('Y-m-d'),
        'end_date'=>$w[$to]->format('Y-m-d'),'timezone'=>$w['today']->getTimezone()->getName()];
    $current = ['field'=>'giving:activity']+$dates('start','end');
    $prior = ['field'=>'giving:activity']+$dates('from','to');
    $before = static fn(array $range, string $op='before')=>['field'=>'giving:activity','operator'=>$op,
        'value'=>$range['value'],'timezone'=>$range['timezone']];
    return [
        'all'=>[$current],
        'first'=>[$current,$before($current,'not_before')],
        'returning'=>[$current,$before($current)],
        'retained'=>[$current,$prior],
        'lapsed'=>[$prior,['operator'=>'not_between']+$current],
        'reactivated'=>[$current,['operator'=>'not_between']+$prior,$before($prior)],
        'other'=>[$current,$before($current),['operator'=>'not_between']+$prior,$before($prior,'not_before')],
        'thank_you'=>[givingThankYouRule($w,'between')],
        'needs_thanks'=>givingFollowUpRules($w, 'net', givingHiddenFollowUpStatuses($w)),
    ];
}

function givingDashboardParams(array $window): array
{
    return ['view'=>'analytics','section'=>'giving','scope'=>$window['scope'],
        'range'=>$window['range'],'compare'=>$window['compare'],
        'start'=>$window['start']->format('Y-m-d'),'end'=>$window['end']->format('Y-m-d')];
}

/** Return a readable cadence and expected payments/year for supported, unambiguous RRULEs. */
function givingCadence(string $rrule): array
{
    // A provider schedule may have a separate iCalendar start line.
    $lines = preg_split('/\R/',strtoupper(trim($rrule)));
    if (count($lines)===2 && str_starts_with($lines[0],'DTSTART')) array_shift($lines);
    if (count($lines)!==1) return ['Other',null];
    $parts = [];
    foreach (explode(';',preg_replace('/^RRULE:/','',$lines[0])) as $pair) {
        $part = explode('=',$pair,2);
        if (count($part)!==2 || isset($parts[$part[0]])) return ['Other',null];
        $parts[$part[0]] = $part[1];
    }
    $freq = $parts['FREQ'] ?? '';
    $interval = $parts['INTERVAL'] ?? '1';
    $rates = ['DAILY'=>365,'WEEKLY'=>52,'MONTHLY'=>12,'YEARLY'=>1];
    if (!isset($rates[$freq]) || !ctype_digit($interval) || (int)$interval<1
        || array_diff(array_keys($parts),['FREQ','INTERVAL','BYMONTHDAY','BYDAY','BYMONTH','WKST'])) return ['Other',null];
    $unit = ['DAILY'=>'day','WEEKLY'=>'week','MONTHLY'=>'month','YEARLY'=>'year'][$freq];
    $label = (int)$interval===1 ? ucfirst(strtolower($freq)) : "Every $interval ".$unit.'s';
    $times = 1;
    if (isset($parts['BYMONTHDAY'])) {
        if ($freq!=='MONTHLY' || !preg_match('/^(?:[1-9]|[12]\d|3[01]|-1)(?:,(?:[1-9]|[12]\d|3[01]|-1))*$/D',$parts['BYMONTHDAY'])) return ['Other',null];
        $times = count(array_unique(explode(',',$parts['BYMONTHDAY'])));
    }
    if (isset($parts['BYDAY'])) {
        if ($freq!=='WEEKLY' || !preg_match('/^(MO|TU|WE|TH|FR|SA|SU)(,(MO|TU|WE|TH|FR|SA|SU))*$/D',$parts['BYDAY'])) return ['Other',null];
        $times = count(array_unique(explode(',',$parts['BYDAY'])));
    }
    if (isset($parts['BYMONTH'])) return ['Other',null];
    if ($times>1) $label = $times===2 && $freq==='MONTHLY' && $interval==='1' ? 'Twice monthly' : "$label × $times";
    return [$label,$rates[$freq]*$times/(int)$interval];
}

function givingFundNames(AudienceStore $store): array
{
    $names = [];
    foreach ($store->all("SELECT f.remote_id,f.label,p.label parent FROM marketing_giving_funds f
        LEFT JOIN marketing_giving_funds p ON p.audience_id=f.audience_id AND p.run_key=f.run_key AND p.remote_id=f.parent_id
        WHERE f.audience_id=? AND f.published=1",[$store->audienceId]) as $fund) {
        $names[$fund['remote_id']] = ($fund['parent'] ? $fund['parent'].' › ' : '').$fund['label'];
    }
    return $names;
}

function givingFundList(?string $json, array $names): string
{
    $parts = $json ? audienceJson($json) : [];
    $labels = [];
    foreach ($parts as $id=>$amount) $labels[] = ($names[$id] ?? 'Unknown fund').(count($parts)>1 ? ' '.givingUsd($amount) : '');
    return implode(', ',$labels) ?: '—';
}

/** Check the current snapshot, independent of the reporting period. Keep provider dates and statuses intact. */
function givingScheduleProjections(array $rows, DateTimeImmutable $now): array
{
    $latestDay = $now->setTimezone(new DateTimeZone('UTC'))->modify('+'.GIVING_SCHEDULE_REVIEW_YEARS.' years')->format('Y-m-d');
    $forecast = $active = $unknown = $excludedDates = 0;
    $review = $regular = [];
    foreach ($rows as $row) {
        // Subsplash's creation date and the first payment in its recurrence rule can differ.
        $dates = ['started_at'=>substr((string)$row['started_at'],0,10), 'next_at'=>substr((string)$row['next_at'],0,10)];
        if (preg_match('/^DTSTART(?:;[^:\r\n]+)?:(\d{4})(\d{2})(\d{2})/im',trim($row['cadence']),$start)) {
            $dates['recurrence_start'] = "$start[1]-$start[2]-$start[3]";
        }
        $row['date_warnings'] = array_filter($dates,static fn(string $date): bool => $date > $latestDay);
        [$row['frequency'],$rate] = givingCadence($row['cadence']);
        $row['annual'] = null;
        if ($row['status']==='active') {
            ++$active;
            if ($row['date_warnings']) ++$excludedDates;
            elseif ($rate===null || $row['amount_cents']===null) ++$unknown;
            else {
                $row['annual'] = (int)round($row['amount_cents']*$rate);
                $forecast += $row['annual'];
            }
        }
        // Surface exceptions on the first page even when a far-future date sorts last.
        if ($row['date_warnings']) $review[] = $row;
        else $regular[] = $row;
    }
    return compact('active','forecast','unknown','excludedDates') + ['rows'=>array_merge($review,$regular)];
}

function givingSchedules(AudienceStore $store, ?int $contact = null, bool $includeUnmatched = false, ?DateTimeImmutable $now = null): array
{
    $rows = $store->all("SELECT r.status,r.profile_id,r.amount_cents,r.cadence,r.started_at,r.next_at,r.designations,r.previous_cents,r.changed_at,
        c.id contact_id,COALESCE(NULLIF(TRIM(CONCAT(c.first_name,' ',c.last_name)),''),c.email,CONCAT('Subsplash Donor #',c.id)) donor
        FROM marketing_giving_schedules r LEFT JOIN marketing_contacts c ON c.id=r.contact_id AND c.audience_id=r.audience_id AND c.deleted_at IS NULL
        WHERE r.audience_id=? AND r.published=1 AND r.fresh=1".
        ($includeUnmatched ? '' : ' AND c.id IS NOT NULL').
        ($contact ? ' AND c.id=?' : '')." ORDER BY r.status,r.next_at,r.remote_id",$contact ? [$store->audienceId,$contact] : [$store->audienceId]);
    $state = $store->one('SELECT stats_json FROM marketing_subsplash_state WHERE audience_id=?',[$store->audienceId]);
    $available = $rows || !empty(audienceJson($state['stats_json'] ?? '{}')['schedules']);
    return ['available'=>$available] + givingScheduleProjections($rows,$now ?? new DateTimeImmutable());
}

/** A stable unmatched profile is a donor, but anonymous gifts cannot form a pattern. */
function givingDonorKey(array $row): int|string|null
{
    return $row['id'] ?? (isset($row['unmatched_profile']) ? 'profile:'.$row['unmatched_profile'] : null);
}

/** One pass over posted payments. Every threshold includes more frequent donors once.
 * Only the most recent 12 complete months contribute money to the forecast. */
function givingManualRecurringTotals(iterable $payments, iterable $schedules, DateTimeImmutable $asOf): array
{
    [$start,$end] = audienceManualRecurringWindow($asOf);
    $previous = $start->modify('-1 year')->setTime(0, 0);
    $zone = $asOf->getTimezone();
    $monthIndex = [];
    for ($i=0; $i<12; ++$i) $monthIndex[$start->modify("+$i months")->format('Y-m')] = $i;
    $excluded = $months = $missingGross = $prior = $gross = [];
    foreach ($schedules as $schedule) {
        if ($schedule['status'] !== 'active') continue;
        if (isset($schedule['contact_id'])) $excluded[$schedule['contact_id']] = true;
        if (isset($schedule['profile_id'])) $excluded['profile:'.$schedule['profile_id']] = true;
    }
    $utc = new DateTimeZone('UTC');
    foreach ($payments as $payment) {
        $id = givingDonorKey($payment);
        if ($id === null || isset($excluded[$id]) || !in_array($payment['frequency'],['one_time','recurring'],true)) continue;
        $date = (new DateTimeImmutable($payment['donated_at'], $utc))->setTimezone($zone);
        if ($date < $previous || $date >= $end) continue;
        if ($date < $start) {
            // Only an exclusively one-time prior year establishes a two-year pattern.
            $prior[$id] = ($prior[$id] ?? true) && $payment['frequency'] === 'one_time';
            continue;
        }
        if ($payment['frequency'] === 'recurring') {
            $excluded[$id] = true;
            unset($months[$id]);
            continue;
        }
        $months[$id][$monthIndex[$date->format('Y-m')]] = true;
        if ($payment['gross_cents'] === null) $missingGross[$id] = true;
        $gross[$id] = ($gross[$id] ?? 0) + (int)$payment['gross_cents'];
    }
    $totals = array_fill_keys(GIVING_MANUAL_FREQUENCIES, []);
    foreach ($months as $id => $active) {
        $annual = isset($missingGross[$id]) ? null : $gross[$id];
        $quarters = [];
        foreach ($active as $month=>$_) $quarters[intdiv($month,3)] = true;
        if (count($active) === 12) $totals['monthly'][$id] = $annual;
        if (count($quarters) === 4) $totals['quarterly'][$id] = $annual;
        if (count($quarters) === 4 || !empty($prior[$id])) $totals['annually'][$id] = $annual;
    }
    return $totals;
}

/** The projections and the gift-detail badges share the same donor groups. */
function givingManualRecurringDonors(AudienceStore $store, DateTimeImmutable $today, string $source,
    array $params, string $profile, string $pending, ?array $schedules = null): array
{
    [$start,$end] = audienceManualRecurringWindow($today);
    $schedules ??= $store->all("SELECT contact_id,profile_id,status FROM marketing_giving_schedules
        WHERE audience_id=? AND published=1 AND fresh=1 AND status='active'", [$store->audienceId]);
    $payments = $store->db->execute_query("SELECT c.id,$profile AS unmatched_profile,d.donated_at,d.frequency,d.gross_cents
        $source AND d.donated_at>=? AND d.donated_at<? AND NOT ($pending) AND d.frequency IN ('one_time','recurring')",
        [...$params,audienceGivingRuleInstant($start->modify('-1 year')->setTime(0, 0)),audienceGivingRuleInstant($end)]);
    return givingManualRecurringTotals($payments,$schedules,$today);
}

/** The groups overlap. Keep the most frequent pattern, even when the gross amount is unknown. */
function givingManualBadgeFrequencies(array $groups): array
{
    $badges = [];
    foreach (GIVING_MANUAL_FREQUENCIES as $frequency) {
        foreach ($groups[$frequency] as $key=>$_) $badges[$key] ??= $frequency;
    }
    return $badges;
}

/** Classify only the displayed connections, using current schedules and their own posted gifts. */
function givingConnectionBadges(AudienceStore $store, array $ids, DateTimeImmutable $today): array
{
    $ids = audienceIds($ids);
    if (!$ids) return [];
    $params = [$store->audienceId, ...$ids];
    $where = 'c.audience_id=? AND c.deleted_at IS NULL AND c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
    $schedules = $store->all("SELECT DISTINCT s.contact_id,s.status FROM marketing_giving_schedules s
        JOIN marketing_contacts c ON c.id=s.contact_id AND c.audience_id=s.audience_id
        WHERE $where AND s.published=1 AND s.fresh=1 AND s.status='active'", $params);
    $source = "FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE $where";
    $groups = givingManualRecurringDonors($store,$today,$source,$params,'NULL','0',$schedules);
    return array_fill_keys(array_column($schedules,'contact_id'),'recurring') + givingManualBadgeFrequencies($groups);
}

/** Supplement the ledger only from the last completed Subsplash snapshot. */
function givingDashboardSource(AudienceStore $store, bool $includeUnmatched, bool $details): array
{
    $linked = 'FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
        WHERE c.audience_id=? AND c.deleted_at IS NULL';
    $params = [$store->audienceId];
    $columns = $details ? ',d.gross_cents,d.fee_cents,d.frequency,d.designations' : '';
    $methods = $details && audienceGivingPaymentMethodsInstalled($store->db);
    if ($methods) $columns .= ',d.payment_method';
    $state = ($includeUnmatched || $methods) && subsplashInstalled($store->db) ? $store->one(
        'SELECT stats_json FROM marketing_subsplash_state WHERE audience_id=? AND managed=1',$params) : null;
    $stats = audienceJson($state['stats_json'] ?? '{}');
    $run = $stats['checkpoint']['run'] ?? null;
    if (!$run) return [$linked,$params,'NULL',$columns,'0','NULL',[]];

    // A pending ACH payment has no ledger amount. Use the exact cents only here.
    // Both views count matched payments, grouping them with the same contact's
    // posted gifts. The profile's run_key may already refer to the next download.
    $eligible = $methods ? audiencePendingAchCondition('d') : '0';
    $amount = $methods ? 'COALESCE(d.amount,(d.gross_cents-d.fee_cents)*0.01)' : 'd.amount';
    $params = [$store->audienceId,$store->audienceId,$store->audienceId,$run];
    if ($includeUnmatched) {
        $statuses = implode(',', array_fill(0, count(AUDIENCE_PROCESSED_DONATION_STATUSES), '?'));
        $eligible .= " OR (d.source_status IN ($statuses) AND d.amount>0)";
        array_push($params,...AUDIENCE_PROCESSED_DONATION_STATUSES);
    } else $eligible .= ' AND matched.id IS NOT NULL';
    // Use the stable profile key to read reasons from this published checkpoint.
    // Only pending ACH can use the profile directly for attribution. A posted ID always wins.
    $source = "FROM (
        SELECT d.id,d.contact_id,NULL AS profile_id,NULL AS profile_key,d.donated_at,d.amount,0 AS pending_ach $columns $linked
        UNION ALL
        SELECT NULL,matched.id,IF(matched.id IS NULL,d.profile_id,NULL),p.id,d.donated_at,$amount,d.source_status='pending' $columns
        FROM marketing_subsplash_gifts d
        LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=d.audience_id AND p.remote_id=d.profile_id
        LEFT JOIN marketing_contacts matched ON d.source_status='pending' AND matched.id=p.contact_id
            AND matched.audience_id=d.audience_id AND matched.deleted_at IS NULL
        LEFT JOIN (SELECT DISTINCT d.subsplash_id $linked AND d.subsplash_id IS NOT NULL) posted
            ON posted.subsplash_id=d.remote_id
        WHERE d.audience_id=? AND d.run_key=? AND ($eligible)
            AND d.reason='' AND d.donated_at IS NOT NULL AND posted.subsplash_id IS NULL
    ) d LEFT JOIN marketing_contacts c ON c.id=d.contact_id WHERE 1=1";
    return [$source,$params,'d.profile_id',$columns,'d.pending_ach','d.profile_key',$stats['unmatched_profiles'] ?? []];
}

/** The same half-open UTC interval applies to gifts, the email list and individual letters. */
function givingPeriodBounds(array $w): array
{
    return [audienceGivingRuleInstant($w['start']),
        audienceGivingRuleInstant(min($w['end']->modify('+1 day'), $w['now']->modify('+1 second')))];
}

/** Keep the gift list, donor breakdowns and unmatched review consistent. */
function givingUnmatchedLabel(string $issue): string
{
    return match ($issue) {
        'gdpr' => SUBSPLASH_PROFILE_ISSUES['gdpr'],
        'merged' => 'Merged Subsplash Profile',
        'restricted' => 'Restricted Subsplash Profile',
        'deleted' => 'Deleted MessageMonkey Connection',
        'erased' => 'Permanently Deleted Email',
        'conflict' => 'Shared Email Address',
        'incomplete' => 'Connection Unavailable',
        'missing' => 'No Donor Profile',
        default => 'Unconfirmed Donor',
    };
}

function givingDonorName(array $row, array $issues): string
{
    if ($row['id'] === null) {
        if ($row['unmatched_profile'] === null) return 'Anonymous';
        $key = $row['profile_key'];
        return givingUnmatchedLabel($key === null ? 'missing' : ($issues[$key] ?? 'unknown'));
    }
    return trim($row['first_name'].' '.$row['last_name']) ?: ($row['email'] ?? 'Subsplash Donor #'.$row['id']);
}

/** Limit the selected calendar day or month to the dates actually plotted. */
function givingTrendWindow(array $w, string $bin): array
{
    $monthly = $w['days'] > 120;
    $first = audienceGivingRuleDay($monthly ? $bin.'-01' : $bin, ['timezone'=>$w['today']->getTimezone()->getName()]);
    $last = $monthly ? $first->modify('last day of this month') : $first;
    $w['start'] = max($first, $w['start']);
    $w['end'] = min($last, $w['end']);
    if ($w['start'] > $w['end']) throw new InvalidArgumentException('Choose a date in the selected giving period.');
    return $w;
}

function givingTrendBounds(array $w, string $bin): array
{
    return givingPeriodBounds(givingTrendWindow($w,$bin));
}

function givingTrendGifts(AudienceStore $store, array $w, string $bin, string $basis): array
{
    if (!in_array($basis, ['net','gross'], true)) throw new InvalidArgumentException('Choose Net or Gross.');
    $giftWindow = givingTrendWindow($w, $bin);
    [$start,$end] = givingPeriodBounds($giftWindow);
    $details = audienceGivingAnalyticsInstalled($store->db);
    [$source,$params,$profile,$columns,$pending,$profileKey,$issues] = givingDashboardSource($store, $w['scope']==='subsplash', $details);
    $grossOnly = $basis === 'gross' ? ($details ? ' AND d.gross_cents IS NOT NULL AND d.fee_cents IS NOT NULL' : ' AND FALSE') : '';
    // Older snapshots skipped donors without an address. Never infer this from an unmatched gift alone.
    $legacyMissing = $w['scope']==='subsplash' && $profile!=='NULL';
    $missing = $legacyMissing ? "EXISTS (SELECT 1 FROM marketing_subsplash_profiles sp
        WHERE sp.audience_id=? AND sp.remote_id=$profile AND sp.contact_id IS NULL
            AND sp.reason='The donor has no valid primary email in Subsplash.')" : '0';
    $rowParams = $legacyMissing ? [$store->audienceId,...$params] : $params;
    $rows = $store->all("SELECT c.id,c.first_name,c.last_name,c.email,c.email_status,$profile AS unmatched_profile,$profileKey AS profile_key,d.id AS donation_id,
        IF(c.id IS NULL,$missing,c.email IS NULL) no_email,
        d.donated_at,CAST(d.amount*100 AS UNSIGNED) cents,$pending AS pending_ach $columns
        $source AND d.donated_at>=? AND d.donated_at<? $grossOnly
        ORDER BY d.donated_at DESC,c.last_name,c.first_name,c.id,d.id DESC,cents DESC", [...$rowParams,$start,$end]);

    $thanked = [];
    if ($rows && $store->inboxAvailable()) {
        [$status,$args] = audienceGiftThanksSql($start, $store->audienceId, $w['now']);
        $thanked = array_column($store->all("SELECT id,own_sent_at,peer_sent_at,peer_id FROM ($status) gifts
            WHERE thanked=1 AND donated_at<?", [...$args,$end]), null, 'id');
    }

    // Lifetime is posted net giving across the full history, even on the gross chart.
    // Fetch it once per identity, never combining gifts that lack a donor profile.
    $conditions = $lifetime = [];
    foreach (['id'=>'c.id','unmatched_profile'=>$profile] as $key=>$field) {
        $ids = array_unique(array_filter(array_column($rows,$key),static fn($id)=>$id!==null));
        if (!$ids) continue;
        $conditions[] = $field.' IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        array_push($params,...$ids);
    }
    $manual = [];
    if ($conditions) {
        $where = implode(' OR ', $conditions);
        $totals = $store->all("SELECT c.id,$profile AS unmatched_profile,SUM(d.amount)*100 cents
            $source AND NOT ($pending) AND ($where) GROUP BY c.id,unmatched_profile", $params);
        foreach ($totals as $row) $lifetime[givingDonorKey($row)] = (int)$row['cents'];
        if ($details) {
            $groups = givingManualRecurringDonors($store,$w['today'],"$source AND ($where)",$params,$profile,$pending);
            $manual = givingManualBadgeFrequencies($groups);
        }
    }

    $zone = $w['today']->getTimezone();
    $utc = new DateTimeZone('UTC');
    $net = $gross = $known = 0;
    $gifts = [];
    // Segment Unthanked always excludes both statuses, independent of the dashboard switches.
    $hiddenFollowUp = givingHiddenFollowUpStatuses(['hideNoEmail'=>true, 'hideCleaned'=>true]);
    $followUpDonors = [];
    foreach ($rows as $row) {
        $net += (int)$row['cents'];
        $amount = isset($row['gross_cents'],$row['fee_cents']) ? (int)$row['gross_cents'] : null;
        if ($amount !== null) { ++$known; $gross += $amount; }
        $donor = givingDonorKey($row);
        $recurring = ($row['frequency'] ?? null)==='recurring';
        $manualFrequency = !$recurring && $donor!==null ? ($manual[$donor] ?? null) : null;
        $match = $row['donation_id'] === null ? null : ($thanked[$row['donation_id']] ?? null);
        $wasThanked = $match !== null;
        $explanation = [];
        if ($match) {
            // The matching query compares UTC timestamps at full precision. Prefer the
            // gift owner's correspondence when both profiles have the same latest send.
            $linked = $match['peer_sent_at'] > $match['own_sent_at'];
            $sent = new DateTimeImmutable($linked ? $match['peer_sent_at'] : $match['own_sent_at'], $utc);
            $giftTime = new DateTimeImmutable($row['donated_at'], $utc);
            $format = $giftTime->getTimestamp() === $sent->getTimestamp() ? 'M j, Y, g:i:s.u A T' : 'M j, Y, g:i:s A T';
            $explanation['thank_you'] = [
                'gift' => $giftTime->setTimezone($zone)->format($format),
                'sent' => $sent->setTimezone($zone)->format($format),
                'linked' => $linked,
                'recipient_id' => (int) ($linked ? $match['peer_id'] : $row['id']),
            ];
        }
        if ($row['donation_id']!==null && $row['id']!==null && !$wasThanked && !in_array($row['email_status'], $hiddenFollowUp, true)) {
            $followUpDonors[$row['id']] = true;
        }
        $gifts[] = [
            'contact_id'=>$row['id']===null ? null : (int)$row['id'],
            'donation_id'=>$row['donation_id']===null ? null : (int)$row['donation_id'],
            'recurring'=>$recurring,
            'manually_recurring'=>$manualFrequency!==null, 'manual_frequency'=>$manualFrequency,
            'thanked'=>$wasThanked, ...$explanation,
            'no_email'=>(bool)$row['no_email'],
            'cleaned'=>$row['email_status']==='cleaned',
            'unmatched'=>$row['id']===null && $row['unmatched_profile']!==null,
            'name'=>givingDonorName($row,$issues),
            'timestamp'=>(new DateTimeImmutable($row['donated_at'],$utc))->setTimezone($zone)->format('M j, Y, g:i:s A T'),
            'method'=>$row['pending_ach'] ? 'ACH (pending)' : (GIVING_PAYMENT_METHODS[$row['payment_method'] ?? 'unknown'] ?? 'Unknown'),
            'net'=>givingUsd((int)$row['cents']), 'gross'=>givingUsd($amount),
            'lifetime'=>givingUsd($donor===null ? null : ($lifetime[$donor] ?? 0)),
        ];
    }
    $unthankedUrl = $followUpDonors ? givingConnectionsUrl(givingFollowUpRules($giftWindow, $basis, $hiddenFollowUp)) : null;
    return ['gifts'=>$gifts,'net'=>givingUsd($net),'gross'=>givingUsd($known ? $gross : null),'known'=>$known,
        'unthanked_url'=>$unthankedUrl,'unthanked_count'=>count($followUpDonors)];
}

/** Align prior calendar days to the chart, keeping each gift in exactly one bucket. */
function givingComparisonDays(array $w, string $step): array
{
    $map = $ranges = [];
    $aligned = $w['start'];
    for ($prior=$w['from']; $prior<=$w['to']; $prior=$prior->modify('+1 day')) {
        if ($w['compare']==='year') {
            $aligned = $prior->modify('+1 year');
            if ($prior->format('m-d')==='02-29') $aligned = $aligned->modify('-1 day');
        }
        $bin = max($w['start'],min($w['end'],$aligned))->format($step);
        $date = $prior->format('Y-m-d');
        $map[$date] = $bin;
        $ranges[$bin]['from'] ??= $date;
        $ranges[$bin]['to'] = $date;
        $aligned = $aligned->modify('+1 day');
    }
    return [$map,$ranges];
}

function givingDashboard(AudienceStore $store, array $w, ?array $thankYouList = null): array
{
    $includeUnmatched = $w['scope']==='subsplash';
    $details = audienceGivingAnalyticsInstalled($store->db);
    [$source,$params,$profile,$columns,$pending,$profileKey,$issues] = givingDashboardSource($store,$includeUnmatched,$details);
    $funds = $details ? givingFundNames($store) : [];
    $schedules = $details ? givingSchedules($store,includeUnmatched:$includeUnmatched,now:$w['now']) : ['available'=>false,'rows'=>[]];
    $zone = $w['today']->getTimezone();
    [$start,$end] = givingPeriodBounds($w);
    [$from,$to,$month,$year,$now] = array_map('audienceGivingRuleInstant',[
        $w['from'],$w['to']->modify('+1 day'),
        $w['today']->modify('first day of this month'),$w['today']->modify('first day of January this year'),$w['now']->modify('+1 second')]);
    $manualRecurring = null;
    if ($details) {
        $manual = givingManualRecurringDonors($store,$w['today'],$source,$params,$profile,$pending,$schedules['rows']);
        $manualRecurring = array_map(static fn(array $donors) => [
            'count'=>count($donors), 'forecast'=>array_sum($donors), 'unknown'=>count(array_keys($donors,null,true)),
        ], $manual);
    }
    $thankYouEmails = $store->sentDonorEmails($start, $end, $thankYouList);
    // Sent email volume belongs to the selected dates. Donor coverage instead
    // requires every posted gift in the applicable window to have a match today.
    $fullyThanked = $priorThanked = [];
    if ($store->inboxAvailable()) {
        [$status,$args] = audienceGiftThanksSql($from, $store->audienceId, $w['now']);
        $coverage = $store->all("SELECT contact_id,
            MIN(IF(donated_at>=?,thanked,NULL)) AS current_thanked,
            MIN(IF(donated_at<?,thanked,NULL)) AS prior_thanked
            FROM ($status) gifts WHERE donated_at<? GROUP BY contact_id", [$start,$to,...$args,$end]);
        foreach ($coverage as $row) {
            if ($row['current_thanked']) $fullyThanked[$row['contact_id']] = true;
            if ($row['prior_thanked']) $priorThanked[$row['contact_id']] = true;
        }
    }
    $lastSync = subsplashInstalled($store->db) ? ($store->one(
        'SELECT last_success_at FROM marketing_subsplash_state WHERE audience_id=?',[$store->audienceId])['last_success_at'] ?? null) : null;
    // Match the current calendar day, capped at the last day of a shorter month.
    $previousMonth = $w['today']->modify('first day of previous month');
    $monthDays = min((int)$w['today']->format('j'), (int)$previousMonth->format('t'));
    $previousYear = $w['today']->modify('first day of January last year');
    $previousYearEnd = $w['today']->modify('-1 year');
    if ($w['today']->format('m-d')!=='02-29') $previousYearEnd = $previousYearEnd->modify('+1 day');
    $summary = $store->one("SELECT COALESCE(SUM(IF(d.donated_at>=?,d.amount,0)),0)*100 mtd,
        COALESCE(SUM(IF(d.donated_at>=?,d.amount,0)),0)*100 ytd,
        COALESCE(SUM(IF($pending AND d.donated_at>=?,d.amount,0)),0)*100 pending_mtd,
        COALESCE(SUM(IF($pending AND d.donated_at>=?,d.amount,0)),0)*100 pending_ytd,
        COALESCE(SUM(IF(d.donated_at>=? AND d.donated_at<?,d.amount,0)),0)*100 previous_mtd,
        COALESCE(SUM(IF(d.donated_at<?,d.amount,0)),0)*100 previous_ytd
        $source AND d.donated_at>=? AND d.donated_at<?",[$month,$year,$month,$year,
            audienceGivingRuleInstant($previousMonth),audienceGivingRuleInstant($previousMonth->modify("+$monthDays days")),
            audienceGivingRuleInstant($previousYearEnd),...$params,audienceGivingRuleInstant($previousYear),$now]);
    $fields = array_column(array_filter($store->fields(),static fn($f)=>$f['field_type']==='address'),'id');
    $donors = [];
    $cohorts = array_fill_keys(['all','first','returning','retained','reactivated','other','lapsed','needs_thanks'],[]);
    $net = $count = $previous = $priorCount = $priorDonors = $gross = $fees = $known = 0;
    $unmatchedCount = $unmatchedNet = $anonymousCount = $pendingCount = $pendingNet = 0;
    $unmatchedPendingDonors = 0;
    $groups = ['Donor History'=>[],'Gift Type'=>[],'Funds and Sub-Funds'=>[],'Donor Region'=>[],
        'Day of Week'=>array_fill_keys(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],0),
        'Hour of Day'=>array_fill_keys(array_map(static fn($n)=>sprintf('%02d:00',$n),range(0,23)),0),
        'Net Gift Size'=>array_fill_keys(['Under $25','$25–49','$50–99','$100–249','$250–499','$500–999','$1,000+'],0)];
    $timeline = $paymentMethods = $grossPaymentMethods = [];
    $step = $w['days']>120 ? 'Y-m' : 'Y-m-d';
    for ($day=$w['start'];$day<=$w['end'];$day=$day->modify('+1 day')) $timeline[$day->format($step)] = [0,0];
    $grossTimeline = $timeline;
    [$comparisonDays,$comparisonRanges] = givingComparisonDays($w,$step);
    $empty = array_fill_keys(array_keys($comparisonRanges),0);
    $comparison = ['ranges'=>$comparisonRanges,'net'=>$empty,'gross'=>$empty,'known'=>0,'fees'=>0];
    $baseDonors = $previousRetained = 0;
    $baseWindow = givingWindow(['range'=>'custom','start'=>$w['from']->format('Y-m-d'),
        'end'=>$w['to']->format('Y-m-d'),'compare'=>$w['compare']],$w['now']);
    $baseStart = audienceGivingRuleInstant($baseWindow['from']);
    $baseEnd = audienceGivingRuleInstant($baseWindow['to']->modify('+1 day'));
    $increase = static function (array &$map,string $label,int $value=1): void { $map[$label] = ($map[$label] ?? 0)+$value; };
    $hiddenFollowUp = givingHiddenFollowUpStatuses($w);
    // First-ever gift uses all history. Retention uses only the two selected windows.
    $result = $store->db->execute_query("SELECT c.id,c.first_name,c.last_name,c.email,c.email_status,c.custom_json,c.is_archived,$profile AS unmatched_profile,MAX($profileKey) AS profile_key,
        MIN(d.donated_at) first_at, SUM(d.donated_at>=?) gifts, SUM(IF(d.donated_at>=?,d.amount,0))*100 net,
        MAX(d.donated_at>=? AND d.id IS NOT NULL) has_posted,
        MAX(d.donated_at>=? AND d.donated_at<?) gave_before_prior,
        SUM(d.donated_at>=? AND d.donated_at<?) prior_count, SUM(IF(d.donated_at>=? AND d.donated_at<?,d.amount,0))*100 prior_net
        $source AND d.donated_at<? GROUP BY c.id,unmatched_profile HAVING gifts>0 OR prior_count>0 OR gave_before_prior>0 ORDER BY net DESC,c.id,unmatched_profile",
        [$start,$start,$start,$baseStart,$baseEnd,$from,$to,$from,$to,...$params,$end]);
    foreach ($result as $row) {
        $id = (int)$row['id']; $current = (int)$row['gifts']; $prior = (int)$row['prior_count'];
        $net += (int)$row['net']; $count += $current;
        $previous += (int)$row['prior_net']; $priorCount += $prior;
        if ($row['id'] === null) {
            $unmatchedCount += $current;
            $unmatchedNet += (int)$row['net'];
            // No profile means no reliable donor identity, even when there are multiple gifts.
            if ($row['unmatched_profile'] === null) {
                $anonymousCount += $current;
                continue;
            }
            $id = 'profile:'.$row['unmatched_profile'];
        }
        if ($row['gave_before_prior']) {
            ++$baseDonors;
            if ($prior) ++$previousRetained;
        }
        if (!$current && !$prior) continue;
        if ($prior) ++$priorDonors;
        if ($current) {
            $cohorts['all'][] = $id;
            $kind = $row['first_at'] >= $start ? 'first' : 'returning';
            $cohorts[$kind][] = $id;
            $increase($groups['Donor History'],$kind==='first'?'First-time':'Returning');
            if ($prior) $cohorts['retained'][] = $id;
            elseif ($row['first_at'] < $from) $cohorts['reactivated'][] = $id;
            elseif ($kind==='returning') $cohorts['other'][] = $id;
            // The status filters change follow-up only. Keep every donor in the period totals.
            if (!isset($fullyThanked[$id]) && !in_array($row['email_status'],$hiddenFollowUp,true)) {
                if ($row['has_posted']) $cohorts['needs_thanks'][] = $id;
                else ++$unmatchedPendingDonors;
            }
            $custom = audienceJson($row['custom_json'] ?? '{}');
            $region = '';
            foreach ($fields as $field) {
                $parts = audienceAddressParts($custom[$field] ?? '');
                $country = trim($parts['country']);
                $region = normalizeAddressRegion($country ?: 'US',$parts['region']) ?? trim($parts['region']);
                if ($region==='') $region = $country;
                if ($region !== '') break;
            }
            $increase($groups['Donor Region'],$region ?: 'Unknown');
        } else $cohorts['lapsed'][] = $id;
        $donors[$id] = ['name'=>givingDonorName($row,$issues),
            'archived'=>$row['is_archived'],'gifts'=>$current,'net'=>(int)$row['net'],'prior'=>(int)$row['prior_net']];
    }
    $result->free();
    // Compare distinct donor IDs. Only linked profiles can match a thank-you recipient.
    $share = static fn(int $part, int $total): ?float => $total ? round(100*$part/$total,1) : null;
    $donorCount = count($cohorts['all']);
    $donorShares = [];
    foreach ($cohorts as $key=>$ids) {
        if ($key!=='needs_thanks') {
            $thanked = count(array_intersect_key(array_flip($ids), $key==='lapsed' ? $priorThanked : $fullyThanked));
            if ($key==='all') $thankYouEmails['uniqueDonors'] = $thanked;
            $thankYouEmails['percentages'][$key] = $share($thanked, count($ids));
        }
        if ($key!=='all') $donorShares[$key] = $share(count($ids), $key==='lapsed' ? $priorDonors : $donorCount);
    }
    $donorShares['unmatched_pending'] = $share($unmatchedPendingDonors, $donorCount);
    unset($thankYouEmails['byRecipient']);
    $recurringContacts = [];
    $gifts = $store->db->execute_query("SELECT d.contact_id,d.donated_at,CAST(d.amount*100 AS UNSIGNED) cents,$pending AS pending_ach $columns
        $source AND ((d.donated_at>=? AND d.donated_at<?) OR (d.donated_at>=? AND d.donated_at<?))",
        [...$params,$start,$end,$from,$to]);
    foreach ($gifts as $gift) {
        $at = (new DateTimeImmutable($gift['donated_at'],new DateTimeZone('UTC')))->setTimezone($zone);
        $cents = (int)$gift['cents'];
        if ($at < $w['start']) {
            $bin = $comparisonDays[$at->format('Y-m-d')];
            $comparison['net'][$bin] += $cents;
            if (isset($gift['gross_cents'],$gift['fee_cents'])) {
                ++$comparison['known'];
                $comparison['gross'][$bin] += (int)$gift['gross_cents'];
                $comparison['fees'] += (int)$gift['fee_cents'];
            }
            continue;
        }
        if ($gift['pending_ach']) { ++$pendingCount; $pendingNet += $cents; }
        // Count only linked, posted payments, regardless of the schedule's current status.
        elseif ($gift['contact_id'] !== null && ($gift['frequency'] ?? null) === 'recurring') {
            $recurringContacts[$gift['contact_id']] = true;
        }
        $key = $at->format($step);
        ++$timeline[$key][0]; $timeline[$key][1]+=$cents;
        $method = $gift['payment_method'] ?? 'unknown';
        $increase($paymentMethods,$method,$cents);
        ++$groups['Day of Week'][$at->format('D')];
        ++$groups['Hour of Day'][$at->format('H:00')];
        $bucket = match(true) {
            $cents<2500=>'Under $25',$cents<5000=>'$25–49',$cents<10000=>'$50–99',$cents<25000=>'$100–249',
            $cents<50000=>'$250–499',$cents<100000=>'$500–999',default=>'$1,000+',
        };
        ++$groups['Net Gift Size'][$bucket];
        $increase($groups['Gift Type'],match($gift['frequency']??null){'recurring'=>'Recurring','one_time'=>'One-time',default=>'Unspecified'},$cents);
        if (!isset($gift['gross_cents'],$gift['fee_cents'])) continue;
        ++$known; $gross+=(int)$gift['gross_cents']; $fees+=(int)$gift['fee_cents'];
        ++$grossTimeline[$key][0]; $grossTimeline[$key][1]+=(int)$gift['gross_cents'];
        $increase($grossPaymentMethods,$method,(int)$gift['gross_cents']);
        $parts = isset($gift['designations']) ? audienceJson($gift['designations']) : [];
        if (!$parts) $increase($groups['Funds and Sub-Funds'],'Unallocated',(int)$gift['gross_cents']);
        foreach ($parts as $fund=>$amount) $increase($groups['Funds and Sub-Funds'],$funds[$fund] ?? 'Unknown fund',$amount);
    }
    arsort($paymentMethods); arsort($grossPaymentMethods);
    arsort($groups['Donor Region']); arsort($groups['Funds and Sub-Funds']);
    $priorRetention = $baseDonors ? round(100*$previousRetained/$baseDonors,1) : null;
    $retention = $priorDonors ? round(count($cohorts['retained'])*100/$priorDonors,1) : null;
    $recurringDonors = $details ? count($recurringContacts) : null;
    return compact('priorRetention','comparison','lastSync','summary','net','count','previous','priorCount','priorDonors','retention','cohorts','donors','timeline','grossTimeline','recurringDonors',
        'paymentMethods','grossPaymentMethods','groups','gross','fees','known','funds','schedules','manualRecurring','unmatchedCount','unmatchedNet','anonymousCount',
        'pendingCount','pendingNet','thankYouEmails','donorShares');
}
