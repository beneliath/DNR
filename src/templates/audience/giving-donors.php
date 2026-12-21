<section class="analytics-card giving-disclosure" id="giving-donors">
<header><h2><button type="button" aria-controls="giving-donor-list" aria-expanded="<?= $donorsOpen?'true':'false' ?>">Donor Retention in Selected Period</button></h2><span><?= $g['retention']===null?'No prior donors':$g['retention'].'% retained · '.(100-$g['retention']).'% attrition' ?></span></header>
<div class="giving-cards">
<?php foreach ($cohortNames as $key=>$name):
    $cardCount = $key==='thank_you' ? $g['thankYouEmails']['total'] : count($g['cohorts'][$key]); ?>
    <a href="<?= $h($url(['cohort'=>$key]+$givingParams)) ?>#giving-donors"<?= $selected===$key?' aria-current="true"':'' ?>><?= $name ?><strong><?= number_format($cardCount) ?></strong></a>
<?php endforeach; ?>
</div>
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
$matchingUrl = $url(['view'=>'contacts','rules'=>json_encode(['match'=>'all','rules'=>$conditions],JSON_THROW_ON_ERROR)]);
if (!$showEmails):
?>
<p class="audience-help">First-time donors made their first recorded gift during this period. Retained donors gave in both periods. Lapsed donors gave in the comparison period only.
<?php if (!empty($g['anonymousCount'])): ?>Gifts without a donor profile count toward giving totals only.<?php endif; ?></p>
<?php endif; ?>
<header><h3><?= $cohortNames[$selected] ?></h3>
<?php if ($showEmails): ?><span>Sent <?= $fmtDay($w['start']) ?> – <?= $fmtDay($w['end']) ?></span><?php endif; ?>
<a href="<?= $h($matchingUrl) ?>"><?= $showEmails || $w['scope']==='subsplash'?'Open Matching Audience Members in Connections':'Open in Connections to Save as a Segment' ?></a></header>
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
<tr><td><?php if (is_int($cid)): ?><a href="<?= $h($url(['view'=>'contact','id'=>$cid,'tab'=>'giving'])) ?>"><?= $h($donor['name']) ?></a><?= $donor['archived']?' · Archived':'' ?><?php else: ?><?= $h($donor['name']) ?><?php endif; ?></td>
<td><?= number_format($donor['gifts']) ?></td><td><?= givingUsd($donor['net']) ?></td><td><?= givingUsd($donor['prior']) ?></td></tr>
<?php endforeach; ?>
<?php if (!$ids): ?><tr><td colspan="4" class="audience-empty">No donors in this group</td></tr><?php endif; ?>
</tbody></table></div>
<?php audiencePagination(['total'=>count($ids),'size'=>$size,'page'=>$page,'page_key'=>'giving_page','size_key'=>'giving_size','label'=>'Donor Pages',
    'params'=>$givingParams,'url'=>$url,'anchor'=>'giving-donors']); ?>
<?php endif; ?>
</div>
</section>
