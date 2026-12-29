<?php
$draft=$view==='campaign-delivery'?($deliverySnapshot['draft']??$campaign['draft']):($dispatchReview['snapshot']['draft']??$campaign['draft']);$schedule=($draft['send_time']['mode']??'now')==='schedule';
$messageSize=$dispatchReview['message_size']??null;
$sendLabel=$schedule?'Schedule':'Send Now';$campaignLink=$campaign['deleted_at']?$url(['view'=>'campaigns','trash'=>'1']):$url(['view'=>'campaign','id'=>$id]);
$dispatchForm=static function(string $action,array $extra=[])use($csrf,$id){echo $csrf;audienceInputs(['action'=>$action,'id'=>$id]+$extra);};
?>
<a class="audience-back-link" href="<?= $h($campaignLink) ?>">← <?= $campaign['deleted_at']?'Back to Archived':'Back to email' ?></a>
<?php if($campaign['deleted_at']): ?><p class="audience-notice">This campaign is archived. Its reports are available, and delivery cannot resume until it is restored.</p><?php endif; ?>
<?php if($view==='campaign-send'): ?>
<div class="campaign-send-layout"><section class="campaign-send-review">
<h2>Review Your Email</h2><p>Take a moment to check the details before you <?= $schedule?'schedule':'send' ?> your email.</p>
<?php if($dispatchError): ?><div role="alert" class="audience-notice error"><strong>Before you send</strong><p><?= $h($dispatchError) ?></p><?php if($canDelete): ?><a href="<?= $h($url(['view'=>'delivery'])) ?>">Manage Email Delivery</a><?php else: ?><p>Ask an administrator to review email delivery setup.</p><?php endif; ?></div><?php endif; ?>
<?php if(!empty($messageSize['warning']))include __DIR__.'/campaign-size-warning.php'; ?>
<dl class="campaign-send-details">
<div><dt>To</dt><dd><strong><?= $dispatchReview?number_format($dispatchReview['count']).($schedule?' eligible now':' recipients'):'Review eligible recipients' ?></strong><span><?= $h($audience['name']) ?></span><small>Only subscribed, active connections. Exclusions and opt-outs take priority.</small><?php if($dispatchReview): ?><a href="#campaign-send-recipients" data-open-dialog="campaign-send-recipients" aria-haspopup="dialog" aria-controls="campaign-send-recipients">Preview Your Recipients</a><?php endif; ?></dd></div>
<div><dt>From</dt><dd><strong><?= $h($draft['from_name']??'Not Set') ?></strong><span><?= $h($draft['from_email']??'') ?></span></dd></div>
<div><dt>Subject</dt><dd><strong><?= $h($draft['subject']??'Not Set') ?></strong><?php if(!empty($draft['preview_text'])): ?><span><?= $h($draft['preview_text']) ?></span><?php endif; ?></dd></div>
<div><dt>Send Time</dt><dd><strong><?= $schedule?$h($draft['send_time']['local']??'Choose a time'):'Send Now' ?></strong><?php if($schedule): ?><span><?= $h($draft['send_time']['timezone']??'') ?></span><small><?= $h(formatUserTimestamp($dispatchReview['due']??$draft['send_time']['utc']??'')) ?></small><?php endif; ?><?php if(!empty($draft['send_time']['optimization_basis'])): ?><small><?= $h($draft['send_time']['optimization_basis']) ?></small><?php endif; ?><?php if(($draft['send_time']['delivery']??'')==='timewarp'): ?><small>Recipient-local times; unknown zones use the selected zone. The time shown is the fallback time.</small><?php endif; ?></dd></div>
<div><dt>Content</dt><dd><strong><?= $campaign['campaign_type']==='plain-text'?'Plain-Text Email':'HTML and plain-text email' ?></strong><?php if($messageSize&&$campaign['campaign_type']!=='plain-text'): ?><small>Estimated HTML size: <?= number_format($messageSize['html_bytes']/1000,1) ?> KB. Based on a personalized sample; size may vary by recipient.</small><?php endif; ?><a href="<?= $h($url(['view'=>'campaign-review','id'=>$id])) ?>" data-open-dialog="campaign-send-preview" aria-haspopup="dialog" aria-controls="campaign-send-preview">Preview Your Email</a></dd></div>
</dl>
<p class="audience-help"><?= $schedule?'At send time, MessageMonkey selects subscribed connections who match your audience filters, including people who subscribe after scheduling.':'Recipients and content are saved when you confirm.' ?> Connections who unsubscribe or become ineligible before dispatch will be skipped. Messages already handed to SES cannot be recalled.</p>
<div class="dialog-actions"><a data-button="tertiary" class="audience-button" href="<?= $h($campaignLink) ?>">Cancel</a><button type="button" class="primary" data-open-dialog="campaign-send-confirm"<?= !$dispatchReview?' disabled':'' ?>><?= $sendLabel ?></button></div>
</section><aside class="campaign-content-preview"><h2>Email Preview</h2><?php if(!empty($draft['design'])): ?><iframe title="Email Content Preview" sandbox="" class="campaign-email-frame" data-email-preview="<?= $h(audienceDesignPreviewHtml($draft['design'],contentSecurityPolicyNonce(),null,false,$previewIdentity)) ?>"></iframe><?php else: ?><pre><?= $h($draft['text']??'Add content to your email.') ?></pre><?php endif; ?></aside></div>
<?php if($dispatchReview): ?>
<dialog id="campaign-send-recipients" class="campaign-recipient-preview" aria-labelledby="campaign-send-recipients-title"><header class="dialog-heading"><h2 id="campaign-send-recipients-title">Preview Your Recipients</h2><button type="button" data-close-dialog aria-label="Close Recipient Preview">×</button></header>
<p><?= number_format($dispatchReview['count']) ?> eligible recipients<?php if($dispatchReview['count']>count($dispatchReview['recipients'])): ?> · Showing the first <?= count($dispatchReview['recipients']) ?> by connection ID<?php endif; ?></p>
<table class="data-table"><thead><tr><th scope="col">Name</th><th scope="col">Email Address</th></tr></thead><tbody><?php foreach($dispatchReview['recipients'] as$person): $name=trim(($person['first_name']??'').' '.($person['last_name']??'')); ?><tr><td><?= $h($name?:'—') ?></td><td><?= $h($person['email']) ?></td></tr><?php endforeach; ?></tbody></table>
<p class="audience-help"><?= $schedule?'This preview shows who qualifies now. The final list is built when delivery begins.':'These recipients were eligible when you loaded this review. Changes before confirmation require a new review.' ?></p><div class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Close</button></div></dialog>
<?php endif; ?>
<dialog id="campaign-send-preview" class="campaign-send-preview" aria-labelledby="campaign-send-preview-title"><header class="dialog-heading"><h2 id="campaign-send-preview-title">Email Preview</h2><button type="button" data-close-dialog aria-label="Close Email Preview">×</button></header><?php if(!empty($draft['design'])): ?><iframe title="Email Preview" sandbox="" referrerpolicy="no-referrer" class="campaign-email-frame" data-email-preview="<?= $h(audienceDesignPreviewHtml($draft['design'],contentSecurityPolicyNonce(),null,false,$previewIdentity)) ?>"></iframe><?php else: ?><pre><?= $h($draft['text']??'Add content to your email.') ?></pre><?php endif; ?><div class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Close</button></div></dialog>
<dialog id="campaign-send-confirm" class="audience-dialog campaign-send-dialog"><form method="post">
<?php $dispatchForm('campaign_dispatch_confirm',['version'=>$campaign['version'],'review_proof'=>$dispatchReview['proof']??'','confirmed'=>'1']); ?>
<header class="dialog-heading"><h2><?= $schedule?'Ready to schedule?':'Ready to send?' ?></h2><button type="button" data-close-dialog aria-label="Close">×</button></header>
<div class="dialog-body"><div class="campaign-send-symbol" aria-hidden="true"><?php audienceNavIcon('mail'); ?></div><p>You’re about to <?= $schedule?'schedule':'send' ?> <strong><?= $h($campaign['name']) ?></strong><?= $schedule?'.':' to:' ?></p><p class="campaign-send-number"><?= number_format($dispatchReview['count']??0) ?> <?= $schedule?'eligible now':'recipients' ?></p><p><?= $h($audience['name']) ?></p><?php if($schedule): ?><p><strong><?= $h($draft['send_time']['local']??'') ?></strong><br><?= $h($draft['send_time']['timezone']??'') ?></p><?php endif; ?><?php if(!empty($messageSize['warning']))include __DIR__.'/campaign-size-warning.php'; ?><p class="audience-help"><?= $schedule?'The final audience is selected when delivery begins. You can cancel before then to return the email to Draft.':'Sending starts after confirmation. Emails accepted by SES cannot be recalled.' ?></p></div>
<footer class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button type="submit" class="primary" data-campaign-dispatch-submit<?= !$dispatchReview?' disabled':'' ?>><?= $sendLabel ?></button></footer>
</form></dialog>
<dialog id="campaign-dispatch-progress" class="audience-dialog campaign-dispatch-progress" closedby="none" aria-labelledby="campaign-dispatch-progress-title" aria-describedby="campaign-dispatch-progress-message">
    <span class="campaign-dispatch-spinner" aria-hidden="true"></span>
    <h2 id="campaign-dispatch-progress-title"><?= $schedule?'Scheduling your campaign':'Preparing to send your campaign' ?></h2>
    <p id="campaign-dispatch-progress-message"><?= $schedule?'Please keep this page open until your schedule is confirmed.':'Please keep this page open while MessageMonkey queues your email for delivery.' ?></p>
</dialog>
<?php elseif(!$delivery): ?><div class="audience-empty"><h2>No Delivery Yet</h2><p>Finish your email checklist, then review and confirm delivery.</p><a class="audience-button primary" href="<?= $h($campaignLink) ?>"><?= $campaign['deleted_at']?'Back to Archived':'Edit Email' ?></a></div>
<?php else:
$state=$delivery['state'];$counts=$deliveryCounts;$finished=array_sum(array_intersect_key($counts,array_flip(['accepted','development','suppressed','failed','uncertain','cancelled'])));$total=array_sum($counts);$active=in_array($state,['scheduled','sending','paused'],true);
$unreviewedCount=max(0,(int)($counts['uncertain']??0)-$deliveryReviewedCount);
$when=(new DateTimeImmutable($delivery['due_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($delivery['timezone']));
$timewarp=$schedule&&($draft['send_time']['delivery']??'')==='timewarp';
$headline=match($state){'scheduled'=>'Your Email Is Scheduled','sending'=>'Your Email Is on Its Way','paused'=>'Your Email Is Paused','cancelled'=>'Delivery Cancelled',default=>'Email Processing Complete'};
?>
<section class="campaign-delivery-card" data-campaign-delivery-auto-refresh="20000"><div class="campaign-delivery-heading"><div><span class="campaign-status"><?= $h(\Dnr\Domain\ReferenceData::label($state)) ?></span><h2><?= $headline ?></h2><p><?= $h($campaign['name']) ?></p></div><div class="campaign-delivery-refresh"><a class="audience-button" href="<?= $h($url(['view'=>'campaign-delivery','id'=>$id])) ?>">Refresh Status</a><small>Auto-refreshes every 20 seconds</small></div></div>
<dl class="campaign-delivery-summary"><div><dt>Delivery Time</dt><dd><?php if($timewarp): ?><?= $h($draft['send_time']['local']) ?> in each recipient’s time zone<small>Fallback time zone: <?= $h($delivery['timezone']) ?></small><?php else: ?><?= $h(formatUserTimestamp($delivery['due_at'])) ?><small>Scheduled timezone: <?= $h($delivery['timezone']) ?> · <?= $h(formatUserTimestamp($delivery['due_at'],'Y-m-d H:i:s')) ?></small><?php endif; ?></dd></div><div><dt>Audience</dt><dd><?= $h($audience['name']) ?><small><?= number_format((int)$delivery['recipient_count']) ?> <?= $awaitingAudience?'eligible when scheduled':'recipients' ?></small></dd></div></dl>
<?php if($delivery['error_message']): ?><div class="audience-notice error" role="alert"><?= $h($delivery['error_message']) ?> <?php if($canDelete): ?><a href="<?= $h($url(['view'=>'delivery'])) ?>">Email Delivery Setup</a><?php else: ?>Ask an administrator to review email delivery setup.<?php endif; ?></div><?php endif; ?>
<?php if($awaitingAudience): ?>
<p class="audience-help"><?php if($state==='cancelled'): ?>The schedule was cancelled before recipients were selected.<?php else: ?><?php if($showEligibleNow): ?>Eligible Now counts subscribed connections who match your audience filters. <?php endif; ?>The final recipient list is set when delivery begins.<?php endif; ?></p>
<?php if($eligibilityError!==''): ?><p class="audience-notice error">The current audience count is unavailable. <?= $h($eligibilityError) ?></p><?php endif; ?>
<?php elseif($schedule&&$state==='completed'&&!(int)$delivery['recipient_count']): ?><p class="audience-help">No subscribed connections matched the audience filters when delivery began.</p><?php else: ?>
<?php
// Rounding must not show 100% while any recipients are still waiting or in progress.
$percent=$total>0?min($finished<$total?99.9:100,100*$finished/$total):0;
$completion=number_format($percent,1).'%';
$processed=number_format($finished).' of '.number_format($total).' processed';
$rate=number_format($deliveryRate,$deliveryRate>0&&$deliveryRate<1?2:1);
?>
<div class="campaign-delivery-progress">
    <div class="campaign-progress-info">
        <div class="campaign-progress-done">
            <span><b><?= $completion ?></b> complete</span>
            <span><?= $processed ?></span>
        </div>
        <div class="campaign-progress-rate" title="Messages accepted by SES in the last 60 seconds, divided by 60">
            <svg viewBox="0 0 24 24" width="23" height="23" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M3.3 19a10 10 0 1 1 17.4 0Z"/><path d="m12 14 4.6-5.6M5 11h1M8 6.8l.55.85M12 5.6v1.2M19 11h-1"/><circle cx="12" cy="14" r="1.35" stroke="none" fill="currentColor"/>
            </svg>
            <span><b><?= $rate ?></b> messages/sec</span><small>60-second average</small>
        </div>
    </div>
    <progress max="<?= max(1,$total) ?>" value="<?= $finished ?>" aria-label="Campaign Processing Progress" aria-valuetext="<?= $completion ?> complete, <?= $processed ?>"><?= $completion ?></progress>
</div>
<?php endif; ?>
<div class="campaign-delivery-metrics">
<?php foreach(['accepted'=>'Accepted by SES','queued'=>'Waiting','suppressed'=>'Suppressed','failed'=>'Failed','uncertain'=>'Uncertain','cancelled'=>'Cancelled','development'=>'Development Only'] as $key=>$label):
    if($key==='development'&&empty($counts[$key]))continue;
    $value=(int)($counts[$key]??0);
    if($key==='uncertain')$value=$unreviewedCount;
    if($key==='queued'&&$showEligibleNow){
        $label='Eligible Now';
        $value=$eligibleNow;
    }
?>
<div><strong><?= $value===null?'—':number_format($value) ?></strong><span><?= $label ?></span></div>
<?php endforeach; ?>
<?php if($deliveryReviewedCount): ?><div><strong><?= number_format($deliveryReviewedCount) ?></strong><span>Reviewed — Outcome Unknown</span></div><?php endif; ?>
</div>
<?php if($unreviewedCount): ?><div class="audience-notice error"><p>Some messages have no confirmed SES receipt. They will not be retried automatically because they may already have been accepted.</p><?php if($canDelete&&$deliveryUncertainReviewIds): ?><button data-button="secondary" type="button" data-open-dialog="campaign-uncertainty-review">Review Uncertain Sends</button><?php else: ?><p>An administrator can review these unknown outcomes.</p><?php endif; ?></div><?php endif; ?>
<?php if($deliveryReviewedCount): ?><p class="audience-notice"><?= number_format($deliveryReviewedCount) ?> send(s) reviewed with outcome unknown. These attempts no longer trigger a queue alert. No messages were resent. Verified receipts can still resolve their outcomes.</p><?php endif; ?>
<p class="audience-help">Accepted by SES confirms API acceptance. Delivery receipts come from signed SES delivery events; observed opens and clicks appear below. Pause and cancel apply to remaining messages; a message in progress may finish first.</p>
<?php if($canSend&&$active): ?><div class="campaign-delivery-actions"><?php foreach(($state==='paused'?['resume'=>'Resume Sending']:['pause'=>'Pause'])as$operation=>$label): ?><form method="post"><?php $dispatchForm('campaign_delivery_operation',['version'=>$delivery['version'],'operation'=>$operation]); ?><button data-button="secondary"><?= $label ?></button></form><?php endforeach; ?><button data-button="destructive" type="button" data-open-dialog="campaign-delivery-cancel">Cancel Remaining Delivery</button><?php if($state==='paused'&&$finished===0): ?><p class="audience-help">To change the time or content, cancel this delivery, edit the draft and confirm the new schedule.</p><?php endif; ?></div><?php endif; ?>
<?php if($state==='cancelled'&&$campaign['status']==='draft'): ?><a class="audience-button primary" href="<?= $h($campaignLink) ?>">Edit Email and Reschedule</a><?php endif; ?>
</section>
<?php if(!empty($runtimeInstalled)):
$reportTotals=$store->analyticsTotals($deliveryReport);$reportTotals['delayed']=array_sum(array_column($deliveryReport,'delayed'));
?>
<section class="campaign-delivery-card campaign-email-report" aria-labelledby="campaign-email-report-title">
    <h2 id="campaign-email-report-title">Email Report</h2>
    <div class="campaign-report-cards">
        <?php foreach (AUDIENCE_EMAIL_REPORT_METRICS as $key=>$label):
            $reportRule = ['field'=>'email_report', 'operator'=>$key, 'value'=>(string)$delivery['id']];
            $reportUrl = $url(['view'=>'contacts', 'archived'=>'all',
                'rules'=>json_encode(['match'=>'all', 'rules'=>[$reportRule]], JSON_THROW_ON_ERROR)]);
            if ($key === 'delivered') {
                $detail = number_format($reportTotals['awaiting_receipt']).' pending';
            } else {
                $share = audienceAnalyticsRate($reportTotals[$key], $reportTotals['delivered']);
                $detail = $share === null ? '—' : number_format($share, 2).'%';
                if ($share === 0.0 && $reportTotals[$key] > 0) $detail = '<0.01%';
            }
        ?>
        <a href="<?= $h($reportUrl) ?>" target="_blank" rel="noopener" aria-description="View matching connections in a new tab">
            <span class="campaign-report-label"><?= $h($label) ?> <span aria-hidden="true">↗</span></span>
            <strong><?= number_format($reportTotals[$key]) ?></strong>
            <span class="campaign-report-detail"><?= $h($detail) ?></span>
        </a>
        <?php endforeach; ?>
    </div>
    <p class="audience-help" id="campaign-report-basis">
        <?php if ($reportTotals['delivered']): ?>
        Each card counts unique messages. Percentages use delivery receipts as the total.
        <?php else: ?>
        Percentages appear after the first delivery receipt. A missing receipt does not indicate a failed delivery.
        <?php endif; ?>
        Clicks count as opens. Open and click counts exclude known bots. Privacy settings and image blocking can affect tracking.
    </p>
<?php if(!empty($deliverySnapshot['draft']['send_time']['optimization_basis'])): ?><p><?= $h($deliverySnapshot['draft']['send_time']['optimization_basis']) ?></p><?php endif; ?>
<?php if(!empty($delivery['resend_due_at'])): ?><h3>Automatic Resend</h3><p><?= !empty($delivery['resend_created_at'])?'Resend processing started or was cancelled.':'Scheduled for '.$h(formatUserTimestamp($delivery['resend_due_at'])).' after the original delivery completes.' ?></p><?php if($canSend&&empty($delivery['resend_created_at'])&&$state!=='cancelled'): ?><form method="post" data-confirm="Cancel the pending automatic resend?"><?php $dispatchForm('campaign_runtime_operation',['version'=>$delivery['version'],'operation'=>'cancel-resend']); ?><button data-button="destructive">Cancel Automatic Resend</button></form><?php endif; ?><?php endif; ?>
</section>
<?php endif; ?>
<?php if (isset($givingResponse)) require __DIR__.'/campaign-giving.php'; ?>
<?php if($deliveryRows): ?>
<details class="campaign-delivery-card campaign-recipient-activity">
    <summary><h2>Recent Recipient Activity</h2></summary>
    <p class="audience-help">The most recent 25 recipient records. Resends have a separate receipt. Waiting rows show the next attempt time.</p>
    <div class="campaign-table-scroll">
        <table class="data-table campaign-table">
            <thead><tr><th>Connection</th><th>Status</th><th>Attempts</th><th>Details</th></tr></thead>
            <tbody>
                <?php foreach($deliveryRows as$r): ?>
                <tr>
                    <td><a href="<?= $h($url(['view'=>'contact','id'=>$r['contact_id']])) ?>">Connection #<?= (int)$r['contact_id'] ?></a></td>
                    <td><?= $h($r['state']==='uncertain'&&$r['uncertainty_reviewed_at']?'Reviewed — Outcome Unknown':\Dnr\Domain\ReferenceData::label($r['state'])) ?></td>
                    <td><?= (int)$r['attempts'] ?></td>
                    <td>
                        <?= $h($r['error_message']?:($r['accepted_at']?formatUserTimestamp($r['accepted_at'],'Y-m-d H:i:s'):($r['state']==='queued'?formatUserTimestamp($r['next_attempt_at'],'Y-m-d H:i:s'):'—'))) ?>
                        <?php if($r['uncertainty_reviewed_at']): ?><p class="audience-help">Reviewed with outcome unknown by <?= $h($r['uncertainty_reviewed_by_label']) ?> · <?= $h(formatUserTimestamp($r['uncertainty_reviewed_at'],'Y-m-d H:i:s')) ?></p><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</details>
<?php endif; ?>
<?php if($canDelete&&$deliveryUncertainReviewIds): ?>
<dialog id="campaign-uncertainty-review" class="audience-dialog"><form method="post">
<?php $dispatchForm('campaign_review_uncertain',['delivery_id'=>$delivery['id'],'recipient_ids'=>json_encode($deliveryUncertainReviewIds,JSON_THROW_ON_ERROR)]); ?>
<header class="dialog-heading"><h2>Review Uncertain Sends</h2><button type="button" data-close-dialog aria-label="Close">×</button></header>
<div class="dialog-body"><p>Mark <?= number_format(count($deliveryUncertainReviewIds)) ?> uncertain send(s) as reviewed with outcome unknown. Their original attempt details and any later receipts will be retained.</p><p>This acknowledges the queue alert for these attempts. It does not resend messages, confirm delivery, or cancel them. New uncertain sends will still require review.</p><label class="audience-check"><input type="checkbox" name="confirmed" value="1" required>I Have Reviewed These Sends and Their Delivery Outcomes Remain Unknown</label></div>
<footer class="dialog-actions"><button data-button="secondary" type="button" data-close-dialog>Keep Unreviewed</button><button class="primary">Mark Reviewed — Outcome Unknown</button></footer>
</form></dialog>
<?php endif; ?>
<dialog id="campaign-delivery-cancel" class="audience-dialog"><form method="post"><?php $dispatchForm('campaign_delivery_operation',['version'=>$delivery['version'],'operation'=>'cancel']); ?><header class="dialog-heading"><h2>Cancel Remaining Delivery?</h2><button type="button" data-close-dialog aria-label="Close">×</button></header><div class="dialog-body"><p>Waiting recipients will be cancelled. Emails already accepted by SES cannot be recalled.</p><p>If no messages have started, this email returns to Draft so you can edit or reschedule it.</p></div><footer class="dialog-actions"><button data-button="secondary" type="button" data-close-dialog>Keep Delivery</button><button data-button="destructive" class="primary">Cancel Delivery</button></footer></form></dialog>
<?php endif; ?>
