<?php if($canDelete): ?>
<section class="audience-panel notification-retention" aria-labelledby="notification-retention-title">
    <h2 id="notification-retention-title">Clear Older Notifications</h2>
    <form method="get" action="audience.php" class="notification-retention-form">
        <?php audienceInputs(['view'=>'notifications','per_page'=>$historySize]); ?>
        <label for="notification-retention-days">Keep the Last</label>
        <input type="number" id="notification-retention-days" name="retention_days" min="1" max="36500" step="1" inputmode="numeric" required value="<?= $h($retentionInput) ?>" aria-describedby="notification-retention-unit">
        <span id="notification-retention-unit">days</span>
        <button data-button="secondary" type="submit">Preview Clearing</button>
    </form>
    <?php if($retentionPreview): ?>
        <div class="notification-retention-preview" role="status">
            <p><strong><?= number_format($retentionPreview['count']) ?></strong> of <?= number_format($historyTotal) ?> notifications will be removed from history and the bell.</p>
            <p>Notifications before <?= $h(formatUserTimestamp($retentionPreview['cutoff'],'Y-m-d H:i:s T')) ?> will be cleared.</p>
        </div>
        <?php if($retentionPreview['count']>0): ?>
            <form method="post" action="<?= $h($url(['view'=>'notifications','per_page'=>$historySize])) ?>" data-audience-protected-form data-admin-unlock-required data-confirm="Clear these older notifications from history and the bell? This cannot be undone.">
                <?= $csrf ?>
                <?php audienceInputs(['action'=>'clear_notification_history','retention_days'=>$retentionPreview['days'],'preview_token'=>$retentionPreview['token'],
                    '_admin_unlock_return'=>$url(['view'=>'notifications','per_page'=>$historySize,'retention_days'=>$retentionPreview['days']])]); ?>
                <button data-button="destructive" type="submit" data-admin-unlock-required title="Admin Unlock Required">Clear <?= number_format($retentionPreview['count']) ?> Notification<?= $retentionPreview['count']===1?'':'s' ?></button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>

<div class="audience-table-card notification-history">
    <div class="audience-table-scroll">
        <table class="data-table audience-table" data-mm-paginated-table>
            <thead><tr><th scope="col">Date</th><th scope="col">Notification</th><th scope="col">Related Item</th><th scope="col">Result</th><th scope="col">Bell Status</th></tr></thead>
            <tbody>
                <?php foreach($historyItems as $item): ?>
                    <tr>
                        <td><?= $h(formatUserTimestamp($item['occurred_at'],'Y-m-d H:i:s')) ?></td>
                        <td class="wrap-cell"><a href="<?= $h($item['target_url'].'&notification='.rawurlencode($notificationScope.':'.$item['notification_key'])) ?>"><?= $h($item['label']) ?></a></td>
                        <td class="wrap-cell"><?= $h($item['related_item']) ?><?php if($item['related_detail']!==''): ?><small class="notification-context"><?= $h($item['related_detail']) ?></small><?php endif; ?></td>
                        <td class="wrap-cell"><?= $h($item['result']) ?><?php if($item['result_detail']!==''): ?><small class="notification-context"><?= $h($item['result_detail']) ?></small><?php endif; ?></td>
                        <td><span class="notification-bell-status"><?= $h($item['bell_status']) ?></span><?php if(!empty($item['dismissed_at'])): ?><small class="notification-context"><?= $h(formatUserTimestamp($item['dismissed_at'],'Y-m-d H:i:s')) ?></small><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if(!$historyItems): ?><tr><td colspan="5" class="audience-empty">No notification history to show</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php audiencePagination(['total'=>$historyTotal,'page'=>$historyPage,'size'=>$historySize,'label'=>'Notification History Pages',
    'params'=>['view'=>'notifications']+($retentionPreview?['retention_days'=>$retentionPreview['days']]:[]),'url'=>$url]); ?>
