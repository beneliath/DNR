<?php
require_once dirname(__DIR__,2).'/audience_ai_giving.php';
$w = $givingWindow;
$g = $givingData;
$schedules = $g['schedules'];
$schedulesOpen = isset($_GET['schedule_page']);
$projected = $schedules['available'] && (!$schedules['active'] || $schedules['unknown']+$schedules['excludedDates']<$schedules['active']);
$fmtDay = static fn($date)=>$date->format('M j, Y');
$paymentDates = $w['days'] === 1 ? $fmtDay($w['start'])
    : $w['start']->format($w['start']->format('Y') === $w['end']->format('Y') ? 'M j' : 'M j, Y').' – '.$fmtDay($w['end']);
$includedSchedules = $schedules['available'] ? $schedules['active'] - $schedules['unknown'] - $schedules['excludedDates'] : 0;
$givingParams = givingDashboardParams($w);
$givingCharts = ['trend_basis'=>'Giving Over Time','payment_basis'=>'Gifts by Payment Method'];
$chartBasis = ($_GET['trend_basis'] ?? $_GET['payment_basis'] ?? '')==='gross' ? 'gross' : 'net';
if ($chartBasis==='gross') $givingParams['trend_basis'] = $givingParams['payment_basis'] = 'gross';
$analyticsAiQuery = ['view'=>'assistant','mode'=>'analytics','dataset'=>'giving']
    + array_intersect_key($givingParams,array_flip(['start','end','compare','scope']));
$hideUnmatched = $w['scope']==='audience';
$rangeNames = ['today'=>'Today','30'=>'Last 30 Days','90'=>'Last 90 Days','365'=>'Last 365 Days','mtd'=>'Month to Date','ytd'=>'Year to Date','custom'=>'Custom Dates'];
$cohortNames = ['all'=>'All Donors','first'=>'First-Time Donors','returning'=>'Returning Donors','retained'=>'Retained Donors','lapsed'=>'Lapsed Donors','thank_you'=>'Thank You Emails'];
$selected = is_string($_GET['cohort'] ?? null) && isset($cohortNames[$_GET['cohort']]) ? $_GET['cohort'] : 'all';
$donorsOpen = isset($_GET['cohort']) || isset($_GET['giving_page']);
if ($donorsOpen) $givingParams['cohort'] = $selected;
$partial = $g['known'] > 0 && $g['known'] < $g['count'] ? ' (Partial)' : '';
$coverage = number_format($g['known']).' of '.number_format($g['count']).' '.($g['count']===1?'gift':'gifts').' with fee details';
$feeShare = $g['known'] && $g['gross'] > 0 ? number_format(100 * $g['fees'] / $g['gross'], 1).'% of gross' : null;
$netNote = static fn(int $pending) => $pending ? 'Net giving · '.givingUsd($pending).' pending ACH' : 'Net giving';
$donorSegmentUrl = static fn(array $rule) => $url(['view'=>'contacts','archived'=>'all',
    'rules'=>json_encode(['match'=>'all','rules'=>[$rule]],JSON_THROW_ON_ERROR)]);
$giftSegmentUrl = static fn(string $method, string $basis) => $donorSegmentUrl([
    'field'=>'giving:payment_method','operator'=>$basis,'value'=>$method,'period'=>'between',
    'start_date'=>$w['start']->format('Y-m-d'),'end_date'=>$w['end']->format('Y-m-d'),
    'timezone'=>$w['today']->getTimezone()->getName(),
]);
$cards = [
    ['Net Giving',givingUsd($g['net']),givingUsd($g['previous']).' prior'],
    ['Gross Giving'.$partial,givingUsd($g['known'] ? $g['gross'] : null),$coverage],
    ['Average Gift',givingUsd($g['count'] ? (int)round($g['net']/$g['count']) : null),'Net per donation'],
    ['Donor Retention',$g['retention']===null?'—':$g['retention'].'%',count($g['cohorts']['retained']).' of '.$g['priorDonors'].' prior donors'],
    ['Month to Date',givingUsd((int)$g['summary']['mtd']),$netNote((int)($g['summary']['pending_mtd'] ?? 0))],
    ['Year to Date',givingUsd((int)$g['summary']['ytd']),$netNote((int)($g['summary']['pending_ytd'] ?? 0))],
    ['Donations',number_format($g['count']),number_format($g['priorCount']).' prior','href'=>$giftSegmentUrl('any','net')],
    ['Processing Fees'.$partial,givingUsd($g['known'] ? $g['fees'] : null),$coverage,'share'=>$feeShare],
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
        <button class="primary" type="submit" name="scope" value="<?= $w['scope'] ?>">Apply</button>
        <button class="giving-scope" role="switch" type="submit"
            name="scope" value="<?= $hideUnmatched?'subsplash':'audience' ?>" aria-checked="<?= $hideUnmatched?'true':'false' ?>"
            aria-description="Both views include linked gifts, including pending ACH payments. Turn off to include Subsplash gifts without a matching audience email.">
            Hide Non-Attributable Gifts
        </button>
    </form>
    <p class="audience-help giving-context">
        <span><?= $fmtDay($w['start']) ?> – <?= $fmtDay($w['end']) ?> compared with <?= $fmtDay($w['from']) ?> – <?= $fmtDay($w['to']) ?> · <?= $h($w['today']->getTimezone()->getName()) ?></span>
        <span class="giving-scope-note" role="status">
            <?php if (!$hideUnmatched): ?>
                <?php if ($g['unmatchedCount']): ?>
                Includes <strong><?= number_format($g['unmatchedCount']) ?> <?= $g['unmatchedCount']===1?'gift':'gifts' ?> · <?= givingUsd($g['unmatchedNet']) ?> net</strong> without a matching audience email. Donor segments include only matching connections.
                <?php else: ?>No unmatched Subsplash gifts in this period.<?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($g['pendingCount'])): ?>
                <?php if (!$hideUnmatched): ?><br><?php endif; ?>
                Includes <strong><?= number_format($g['pendingCount']) ?> pending ACH <?= $g['pendingCount']===1?'gift':'gifts' ?> totaling <?= givingUsd($g['pendingNet']) ?> net</strong>, subject to bank clearance.
            <?php endif; ?>
        </span>
    </p>
    <p class="audience-help" role="alert" data-giving-error hidden>Couldn’t update giving totals. Your previous results are still shown. Try again.</p>
</section>
<div class="giving-results" data-giving-scope="<?= $w['scope'] ?>">
<div class="giving-cards"<?php if (empty($error)): ?> id="giving-summary"<?php endif; ?>>
    <?php foreach ($cards as $card): [$label,$value,$note]=$card; ?>
    <?php if (isset($card['href'])): ?>
    <a class="analytics-card giving-segment" href="<?= $h($card['href']) ?>" target="_blank" rel="noopener" aria-description="View donors for this period in a new tab">
    <?php else: ?>
    <section class="analytics-card">
    <?php endif; ?>
        <h2><?= $label ?></h2>
        <div class="giving-card-total">
            <strong><?= $h($value) ?></strong>
            <?php if (isset($card['share'])): ?><span class="giving-fee-share"><?= $h($card['share']) ?></span><?php endif; ?>
        </div>
        <small><?= $h($note) ?></small>
    <?php if (isset($card['href'])): ?></a><?php else: ?></section><?php endif; ?>
    <?php endforeach; ?>
</div>
<div class="giving-charts">
<?php foreach ($givingCharts as $field=>$title): $isTrend = $field==='trend_basis'; ?>
<section class="analytics-card <?= $isTrend?'giving-time':'giving-methods' ?>">
    <header>
        <h2><?= $title ?></h2>
        <?php if ($isTrend): ?><span><?= $w['days']>120?'Monthly':'Daily' ?> · USD</span><?php endif; ?>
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
        <div class="giving-projections">
            <div>Monthly Projection<strong><?= $projected?givingUsd((int)round($schedules['forecast']/12)):'—' ?></strong></div>
            <div>Annual Projection<strong><?= $projected?givingUsd($schedules['forecast']):'—' ?></strong></div>
            <small>
                <?php if ($schedules['available']): ?>
                    Before fees · <?= $includedSchedules !== $schedules['active'] ? number_format($includedSchedules).' of ' : '' ?><?= number_format($schedules['active']) ?>
                    active <?= $schedules['active'] === 1 ? 'schedule' : 'schedules' ?> at the last sync
                <?php else: ?>
                    Schedule data unavailable
                <?php endif; ?>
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
            'Gift Type'=>['Net USD',$g['net'],true],
            'Donor History'=>['Donors',count($g['cohorts']['all']),false],
            'Funds and Sub-Funds'=>['Gross USD'.$partial,$g['gross'],true],
            'Net Gift Size'=>['Gifts',$g['count'],false],
            'Donor Region'=>['Donors',null,false],
            default=>['Gifts',null,false],
        };
        $max = $total ?? max($group ?: [0]);
    ?>
    <section class="analytics-card">
        <header><h2><?= $title ?></h2><span><?= $unit ?></span></header>
        <?php if (!$max || !$group): ?><p class="audience-help">No data available for this period.</p><?php else: ?>
        <div class="giving-bars<?= $total !== null ? ' giving-share-bars' : '' ?>">
        <?php foreach ($group as $label=>$value): ?>
            <div>
                <span><?= $h($label) ?></span>
                <progress aria-label="<?= $h($label) ?>" max="<?= $max ?>" value="<?= $value ?>"></progress>
                <strong><?= $money ? givingUsd($value) : number_format($value) ?><?php if ($total !== null): ?>
                    <span class="giving-share">(<?= number_format(100*$value/$total,1) ?>%)</span>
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
