<?php
$noticePrefs=$settings['subscriber_notifications']??[];
$noticeUsers=$store->audienceNotificationUsers();
$noticeError=$error!==''&&($_POST['action']??'')==='save_audience'&&isset($_POST['notifications_present']);
?>
<h3>Subscriber Notifications</h3>
<input type="hidden" name="notifications_present" value="1">
<p class="audience-help">Daily summary emails list subscriptions, pending sign-ups and unsubscribes for the 24 hours ending at 11:11 p.m. Chicago time. The email shows the reporting window and event times in Chicago time. Each row shows lifetime giving and links to the connection profile. Individual alerts start with new activity after these preferences are saved. Imported snapshots are excluded. Summaries are queued daily, including days with no changes. Delivery may be delayed by the sending queue or provider limits.</p>
<?php foreach(['signup'=>'New Subscriptions','unsubscribe'=>'Unsubscribes','digest'=>'Daily Summary']as$kind=>$label): ?>
<label class="audience-check"><input type="checkbox" name="in_app_<?= $kind ?>" value="1"<?= ($noticeError?($_POST['in_app_'.$kind]??'')==='1':!empty($noticePrefs['in_app_'.$kind]))?' checked':'' ?>>Show <?= $h($label) ?> in the Notification Bell</label>
<label for="notification-<?= $kind ?>">Email <?= $h($label) ?> To</label>
<textarea id="notification-<?= $kind ?>" name="<?= $kind ?>_emails" rows="2" maxlength="2000" aria-describedby="notification-staff-help" placeholder="staff@example.org"><?= $h($noticeError?audienceText($_POST,$kind.'_emails',2000):implode(', ',$noticePrefs[$kind.'_emails']??[])) ?></textarea>
<?php endforeach; ?>
<p id="notification-staff-help" class="audience-help">Up to five comma-separated addresses per notification. Recipients must be active editors or administrators with verified email addresses in this account. Leave blank to disable email alerts. Email alerts use the approved MessageMonkey sender and sending controls; saving preferences does not enable sending.</p>
<?php if($noticeUsers): ?><details><summary>Eligible Staff Email Addresses</summary><ul><?php foreach($noticeUsers as$user): ?><li><?= $h($user['email']) ?></li><?php endforeach; ?></ul></details><?php else: ?><p class="audience-help">No verified staff email addresses are currently eligible.</p><?php endif; ?>
