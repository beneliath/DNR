<?php
$scheduleTotal=count($schedules['rows']);
$paginateSchedules=$view!=='contact' || $scheduleTotal>AUDIENCE_CONTACT_GIVING_UNPAGED_LIMIT;
$scheduleSize=$paginateSchedules ? audiencePageSize($_GET,'schedule_size') : AUDIENCE_CONTACT_GIVING_UNPAGED_LIMIT;
$schedulePage=max(1,min((int)($_GET['schedule_page']??1),(int)ceil($scheduleTotal/$scheduleSize)));
?>
<div class="audience-table-scroll"><table class="data-table audience-table" data-mm-paginated-table>
<thead><tr><?php if ($view==='analytics'): ?><th>Connection</th><?php endif; ?><th>Status</th><th>Amount</th><th>Frequency</th><th>Fund</th><th>Started</th><th>Next Gift</th><th>Monthly</th><th>Annual</th></tr></thead>
<tbody>
<?php foreach (array_slice($schedules['rows'],($schedulePage-1)*$scheduleSize,$scheduleSize) as $item):
    $annual=$item['status']==='active'?$item['annual']:null; ?>
<tr>
    <?php if ($view==='analytics'): ?><td><?php if ($item['contact_id']): ?><a href="<?= $h($url(['view'=>'contact','id'=>$item['contact_id'],'tab'=>'giving'])) ?>"><?= $h($item['donor']) ?></a><?php else: ?>Unmatched<?php endif; ?></td><?php endif; ?>
    <td><?= $h(ucfirst($item['status'])) ?></td>
    <td><?= givingUsd($item['amount_cents']===null?null:(int)$item['amount_cents']) ?>
        <?php if ($item['previous_cents']!==null): ?><small>Previously <?= givingUsd((int)$item['previous_cents']) ?></small><?php endif; ?></td>
    <td><?= $h($item['frequency']) ?></td><td><?= $h(givingFundList($item['designations'],$givingFunds)) ?></td>
    <?php foreach ([$item['started_at'],$item['status']==='active'?$item['next_at']:null] as $at): ?><td><?= $at?$h(formatUserTimestamp($at,'M j, Y')):'—' ?></td><?php endforeach; ?>
    <td><?= givingUsd($annual===null?null:(int)round($annual/12)) ?></td><td><?= givingUsd($annual) ?></td>
</tr>
<?php endforeach; ?>
<?php if (!$scheduleTotal): ?><tr><td colspan="<?= $view==='analytics'?9:8 ?>" class="audience-empty">No schedules recorded</td></tr><?php endif; ?>
</tbody></table></div>
<?php if ($paginateSchedules): ?>
    <?php audiencePagination(['total'=>$scheduleTotal,'size'=>$scheduleSize,'page'=>$schedulePage,'page_key'=>'schedule_page','size_key'=>'schedule_size','label'=>'Recurring Gift Pages',
        'params'=>$scheduleParams,'url'=>$url,'anchor'=>'giving-recurring']); ?>
<?php endif; ?>
