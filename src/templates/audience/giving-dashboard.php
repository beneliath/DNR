<?php
require_once dirname(__DIR__,2).'/audience_ai_giving.php';
$w = $givingWindow;
$g = $givingData;
$schedules = $g['schedules'];
$schedulesOpen = isset($_GET['schedule_page']);
$projected = $schedules['available'] && (!$schedules['active'] || $schedules['unknown']<$schedules['active']);
$fmtDay = static fn($date)=>$date->format('M j, Y');
$givingParams = givingDashboardParams($w);
$analyticsAiQuery = ['view'=>'assistant','mode'=>'analytics','dataset'=>'giving']
    + array_intersect_key($givingParams,array_flip(['start','end','compare','scope']));
$hideUnmatched = $w['scope']==='audience';
$rangeNames = ['30'=>'Last 30 Days','90'=>'Last 90 Days','365'=>'Last 365 Days','mtd'=>'Month to Date','ytd'=>'Year to Date','custom'=>'Custom Dates'];
$cohortNames = ['all'=>'All Donors','first'=>'First-Time Donors','returning'=>'Returning Donors','retained'=>'Retained Donors','lapsed'=>'Lapsed Donors'];
$selected = is_string($_GET['cohort'] ?? null) && isset($cohortNames[$_GET['cohort']]) ? $_GET['cohort'] : 'all';
$donorsOpen = isset($_GET['cohort']) || isset($_GET['giving_page']);
if ($donorsOpen) $givingParams['cohort'] = $selected;
$partial = $g['known'] > 0 && $g['known'] < $g['count'] ? ' (Partial)' : '';
$coverage = number_format($g['known']).' of '.number_format($g['count']).' '.($g['count']===1?'gift':'gifts').' with fee details';
$cards = [
    ['Net Giving',givingUsd($g['net']),givingUsd($g['previous']).' prior'],
    ['Gross Giving'.$partial,givingUsd($g['known'] ? $g['gross'] : null),$coverage],
    ['Average Gift',givingUsd($g['count'] ? (int)round($g['net']/$g['count']) : null),'Net per donation'],
    ['Donor Retention',$g['retention']===null?'—':$g['retention'].'%',count($g['cohorts']['retained']).' of '.$g['priorDonors'].' prior donors'],
    ['Month to Date',givingUsd((int)$g['summary']['mtd']),'Net giving'],
    ['Year to Date',givingUsd((int)$g['summary']['ytd']),'Net giving'],
    ['Donations',number_format($g['count']),number_format($g['priorCount']).' prior'],
    ['Processing Fees'.$partial,givingUsd($g['known'] ? $g['fees'] : null),$coverage],
];
?>
<div class="analytics-report-layout">
<aside class="analytics-report-prompts" aria-label="Ask Analytics AI">
    <div class="analytics-ai-tools"><?php include __DIR__.'/analytics-ai-questions.php'; ?></div>
</aside>
<div class="analytics-workspace giving-dashboard">
<section class="analytics-card">
    <form method="get" action="audience.php#giving-summary" class="analytics-filters" data-giving-filters>
        <?php audienceInputs(['view'=>'analytics','section'=>'giving']); ?>
        <?php if ($donorsOpen) audienceInputs(['cohort'=>$selected]); ?>
        <label>Period<select name="range"><?php foreach ($rangeNames as $key=>$name): ?><option value="<?= $key ?>"<?= $w['range']===(string)$key?' selected':'' ?>><?= $name ?></option><?php endforeach; ?></select></label>
        <?php foreach (['start'=>'Custom Start','end'=>'Custom End'] as $field=>$caption): ?>
        <label><?= $caption ?><input type="date" name="<?= $field ?>" value="<?= $givingParams[$field] ?>" max="<?= $w['today']->format('Y-m-d') ?>"></label>
        <?php endforeach; ?>
        <label>Compare With<select name="compare"><option value="previous">Previous Period</option><option value="year"<?= $w['compare']==='year'?' selected':'' ?>>Same Dates Last Year</option></select></label>
        <button class="primary" type="submit" name="scope" value="<?= $w['scope'] ?>">Apply</button>
        <button class="giving-scope" role="switch" type="submit" formaction="audience.php"
            name="scope" value="<?= $hideUnmatched?'subsplash':'audience' ?>" aria-checked="<?= $hideUnmatched?'true':'false' ?>"
            aria-description="Both views include all gifts linked to audience contacts. Turn off to also include processed Subsplash gifts without a matching audience email.">
            Hide Non-Attributable Gifts
        </button>
    </form>
    <p class="audience-help giving-context">
        <span><?= $fmtDay($w['start']) ?> – <?= $fmtDay($w['end']) ?> compared with <?= $fmtDay($w['from']) ?> – <?= $fmtDay($w['to']) ?> · <?= $h($w['today']->getTimezone()->getName()) ?></span>
        <span class="giving-scope-note" role="status">
            <?php if (!$hideUnmatched): ?>
                <?php if ($g['unmatchedCount']): ?>
                Includes <strong><?= number_format($g['unmatchedCount']) ?> <?= $g['unmatchedCount']===1?'gift':'gifts' ?> · <?= givingUsd($g['unmatchedNet']) ?> net</strong> without a matching audience email.
                <?php else: ?>No unmatched Subsplash gifts in this period.<?php endif; ?>
            <?php endif; ?>
        </span>
    </p>
    <p class="audience-help" role="alert" data-giving-error hidden>Couldn’t update giving totals. Your previous results are still shown. Try again.</p>
</section>
<div class="giving-results" data-giving-scope="<?= $w['scope'] ?>">
<div class="giving-cards"<?php if (empty($error)): ?> id="giving-summary"<?php endif; ?>>
    <?php foreach ($cards as [$label,$value,$note]): ?>
    <section class="analytics-card"><h2><?= $label ?></h2><strong><?= $h($value) ?></strong><small><?= $h($note) ?></small></section>
    <?php endforeach; ?>
</div>
<section class="analytics-card">
    <header><h2>Giving Over Time</h2><span><?= $w['days']>120?'Monthly':'Daily' ?> · USD</span></header>
    <?php if ($g['count']): ?>
    <?php require __DIR__.'/giving-trend.php'; ?>
    <?php else: ?><p>No gifts in this period. Choose a longer period to see earlier donations.</p><?php endif; ?>
</section>
<?php require __DIR__.'/giving-donors.php'; ?>
<section class="analytics-card giving-disclosure" id="giving-recurring">
    <header><h2><button type="button" aria-controls="giving-schedule-list" aria-expanded="<?= $schedulesOpen?'true':'false' ?>">Recurring Gifts</button></h2><span><?= $schedules['available']?'Current schedules':'Schedules unavailable' ?></span></header>
    <div class="giving-cards">
        <div>Active schedules<strong><?= $schedules['available']?number_format($schedules['active']):'—' ?></strong></div>
        <div>Projected monthly<strong><?= $projected?givingUsd((int)round($schedules['forecast']/12)):'—' ?></strong></div>
        <div>Projected annually<strong><?= $projected?givingUsd($schedules['forecast']):'—' ?></strong></div>
    </div>
    <div id="giving-schedule-list"<?= $schedulesOpen?'':' hidden' ?>>
    <?php if (!$schedules['available']): ?>
    <p>The next successful recurring gift sync will update this section.</p>
    <?php else: ?>
    <p class="audience-help">Estimates use active USD schedules before fees. <?= $schedules['unknown'] ? number_format($schedules['unknown']).' schedules with an unknown amount or frequency are excluded.' : '' ?></p>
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
