<?php if (!empty($api)): $stats=$api['stats']; $peak=max(1,...$api['hours']); ?>
<section class="audience-panel subsplash-api" aria-labelledby="api-title">
    <div class="section-title"><h2 id="api-title">API Activity</h2><span>Last 24 hourly intervals</span></div>
    <p>Last successful request · <?= $api['last']?$h(formatUserTimestamp($api['last'])):'None recorded' ?></p>
    <svg role="img" viewBox="0 0 720 84" preserveAspectRatio="none" aria-label="Hourly Subsplash Requests Including Authentication">
        <?php foreach ($api['hours'] as $i=>$value): $bar=78*$value/$peak; ?>
        <g><title><?= $h(formatUserTimestamp(gmdate('Y-m-d H:i:s',$api['start']+$i*3600),'M j, g A T')) ?> · <?= $value ?> requests</title>
            <rect x="<?= $i*30+2 ?>" width="26" y="0" height="80" fill="currentColor" opacity=".08"/>
            <rect x="<?= $i*30+2 ?>" width="26" y="<?= 80-$bar ?>" height="<?= $bar ?>" fill="currentColor" rx="2"/></g>
        <?php endforeach; ?>
    </svg>
    <div class="subsplash-api-range"><span><?= $h(formatUserTimestamp(gmdate('Y-m-d H:i:s',$api['start']),'M j, g A T')) ?></span><span>Now</span></div>
    <dl>
        <?php foreach (['requests'=>'Requests','failed'=>'Failed Requests','limited'=>'Rate Limited','retried'=>'Retries'] as $key=>$name): ?>
            <div><dt><?= $name ?></dt><dd><?= number_format($api[$key]) ?></dd></div>
        <?php endforeach; ?>
        <div><dt>Average Response</dt><dd><?= $api['requests'] ? number_format($api['duration']/$api['requests']).' ms' : '—' ?></dd></div>
    </dl>
    <h3>Last Completed Sync</h3>
    <dl>
        <?php foreach (['added'=>'New Donations','updated'=>'Updated Donations','profiles'=>'Profiles Refreshed','excluded'=>'Excluded','needs_attention'=>'Skipped or Unmatched'] as $key=>$name): ?>
            <div><dt><?= $name ?></dt><dd><?= isset($stats[$key])?number_format($stats[$key]):'—' ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <?php foreach (['funds'=>'Funds','schedules'=>'Recurring schedules'] as $key=>$label): ?>
        <?php if (isset($stats[$key]) && !$stats[$key]): ?><p><?= $label ?> unavailable during the last sync. Check Subsplash read permissions and retry.</p><?php endif; ?>
    <?php endforeach; ?>
</section>
<?php endif; ?>
