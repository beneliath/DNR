<section class="analytics-card giving-disclosure" id="giving-donors">
<header><h2><button type="button" aria-controls="giving-donor-list" aria-expanded="<?= $donorsOpen?'true':'false' ?>">Donor Activity &amp; Communication in Selected Period</button></h2></header>
<div class="giving-cards">
<?php foreach ($cohortNames as $key=>$name):
    $cardCount = $key==='thank_you' ? $g['thankYouEmails']['total'] : count($g['cohorts'][$key]);
    $donorShare = $g['donorShares'][$key] ?? null;
    $thankYouShare = $g['thankYouEmails']['percentages'][$key] ?? null;
    $descriptions = [];
    if ($donorShare!==null) $descriptions[] = $key==='thank_you'
        ? "$donorShare% of all donors were sent a thank-you email." : "$donorShare% of all donors in the selected period.";
    if ($thankYouShare!==null) $descriptions[] = "$thankYouShare% of this group were sent a thank-you email during the selected period."; ?>
    <a data-giving-cohort="<?= $key ?>" href="<?= $h($url(['cohort'=>$key]+$givingParams)) ?>#giving-donors"<?= $selected===$key?' aria-current="true"':'' ?>
        <?php if ($descriptions): ?>aria-description="<?= $h(implode(' ', $descriptions)) ?>"<?php endif; ?>>
        <?= $name ?>
        <span class="giving-donor-figures">
            <strong><?= number_format($cardCount) ?></strong>
            <span class="giving-donor-shares" aria-hidden="true">
                <?php if ($key!=='all'): ?>
                    <span class="giving-all-share"><?= $donorShare===null?'—':$donorShare.'%' ?></span>
                <?php endif; ?>
                <?php if ($key!=='thank_you'): ?>
                    <span class="giving-thank-you-share"><?= $thankYouShare===null?'—':$thankYouShare.'%' ?></span>
                <?php endif; ?>
            </span>
        </span>
    </a>
<?php endforeach; ?>
</div>
<p class="audience-help">
    <strong>All Donors</strong> counts each donor once in the selected period. It includes <strong>First-Time Donors</strong>, who made their first recorded gift in that period, and <strong>Returning Donors</strong>, who had given before the period began.
    <?php if (!empty($g['anonymousCount'])): ?>Gifts without a donor profile count toward giving totals only.<?php endif; ?>
    <br><strong>Retained Donors</strong> gave in both the selected and comparison periods. <strong>Lapsed Donors</strong> gave in the comparison period and made no gift in the selected period.
    <br><strong>Thank You Emails</strong> counts each thank-you email sent during the selected period, including multiple emails to the same recipient.
</p>
<div id="giving-donor-list"<?= $donorsOpen?'':' hidden' ?>>
<?php
$showEmails = $selected==='thank_you';
$dates = static fn(array $w,$a,$b)=>['field'=>'giving:date','operator'=>'between','value'=>$w[$a]->format('Y-m-d'),'end_date'=>$w[$b]->format('Y-m-d'),'timezone'=>$w['today']->getTimezone()->getName()];
$current = $dates($w,'start','end');
$prior = $dates($w,'from','to');
$conditions = match ($selected) {
    'first'=>[['field'=>'giving:first']+$current],
    'returning'=>[$current,['field'=>'giving:first','operator'=>'before']+$current],
    'retained'=>[$current,$prior],
    'lapsed'=>[$prior,['field'=>'giving:count','operator'=>'is','period'=>'between','value'=>'0','start_date'=>$current['value']]+$current],
    'thank_you'=>[['field'=>'giving:thank_you']+$current],
    default=>[$current],
};
$connectionParams = static fn(array $rules) => ['view'=>'contacts','rules'=>json_encode(['match'=>'all','rules'=>$rules],JSON_THROW_ON_ERROR)];
$matchingUrl = $url($connectionParams($conditions));
?>
<header><h3><?= $cohortNames[$selected] ?></h3>
<?php if ($showEmails): ?>
    <span>Sent <?= $fmtDay($w['start']) ?> – <?= $fmtDay($w['end']) ?></span>
    <div class="giving-email-lists">
        <a href="<?= $h($matchingUrl) ?>">Received Thank You Email(s)</a>
        <span aria-hidden="true">•</span>
        <a href="<?= $h($url($connectionParams([$current,['field'=>'giving:thank_you','operator'=>'not_between']+$current]))) ?>"
            target="_blank" rel="noopener" aria-description="Opens Connections in a new tab for donors with a posted gift and no recorded thank-you email sent during the selected period">Did <strong>NOT</strong> Receive Thank You Email</a>
    </div>
<?php else: ?>
    <a href="<?= $h($matchingUrl) ?>"><?= $w['scope']==='subsplash'?'Open Matching Audience Members in Connections':'Open in Connections to Save as a Segment' ?></a>
<?php endif; ?>
</header>
<?php if ($showEmails):
    require __DIR__.'/giving-thank-you-emails.php';
else:
$ids = $g['cohorts'][$selected];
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
    'params'=>$givingParams,'url'=>$url,'anchor'=>'giving-donors']); ?>
<?php endif; ?>
</div>
</section>
