<?php if (!empty($api)): $stats=$api['stats']; $peak=max(1,...$api['hours']); ?>
<section class="audience-panel subsplash-api" aria-labelledby="api-title">
    <div class="section-title"><h2 id="api-title">API Activity</h2><span>Last 24 hourly intervals</span></div>
    <p class="subsplash-api-last">Last successful request · <?= $api['last']?$h(formatUserTimestamp($api['last'])):'None recorded' ?></p>
    <div class="subsplash-api-plot">
    <svg role="img" viewBox="0 0 720 84" preserveAspectRatio="none" aria-label="Hourly Subsplash Requests Including Authentication">
        <?php foreach ($api['hours'] as $i=>$value):
            $bar=78*$value/$peak;
            $hour=$api['hourly'][$i];
            $label=formatUserTimestamp(gmdate('Y-m-d H:i:s',$api['start']+$i*3600),'D, M j, g A T');
            $count=number_format($value).($value===1?' request':' requests');
            if ($value) $count.=' · '.number_format($hour['duration']/$value).' ms avg';
            $issueLabel=$value ? number_format($hour['failed']).' failed · '.number_format($hour['limited']).' rate limited · '.
                number_format($hour['retried']).($hour['retried']===1?' retry':' retries') : '';
        ?>
        <g data-hour="<?= $h($label) ?>" data-count="<?= $h($count) ?>" data-issues="<?= $h($issueLabel) ?>">
            <rect x="<?= $i*30+2 ?>" width="26" y="0" height="80" fill="currentColor" opacity=".08"/>
            <rect x="<?= $i*30+2 ?>" width="26" y="<?= 80-$bar ?>" height="<?= $bar ?>" fill="currentColor" rx="2"/></g>
        <?php endforeach; ?>
    </svg>
    <input type="range" min="0" max="23" value="23" aria-label="API Requests by Hour" hidden>
    <div class="subsplash-api-tip" aria-hidden="true" hidden><strong></strong><span></span><small></small></div>
    </div>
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
    <?php if (!empty($contactReview)): ?>
        <h3 id="contact-review">Review Connection Details (<?= number_format($contactReview['total']) ?>)</h3>
        <p>Compare these Connections with Subsplash. Email permissions and gift links stayed the same. Verify any new email before editing <strong>Subscription Status</strong>.</p>
        <ul>
            <?php foreach ($contactReview['rows'] as $row): ?>
                <li><a href="<?= $h($url(['view'=>'contact','id'=>$row['id']])) ?>" target="_blank" rel="noopener"><?= $h(trim($row['first_name'].' '.$row['last_name']) ?: 'Connection') ?> #<?= (int)$row['id'] ?></a>
                    · <?= $row['reason']==='shared' ? 'Linked profiles disagree. Contact details kept.' : 'Subsplash email differs or is unavailable. Email kept.' ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($contactReview['pages'] > 1): ?>
            <nav class="audience-actions" aria-label="Connection Review Pages">
                <?php foreach ([-1=>'Previous',1=>'Next'] as $step=>$label):
                    $next = $contactReview['page'] + $step;
                    if ($next < 1 || $next > $contactReview['pages']) continue; ?>
                    <a href="<?= $h($url(['view'=>'subsplash','review_page'=>$next])) ?>#contact-review"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
