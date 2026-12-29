<?php
if (isset($donorLinks)) {
    require __DIR__.'/giving-donor-links.php';
    return;
}
if (isset($unmatchedReview)) {
    require __DIR__.'/giving-unmatched.php';
    return;
}
require_once dirname(__DIR__,2).'/audience_ai_giving.php';
require_once dirname(__DIR__,2).'/audience_rendering_helpers.php';
$w = $givingWindow;
$g = $givingData;
$schedules = $g['schedules'];
$schedulesOpen = isset($_GET['schedule_page']);
$projected = $schedules['available'] && (!$schedules['active'] || $schedules['unknown']+$schedules['excludedDates']<$schedules['active']);
$scheduledAnnual = $projected ? $schedules['forecast'] : null;
$monthlyProjection = static fn(?int $annual) => $annual === null ? null : intdiv($annual + 6, 12);
[$manualStart,$manualEnd] = audienceManualRecurringWindow($w['today']);
$fmtDay = static fn($date)=>$date->format('M j, Y');
$paymentDates = $w['days'] === 1 ? $fmtDay($w['start'])
    : $w['start']->format($w['start']->format('Y') === $w['end']->format('Y') ? 'M j' : 'M j, Y').' – '.$fmtDay($w['end']);
$includedSchedules = $schedules['available'] ? $schedules['active'] - $schedules['unknown'] - $schedules['excludedDates'] : 0;
$givingParams = givingDashboardParams($w);
$givingCharts = ['trend_basis'=>'Giving Over Selected Time','payment_basis'=>'Gifts by Payment Method'];
$chartBasis = ($_GET['trend_basis'] ?? $_GET['payment_basis'] ?? '')==='gross' ? 'gross' : 'net';
if ($chartBasis==='gross') $givingParams['trend_basis'] = $givingParams['payment_basis'] = 'gross';
$analyticsAiQuery = ['view'=>'assistant','mode'=>'analytics','dataset'=>'giving']
    + array_intersect_key($givingParams,array_flip(['start','end','compare','scope']));
$hideUnmatched = $w['scope']==='audience';
$rangeNames = ['today'=>'Today'] + GIVING_ROLLING_PERIODS + ['mtd'=>'Month to Date','ytd'=>'Year to Date','custom'=>'Custom Dates'];
$cohortNames = ['all'=>'All Donors','first'=>'New Donors','returning'=>'Returning Donors','retained'=>'Retained Donors',
    'reactivated'=>'Reactivated Donors','other'=>'Other Returning Donors','lapsed'=>'Lapsed Donors',
    'needs_thanks'=>'Needing Thank-You','thank_you'=>'Thank You Emails'];
$selected = is_string($_GET['cohort'] ?? null) && isset($cohortNames[$_GET['cohort']]) ? $_GET['cohort'] : 'all';
$donorsOpen = isset($_GET['cohort']) || isset($_GET['giving_page']);
if ($donorsOpen) $givingParams['cohort'] = $selected;
$partial = $g['known'] > 0 && $g['known'] < $g['count'] ? ' (Partial)' : '';
$coverage = number_format($g['known']).' of '.number_format($g['count']).' '.($g['count']===1?'gift':'gifts').' with fee details';
$feeShare = $g['known'] && $g['gross'] > 0 ? number_format(100 * $g['fees'] / $g['gross'], 1).'% of gross' : null;
$netNote = static fn(int $pending) => $pending ? 'Net giving · '.givingUsd($pending).' pending ACH' : 'Net giving';
$cohortRules = givingCohortRules($w);
$donorListUrl = static fn(string $key) => $url(['cohort'=>$key]+$givingParams).'#giving-donor-list';
$connectionsUrl = givingConnectionsUrl(...);
$donorSegmentUrl = static fn(array $rule) => $connectionsUrl([$rule]);
$giftSegmentUrl = static fn(string $method, string $basis, ?DateTimeImmutable $start=null) => $donorSegmentUrl(
    givingPaymentRule($method,$basis,$start ?? $w['start'],$start ? $w['today'] : $w['end']));
$comparison = $g['comparison'] ?? null;
$fullCoverage = $comparison && $g['known']===$g['count'] && $comparison['known']===$g['priorCount'];
$average = static fn(int $net,int $gifts)=>$gifts ? (int)round($net/$gifts) : null;
$delta = static function($value,$prior,string $unit='usd'): ?array {
    if ($value===null || $prior===null) return null;
    $diff = $value-$prior;
    if ($diff==0) return ['flat','No change'];
    $label = match ($unit) {
        'count'=>number_format(abs($diff)).($diff>0?' more':' fewer'),
        'points'=>number_format(abs($diff),1).' pp',
        default=>givingUsd(abs($diff)),
    };
    if ($unit!=='points' && $prior>0) $label.=' · '.number_format(100*abs($diff)/$prior,1).'%';
    return $diff>0 ? ['up','↑ '.$label] : ['down','↓ '.$label];
};
$datesText = $paymentDates.' compared with '.$fmtDay($w['from']).' – '.$fmtDay($w['to']);
$givingInfoButton = static function(string $title, string $description, ?string $dates=null) use ($h,$datesText): void { ?>
    <button type="button" class="marketing-info giving-info" aria-haspopup="dialog" aria-controls="giving-card-info"
        aria-label="About <?= $h($title) ?>" data-giving-title="<?= $h($title) ?>"
        data-giving-info="<?= $h($description) ?>" data-dates="<?= $h($dates??$datesText) ?>">
        <?php audienceNavIcon('info'); ?>
    </button>
<?php };
$today = $fmtDay($w['today']);
$cards = [
    ['Gross Giving'.$partial,givingUsd($g['known'] ? $g['gross'] : null),$coverage,
        'info'=>'The total before processing fees. Only gifts with both a gross amount and fee details count. A partial total leaves out gifts with missing details. A comparison appears when both periods have complete coverage.',
        'href'=>$g['known'] ? $giftSegmentUrl('any','gross') : null,
        'delta'=>$fullCoverage && $g['known'] ? $delta($g['gross'],array_sum($comparison['gross'])) : null],
    ['Net Giving',givingUsd($g['net']),givingUsd($g['previous']).' prior',
        'info'=>'The total after processing fees. This includes posted gifts and eligible pending ACH transfers, which can change before they clear. The change uses the comparison period’s net total as its baseline.',
        'href'=>$giftSegmentUrl('any','net'),'delta'=>$delta($g['net'],$g['previous'])],
    ['Processing Fees'.$partial,givingUsd($g['known'] ? $g['fees'] : null),$coverage,'share'=>$feeShare,
        'info'=>'The fees recorded for gifts with complete fee details. The percentage of gross divides those fees by the gross amount of those same gifts. The arrow shows how the dollar total changed between periods.',
        'delta'=>$fullCoverage && $g['known'] ? $delta($g['fees'],$comparison['fees']) : null],
    ['Donor Retention',$g['retention']===null?'—':$g['retention'].'%',count($g['cohorts']['retained']).' of '.$g['priorDonors'].' prior donors',
        'info'=>'The percentage of comparison-period donors who gave again in the selected period. Each donor counts once. The change in percentage points (pp) compares this retention rate with the previous rate.',
        'href'=>$connectionsUrl($cohortRules['retained']),'delta'=>$delta($g['retention'],$g['priorRetention']??null,'points')],
    ['Gifts',number_format($g['count']),number_format($g['priorCount']).' prior',
        'info'=>'The number of gifts, including eligible pending ACH transfers. A donor who gives three times adds three gifts. The linked list shows each matching connection once, so it may be shorter.',
        'href'=>$giftSegmentUrl('any','net'),'delta'=>$delta($g['count'],$g['priorCount'],'count')],
    ['Average Gift',givingUsd($average($g['net'],$g['count'])),'Net per donation',
        'info'=>'Net giving divided by the number of donations. Each gift counts separately, even if one donor gave several times. An empty period has no average.',
        'delta'=>$delta($average($g['net'],$g['count']),$average($g['previous'],$g['priorCount']))],
    ['Month to Date',givingUsd((int)$g['summary']['mtd']),$netNote((int)($g['summary']['pending_mtd'] ?? 0)).' · vs. last month',
        'info'=>'Net giving from the first of this month through today, including pending ACH. The comparison ends on the same day last month or its last day if shorter. Changing the report dates does not change this card.',
        'dates'=>$fmtDay($w['today']->modify('first day of this month')).' – '.$today,
        'href'=>$giftSegmentUrl('any','net',$w['today']->modify('first day of this month')),
        'delta'=>$delta((int)$g['summary']['mtd'],$g['summary']['previous_mtd']??null)],
    ['Year to Date',givingUsd((int)$g['summary']['ytd']),$netNote((int)($g['summary']['pending_ytd'] ?? 0)).' · vs. last year',
        'info'=>'Net giving from January 1 through today, including pending ACH. The change compares the same stretch of last year. This card always follows the current calendar year.',
        'dates'=>$fmtDay($w['today']->modify('first day of January this year')).' – '.$today,
        'href'=>$giftSegmentUrl('any','net',$w['today']->modify('first day of January this year')),
        'delta'=>$delta((int)$g['summary']['ytd'],$g['summary']['previous_ytd']??null)],
];
?>
<div class="analytics-report-layout">
<aside class="analytics-report-prompts" aria-label="Ask Analytics AI">
    <div class="analytics-ai-tools"><?php include __DIR__.'/analytics-ai-questions.php'; ?></div>
</aside>
<div class="analytics-workspace giving-dashboard">
<section class="analytics-card">
    <form method="get" action="audience.php" id="giving-filters" class="analytics-filters" data-giving-filters>
        <?php audienceInputs(['view'=>'analytics','section'=>'giving']); ?>
        <?php if ($donorsOpen) audienceInputs(['cohort'=>$selected]); ?>
        <label>Period<select name="range"><?php foreach ($rangeNames as $key=>$name): ?><option value="<?= $key ?>"<?= $w['range']===(string)$key?' selected':'' ?>><?= $name ?></option><?php endforeach; ?></select></label>
        <?php foreach (['start'=>'Custom Start','end'=>'Custom End'] as $field=>$caption): ?>
        <label><?= $caption ?><input type="date" name="<?= $field ?>" value="<?= $givingParams[$field] ?>" max="<?= $w['today']->format('Y-m-d') ?>"></label>
        <?php endforeach; ?>
        <label>Compare With<select name="compare"><option value="previous">Previous Period</option><option value="year"<?= $w['compare']==='year'?' selected':'' ?>>Same Dates Last Year</option></select></label>
        <button data-button="secondary" class="primary" type="submit" name="scope" value="<?= $w['scope'] ?>">Apply</button>
        <button class="giving-scope" role="switch" type="submit"
            name="scope" value="<?= $hideUnmatched?'subsplash':'audience' ?>" aria-checked="<?= $hideUnmatched?'true':'false' ?>"
            aria-description="Both views include linked gifts, including pending ACH payments. Turn off to include Subsplash gifts without a matching Connection.">
            Hide Non-Attributable Gifts
        </button>
    </form>
    <p class="audience-help giving-context">
        <span><?= $fmtDay($w['start']) ?> – <?= $fmtDay($w['end']) ?> compared with <?= $fmtDay($w['from']) ?> – <?= $fmtDay($w['to']) ?> · <?= $h($w['today']->getTimezone()->getName()) ?></span>
        <span class="giving-scope-note" role="status">
            <?php if (!$hideUnmatched): ?>
                <?php if ($g['unmatchedCount']): ?>
                Includes <strong><?= number_format($g['unmatchedCount']) ?> <?= $g['unmatchedCount']===1?'gift':'gifts' ?> · <?= givingUsd($g['unmatchedNet']) ?> net</strong> without a matching Connection.
                <?php else: ?>No unmatched Subsplash gifts in this period.<?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($g['pendingCount'])): ?>
                <?php if (!$hideUnmatched): ?><br><?php endif; ?>
                Includes <strong><?= number_format($g['pendingCount']) ?> pending ACH <?= $g['pendingCount']===1?'gift':'gifts' ?> totaling <?= givingUsd($g['pendingNet']) ?> net</strong>, subject to bank clearance.
            <?php endif; ?>
        </span>
    </p>
    <p class="audience-help" role="alert" data-giving-error hidden>Couldn’t update giving totals. Your previous results are still shown. Try again.</p>
    <?php require __DIR__.'/giving-goals.php'; ?>
</section>
<div class="giving-results" data-giving-scope="<?= $w['scope'] ?>" data-hide-no-email="<?= $w['hideNoEmail']?'1':'0' ?>"
    data-hide-cleaned="<?= $w['hideCleaned']?'1':'0' ?>">
<div class="giving-cards giving-summary"<?php if (empty($error)): ?> id="giving-summary"<?php endif; ?>>
    <?php foreach ($cards as $card): [$label,$value,$note]=$card; ?>
    <div class="giving-summary-item">
    <?php if (isset($card['href'])): ?>
    <a class="analytics-card giving-segment" href="<?= $h($card['href']) ?>" target="_blank" rel="noopener" aria-description="View matching connections in a new tab">
        <span aria-hidden="true">↗</span>
    <?php else: ?>
    <section class="analytics-card">
    <?php endif; ?>
        <h2><?= $label ?></h2>
        <div class="giving-card-total">
            <strong><?= $h($value) ?></strong>
            <?php if (isset($card['share'])): ?><span class="giving-fee-share"><?= $h($card['share']) ?></span><?php endif; ?>
        </div>
        <?php if (!empty($card['delta'])): [$direction,$change]=$card['delta']; ?>
        <span class="giving-delta mm-trend-<?= $direction ?>"><?= $h($change) ?></span>
        <?php endif; ?>
        <small><?= $h($note) ?></small>
    <?php if (isset($card['href'])): ?></a><?php else: ?></section><?php endif; ?>
        <?php $givingInfoButton($label,$card['info'],$card['dates']??null); ?>
    </div>
    <?php endforeach; ?>
</div>
<dialog id="giving-card-info" aria-labelledby="giving-info-title" aria-describedby="giving-info-description giving-info-dates">
    <form method="dialog" class="dialog-heading">
        <h2 id="giving-info-title"></h2>
        <button type="submit" aria-label="Close" autofocus>×</button>
    </form>
    <div class="giving-info-body">
        <div id="giving-info-description"></div>
        <p id="giving-info-dates"></p>
    </div>
</dialog>
<div class="giving-freshness">
    <span>Posted net <b><?= givingUsd($g['net']-($g['pendingNet']??0)) ?></b></span>
    <span>Pending ACH <b><?= givingUsd($g['pendingNet']??0) ?></b></span>
    <span>Last successful Subsplash sync · <?= !empty($g['lastSync']) ? $h(formatUserTimestamp($g['lastSync'])) : 'No successful sync recorded' ?></span>
</div>
<div class="giving-charts">
<?php foreach ($givingCharts as $field=>$title): $isTrend = $field==='trend_basis'; ?>
<section class="analytics-card <?= $isTrend?'giving-time':'giving-methods' ?>">
    <header>
        <h2><?= $title ?></h2>
        <?php if ($isTrend && $g['count'] && $comparison): ?>
        <button type="button" class="giving-comparison-switch" role="switch" aria-checked="true"
            aria-description="Show the comparison period on this chart only">Show Comparison</button>
        <?php endif; ?>
        <div class="giving-basis-toggle" role="radiogroup" aria-label="<?= $title ?> in USD">
            <?php foreach (['net'=>'Net','gross'=>'Gross'] as $basis=>$caption): ?>
            <label><input type="radio" form="giving-filters" name="<?= $field ?>" value="<?= $basis ?>"<?= $chartBasis===$basis?' checked':'' ?>><?= $caption ?></label>
            <?php endforeach; ?>
        </div>
    </header>
    <?php if (!$g['count']): ?>
    <p>No gifts in this period.<?= $isTrend?' Choose a longer period to see earlier donations.':'' ?></p>
    <?php else: ?>
    <?php foreach (['net','gross'] as $basis): ?>
    <div class="giving-chart-view" data-giving-basis="<?= $basis ?>">
        <?php if ($basis==='gross' && !$g['known']): ?>
        <p>Gross amounts are unavailable for these gifts.</p>
        <?php else: ?>
        <?php if ($isTrend): ?>
            <?php require __DIR__.'/giving-trend.php'; ?>
        <?php else: ?>
            <?php $methods = $basis==='gross' ? $g['grossPaymentMethods'] : $g['paymentMethods']; ?>
            <?php require __DIR__.'/giving-payment-methods.php'; ?>
        <?php endif; ?>
        <?php if ($basis==='gross' && $partial): ?>
        <small>Partial · <?= $coverage ?></small>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</section>
<?php endforeach; ?>
</div>
<?php if ($g['count']) require __DIR__.'/giving-trend-dialog.php'; ?>
<?php require __DIR__.'/giving-donors.php'; ?>
<section class="analytics-card giving-disclosure" id="giving-recurring">
    <header><h2><button type="button" aria-controls="giving-schedule-list" aria-expanded="<?= $schedulesOpen?'true':'false' ?>">Recurring Gifts</button></h2></header>
    <div class="giving-cards">
        <?php if (isset($g['recurringDonors'])): ?>
        <a class="giving-segment" href="<?= $h($donorSegmentUrl(['field'=>'giving:recurring_payment','operator'=>'between',
            'value'=>$givingParams['start'],'end_date'=>$givingParams['end'],'timezone'=>$w['today']->getTimezone()->getName()])) ?>"
            target="_blank" rel="noopener" aria-description="View connections with a recurring payment during these dates in a new tab">
            Recurring Donors <span aria-hidden="true">↗</span>
            <strong><?= number_format($g['recurringDonors']) ?></strong>
            <small>Payments · <?= $paymentDates ?></small>
        </a>
        <?php else: ?>
        <div>Recurring Donors<strong>—</strong><small>Payment history unavailable</small></div>
        <?php endif; ?>
        <?php
        $manualOptions = [];
        foreach (GIVING_MANUAL_FREQUENCIES as $operator=>$frequency) {
            $group = $g['manualRecurring'][$frequency] ?? null;
            if (!$group) continue;
            $amount = $group['forecast'];
            $combined = $amount ? ($scheduledAnnual ?? 0) + $amount : $scheduledAnnual;
            $first = $frequency === 'annually' ? $manualStart->modify('-1 year') : $manualStart;
            $criteria = match ($frequency) {
                'monthly'=>'A posted one-time gift in each of the last 12 complete months.',
                'quarterly'=>'A posted one-time gift in each of the last four 3-month periods.',
                'annually'=>'A posted one-time gift in each of the last two 12-month periods. Donors who qualify quarterly also count, even if they started more recently.',
            };
            $manualOptions[$frequency] = [
                'count'=>number_format($group['count']),
                'href'=>$donorSegmentUrl(['field'=>'giving:manual_recurring','operator'=>$operator,
                    'value'=>$w['today']->format('Y-m-d'),'timezone'=>$w['today']->getTimezone()->getName()]),
                'dates'=>$first->format('M Y').' – '.$manualEnd->modify('-1 month')->format('M Y').' · '.$manualEnd->getTimezone()->getName(),
                'info'=>$criteria.' Periods end before this month. More frequent donors count once. An active schedule or a recurring payment in the qualifying period excludes a donor.'
                    .' Projections use the last 12 complete months of giving before fees.'
                    . ($amount ? ' The monthly average is '.givingUsd($monthlyProjection($amount)).'.' : '')
                    . ($group['unknown'] ? ' Donors with incomplete gross amounts are counted but excluded from projections.' : '')
                    .' Select the card to open matching Connections. Unlinked donors cannot appear in that list.',
                'monthly'=>givingUsd($monthlyProjection($combined)),
                'annual'=>givingUsd($combined),
                'contribution'=>$amount ? ' · '.($projected ? 'Includes' : 'Manual gifts only ·').' '.givingUsd($monthlyProjection($amount)).' per month from manually recurring donors' : '',
            ];
        }
        $defaultManualFrequency = 'annually';
        $initialManual = $manualOptions[$defaultManualFrequency] ?? null;
        ?>
        <div class="giving-summary-item giving-manual-recurring">
            <?php if (!$initialManual): ?>
                <div><span class="giving-manual-title">Manually Recurring Donors</span><strong>—</strong><small>Payment history unavailable</small></div>
            <?php else: ?>
                <a class="giving-segment" href="<?= $h($initialManual['href']) ?>" target="_blank" rel="noopener"
                    aria-description="View matching connections for the selected frequency in a new tab">
                    <span class="giving-manual-title">Manually Recurring Donors</span> <span aria-hidden="true">↗</span>
                    <strong aria-live="polite"><?= $initialManual['count'] ?></strong>
                </a>
                <?php $givingInfoButton('Manually Recurring Donors',$initialManual['info'],$initialManual['dates']); ?>
                <select id="giving-manual-frequency" aria-label="Minimum Giving Frequency" aria-controls="giving-projections" autocomplete="off">
                    <?php foreach ($manualOptions as $frequency=>$option): ?>
                        <option value="<?= $frequency ?>"<?= $frequency === $defaultManualFrequency ? ' selected' : '' ?>
                            data-count="<?= $option['count'] ?>" data-href="<?= $h($option['href']) ?>"
                            data-dates="<?= $h($option['dates']) ?>" data-info="<?= $h($option['info']) ?>"
                            data-monthly="<?= $option['monthly'] ?>" data-annual="<?= $option['annual'] ?>"
                            data-contribution="<?= $h($option['contribution']) ?>"><?= ucfirst($frequency) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="giving-projection-switch" role="switch" aria-checked="true"
                    aria-controls="giving-projections"<?= $initialManual['contribution'] ? '' : ' disabled' ?>>Include in Projections</button>
            <?php endif; ?>
        </div>
        <div class="giving-projections" id="giving-projections" aria-live="polite" aria-atomic="true">
            <?php foreach (['monthly'=>$monthlyProjection($scheduledAnnual),'annual'=>$scheduledAnnual] as $period=>$base): ?>
            <div><?= ucfirst($period) ?> Projection<strong data-projection="<?= $period ?>" data-scheduled="<?= givingUsd($base) ?>"><?= $initialManual[$period] ?? givingUsd($base) ?></strong></div>
            <?php endforeach; ?>
            <small>
                <?php if ($schedules['available']): ?>
                    Before fees · <?= $includedSchedules !== $schedules['active'] ? number_format($includedSchedules).' of ' : '' ?><?= number_format($schedules['active']) ?>
                    active <?= $schedules['active'] === 1 ? 'schedule' : 'schedules' ?> at the last sync
                <?php else: ?>
                    Schedule data unavailable
                <?php endif; ?>
                <span data-manual-contribution<?= empty($initialManual['contribution']) ? ' hidden' : '' ?>><?= $h($initialManual['contribution'] ?? '') ?></span>
            </small>
        </div>
    </div>
    <?php require __DIR__.'/giving-schedule-warning.php'; ?>
    <div id="giving-schedule-list"<?= $schedulesOpen?'':' hidden' ?>>
    <?php if (!$schedules['available']): ?>
    <p>The next successful recurring gift sync will update this section.</p>
    <?php else: ?>
    <p class="audience-help">Schedules at the last sync are shown regardless of the selected dates. <?= $schedules['unknown'] ? number_format($schedules['unknown']).' schedules with an unknown amount or frequency are excluded from projections.' : '' ?></p>
    <?php $scheduleParams=$givingParams; require __DIR__.'/giving-schedules.php'; ?>
    <?php endif; ?>
    </div>
</section>
<div class="giving-breakdowns">
    <?php foreach ($g['groups'] as $title=>$group):
        [$unit,$total,$money] = match ($title) {
            'Donor History'=>['Donors',count($g['cohorts']['all']),false],
            'Gift Type'=>['Net USD',$g['net'],true],
            'Funds and Sub-Funds'=>['Gross USD'.$partial,$g['gross'],true],
            'Net Gift Size'=>['Gifts',$g['count'],false],
            'Donor Region'=>['Donors',null,false],
            default=>['Gifts',null,false],
        };
        // Gift-size bars compare frequencies. Their labels still use all gifts.
        $max = $total === null || $title === 'Net Gift Size' ? max($group ?: [0]) : $total;
    ?>
    <section class="analytics-card">
        <header><h2><?= $title ?></h2><span><?= $unit ?></span></header>
        <?php if (!$max || !$group): ?><p class="audience-help">No data available for this period.</p><?php else: ?>
        <div class="giving-bars<?= $total !== null ? ' giving-share-bars' : '' ?>">
        <?php foreach ($group as $label=>$value):
            $share = $total ? number_format(100*$value/$total,1).'%' : null; ?>
            <div<?= $title==='Hour of Day' && $label==='12:00' ? ' data-giving-noon' : '' ?>>
                <span><?= $h($label) ?></span>
                <progress aria-label="<?= $h($label) ?>" max="<?= $max ?>" value="<?= $value ?>"<?php if ($title==='Net Gift Size'): ?>
                    aria-valuetext="<?= number_format($value) ?> of <?= number_format($total) ?> gifts (<?= $share ?>)"<?php endif; ?>></progress>
                <strong><?= $money ? givingUsd($value) : number_format($value) ?><?php if ($share !== null): ?>
                    <span class="giving-share">(<?= $share ?>)</span>
                <?php endif; ?></strong>
            </div>
        <?php endforeach; ?>
        </div><?php endif; ?>
    </section>
    <?php endforeach; ?>
</div>
</div>
</div>
</div>
