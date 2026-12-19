<h1>Manage Sources</h1>
<div class="inbox-source-workspace">
<section class="inbox-routing-card" aria-labelledby="inbox-routing-title">
<h2 id="inbox-routing-title">Forward Mail to Inbox</h2>
<p>Use this account’s receiving address for direct messages. Send a test from an external mailbox, such as Gmail or Outlook, and refresh this page to check receipt and sender authentication.</p>
<p>Preparing an address does not connect email sources or send an email. Test messages stay in Incoming Mail review until routing is connected.</p>
<?php if($canSources): ?>
<?php if(!$routing['configured']): ?><p class="inbox-gate">The receiving gateway is not configured for this installation. An administrator must configure its existing mailbox before preparing an address.</p>
<?php elseif($routing['address']===''): ?><form method="post"><?php $form('inbox_prepare_route'); ?><button class="primary">Prepare Receiving Address</button></form>
<?php else: ?><label>Account Receiving Address<input readonly value="<?= $h($routing['address']) ?>" aria-label="Inbox Receiving Test Address" autocomplete="off"></label>
<div class="inbox-routing-result" role="status">
<?php if($routing['verified_at']): ?><strong>Authenticated message received</strong><p>Verified by the receiving gateway on <?= $h(formatUserTimestamp($routing['verified_at'],'Y-m-d H:i:s')) ?>. You can confirm routing below, save your sources, and retry the held message from Incoming Mail.</p>
<?php elseif($routing['latest']): ?><strong>Message received — sender not verified</strong><p>The mailbox received a message on <?= $h(formatUserTimestamp($routing['latest']['received_at'],'Y-m-d H:i:s')) ?>, but the receiving provider did not authenticate its sender. It stays in review. Try a message from an external mailbox with authenticated email.</p>
<?php else: ?><strong>Waiting for a receiving test</strong><p>Send a short message to the address above. No message has been recorded for this route yet.</p><?php endif; ?>
</div><a class="audience-button" href="<?= $h($url(['panel'=>'sources'])) ?>">Refresh Receiving Status</a>
<?php endif; ?>
<?php else: ?><p>An unrestricted administrator manages receiving addresses and sources.</p><?php endif; ?>
</section>
<?php if ($canSources && isset($routing['proton_recipient'])): ?>
<section class="inbox-routing-card" aria-labelledby="inbox-proton-title">
    <h2 id="inbox-proton-title">Proton Mail Correspondence</h2>
    <p>In Proton Mail, apply the <strong>MOED Correspondence</strong> label to an original message addressed to <strong><?= $h($routing['proton_recipient']) ?></strong>. A separate Bridge files a copy in Audience Inbox. The original stays in Proton Mail. No email is forwarded.</p>
    <p>Verified senders with a matching connection appear in that profile’s Correspondence tab. Other senders go to Needs Review. Removing the label leaves the Inbox conversation in place.</p>
    <p>Reply directly to the connection from <strong><?= $h($routing['proton_recipient']) ?></strong> in Proton Mail. Your one-to-one replies appear in the same conversation automatically. Only the incoming email needs the label.</p>
    <div class="inbox-routing-result" role="status">
        <?php if (!$settings['gateway_confirmed']): ?>Confirm Email Routing below to enable label imports.
        <?php elseif ($routing['proton_checked_at']): ?>Label last checked <?= $h(formatUserTimestamp($routing['proton_checked_at'],'Y-m-d H:i:s')) ?>.
            <?php if ($routing['proton_sent_checked_at']): ?>Sent last checked <?= $h(formatUserTimestamp($routing['proton_sent_checked_at'],'Y-m-d H:i:s')) ?>.<?php endif; ?>
        <?php else: ?>Waiting for the dedicated Proton Mail Bridge to find the label.<?php endif; ?>
    </div>
</section>
<?php endif; ?>
<h2 class="inbox-sources-heading">Add Sources to Help Your Audience Reach You</h2>
<form method="post" class="inbox-settings inbox-sources-form"><?php $form('inbox_sources',['version'=>$settings['version']]); ?>
<fieldset<?= !$canSources?' disabled':'' ?>><legend class="sr-only">Inbox Sources</legend>
<section class="inbox-source-card"><div class="inbox-source-copy"><span class="inbox-source-state"><?= $settings['gateway_confirmed']?'Confirmed by administrator':'Not connected' ?></span><h2>Email Routing</h2><p>Confirm the signed receiving address reaches this account and the provider authenticates its sender. Replies remain subject to Email delivery readiness.</p></div><label class="inbox-check"><input type="checkbox" name="gateway_confirmed" value="1"<?= $settings['gateway_confirmed']?' checked':'' ?>>Confirm Routing</label></section>
<section class="inbox-source-card"><div class="inbox-source-copy"><span class="inbox-source-state"><?= $settings['gateway_confirmed']&&$settings['campaign_replies']?'Connected':'Not connected' ?></span><h2>Campaign &amp; Automation Replies</h2><p>Receive replies from new campaign and flow emails. Previously sent email keeps its original reply address.</p></div><label class="inbox-check"><input type="checkbox" name="campaign_replies" value="1"<?= $settings['campaign_replies']?' checked':'' ?>>Connect Email Replies</label></section>
<section class="inbox-source-card"><div class="inbox-source-copy"><span class="inbox-source-state"><?= $settings['survey_replies']?'Connected':'Not connected' ?></span><h2>Reply to Survey Responses</h2><p>Collect native survey responses that include an email address and an open text answer. Signed recipient links identify existing connections.</p></div><label class="inbox-check"><input type="checkbox" name="survey_replies" value="1"<?= $settings['survey_replies']?' checked':'' ?>>Connect Survey Responses</label></section>
<section class="inbox-source-card inbox-contact-source"><div class="inbox-source-copy"><span class="inbox-source-state"><?= $settings['contact_enabled']?'Connected':'Not connected' ?></span><h2>Contact Form</h2><p>Let visitors send you a message using a hosted page. Sending a message does not subscribe them to newsletters.</p></div><label class="inbox-check"><input type="checkbox" name="contact_enabled" value="1"<?= $settings['contact_enabled']?' checked':'' ?>>Enable Contact Form</label>
<details class="inbox-contact-design"><summary>Edit Contact Form</summary><?php foreach(['title'=>'Form Title','intro'=>'Introduction','button'=>'Button Text','success'=>'Success message']as$key=>$label): ?><label><?= $label ?><input name="<?= $key ?>" value="<?= $h($settings['document'][$key]) ?>" maxlength="<?= in_array($key,['intro','success'],true)?1000:120 ?>" required></label><?php endforeach; ?><?php if($settings['contact_enabled']): ?><a href="audience_inbox_contact.php?key=<?= $h($settings['contact_token']) ?>" target="_blank" rel="noopener">Open Contact Form ↗</a><?php endif; ?></details></section>
<div class="inbox-source-save"><button class="primary">Save Sources</button><p>Saving source preferences does not send any email.</p></div>
</fieldset></form>
</div>
