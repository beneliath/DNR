<?php
$cohorts = $g['cohorts'];
$donorCount = count($cohorts['all']);
$netChange = $donorCount - $g['priorDonors'];
$growthDescriptions = [
    'first'=>'Donors whose first recorded gift falls in the selected period. Each donor counts once, even if they gave several times.',
    'retained'=>'Donors who gave at least once in both the comparison period and the selected period. Each donor counts once.',
    'reactivated'=>'Donors who gave before the comparison period, skipped that period and gave again in the selected period.',
];
if ($cohorts['other']) {
    $growthDescriptions['other']='Donors whose first recorded gift fell between the two periods and who gave again in the selected period.';
}
$growthDescriptions['lapsed']='Donors who gave during the comparison period and had no recorded gifts in the selected period. Their percentage uses all donors in the comparison period.';
$percent = static fn(?float $value) => $value===null ? '—' : $value.'%';
$thanked = $g['thankYouEmails']['percentages'] ?? [];
$uniqueThanked = $g['thankYouEmails']['uniqueDonors'];
?>
<section class="analytics-card giving-disclosure" id="giving-donors">
<header class="giving-growth-heading">
    <h2><button type="button" aria-controls="giving-donor-list" aria-expanded="<?= $donorsOpen?'true':'false' ?>">Donor Statistics and Appreciation</button></h2>
    <span class="giving-donor-summary">
        <span><?= number_format($donorCount) ?> donors</span> <span aria-hidden="true">•</span>
        <span><?= number_format($g['priorDonors']) ?> prior</span> <span aria-hidden="true">•</span>
        <strong class="<?= audienceAnalyticsTrendClass($netChange) ?>">Net <?= $netChange>0 ? '+' : '' ?><?= number_format($netChange) ?></strong>
    </span>
</header>
<div class="giving-cards giving-donor-cards">
    <?php foreach ($growthDescriptions as $key=>$description): ?>
    <div class="giving-summary-item giving-growth">
        <a class="giving-segment" href="<?= $h($connectionsUrl($cohortRules[$key])) ?>" target="_blank" rel="noopener"
            aria-description="View matching connections in a new tab">
            <span aria-hidden="true">↗</span><span class="giving-growth-label"><?= $h($cohortNames[$key]) ?></span>
            <strong><?= number_format(count($cohorts[$key])) ?></strong>
            <small class="giving-donor-shares">
                <span><b><?= $percent($g['donorShares'][$key]??null) ?></b> of <?= $key==='lapsed'?'prior ':'' ?>donors</span>
                <span><b><?= $percent($thanked[$key]??null) ?></b> thanked</span>
            </small>
        </a>
        <?php $givingInfoButton($cohortNames[$key],$description); ?>
    </div>
    <?php endforeach; ?>
    <div class="giving-summary-item giving-communication">
        <a class="giving-email-card" href="<?= $h($donorListUrl('thank_you')) ?>" data-giving-cohort="thank_you">
            <span class="giving-growth-label">Thank You Emails</span>
            <strong><?= number_format($g['thankYouEmails']['total']) ?></strong>
            <small class="giving-donor-shares">
                <span><b><?= number_format($uniqueThanked) ?></b> unique <?= $uniqueThanked===1?'donor':'donors' ?> thanked</span>
                <?php if ($donorCount): ?>
                <span><b><?= $percent($thanked['all']??null) ?></b> of <?= $donorCount===1?'1 donor':'all '.number_format($donorCount).' donors' ?></span>
                <?php else: ?>
                <span>No donors in this period</span>
                <?php endif; ?>
            </small>
        </a>
        <?php $givingInfoButton('Thank You Emails','The total counts qualifying thank-you emails sent during the selected period. The donor count and percentage include donors whose posted gifts in that period are all covered. One email covers every earlier gift, including gifts on other dates. An approved donor link shares coverage across both connections without adding to the email count.'); ?>
    </div>
    <div class="giving-summary-item giving-communication giving-follow-up">
        <a class="giving-segment" href="<?= $h($connectionsUrl($cohortRules['needs_thanks'])) ?>" target="_blank" rel="noopener"
            aria-labelledby="giving-follow-up-label giving-follow-up-count" aria-description="View matching connections in a new tab">
            <span aria-hidden="true">↗</span><span id="giving-follow-up-label" class="giving-growth-label"><?= $h($cohortNames['needs_thanks']) ?></span>
            <small class="giving-donor-shares">
                <span><b><?= $percent($g['donorShares']['unmatched_pending']??null) ?></b> <span>unmatched/<wbr>pending</span></span>
                <span><b><?= $percent($g['donorShares']['needs_thanks']??null) ?></b> <span>posted and not thanked</span></span>
            </small>
        </a>
        <?php $givingInfoButton($cohortNames['needs_thanks'],'Each connection counts once if any posted gift in the selected period still needs a thank-you.'); ?>
        <template data-giving-info-details>
            <p><strong>Hide No Email Address</strong> and <strong>Hide Cleaned</strong> start on each time you load the dashboard. Each switch hides that status from this count and the follow-up lists. Turn either off to include those donors.</p>
            <p><strong>What does Cleaned mean?</strong> MessageMonkey excludes the address from campaign email, usually after a hard bounce. That means the receiving mail server reported a permanent delivery failure, such as a mailbox that no longer exists. Showing these donors here doesn’t change their status or allow email to be sent.</p>
            <p><strong>Which gifts count?</strong> One thank-you covers every gift made before it was sent. A Tuesday email clears Sunday’s and Monday’s gifts, even if your report ends Monday. Gifts made at or after the send time still need another email.</p>
            <p><strong>What does the envelope mean?</strong> MessageMonkey recorded a sent donor thank-you email. It cannot confirm delivery. Replies, campaigns, queued mail and ordinary Inbox messages don’t count.</p>
            <p><strong>Two connections for one donor?</strong> Administrators can select <strong>Review Duplicate Connections</strong> at the bottom left of this section. In the new tab, compare the evidence and preview affected gifts before approving. A shared name alone is insufficient. Nothing links automatically.</p>
            <p>After approval, either connection’s thank-yous cover earlier gifts on both. Each connection can have one link. Removing it restores separate matching. Both decisions are logged. No email is sent. Gifts, messages and subscriptions stay on their original profiles.</p>
            <p><strong>Unmatched/pending</strong> counts donors with only unmatched gifts or pending ACH payments. Both percentages use all donors in the period.</p>
        </template>
        <div class="giving-card-total">
            <strong id="giving-follow-up-count"><?= number_format(count($cohorts['needs_thanks'])) ?></strong>
            <div class="giving-follow-up-filters">
                <?php foreach (['hideNoEmail'=>'no_email_address','hideCleaned'=>'cleaned'] as $key=>$status): ?>
                <button type="button" class="giving-follow-up-switch" role="switch" data-follow-up-filter="<?= $key ?>"
                    aria-checked="<?= $w[$key]?'true':'false' ?>" aria-description="Exclude this status from the count and follow-up list">Hide <span class="audience-status <?= $status ?>"><?= $h(audienceStatusLabel($status)) ?></span></button>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<?php if (!empty($g['anonymousCount'])): ?><p class="audience-help">Gifts without a donor profile count toward giving totals only.</p><?php endif; ?>
<div id="giving-donor-list"<?= $donorsOpen?'':' hidden' ?>>
<nav class="giving-list-filters" aria-label="Donor and Email Lists">
    <?php foreach ($cohortNames as $key=>$name):
        if ($key==='other' && !$cohorts['other'] && $selected!=='other') continue; ?>
        <a href="<?= $h($donorListUrl($key)) ?>" data-giving-cohort="<?= $key ?>"<?= $selected===$key?' aria-current="true"':'' ?>><?= $h($name) ?></a>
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
            target="_blank" rel="noopener" aria-description="Opens Connections in a new tab for donors who still have an unthanked posted gift"><?= $h($cohortNames['needs_thanks']) ?></a>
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
<tr><td class="giving-text"><?php if (is_int($cid)): ?><a href="<?= $h($url(['view'=>'contact','id'=>$cid,'tab'=>'giving'])) ?>"><?= $h($donor['name']) ?></a><?= $donor['archived']?' · Archived':'' ?><?php else: ?><span class="giving-unmatched-donor"><?= $h($donor['name']) ?></span><?php endif; ?></td>
<td><?= number_format($donor['gifts']) ?></td><td><?= givingUsd($donor['net']) ?></td><td><?= givingUsd($donor['prior']) ?></td></tr>
<?php endforeach; ?>
<?php if (!$ids): ?><tr><td colspan="4" class="audience-empty">No donors in this group</td></tr><?php endif; ?>
</tbody></table></div>
<?php audiencePagination(['total'=>count($ids),'size'=>$size,'page'=>$page,'page_key'=>'giving_page','size_key'=>'giving_size','label'=>'Donor Pages',
    'params'=>$givingParams,'url'=>$url,'anchor'=>'giving-donor-list']); ?>
<?php endif; ?>
</div>
<div class="giving-donor-actions">
    <?php if (!empty($canDelete)): ?>
    <a class="audience-button" href="<?= $h($url(['review'=>'duplicates']+$givingParams)) ?>" target="_blank" rel="noopener"
        aria-description="Opens in a new tab">Review Duplicate Connections</a>
    <?php endif; ?>
    <a class="giving-all-donors" href="<?= $h($donorListUrl('all')) ?>" data-giving-cohort="all">View All Donors</a>
</div>
</section>
