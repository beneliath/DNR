<?php
$cohorts = $g['cohorts'];
$donorCount = count($cohorts['all']);
$netChange = $donorCount - $g['priorDonors'];
$growth = [
    'first'=>['New','Donors whose first recorded gift falls in the selected period. Each donor counts once, even if they gave several times.'],
    'retained'=>['Retained','Donors who gave at least once in both the comparison period and the selected period. Each donor counts once.'],
    'reactivated'=>['Reactivated','Donors who gave before the comparison period, skipped that period and gave again in the selected period.'],
];
if ($cohorts['other']) {
    $growth['other']=['Other Returning','Donors whose first recorded gift fell between the two periods and who gave again in the selected period.'];
}
$growth['lapsed']=['Lapsed','Donors who gave during the comparison period and had no recorded gifts in the selected period. Their percentage uses all donors in the comparison period.'];
$percent = static fn(?float $value) => $value===null ? '—' : $value.'%';
$listUrl = static fn(string $key) => $url(['cohort'=>$key]+$givingParams).'#giving-donor-list';
$thanked = $g['thankYouEmails']['percentages'] ?? [];
?>
<section class="analytics-card giving-disclosure" id="giving-donors">
<header class="giving-growth-heading">
    <h2><button type="button" aria-controls="giving-donor-list" aria-expanded="<?= $donorsOpen?'true':'false' ?>">Donor Growth &amp; Communication</button></h2>
    <span><?= number_format($donorCount) ?> donors · <?= number_format($g['priorDonors']) ?> prior</span>
    <strong>Net <?= $netChange>0 ? '+' : '' ?><?= number_format($netChange) ?></strong>
</header>
<div class="giving-growth">
    <div class="giving-cards">
        <?php foreach ($growth as $key=>[$label,$description]): ?>
        <div class="giving-summary-item">
            <a class="giving-segment" href="<?= $h($connectionsUrl($cohortRules[$key])) ?>" target="_blank" rel="noopener"
                aria-description="View matching connections in a new tab">
                <span aria-hidden="true">↗</span><span class="giving-growth-label"><?= $label ?></span>
                <strong><?= number_format(count($cohorts[$key])) ?></strong>
                <small class="giving-donor-shares">
                    <span><b><?= $percent($g['donorShares'][$key]??null) ?></b> of <?= $key==='lapsed'?'prior ':'' ?>donors</span>
                    <span><b><?= $percent($thanked[$key]??null) ?></b> thanked</span>
                </small>
            </a>
            <?php $givingInfoButton($cohortNames[$key],$description); ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<div class="giving-communication">
    <div>
        <a href="<?= $h($listUrl('thank_you')) ?>" data-giving-cohort="thank_you">Thank You Emails <strong><?= number_format($g['thankYouEmails']['total']) ?></strong></a>
        <span><b><?= $percent($thanked['all']??null) ?></b> of donors thanked</span>
        <?php $givingInfoButton('Thank You Emails','The email total includes repeat messages. The percentage thanked shows the share of donors in each group who were sent at least one thank-you email during the selected period.'); ?>
    </div>
    <div class="giving-follow-up">
        <a class="giving-segment" href="<?= $h($connectionsUrl($cohortRules['needs_thanks'])) ?>" target="_blank" rel="noopener"
            aria-description="View matching connections in a new tab">Needs a Thank-You <strong><?= number_format(count($cohorts['needs_thanks'])) ?></strong> <span aria-hidden="true">↗</span></a>
        <?php $givingInfoButton('Needs a Thank-You','Connections with a posted gift and no recorded thank-you email during the selected period. Donors with only pending ACH transfers are excluded.'); ?>
    </div>
    <a href="<?= $h($listUrl('all')) ?>" data-giving-cohort="all">View All Donors</a>
</div>
<?php if (!empty($g['anonymousCount'])): ?><p class="audience-help">Gifts without a donor profile count toward giving totals only.</p><?php endif; ?>
<div id="giving-donor-list"<?= $donorsOpen?'':' hidden' ?>>
<nav class="giving-list-filters" aria-label="Donor and Email Lists">
    <?php foreach ($cohortNames as $key=>$name):
        if ($key==='other' && !$cohorts['other'] && $selected!=='other') continue; ?>
        <a href="<?= $h($listUrl($key)) ?>" data-giving-cohort="<?= $key ?>"<?= $selected===$key?' aria-current="true"':'' ?>><?= $h($name) ?></a>
    <?php endforeach; ?>
</nav>
<?php
$showEmails = $selected==='thank_you';
$matchingUrl = $connectionsUrl($cohortRules[$selected]);
?>
<header><h3><?= $cohortNames[$selected] ?></h3>
<?php if ($selected==='returning'): ?>
    <span><?= number_format(count($cohorts['returning'])) ?> donors · <?= $percent($g['donorShares']['returning']??null) ?> of donors · <?= $percent($thanked['returning']??null) ?> thanked</span>
<?php endif; ?>
<?php if ($showEmails): ?>
    <span>Sent <?= $fmtDay($w['start']) ?> – <?= $fmtDay($w['end']) ?></span>
    <div class="giving-email-lists">
        <a href="<?= $h($matchingUrl) ?>">Received Thank You Email(s)</a>
        <span aria-hidden="true">•</span>
        <a href="<?= $h($connectionsUrl($cohortRules['needs_thanks'])) ?>"
            target="_blank" rel="noopener" aria-description="Opens Connections in a new tab for donors with a posted gift and no recorded thank-you email sent during the selected period">Did <strong>NOT</strong> Receive Thank You Email</a>
    </div>
<?php else: ?>
    <a href="<?= $h($matchingUrl) ?>"><?= $w['scope']==='subsplash'?'Open Matching Audience Members in Connections':'Open in Connections to Save as a Segment' ?></a>
<?php endif; ?>
</header>
<?php if ($showEmails):
    require __DIR__.'/giving-thank-you-emails.php';
else:
$ids = $cohorts[$selected];
$size = audiencePageSize($_GET,'giving_size');
$page = max(1,min((int)($_GET['giving_page'] ?? 1),(int)ceil(count($ids)/$size)));
?>
<div class="audience-table-scroll"><table class="data-table audience-table" data-mm-paginated-table>
<thead><tr><th>Connection</th><th>Gifts</th><th>Net Giving</th><th>Prior Net</th></tr></thead>
<tbody>
<?php foreach (array_slice($ids,($page-1)*$size,$size) as $cid): $donor=$g['donors'][$cid]; ?>
<tr><td class="giving-text"><?php if (is_int($cid)): ?><a href="<?= $h($url(['view'=>'contact','id'=>$cid,'tab'=>'giving'])) ?>"><?= $h($donor['name']) ?></a><?= $donor['archived']?' · Archived':'' ?><?php else: ?><?= $h($donor['name']) ?><?php endif; ?></td>
<td><?= number_format($donor['gifts']) ?></td><td><?= givingUsd($donor['net']) ?></td><td><?= givingUsd($donor['prior']) ?></td></tr>
<?php endforeach; ?>
<?php if (!$ids): ?><tr><td colspan="4" class="audience-empty">No donors in this group</td></tr><?php endif; ?>
</tbody></table></div>
<?php audiencePagination(['total'=>count($ids),'size'=>$size,'page'=>$page,'page_key'=>'giving_page','size_key'=>'giving_size','label'=>'Donor Pages',
    'params'=>$givingParams,'url'=>$url,'anchor'=>'giving-donor-list']); ?>
<?php endif; ?>
</div>
</section>
