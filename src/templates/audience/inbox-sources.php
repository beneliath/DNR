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
    <p>Use <strong>Send Reply</strong> in MessageMonkey to keep the conversation together. With <?= $h($routing['proton_recipient']) ?> as your sending address, MessageMonkey uses it for both From and Reply-To.</p>
    <details>
        <summary>Set Up Automatic Reply Tracking</summary>
        <p>In Proton Mail, create the <strong>MessageMonkey Replies</strong> label if needed. Under Settings → All settings → Filters, add this Sieve filter for new mail or replace the existing MessageMonkey filter. Keep the separate MOED Correspondence label for messages you select yourself.</p>
        <pre style="white-space:pre-wrap;overflow-wrap:anywhere"><code>require ["fileinto", "include", "environment", "variables", "relational", "comparator-i;ascii-numeric", "spamtest"];

if allof (environment :matches "vnd.proton.spam-threshold" "*",
          spamtest :value "ge" :comparator "i;ascii-numeric" "${1}") {
    return;
}

if allof (
    address :is "To" <?= $h(json_encode($routing['proton_recipient'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) ?>,
    address :count "eq" :comparator "i;ascii-numeric" "To" "1",
    not address :is "From" <?= $h(json_encode($routing['proton_recipient'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) ?>,
    not exists "Cc",
    not exists "Bcc",
    anyof (
        header :contains "In-Reply-To" [".amazonses.com&gt;", "@amazonses.com&gt;"],
        allof (
            not exists "In-Reply-To",
            header :contains "References" "@replies.message-monkey.invalid&gt;",
            header :contains "References" [".amazonses.com&gt;", "@amazonses.com&gt;"]
        )
    )
) {
    fileinto "MessageMonkey Replies";
}</code></pre>
        <p>Proton may label replies to other Amazon SES emails. MessageMonkey checks sender authentication and the original delivery before reading the message body. If a mail app drops the tracking reference, a verified direct reply can still reopen the conversation in To Do. Use MOED Correspondence to file older or unmatched replies manually.</p>
        <p>When SPF passes and DMARC returns none, an exact match on sender address, delivery ID and campaign tracking reference appears in Needs Review. Check the suggested connection before choosing <strong>Confirm &amp; Link</strong>.</p>
    </details>
    <div class="inbox-routing-result" role="status">
        <?php if (!$settings['gateway_confirmed']): ?>Confirm Email Routing below to enable label imports.
        <?php else: ?>
            <?php if ($routing['proton_replies_checked_at']): ?>MessageMonkey Replies last checked <?= $h(formatUserTimestamp($routing['proton_replies_checked_at'],'Y-m-d H:i:s')) ?>.
            <?php else: ?>Waiting for the MessageMonkey Replies label.<?php endif; ?>
            <?php if ($routing['proton_checked_at']): ?>MOED Correspondence last checked <?= $h(formatUserTimestamp($routing['proton_checked_at'],'Y-m-d H:i:s')) ?>.
            <?php else: ?>Waiting for the MOED Correspondence label.<?php endif; ?>
            <?php if ($routing['proton_sent_checked_at']): ?>Sent last checked <?= $h(formatUserTimestamp($routing['proton_sent_checked_at'],'Y-m-d H:i:s')) ?>.<?php endif; ?>
            <?php foreach ($routing['donor_checks'] as $folder=>$checked): ?>
                <p><?= $h($folder) ?> · <?= $checked ? 'Last checked '.$h(formatUserTimestamp($checked,'Y-m-d H:i:s')) : 'Awaiting first successful check' ?></p>
            <?php endforeach; ?>
        <?php endif; ?>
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
<div class="inbox-source-save"><button data-pending-reminder="inbox-sources-save-sources" class="primary">Save Sources</button><p>Saving source preferences does not send any email.</p></div>
</fieldset></form>
</div>
