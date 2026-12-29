<?php if($canManage && !empty($cleanedReview) && !$cleanedReview['reviewed']): ?>
<a class="audience-back" href="<?= $h($url(['archived'=>'0','status'=>['cleaned']])) ?>">← Back to Cleaned Connections</a>
<?php include __DIR__.'/person-cleaned-review.php'; ?>
<?php else: ?><a class="audience-back" href="<?= $h($url()) ?>">← Back to All Connections</a><?php endif; ?>
<?php if(!$id): include __DIR__.'/person-form.php'; else: ?>
<?php $profileName=trim(trim($contact['first_name']??'').' '.trim($contact['last_name']??'')); if($profileName==='' && $contact['email']===null) $profileName='Subsplash Donor #'.$id; $canBrief=$canManage&&aiCoachEnabled(); ?>
<?php if(!empty($linkedDonor)):
    $peerId=(int)$linkedDonor['id'];
    $peerName=trim($linkedDonor['first_name'].' '.$linkedDonor['last_name']) ?: 'Connection #'.$peerId;
?>
<section class="person-donor-link" aria-labelledby="linked-connection-title">
    <div class="person-link-icon"><?php audienceNavIcon('link'); ?></div>
    <div class="person-link-details">
        <h2 id="linked-connection-title">Linked Connection</h2>
        <div class="person-link-identity">
            <a href="<?= $h($url(['view'=>'contact','id'=>$peerId])) ?>" target="_blank" rel="noopener"
                aria-description="Open connection #<?= $peerId ?> in a new tab"><?= $h($peerName) ?> <?php audienceNavIcon('external'); ?></a>
            <span class="audience-record-state<?= $linkedDonor['is_archived']?' is-archived':'' ?>"><?= $linkedDonor['is_archived']?'Archived':'Active' ?></span>
            <span><?= $h($linkedDonor['email'] ?? 'No Email Address') ?></span>
        </div>
        <p>Thank-yous sent to either connection cover earlier gifts on both. Giving totals and email preferences stay separate.</p>
    </div>
    <?php if($canManage && $canDelete):
        $reviewUrl=$url(['view'=>'analytics','section'=>'giving','review'=>'duplicates','left'=>min($id,$peerId),'right'=>max($id,$peerId)]); ?>
        <a class="audience-button" href="<?= $h($reviewUrl) ?>" target="_blank" rel="noopener"
            aria-description="Review the approved donor link in a new tab">Review Link <?php audienceNavIcon('external'); ?></a>
    <?php endif; ?>
</section>
<?php endif; ?>
<div class="audience-person-layout">
    <aside class="audience-person-summary">
        <section class="audience-panel subtle person-marketing-card">
            <div class="person-heading">
                <?php if(isset($connectionBadges[$id])) audienceRecurringBadge($connectionBadges[$id]); ?>
                <?php if($profileName!==''): ?>
                    <h2 class="person-identity"><?= $h($profileName) ?></h2>
                <?php else: ?>
                    <h2 class="person-identity person-email" title="<?= $h($contact['email']) ?>"><?= $h($contact['email']) ?></h2>
                <?php endif; ?>
                <?php if($canBrief): ?>
                    <button type="button" class="person-briefing-trigger" data-connection-briefing="<?= (int)$id ?>" aria-label="Generate AI Connection Briefing" aria-haspopup="dialog" aria-controls="connection-briefing"<?= audienceTooltip('Generate AI Connection Briefing') ?>><?php audienceNavIcon('sparkles'); ?></button>
                <?php endif; ?>
            </div>
            <?php if($profileName!=='' && $contact['email']!==null): ?><p class="person-email" title="<?= $h($contact['email']) ?>"><?= $h($contact['email']) ?></p><?php endif; ?>
<?php $record_ref = !empty($contact['is_archived']) ? null : 'connections:' . (int) $id; include __DIR__ . '/../record_favorite.php'; ?>            <p class="audience-help">Created on <?= $h(audienceProfileDate($contact['created_at'])) ?></p><hr>
            <div class="section-title"><h3>Subscription Status <button type="button" class="marketing-info" popovertarget="marketing-status-help" aria-label="What Do These Statuses Mean?"><?php audienceNavIcon('info'); ?></button></h3><?php if($canManage): ?><button class="text-button" data-open-dialog="edit-marketing">Edit</button><?php endif; ?></div>
            <div class="person-marketing-actions">
                <details class="person-marketing-details">
                    <summary><?php audienceNavIcon('chevron'); ?><strong>Email</strong><span class="audience-status <?= $h($contact['email_status']) ?>"><?= $h(\Dnr\Domain\ReferenceData::label($contact['email_status'])) ?></span></summary>
                    <dl><dt><?= $h($marketingDetails['label']) ?></dt><dd><?php if($marketingDetails['date']!==''): ?><time datetime="<?= $h($marketingDetails['datetime']) ?>" title="<?= $h($marketingDetails['note']) ?>"><?= $h($marketingDetails['date']) ?></time><?php else: ?>Not recorded<?php endif; ?></dd><dt>Source</dt><dd><?= $h($marketingDetails['source'])?:'Not Recorded' ?></dd></dl>
                </details>
                <?php if($canManage&&$contact['email_status']==='subscribed'&&!$contact['is_archived']): ?>
                    <a class="button profile-inbox-message" href="audience.php?view=inbox&amp;panel=compose&amp;contact=<?= (int)$id ?>" target="_blank" rel="noopener" title="Opens in a New Tab">Send an Inbox Message <?php audienceNavIcon('external'); ?></a>
                <?php endif; ?>
            </div>
            <?php if($contact['is_archived']): ?><p class="audience-notice">Archived · excluded from campaigns</p><?php endif; ?>
        </section>
        <?php if($canBrief) include __DIR__.'/person-briefing.php'; ?>
        <section class="audience-panel subtle person-giving-card" aria-labelledby="person-giving-title">
            <div>
                <h3 id="person-giving-title">All-Time Giving</h3>
                <a href="<?= $h($url(['view'=>'contact','id'=>$id,'tab'=>'giving'])) ?>">View Giving History</a>
            </div>
            <p class="person-giving-total">$<?= $h(number_format((float)$givingSummary['amount'], 2)) ?> <span>USD</span></p>
        </section>
        <section class="audience-panel subtle person-details-card">
            <div class="section-title"><h3>Connection Details</h3><?php if($canManage): ?><button class="text-button" data-open-dialog="edit-details">Edit</button><?php endif; ?></div>
            <dl>
                <div><dt>First Name</dt><dd><?= $h($contact['first_name'])?:'—' ?></dd></div>
                <div><dt>Last Name</dt><dd><?= $h($contact['last_name'])?:'—' ?></dd></div>
                <?php foreach($fields as $field): $value=audienceProfileFieldValue($field,$contact['custom'][$field['id']]??''); ?>
                    <div><dt><?= $h($field['label']) ?></dt><dd><?= $value!==''?$h($value):'—' ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </section>
        <section class="audience-panel subtle person-tags-card">
            <div class="section-title"><h3>Tags</h3><a class="person-manage-tags" href="<?= $h($url(['view'=>'tags'])) ?>" target="_blank" rel="noopener">Manage Tags <?php audienceNavIcon('external'); ?></a></div>
            <div class="person-tag-list">
                <?php foreach($tags as$tag): if(!in_array((int)$tag['id'],$contact['tag_ids'],true))continue; ?>
                <span class="person-tag-chip"><span><?= $h($tag['name']) ?><?= !empty($tag['archived_at'])?' (Archived)':'' ?></span><?php if($canManage): ?><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'person_action','operation'=>'untag','id'=>$id,'version'=>$contact['version'],'tag_id'=>$tag['id']]); ?><button type="submit" aria-label="Remove Tag <?= $h($tag['name']) ?>" title="Remove tag <?= $h($tag['name']) ?>"><?php audienceNavIcon('close'); ?></button></form><?php endif; ?></span>
                <?php endforeach; ?>
                <?php if($canManage): ?><button data-button="secondary" type="button" class="person-add-tag" popovertarget="person-add-tag" aria-haspopup="dialog"><?php audienceNavIcon('plus-circle'); ?>Add Tags</button><?php elseif(!$contact['tag_ids']): ?><span class="audience-help">No tags yet.</span><?php endif; ?>
            </div>
        </section>
        <?php if($canManage):
            $availableTags = array_filter($activeTags, static fn($tag) => !in_array((int)$tag['id'], $contact['tag_ids'], true));
        ?>
        <div id="person-add-tag" class="audience-filter-panel person-tag-picker" popover="auto" role="dialog" aria-label="Add Tags" data-filter-panel>
            <?php if($availableTags): ?>
                <label class="filter-search"><?php audienceNavIcon('search'); ?><input type="search" autocomplete="off" placeholder="Search Tags" aria-label="Search Available Tags" data-filter-search></label>
            <?php endif; ?>
            <form method="post">
                <?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_profile_section','section'=>'tags','id'=>$id,'version'=>$contact['version']]); ?>
                <?php if($availableTags): ?>
                    <div class="filter-choice-scroll">
                        <?php foreach($availableTags as $tag): ?>
                            <label class="filter-option" data-filter-choice><input type="checkbox" name="tag_ids[]" value="<?= (int)$tag['id'] ?>"><span><?= $h($tag['name']) ?></span></label>
                        <?php endforeach; ?>
                        <p class="filter-empty" data-filter-empty hidden>No matching tags</p>
                    </div>
                <?php endif; ?>
                <label class="person-create-tag">New Tags<textarea name="new_tags" rows="2" maxlength="5000" placeholder="One tag per line"></textarea></label>
                <div class="person-tag-actions">
                    <button data-button="tertiary" type="button" popovertarget="person-add-tag" popovertargetaction="hide">Cancel</button>
                    <button type="submit" class="primary">Add Tags</button>
                </div>
            </form>
        </div>
        <?php endif; ?>
        <section class="audience-panel subtle person-groups-card"><div class="section-title"><h3>Groups</h3><?php if($canManage): ?><button data-button="secondary" data-open-dialog="edit-groups">Edit Groups</button><?php endif; ?></div><?php foreach($groups as$group): $chosen=array_filter($group['options'],fn($o)=>in_array((int)$o['id'],$contact['group_ids'],true));if(!$chosen)continue; ?><dl class="person-group-row"><dt><?= $h($group['name']) ?><?= !empty($group['archived_at'])?' (Archived)':'' ?></dt><dd><?= $h(implode(', ',array_column($chosen,'name'))) ?></dd></dl><?php endforeach; ?><?php if(!$contact['group_ids']): ?><p class="audience-help">No groups selected.</p><?php endif; ?></section>
        <section id="person-interaction-locations" class="audience-panel subtle person-interaction-card" aria-labelledby="person-interaction-title">
            <h3 id="person-interaction-title">Interaction Locations</h3>
            <p class="audience-help">Locations are estimated from the IP address at the time of the interaction. A current IP estimate can add city or state detail missing from an older record. Email opens, clicks, and one-click unsubscribes may come from a mail service.</p>
            <?php $estimateLookup=audienceInteractionEstimateLookup(); $locationLabels=['signup'=>'Signup Submitted','confirmed'=>'Subscription Confirmed','preferences'=>'Preferences Updated','unsubscribe'=>'Unsubscribed','survey'=>'Survey Submitted']; ?>
            <?php $foundLocation=false; foreach($locationLabels as$key=>$label): if(!isset($interactionHistory[$key]))continue; $foundLocation=true; $entry=$interactionHistory[$key]; $observed=$entry['location']; ?>
            <div class="person-interaction-entry"><strong><?= $h($label) ?></strong><p class="audience-help"><?= $h(audienceProfileDate($entry['at'])) ?></p>
                <?php include __DIR__.'/person-interaction-location.php'; ?>
            </div>
            <?php endforeach; if(!$foundLocation): ?><p>No recorded interaction locations yet.</p><?php endif; ?>
            <p class="audience-help"><a href="https://db-ip.com/" rel="noreferrer">IP geolocation by DB-IP</a></p>
        </section>
    </aside>
    <section class="audience-panel audience-person-main">
        <nav class="audience-tabs" aria-label="Connection Profile">
            <?php $profileTabCounts=[
                'notes'=>count($notes),
                'correspondence'=>$correspondence['total']??0,
                'giving'=>$givingSummary['total'],
            ]; ?>
            <?php foreach(audienceProfileTabs($canManage) as $key=>$label): ?>
                <a href="<?= $h($url(['view'=>'contact','id'=>$id,'tab'=>$key])) ?>"<?= $tab===$key?' aria-current="page"':'' ?>><?= $label ?><?= isset($profileTabCounts[$key]) ? ' '.listCountBadge((int)$profileTabCounts[$key]) : '' ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if($tab==='overview'): include __DIR__.'/person-activity.php'; ?>
        <?php elseif($tab==='notes'): ?>
            <?php if($canManage): ?><form method="post" class="audience-note-form"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_note','id'=>$id]); ?><label for="new-note">Write a Note</label><textarea id="new-note" name="body" rows="4" maxlength="10000" required><?= $h($error!==''&&($_POST['action']??'')==='save_note'&&empty($_POST['note_id'])&&is_string($_POST['body']??null)?$_POST['body']:'') ?></textarea><button data-button="secondary" data-pending-reminder="profile-add-note">Add Note</button></form><?php endif; ?>
            <h2 class="person-notes-heading">Notes</h2><?php if(!$notes): ?><p>You have not added any notes to this connection yet.</p><?php endif; ?>
            <?php foreach($notes as$note): $failedNote=$error!==''&&($_POST['action']??'')==='save_note'&&(int)($_POST['note_id']??0)===(int)$note['id']; ?><article class="audience-note" id="note-<?= (int)$note['id'] ?>"><p class="audience-help"><?= $h($note['actor_label']) ?> · <?= $h(audienceProfileDate($note['created_at'])) ?><?= $note['version']>1?' · edited':'' ?></p><p class="preserve-lines"><?= $h($note['body']) ?></p><?php if($canManage): ?><details<?= $failedNote?' open':'' ?>><summary>Edit Note</summary><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_note','id'=>$id,'note_id'=>$note['id'],'version'=>$failedNote?(int)($_POST['version']??0):$note['version']]); ?><textarea name="body" rows="4" maxlength="10000" required aria-label="Edit Note"><?= $h($failedNote&&is_string($_POST['body']??null)?$_POST['body']:$note['body']) ?></textarea><button data-button="primary" data-pending-reminder="person-save-changes">Save Changes</button></form><form method="post" data-confirm="Delete this note? This cannot be undone."><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'delete_note','id'=>$id,'note_id'=>$note['id'],'version'=>$note['version']]); ?><button class="danger-text">Delete Note</button></form></details><?php endif; ?></article><?php endforeach; ?>
        <?php elseif($tab==='correspondence' && $canManage): include __DIR__.'/person-correspondence.php'; ?>
        <?php elseif($tab==='giving'): include __DIR__.'/person-giving.php'; ?>
        <?php elseif($tab==='settings'): ?>
            <h2>Settings</h2><dl class="settings-details"><dt>Signup Source</dt><dd><?= $h($contact['source']) ?></dd><dt>Language</dt><dd><?= $h($contact['language'])?:'Not Set' ?></dd><dt>Time Zone</dt><dd><?= $h($contact['timezone'])?:'Not Set' ?></dd><dt>Last Changed</dt><dd><?= $h(audienceProfileDate($contact['updated_at'])) ?></dd></dl><?php if($canManage): ?><button data-button="secondary" data-open-dialog="edit-settings">Edit Settings</button><?php endif; ?>
        <?php else: include __DIR__.'/person-insights.php'; ?><?php endif; ?>
    </section>
</div>
<div id="marketing-status-help" class="audience-filter-panel person-status-help" popover="auto" role="dialog" aria-label="Subscription Status Information"><h3>Status</h3><dl><dt>Subscribed</dt><dd>Gave permission to receive audience email.</dd><dt>Unsubscribed</dt><dd>Opted out of audience email.</dd><dt>Non-Subscribed</dt><dd>Has not given permission to receive audience email.</dd><dt>Pending</dt><dd>Has not yet confirmed their subscription.</dd><dt>Cleaned</dt><dd>The address is suppressed after delivery problems.</dd><dt>No Email Address</dt><dd>This donor has no email address on file and cannot receive email.</dd></dl></div>
<?php if($canManage): ?><?php include __DIR__.'/profile-editors.php'; ?><dialog id="person-action"><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'person_action','id'=>$id,'version'=>$contact['version'],'operation'=>'archive']); ?><div class="dialog-heading"><h2 data-person-action-title>Update Connection</h2><button type="button" data-close-dialog aria-label="Close">×</button></div><p data-person-action-description></p><div data-person-delete-confirm hidden><label for="person-delete-word">Type DELETE to Permanently Remove Personal Data</label><input id="person-delete-word" name="confirm_text" autocomplete="off"></div><div class="form-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button class="primary" data-person-action-submit>Confirm</button></div></form></dialog><?php endif; ?>
<?php endif; ?>
