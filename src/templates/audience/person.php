<a class="audience-back" href="<?= $h($url()) ?>">← Back to All Connections</a>
<?php if(!$id): include __DIR__.'/person-form.php'; else: ?>
<div class="audience-person-layout">
    <aside class="audience-person-summary">
        <section class="audience-panel subtle person-marketing-card">
            <h2 class="person-identity"><?= $h($contact['email']) ?></h2>
            <p class="audience-help">Created on <?= $h(audienceProfileDate($contact['created_at'])) ?></p><hr>
            <div class="section-title"><h3>Subscription Status <button type="button" class="marketing-info" popovertarget="marketing-status-help" aria-label="What Do These Statuses Mean?"><span aria-hidden="true">I</span></button></h3><?php if($canManage): ?><button class="text-button" data-open-dialog="edit-marketing">Edit</button><?php endif; ?></div>
            <dl class="person-status-address"><dt>Email</dt><dd><?= $h($contact['email']) ?></dd></dl>
            <details class="person-marketing-details">
                <summary><?php audienceNavIcon('chevron'); ?><strong>Email</strong><span class="audience-status <?= $h($contact['email_status']) ?>"><?= $h(\Dnr\Domain\ReferenceData::label($contact['email_status'])) ?></span></summary>
                <dl><dt><?= $h($marketingDetails['label']) ?></dt><dd><?php if($marketingDetails['date']!==''): ?><time datetime="<?= $h($marketingDetails['datetime']) ?>" title="<?= $h($marketingDetails['note']) ?>"><?= $h($marketingDetails['date']) ?></time><?php else: ?>Not recorded<?php endif; ?></dd><dt>Source</dt><dd><?= $h($marketingDetails['source'])?:'Not Recorded' ?></dd></dl>
            </details>
            <?php if($canManage&&$contact['email_status']==='subscribed'&&!$contact['is_archived']): ?>
                <a class="button profile-inbox-message" href="audience.php?view=inbox&amp;panel=compose&amp;contact=<?= (int)$id ?>" target="_blank" rel="noopener" title="Opens in a New Tab">Send an Inbox Message <?php audienceNavIcon('external'); ?></a>
            <?php endif; ?>
            <?php if($contact['is_archived']): ?><p class="audience-notice">Archived · excluded from campaigns</p><?php endif; ?>
        </section>
        <section class="audience-panel subtle person-giving-card" aria-labelledby="person-giving-title">
            <h3 id="person-giving-title">All-Time Giving</h3>
            <p class="person-giving-total">$<?= $h(number_format((float)$givingSummary['amount'], 2)) ?> <span>USD</span></p>
            <a href="<?= $h($url(['view'=>'contact','id'=>$id,'tab'=>'giving'])) ?>">View Giving History</a>
        </section>
        <section class="audience-panel subtle person-details-card"><div class="section-title"><h3>Connection Details</h3><?php if($canManage): ?><button class="text-button" data-open-dialog="edit-details">Edit</button><?php endif; ?></div><dl><dt>First Name</dt><dd><?= $h($contact['first_name'])?:'—' ?></dd><dt>Last Name</dt><dd><?= $h($contact['last_name'])?:'—' ?></dd><?php foreach($fields as$field): $v=$contact['custom'][$field['id']]??''; ?><dt><?= $h($field['label']) ?></dt><dd><?= $h(is_array($v)?implode(', ',$v):$v)?:'—' ?></dd><?php endforeach; ?></dl></section>
        <section class="audience-panel subtle person-tags-card">
            <div class="section-title"><h3>Tags</h3><a class="person-manage-tags" href="<?= $h($url(['view'=>'tags'])) ?>" target="_blank" rel="noopener">Manage Tags <?php audienceNavIcon('external'); ?></a></div>
            <div class="person-tag-list">
                <?php foreach($tags as$tag): if(!in_array((int)$tag['id'],$contact['tag_ids'],true))continue; ?>
                <span class="person-tag-chip"><span><?= $h($tag['name']) ?><?= !empty($tag['archived_at'])?' (Archived)':'' ?></span><?php if($canManage): ?><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'person_action','operation'=>'untag','id'=>$id,'version'=>$contact['version'],'tag_id'=>$tag['id']]); ?><button type="submit" aria-label="Remove Tag <?= $h($tag['name']) ?>" title="Remove tag <?= $h($tag['name']) ?>"><?php audienceNavIcon('close'); ?></button></form><?php endif; ?></span>
                <?php endforeach; ?>
                <?php if($canManage): ?><button type="button" class="person-add-tag" popovertarget="person-add-tag" aria-haspopup="dialog"><?php audienceNavIcon('plus-circle'); ?>Add Tags</button><?php elseif(!$contact['tag_ids']): ?><span class="audience-help">No tags yet.</span><?php endif; ?>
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
                    <button type="button" popovertarget="person-add-tag" popovertargetaction="hide">Cancel</button>
                    <button type="submit" class="primary">Add Tags</button>
                </div>
            </form>
        </div>
        <?php endif; ?>
        <section class="audience-panel subtle person-groups-card"><div class="section-title"><h3>Groups</h3><?php if($canManage): ?><button data-open-dialog="edit-groups">Edit Groups</button><?php endif; ?></div><?php foreach($groups as$group): $chosen=array_filter($group['options'],fn($o)=>in_array((int)$o['id'],$contact['group_ids'],true));if(!$chosen)continue; ?><dl class="person-group-row"><dt><?= $h($group['name']) ?><?= !empty($group['archived_at'])?' (Archived)':'' ?></dt><dd><?= $h(implode(', ',array_column($chosen,'name'))) ?></dd></dl><?php endforeach; ?><?php if(!$contact['group_ids']): ?><p class="audience-help">No groups selected.</p><?php endif; ?></section>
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
            <?php foreach(audienceProfileTabs($canManage) as $key=>$label): ?>
                <a href="<?= $h($url(['view'=>'contact','id'=>$id,'tab'=>$key])) ?>"<?= $tab===$key?' aria-current="page"':'' ?>><?= $label ?><?= $key==='correspondence' ? ' '.listCountBadge($correspondence['total'] ?? 0) : '' ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if($tab==='overview'): ?>
            <form method="get" class="section-title activity-filters"><?php audienceInputs($baseForm+['view'=>'contact','id'=>$id]); ?><h2>Activity</h2><label>Filtered By <select name="activity_type" data-auto-submit><option value="">All Activity</option><?php foreach($catalog as$key=>$definition): if(!str_starts_with($key,'event:'))continue; ?><option value="<?= $h(substr($key,6)) ?>"<?= ($eventFilter??'')===substr($key,6)?' selected':'' ?>><?= $h($definition['label']) ?></option><?php endforeach; ?><?php foreach(['email_accepted'=>'Email Accepted','email_delivered'=>'Email Delivered','email_open'=>'Email Opened','email_click'=>'Email Clicked','email_hard-bounce'=>'Hard Bounce','email_soft-bounce'=>'Soft Bounce','email_complaint'=>'Complaint']+($canManage?['inbox_inbound'=>'Inbox Received','inbox_outbound'=>'Inbox Outbound','inbox_comment'=>'Inbox Comment','inbox_forward'=>'Email Forwards']:[])as$key=>$label): ?><option value="<?= $h($key) ?>"<?= ($eventFilter??'')===$key?' selected':'' ?>><?= $h($label) ?></option><?php endforeach; ?></select></label><label>Date <select name="activity_range" data-auto-submit><?php foreach([30=>'Last 30 Days',90=>'Last 90 Days']as$n=>$label): ?><option value="<?= $n ?>"<?= !($activityYear??0)&&($days??30)===$n?' selected':'' ?>><?= $label ?></option><?php endforeach; ?><?php foreach(($activityYears??[])as$year): ?><option value="year:<?= $year ?>"<?= ($activityYear??0)===$year?' selected':'' ?>><?= $year ?></option><?php endforeach; ?><option value="0"<?= !($activityYear??0)&&($days??30)===0?' selected':'' ?>>All Time</option></select></label></form>
            <div class="audience-timeline"><?php foreach($events as $event):
                $detail=audienceJson($event['details_json']);
                $eventTitle=ucfirst(str_replace(['contact','_','-'],['person',' ',' '],$event['event_type']));
                $forwardGroups=[];
                if($canManage && $event['event_type']==='inbox_forward'){
                    foreach($detail['recipients'] as $recipient){
                        $label=match($recipient['state']){
                            'accepted'=>'Forwarded To', 'queued','processing'=>'Queued For', 'failed'=>'Failed to Forward To',
                            'uncertain'=>'Acceptance Unconfirmed For', 'cancelled'=>'Forward Cancelled For', default=>'Development Copy For'
                        };
                        $forwardGroups[$label][]=$recipient['email'];
                    }
                    $eventTitle=count($forwardGroups)===1 && isset($forwardGroups['Forwarded To'])?'Email Forwarded':'Email Forward';
                } ?>
                <article><span class="activity-symbol" aria-hidden="true">○</span><div>
                    <time><?= $h(audienceProfileDate($event['created_at'])) ?></time><h3><?= $h($eventTitle) ?></h3>
                    <p class="audience-help"><?= $h($event['actor_label']?:'Account user') ?></p>
                    <?php if(!empty($detail['campaign_id'])): ?><p><a href="<?= $h($url(['view'=>'campaign-delivery','id'=>$detail['campaign_id']])) ?>"><?= $h($detail['campaign']) ?></a><?= !empty($detail['bot'])?' · Known bot activity':'' ?></p><?php endif; ?>
                    <?php if($canManage&&!empty($detail['thread_id'])): ?><p><a href="<?= $h($url(['view'=>'inbox','thread'=>$detail['thread_id']])) ?>"><?= $h(emailSubjectPreview((string)$detail['subject'])) ?></a></p><?php endif; ?>
                    <?php foreach($forwardGroups as $label=>$addresses): sort($addresses,SORT_STRING); ?><p><strong><?= $h($label) ?>:</strong> <?= $h(implode(', ',$addresses)) ?></p><?php endforeach; ?>
                    <?php if(!empty($detail['consent_note'])): ?><p><strong>Permission:</strong> <?= $h($detail['consent_note']) ?></p><?php endif; ?>
                    <?php if(isset($detail['from'],$detail['to'])): ?><p><?= $h($detail['from']) ?> → <?= $h($detail['to']) ?></p><?php endif; ?>
                    <?php if(isset($event['hard_bounce_number'])): ?><p class="audience-help">Hard bounce <?= (int)$event['hard_bounce_number'] ?> in this streak</p><?php endif; ?>
                    <?php include __DIR__.'/person-bounce-reason.php'; ?>
                    <?php if(is_array($detail['interaction_location']??null)): $observed=$detail['interaction_location']; ?>
                        <?php include __DIR__.'/person-interaction-location.php'; ?>
                        <?php if($observed&&in_array($event['event_type'],['email_open','email_click'],true)): ?><p class="audience-help">Tracked email activity may reflect a mail service or scanner's location.</p><?php endif; ?>
                    <?php endif; ?>
                </div></article>
            <?php endforeach; ?><?php if(!$events): ?><div class="audience-empty"><h3>No Activity in This Period</h3><p>Change the filters to see more history.</p></div><?php endif; ?></div>
            <?php audiencePagination(['total'=>$eventTotal,'page'=>$eventPage,'size'=>$eventSize,'page_key'=>'activity_page','size_key'=>'activity_size','label'=>'Connection Activity Pages','params'=>['view'=>'contact','id'=>$id,'tab'=>$tab,'activity_type'=>$eventFilter,'activity_days'=>$days,'activity_year'=>$activityYear??0],'url'=>$url]); ?>
        <?php elseif($tab==='notes'): ?>
            <?php if($canManage): ?><form method="post" class="audience-note-form"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_note','id'=>$id]); ?><label for="new-note">Write a Note</label><textarea id="new-note" name="body" rows="4" maxlength="10000" required><?= $h($error!==''&&($_POST['action']??'')==='save_note'&&empty($_POST['note_id'])&&is_string($_POST['body']??null)?$_POST['body']:'') ?></textarea><button data-pending-reminder="profile-add-note">Add Note</button></form><?php endif; ?>
            <h2 class="person-notes-heading">Notes</h2><?php if(!$notes): ?><p>You have not added any notes to this connection yet.</p><?php endif; ?>
            <?php foreach($notes as$note): $failedNote=$error!==''&&($_POST['action']??'')==='save_note'&&(int)($_POST['note_id']??0)===(int)$note['id']; ?><article class="audience-note" id="note-<?= (int)$note['id'] ?>"><p class="audience-help"><?= $h($note['actor_label']) ?> · <?= $h(audienceProfileDate($note['created_at'])) ?><?= $note['version']>1?' · edited':'' ?></p><p class="preserve-lines"><?= $h($note['body']) ?></p><?php if($canManage): ?><details<?= $failedNote?' open':'' ?>><summary>Edit Note</summary><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_note','id'=>$id,'note_id'=>$note['id'],'version'=>$failedNote?(int)($_POST['version']??0):$note['version']]); ?><textarea name="body" rows="4" maxlength="10000" required aria-label="Edit Note"><?= $h($failedNote&&is_string($_POST['body']??null)?$_POST['body']:$note['body']) ?></textarea><button>Save Changes</button></form><form method="post" data-confirm="Delete this note? This cannot be undone."><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'delete_note','id'=>$id,'note_id'=>$note['id'],'version'=>$note['version']]); ?><button class="danger-text">Delete Note</button></form></details><?php endif; ?></article><?php endforeach; ?>
        <?php elseif($tab==='correspondence' && $canManage): include __DIR__.'/person-correspondence.php'; ?>
        <?php elseif($tab==='giving'): include __DIR__.'/person-giving.php'; ?>
        <?php elseif($tab==='settings'): ?>
            <h2>Settings</h2><dl class="settings-details"><dt>Signup Source</dt><dd><?= $h($contact['source']) ?></dd><dt>Language</dt><dd><?= $h($contact['language'])?:'Not Set' ?></dd><dt>Time Zone</dt><dd><?= $h($contact['timezone'])?:'Not Set' ?></dd><dt>Last Changed</dt><dd><?= $h(audienceProfileDate($contact['updated_at'])) ?></dd></dl><?php if($canManage): ?><button data-open-dialog="edit-settings">Edit Settings</button><?php endif; ?>
        <?php else: include __DIR__.'/person-insights.php'; ?><?php endif; ?>
    </section>
</div>
<div id="marketing-status-help" class="audience-filter-panel person-status-help" popover="auto" role="dialog" aria-label="Subscription Status Information"><h3>Status</h3><dl><dt>Subscribed</dt><dd>Gave permission to receive audience email.</dd><dt>Unsubscribed</dt><dd>Opted out of audience email.</dd><dt>Non-Subscribed</dt><dd>Has not given permission to receive audience email.</dd><dt>Pending</dt><dd>Has not yet confirmed their subscription.</dd><dt>Cleaned</dt><dd>The address is suppressed after delivery problems.</dd></dl></div>
<?php if($canManage): ?><?php include __DIR__.'/profile-editors.php'; ?><dialog id="person-action"><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'person_action','id'=>$id,'version'=>$contact['version'],'operation'=>'archive']); ?><div class="dialog-heading"><h2 data-person-action-title>Update Connection</h2><button type="button" data-close-dialog aria-label="Close">×</button></div><p data-person-action-description></p><div data-person-delete-confirm hidden><label for="person-delete-word">Type DELETE to Permanently Remove Personal Data</label><input id="person-delete-word" name="confirm_text" autocomplete="off"></div><div class="form-actions"><button class="primary" data-person-action-submit>Confirm</button><button type="button" data-close-dialog>Cancel</button></div></form></dialog><?php endif; ?>
<?php endif; ?>
