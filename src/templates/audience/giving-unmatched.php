<?php
$r = $unmatchedReview;
$dashboardParams = givingDashboardParams($givingWindow);
if (($_GET['trend_basis'] ?? '') === 'gross') $dashboardParams['trend_basis'] = $dashboardParams['payment_basis'] = 'gross';
$reviewParams = $dashboardParams + ['review'=>'unmatched'];
$period = $givingWindow['start']->format('M j, Y').' – '.$givingWindow['end']->format('M j, Y');
$explanations = [
    'merged'=>'Subsplash still lists the old profile on these gifts. They will reconnect automatically when Subsplash confirms the new owner.',
    'gdpr'=>'Subsplash did not provide enough consistent information to identify this donor. Check the gift and donor details in Subsplash.',
    'restricted'=>'Subsplash has not made this profile available for matching. Check its status in Subsplash.',
    'deleted'=>'MessageMonkey respects deleted Connections and will not recreate them automatically.',
    'erased'=>'Sync cannot recreate a deleted Connection. Gifts can match a new Connection after the donor signs up again and confirms the same email address.',
    'conflict'=>'Another linked donor supplied the same new address. Verify the profiles in Subsplash and sync again.',
    'incomplete'=>'Check required audience fields and any restrictions on deleted email addresses.',
    'missing'=>'Subsplash supplied no usable donor profile for these gifts. Check the original donations in Subsplash.',
    'unknown'=>'The last sync could not link these gifts to a Connection. Check the original donations in Subsplash after the next sync.',
];
?>
<div class="analytics-workspace giving-review">
<section class="analytics-card">
    <header>
        <h2>Gifts Without a Matching Connection</h2>
        <a class="audience-button" href="<?= $h($url($dashboardParams)) ?>">Back to Giving Dashboard</a>
    </header>
    <?php if (!$r || $error!==''): ?>
        <p>Return to the dashboard and check your filters.</p>
    <?php elseif (!$r['synced']): ?>
        <p class="analytics-empty">No completed Subsplash sync is available yet.</p>
    <?php else:
        $params = $reviewParams;
        if ($r['history']) $params['history'] = 'all';
        if ($r['profile']) $params['profile'] = $r['profile'];
        if ($r['search']!=='') $params['search_id'] = $r['search'];
        $summary = $r['summary'];
    ?>
    <p>These gifts count toward giving totals when non-attributable gifts are shown. Only processed gifts appear here. Pending ACH payments are excluded.</p>
    <p class="audience-help">The sync checks the owner of each gift after a merge. If Subsplash confirms a new owner, the gift reconnects automatically. Make corrections in Subsplash.</p>
    <p class="audience-help">Last completed sync · <?= $h(audienceProfileDate($r['synced'])) ?><?php if ($r['reconnected']): ?> · <?= number_format($r['reconnected']) ?> <?= $r['reconnected']===1?'gift':'gifts' ?> reconnected across all dates<?php endif; ?></p>
    <div class="audience-actions">
        <strong><?= $r['history']?'All dates':$h($period) ?></strong>
        <a href="<?= $h($url(array_replace($params,['history'=>$r['history']?null:'all']))) ?>"><?= $r['history']?'Show '.$h($period):'Show All Dates' ?></a>
        <?php if ($r['profile']): ?>
            <a href="<?= $h($url(array_diff_key($params,['profile'=>true]))) ?>">Back to Unmatched Donors</a>
        <?php endif; ?>
    </div>
    <?php if ($r['showProviderIds']): ?>
    <form method="get" action="audience.php" class="audience-actions">
        <?php audienceInputs(array_diff_key($params,['search_id'=>true])); ?>
        <input type="search" name="search_id" maxlength="36" placeholder="Subsplash Profile or Gift ID" aria-label="Subsplash Profile or Gift ID" value="<?= $h($r['search']) ?>">
        <button data-button="secondary" data-pending-reminder="giving-unmatched-filter" type="submit">Search</button>
        <?php if ($r['search']!==''): ?><a href="<?= $h($url(array_diff_key($params,['search_id'=>true]))) ?>">Clear Search</a><?php endif; ?>
    </form>
    <?php endif; ?>
    <?php if (!$r['total']): ?>
        <p class="analytics-empty"><?= $r['search']!==''?'No unmatched gifts match that ID.':'No unmatched processed gifts were found for these dates.' ?></p>
    <?php else: ?>
        <dl class="analytics-metrics">
            <?php if (!$r['profile']): ?><div><dt>Donor Profiles</dt><dd><?= number_format($summary['profiles']) ?></dd></div><?php endif; ?>
            <div><dt>Unmatched Gifts</dt><dd><?= number_format($summary['gifts']) ?></dd></div>
            <div><dt>Net Giving</dt><dd><?= givingUsd((int)$summary['net']) ?></dd></div>
        </dl>
        <?php if ($r['profile']):
            $first = $r['rows'][0];
            $label = givingUnmatchedLabel($first['issue']);
            $detail = $explanations[$first['issue']] ?? $explanations['unknown']; ?>
            <h3><?= $h($label) ?><?= $first['id']?' · Profile '.$h($first['profile_id'] ?? '#'.$first['id']):'' ?></h3>
            <p><?= $h($detail) ?></p>
        <?php endif; ?>
        <div class="audience-table-scroll">
        <table class="data-table audience-table" data-mm-paginated-table aria-label="<?= $r['profile']?'Unmatched Gifts':'Unmatched Donors' ?>">
        <?php if ($r['profile']): ?>
            <thead><tr><th scope="col">Date &amp; Time</th><th scope="col">Payment Method</th><th scope="col">Status</th>
                <?php if ($r['showProviderIds']): ?><th scope="col">Subsplash Gift ID</th><?php endif; ?><th scope="col" class="currency-cell">Net</th></tr></thead>
            <tbody>
            <?php foreach ($r['rows'] as $row): ?>
                <tr>
                    <td><?= $h(audienceProfileDate($row['donated_at'])) ?></td>
                    <td><?= $h(GIVING_PAYMENT_METHODS[$row['payment_method']] ?? 'Unknown') ?></td>
                    <td><?= $h(ucwords(str_replace('_',' ',$row['source_status']))) ?></td>
                    <?php if ($r['showProviderIds']): ?><td class="giving-text"><?= $h($row['gift_id']) ?></td><?php endif; ?>
                    <td class="currency-cell"><?= givingUsd((int)$row['net']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        <?php else: ?>
            <thead><tr><th scope="col"><?= $r['showProviderIds']?'Subsplash Profile ID':'Profile' ?></th>
                <th scope="col">Profile Status</th><th scope="col">Last Gift</th><th scope="col" class="currency-cell">Gifts</th>
                <th scope="col" class="currency-cell">Net</th><th scope="col">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($r['rows'] as $row):
                $profileLabel = $row['id'] ? ($row['profile_id'] ?? '#'.$row['id']) : 'No profile';
                $label = givingUnmatchedLabel($row['issue']); ?>
                <tr>
                    <td class="giving-text"><?= $h($profileLabel) ?></td>
                    <td class="giving-unmatched-donor"><?= $h($label) ?></td>
                    <td><?= $h(audienceProfileDate($row['donated_at'])) ?></td>
                    <td class="currency-cell"><?= number_format($row['gifts']) ?></td>
                    <td class="currency-cell"><?= givingUsd((int)$row['net']) ?></td>
                    <td><a href="<?= $h($url($params+['profile'=>$row['id'] ?? 'none'])) ?>" aria-label="View Gifts · <?= $h($profileLabel) ?>">View Gifts</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        <?php endif; ?>
        </table>
        </div>
        <?php audiencePagination($r+['params'=>$params,'url'=>$url,'label'=>$r['profile']?'Unmatched Gift Pages':'Unmatched Donor Pages']); ?>
    <?php endif; ?>
    <?php endif; ?>
</section>
</div>
