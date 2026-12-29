<?php
$totals=$overview['totals'];$previous=$overview['previous'];$a=$overview['audience'];
$reportQuery=['view'=>'analytics','range'=>$rangeKey,'start'=>$window['start'],'end'=>$window['end'],'bots'=>$window['bots']];
$rate=static fn($value):string=>$value===null?'—':rtrim(rtrim(number_format((float)$value,2),'0'),'.').'%';
$metrics=['accepted'=>['Total Sends',false],'delivery_rate'=>['Delivery Rate',true],'open_rate'=>['Open Rate',true],'click_rate'=>['Click Rate',true],'clicks_per_open'=>['Clicks Per Unique Opens',true],'unsubscribe_rate'=>['Unsubscribed Rate',true]];
$renderHomeExplanation=static function(string $id,string $text)use($h):void{ ?>
<button data-button="secondary" type="button" class="mm-mobile-only mm-mobile-explanation-toggle" data-home-explanation-toggle aria-controls="<?= $h($id) ?>" aria-expanded="false">About These Metrics</button>
<p class="analytics-explanation" id="<?= $h($id) ?>" data-mm-explanation><?= $h($text) ?></p>
<?php };
?>
<div class="analytics-home-layout">
<div class="analytics-workspace">
<?php if($overview['includes_samples']): ?><p class="analytics-sample-note" role="note">Local sample data included · Campaigns named “Sample” are fictional and did not send email.</p><?php endif; ?>
    <section class="analytics-card audience-overview" aria-labelledby="audience-snapshot">
        <?php include dirname(__DIR__) . '/landscape.php'; ?>
        <header><h2 id="audience-snapshot">Audience</h2><a href="<?= $h($url(['view'=>'contacts'])) ?>">View Connections →</a></header>
        <dl class="analytics-audience"><div><dt>Total Connections</dt><dd><?= number_format($a['visible_total']) ?></dd></div><div><dt>Email Subscribers</dt><dd><?= number_format((int)$a['subscribed']) ?></dd></div><div><dt>Active Connections Added in This Period</dt><dd><?= number_format((int)$a['added']) ?></dd></div></dl>
        <?php $renderHomeExplanation('home-audience-explanation','Current active audience. Total connections excludes pending and cleaned records and donors without email. Observed subscription changes appear below; imported join dates cannot reconstruct past subscriber totals.'); ?>
    </section>
<section class="analytics-card" aria-labelledby="snapshot-heading">
    <header><h2 id="snapshot-heading">Email Snapshot</h2><details class="analytics-bot-info"><summary><?= $window['bots']==='filtered'?'● Known Bots Excluded':'All Observed Data' ?></summary><div><h3>Bot Filtering</h3><p>Exclude known automated opens and clicks. Privacy proxy opens may still be counted.</p><form method="get"><?php audienceInputs(['view'=>'home','range'=>$rangeKey,'start'=>$window['start'],'end'=>$window['end'],'drafts'=>$showDrafts?'1':'0']); ?><label>Engagement Data<select name="bots" data-analytics-submit><option value="filtered"<?= $window['bots']==='filtered'?' selected':'' ?>>Known Bots Excluded</option><option value="all"<?= $window['bots']==='all'?' selected':'' ?>>Include Detected Bots</option></select></label></form></div></details><?php if($view==='home'): ?><a class="audience-button audience-home-hover" href="<?= $h($url($reportQuery)) ?>">Email Dashboard →</a><?php endif; ?></header>
    <dl class="analytics-metrics">
    <?php foreach($metrics as$key=>[$label,$isRate]): $value=$totals[$key];$before=$previous[$key]; ?>
        <div><dt><?= $h($label) ?></dt><dd><?= $h($isRate?$rate($value):number_format($value)) ?></dd>
            <?php if ($isRate && $value !== null && $value >= 0 && $value <= 100): ?>
                <meter min="0" max="100" value="<?= (float) $value ?>" aria-hidden="true"></meter>
            <?php endif; ?>
            <small><?= audienceAnalyticsTrend($value,$before,$key,$window['compare']!=='none') ?></small>
        </div>
    <?php endforeach; ?>
    </dl>
    <?php $renderHomeExplanation('home-email-explanation','Total sends counts SES-accepted messages. Delivery requires provider receipts. Opens and clicks are observations, not proof a person read the email; privacy tools can affect them. '.audienceEngagementExplanation().' Pending delivery receipts: '.(int)$totals['awaiting_receipt'].'. '.number_format($totals['detected_bot']).' messages have detected bot activity.'); ?>
    <?php if(!$totals['accepted']): ?><p class="analytics-empty">No accepted email in this date range. Your results will appear here after qualified sending.</p><?php endif; ?>
</section>
<div class="analytics-home-grid">
    <?php include __DIR__.'/analytics-home-growth.php'; ?>
    <section class="analytics-card analytics-recent-campaigns" aria-labelledby="recent-campaigns"><header><h2 id="recent-campaigns">Recent Campaigns</h2><form method="get" class="analytics-show-drafts"><?php audienceInputs(['view'=>'home','range'=>$rangeKey,'start'=>$window['start'],'end'=>$window['end'],'bots'=>$window['bots']]); ?><label>Show Drafts <input type="checkbox" role="switch" name="drafts" value="1" data-analytics-submit<?= $showDrafts?' checked':'' ?>></label></form><a href="<?= $h($url(['view'=>'campaigns'])) ?>">All Campaigns →</a></header>
        <div class="analytics-table-scroll"><table class="data-table"><thead><tr><th>Name</th><th>Status</th><th>Sent in Period</th><th>Open Rate</th><th>Click Rate</th><th><span class="visually-hidden">Report</span></th></tr></thead><tbody>
        <?php foreach($overview['campaigns'] as$c): ?><tr><td><a href="<?= $h($url(['view'=>'campaign','id'=>$c['id']])) ?>"><?= $h($c['name']) ?></a></td><td><span class="campaign-status"><?= $h(\Dnr\Domain\ReferenceData::label($c['status'])) ?></span></td><td><?= number_format($c['metrics']['accepted']) ?></td><td><?= $h($rate($c['metrics']['open_rate'])) ?></td><td><?= $h($rate($c['metrics']['click_rate'])) ?></td><td><a href="<?= $h($url(['view'=>'campaign-delivery','id'=>$c['id']])) ?>">View Report</a></td></tr><?php endforeach; ?>
        <?php if(!$overview['campaigns']): ?><tr><td colspan="6">No campaigns to show.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
</div>
<?php if($view==='home'&&$canManage): ?><section class="analytics-card"><header><h2>Start with a Template</h2><a href="<?= $h($url(['view'=>'templates'])) ?>">View Email Templates →</a></header><div class="analytics-quick-actions"><a class="audience-button" href="<?= $h($url(['view'=>'campaigns','create'=>1])) ?>">Create Email</a><a class="audience-button" href="<?= $h($url(['view'=>'flow-templates'])) ?>">Choose a Flow Template</a><a class="audience-button" href="<?= $h($url(['view'=>'collection-create','kind'=>'hosted'])) ?>">Create Signup Form</a></div></section><?php endif; ?>
</div>
</div>
