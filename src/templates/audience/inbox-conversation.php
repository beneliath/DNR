<?php
$activeIndex=array_search($threadId,array_map('intval',array_column($list['items'],'id')),true);
$threadDraft=null;foreach($drafts as$d)if((int)$d['thread_id']===$threadId){$threadDraft=$d;break;}
$replyUrl=($threadDraft ? $url(['panel'=>'compose','draft'=>(int)$threadDraft['id']]) : '').'#inbox-reply';
$sendBlocked=!$canSend||!$readiness['ready']||$replyReasons;
$folder = $thread['folder'] ?? $thread['status'];
$noteUrl = $filterUrl(['thread'=>$threadId,'message_page'=>$messagePage,'message_size'=>$messageSize,'before'=>$before]);
$hasEditableNotes = false;
$donorReview = audienceIsDonorMail($thread);
$suggestion = $senderReview['campaign'] ?? null;
$fromProtonLabel = $thread['source'] === 'direct' && (int)($thread['source_ref'] ?? 0) === AUDIENCE_INBOX_PROTON_LABEL;
$directions=$sort==='oldest'?[-1=>'Older',1=>'Newer']:[-1=>'Newer',1=>'Older'];
?>
<header class="inbox-conversation-heading">
    <div class="inbox-conversation-topline"><span class="inbox-source-tag"><?php $icon($thread['source']); ?><?= $h($donorReview ? 'Donor Correspondence' : ($fromProtonLabel ? 'MOED Correspondence' : $sourceNames[$thread['source']])) ?></span><span class="inbox-status-tag inbox-status-<?= $h($folder) ?>"><?= $h($statusNames[$folder]) ?></span><span class="inbox-top-spacer"></span><a class="inbox-icon-button" href="<?= $h($filterUrl(['thread'=>$threadId])) ?>" aria-label="Refresh Conversation" title="Refresh"><?php $icon('refresh'); ?></a></div>
    <?php if ($senderReview && !$suggestion): ?>
        <p class="inbox-notice"><strong><?= $thread['sender_verified'] ? 'Unmatched sender.' : 'Unverified sender.' ?></strong>
            <?php if ($donorReview): ?>Linking this letter moves it to the connection’s Correspondence tab.<?php endif; ?>
            Check the sender’s identity, then choose <strong>Review Sender</strong> to <?= $senderReview['state'] === 'new' ? 'add a non-subscribed connection.' : 'see your options.' ?>
        </p>
    <?php elseif (!$suggestion && ($thread['source'] === 'email' || $fromProtonLabel) && empty($thread['sender_verified'])): ?>
        <p class="inbox-notice"><strong>Unverified sender.</strong></p>
    <?php endif; ?>
    <div class="inbox-subject-row"><h1><?= $h($thread['subject']) ?></h1><?php if (!$donorReview || $thread['status']==='trash'): ?><form method="post" class="inbox-resolve-form"><?php $form('inbox_thread',['thread_id'=>$threadId,'version'=>$thread['version']]); ?><?php if($thread['status']==='trash'): ?><button class="primary" name="operation" value="restore">Restore Conversation</button><?php else: ?><button class="<?= $thread['status']==='todo'?'primary':'' ?>" name="operation" value="<?= $thread['status']==='done'?'todo':'done' ?>"><?php $icon($thread['status']==='done'?'todo':'done'); ?><?= $thread['status']==='done'?'Reopen':'Mark Done' ?></button><?php endif; ?></form><?php endif; ?></div>
    <div class="inbox-person-row">
        <div class="inbox-person">
            <span class="inbox-avatar inbox-avatar-<?= $h($thread['source']) ?>" aria-hidden="true"><?= $h($initials($thread['sender_name']?:$thread['sender_email'])) ?></span>
            <div>
                <strong><?= $h($thread['sender_name']?:$thread['sender_email']) ?></strong>
                <span class="inbox-person-email"><?= $h($thread['sender_email']) ?></span>
            </div>
        </div>
        <div class="inbox-person-tools">
            <?php if ($thread['contact']): ?>
                <a class="inbox-connection-link" href="audience.php?view=contact&amp;id=<?= (int)$thread['contact']['id'] ?>" target="_blank" rel="noopener" title="Open connection in a new tab">View Connection <?php $icon('arrow'); ?></a>
            <?php elseif (!$suggestion): ?>
                <details class="inbox-sender-details">
                    <summary>Review Sender</summary>
                    <div>
                        <?php if (($senderReview['state'] ?? '') === 'new'): ?>
                            <p>Add <?= $h($thread['sender_email']) ?> without subscribing them to email. <?= $donorReview ? 'This files the letter on the new profile.' : 'This links the conversation and moves it to To Do.' ?></p>
                            <form method="post">
                                <?php $form('inbox_add_sender',['thread_id'=>$threadId,'version'=>$thread['version']]); ?>
                                <button data-button="secondary" type="submit">Add to Audience as Non-Subscribed</button>
                            </form>
                        <?php elseif (($senderReview['state'] ?? '') === 'archived'): ?>
                            <p>This connection is archived. Restore it in Audience before linking this conversation.</p>
                        <?php elseif (($senderReview['state'] ?? '') === 'deleted'): ?>
                            <p>This address was permanently deleted. The sender must sign up and confirm their email before you can link this conversation.</p>
                        <?php else: ?>
                            <p><?= $thread['sender_verified']?'This sender is not linked to a connection.':($donorReview ? 'This sender’s identity is unverified. Review the address before linking.' : 'This sender’s identity is unverified. Review the address before linking or replying.') ?></p>
                            <form method="post"><?php $form('inbox_link',['thread_id'=>$threadId,'version'=>$thread['version']]); ?><button data-button="secondary">Link Matching Connection</button></form>
                        <?php endif; ?>
                    </div>
                </details>
            <?php endif; ?>
            <?php if (!$donorReview): ?>
            <div class="inbox-history-switches" role="group" aria-label="Conversation Visibility">
                <?php foreach (['notes'=>$noteTotal, 'email'=>$messageTotal - $noteTotal] as $kind=>$count):
                    $label = ($kind === 'notes' ? 'Hide Internal Note' : 'Hide Email').($count === 1 ? '' : 's');
                ?>
                    <button data-button="secondary" type="button" role="switch" aria-checked="false" data-inbox-hide="<?= $kind ?>" aria-controls="inbox-history" aria-label="<?= $label ?>" aria-describedby="inbox-<?= $kind ?>-count">
                        <span class="inbox-switch-track" aria-hidden="true"><span></span></span>
                        <?= $label ?>
                        <span class="inbox-history-badge" id="inbox-<?= $kind ?>-count"><?= number_format($count) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($suggestion): ?>
        <form method="post" class="inbox-campaign-match" aria-label="Suggested Connection">
            <?php $form('inbox_confirm_campaign_reply', [
                'thread_id'=>$threadId, 'version'=>$thread['version'],
                'contact_id'=>$senderReview['id'], 'recipient_id'=>$thread['source_ref'],
            ]); ?>
            <div>
                <span class="inbox-match-label">Suggested Connection</span>
                <strong><?= $h($suggestion['name'] ?: $thread['sender_email']) ?></strong>
                <?php if ($suggestion['name']): ?><span><?= $h($thread['sender_email']) ?></span><?php endif; ?>
                <p>The address and reply references match <b><?= $h($suggestion['campaign']) ?></b>.</p>
                <small>SPF passed · DMARC none · Sender unverified</small>
            </div>
            <button type="submit" class="primary"><?php $icon('done'); ?>Confirm &amp; Link</button>
        </form>
    <?php endif; ?>
    <div class="inbox-conversation-toolbar">
        <?php if (!$donorReview): ?>
        <details class="inbox-labels-picker"><summary data-button="secondary"><?php $icon('label'); ?>Labels<?php foreach($labels as$l)if(in_array((int)$l['id'],$thread['labels'],true)): ?><span class="inbox-label-tag"><?= $h($l['name']) ?></span><?php endif; ?></summary><div class="inbox-toolbar-popover"><form method="post"><?php $form('inbox_thread',['thread_id'=>$threadId,'version'=>$thread['version'],'operation'=>'labels']); ?><?php if(!$labels): ?><p>No labels yet. <a href="<?= $h($url(['panel'=>'labels','new'=>1])) ?>">Create a Label</a></p><?php else: ?><?php foreach($labels as$l): ?><label class="inbox-check"><input type="checkbox" name="labels[]" value="<?= (int)$l['id'] ?>"<?= in_array((int)$l['id'],$thread['labels'],true)?' checked':'' ?>><?= $h($l['name']) ?></label><?php endforeach; ?><button class="primary" data-button="secondary" data-pending-reminder="thread-labels">Apply Labels</button><?php endif; ?></form></div></details>
        <form method="post"><?php $form('inbox_read',['thread_id'=>$threadId,'read'=>0]); ?><button data-button="secondary" type="submit" class="inbox-mark-unread"><?php $icon('email'); ?>Mark as Unread</button></form>
        <button data-button="secondary" type="button" class="inbox-email-action" data-inbox-add-note aria-controls="inbox-internal-note"><?php $icon('note'); ?>Add an Internal Note</button>
        <?php if($thread['status']!=='trash'): ?><a class="button inbox-email-action inbox-jump-reply" href="<?= $h($replyUrl) ?>"><?php $icon('reply-message'); ?>Reply</a><?php endif; ?>
        <?php if($forwardMessages): ?>
            <button data-button="secondary" type="button" class="inbox-email-action" data-open-dialog="inbox-forward-dialog" aria-haspopup="dialog"><?php $icon('forward'); ?>Forward Email</button>
            <button data-button="secondary" type="button" class="inbox-email-action" data-open-dialog="inbox-reply-task-dialog" aria-haspopup="dialog"><?php $icon('task'); ?>Assign Reply Task</button>
        <?php endif; ?>
        <?php endif; ?>
        <div class="inbox-thread-controls">
            <?php if($thread['status']!=='trash'): ?><form method="post"><?php $form('inbox_thread',['thread_id'=>$threadId,'version'=>$thread['version'],'operation'=>'trash']); ?><button class="action-icon-button inbox-icon-button inbox-move-to-trash" aria-label="Move to Trash" data-tooltip="Move to Trash"><?php $icon('move-to-trash'); ?></button></form><?php elseif($canDelete): ?><form method="post" data-admin-unlock-required data-confirm="Permanently delete this conversation and all its messages, drafts, and attachments from Inbox? This cannot be undone. Delivery receipts are kept."><?php $form('inbox_thread',['thread_id'=>$threadId,'version'=>$thread['version'],'operation'=>'purge']); ?><button type="submit" class="action-icon-button inbox-icon-button inbox-purge-button" data-admin-unlock-required aria-label="Permanently Delete Conversation" data-tooltip="Delete Permanently (Admin Unlock Required)"><?= actionIconSvg('delete') ?></button></form><?php endif; ?>
            <?php if ($activeIndex!==false): ?>
            <div class="inbox-thread-pager" aria-label="Conversation Navigation">
                <span><?= ($list['page']-1)*$list['per_page']+$activeIndex+1 ?> of <?= (int)$list['total'] ?></span>
                <?php foreach ($directions as $offset=>$direction):
                    $neighbor = $list['items'][$activeIndex+$offset] ?? null;
                    $adjacentId = $neighbor['id'] ?? ($offset<0 ? ($list['previousId']??null) : ($list['nextId']??null));
                    $backClass = $offset===-1 ? ' inbox-arrow-back' : '';
                    if ($adjacentId): ?>
                        <a class="inbox-icon-button<?= $backClass ?>" href="<?= $h($filterUrl(['thread'=>(int)$adjacentId,
                            'page'=>$list['page']+($neighbor ? 0 : $offset)])) ?>" aria-label="<?= $direction ?> Conversation" title="<?= $direction ?>"><?php $icon('arrow'); ?></a>
                    <?php else: ?><span class="inbox-icon-button is-disabled<?= $backClass ?>" aria-hidden="true"><?php $icon('arrow'); ?></span><?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <span class="inbox-presence" role="status" data-inbox-presence></span>
</header>
<?php if($forwardMessages): ?>
    <?php include __DIR__.'/inbox-forward-dialog.php'; ?>
    <?php include __DIR__.'/inbox-reply-task-dialog.php'; ?>
<?php endif; ?>
<div class="inbox-conversation-content">
    <?php if($messageTotal>$messageSize): ?><?php audiencePagination(['total'=>$messageTotal,'page'=>$messagePage,'size'=>$messageSize,'page_key'=>'message_page','size_key'=>'message_size','label'=>'Conversation Message Pages','params'=>['thread'=>$threadId,'page'=>$list['page'],'per_page'=>$list['per_page']??25,'before'=>$before],'url'=>$filterUrl]); ?><?php endif; ?>
    <div class="inbox-history-label"><span>Conversation History</span><span role="status" data-inbox-history-count><?= $messageCount($messageTotal) ?></span></div>
    <div class="inbox-messages" id="inbox-history">
        <?php foreach(array_reverse($messages) as$m): ?>
        <article class="inbox-message inbox-message-<?= $h($m['direction']) ?>" id="message-<?= (int)$m['id'] ?>">
            <header>
                <span class="inbox-message-author">
                    <?php if ($m['direction'] === 'comment'): ?>
                        <?php $icon('note'); ?><span>Internal note by</span>
                        <strong><?= $h(audienceInboxNoteAuthor($m)) ?></strong>
                    <?php else: ?>
                        <?php if ($m['direction'] === 'outbound') $icon('reply'); ?>
                        <strong><?= $h($m['sender_name']?:$m['sender_email']?:'Team member') ?></strong>
                        <span><?= $m['direction']==='outbound'?'Reply':'To your team' ?></span>
                    <?php endif; ?>
                </span>
                <?php $time($m['occurred_at']); ?>
            </header>
            <?php if (!empty($m['forwards'])): ?>
            <ul class="inbox-message-forwards" role="list">
                <?php foreach ($m['forwards'] as $forward): ?>
                <li>Forwarded to <strong><?= $h($forward['email']) ?></strong> · <?php if ($forward['forwarded_at'] !== null) $time($forward['forwarded_at']); else echo 'Time unavailable'; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if (!empty($m['parent_note'])):
                $parent = $m['parent_note'];
                $parentUrl = $parent['page'] === $messagePage ? '' : $filterUrl([
                    'thread'=>$threadId, 'message_page'=>$parent['page'], 'message_size'=>$messageSize, 'before'=>$before,
                ]);
            ?>
            <p class="inbox-note-parent"><a href="<?= $h($parentUrl) ?>#message-<?= (int)$m['parent_id'] ?>">Re Internal Note on <?php $time($parent['occurred_at']); ?></a></p>
            <?php endif; ?>
            <?php if (isset($teamQuotes[$m['id']])): $parts = $teamQuotes[$m['id']]; ?>
                <?php if ($parts['reply'] !== ''): ?><div class="inbox-message-text"><?= $h($parts['reply']) ?></div><?php endif; ?>
                <details class="inbox-team-quote">
                    <summary aria-label="Quoted message from your team" title="Show or hide quoted message"><span aria-hidden="true">...</span></summary>
                    <div class="inbox-message-text"><?= $h($parts['quote']) ?></div>
                </details>
                <?php if ($parts['after'] !== ''): ?><div class="inbox-message-text"><?= $h($parts['after']) ?></div><?php endif; ?>
            <?php elseif ($m['direction'] === 'inbound' || $m['proton_reply']): ?>
                <div class="inbox-message-text"><?= $h($m['body_text']) ?></div>
            <?php else: ?>
                <div class="inbox-message-html"><?= audienceDesignRichText($m['body_html']) ?></div>
            <?php endif; ?>
            <?php if ($m['proton_reply']): ?><p class="inbox-delivery">Sent via Proton Mail</p>
            <?php elseif($m['direction']==='outbound'): ?><p class="inbox-delivery">Delivery: <?= $h($m['delivery_state']??'Not queued') ?><?= ($m['delivery_state']??'')==='accepted'?' (provider accepted; delivery confirmation below)':'' ?><?php foreach($m['delivery_events']as$event): ?> · <?= $h($event['event_type'].' '.formatUserTimestamp($event['event_at'],'Y-m-d H:i:s')) ?><?php endforeach; ?><?= $m['delivery_error']?' · '.$h($m['delivery_error']):'' ?><?= ($m['delivery_state']??'')==='uncertain'?' · Acceptance is uncertain. Check the provider receipt before sending again.':'' ?></p><?php endif; ?>
            <?php if($m['attachments']): ?><ul class="inbox-message-files"><?php foreach($m['attachments']as$a): ?><li><a href="<?= $h($url(['attachment'=>(int)$a['id']])) ?>"><?php $icon('draft'); ?><span><?= $h($a['filename']) ?><small><?= (int)ceil($a['byte_size']/1024) ?> KB · Download</small></span></a></li><?php endforeach; ?></ul><?php endif; ?>
            <?php if($m['direction']==='comment'): ?>
            <div class="inbox-note-actions">
                <button data-button="tertiary" class="inbox-quiet-button" type="button" data-inbox-comment-reply="<?= (int)$m['id'] ?>"><?php $icon('reply'); ?>Reply to Note</button>
                <?php if (audienceInboxCanManageNote($m, $actor, $canDelete)): $hasEditableNotes = true; ?>
                <button data-button="tertiary" class="inbox-quiet-button" type="button" data-open-dialog="inbox-note-editor" data-inbox-comment-edit="<?= (int)$m['id'] ?>" aria-haspopup="dialog"><?php $icon('compose'); ?>Edit Note</button>
                <form method="post" action="<?= $h($noteUrl) ?>" data-confirm="Delete this internal note? Replies will stay in the conversation. This cannot be undone.">
                    <?php $form('inbox_comment_delete',['thread_id'=>$threadId,'message_id'=>$m['id'],'version'=>$thread['version']]); ?>
                    <button type="submit" class="inbox-quiet-button danger-text"><?php $icon('trash'); ?>Delete Note</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div>
    <?php if (!$donorReview): ?>
    <?php if($thread['status']!=='trash'): ?>
    <details class="inbox-reply-composer" id="inbox-reply" open>
        <summary><?php $icon('reply'); ?>Reply To <?= $h($thread['sender_name']?:$thread['sender_email']) ?></summary>
        <?php if($threadDraft): ?><div class="inbox-resume-draft"><p>You have a saved draft for this conversation.</p><a class="button primary" href="<?= $h($replyUrl) ?>">Continue Draft <?php $icon('arrow'); ?></a></div>
        <?php else: ?>
        <form method="post" class="inbox-compose-form inbox-inline-compose" data-inbox-compose data-inbox-inline>
            <?php $form('inbox_draft_save',['draft_id'=>0,'version'=>0,'thread_id'=>$threadId,'contact_id'=>$thread['contact']['id']??0,'from_name'=>$displayName,'subject'=>mb_substr('Re: '.$thread['subject'],0,250)]); ?>
            <div class="inbox-reply-recipient"><span>To: <?= $h($thread['sender_email']) ?></span><label class="sr-only" for="inbox-reply-template">Message Template</label><select id="inbox-reply-template" data-inbox-template><option value="">Insert a Template</option><?php foreach($templates as$t): ?><option value="<?= (int)$t['id'] ?>"><?= $h($t['name']) ?></option><?php endforeach; ?></select></div>
            <?php $rich('','Reply message'); ?>
            <div class="inbox-reply-footer"><span class="inbox-muted">Save a draft to add attachments.</span><div class="inbox-actions"><button data-button="secondary" name="save">Save Draft</button><button class="primary" type="button" data-inbox-send<?= $sendBlocked?' disabled':'' ?>>Send Reply <?php $icon('arrow'); ?></button><span data-inbox-save-status role="status"></span></div></div>
        </form>
        <?php endif; ?>
        <?php if($sendBlocked): ?><details class="inbox-send-explainer"><summary>Sending Unavailable · View Requirements</summary><ul><?php foreach(array_unique(array_merge($replyReasons,$readiness['reasons'],!$canSend?['Sending is unavailable in this access mode.']:[]))as$reason): ?><li><?= $h($reason) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
    </details>
    <?php else: ?><div class="inbox-trash-notice"><?php $icon('trash'); ?><p>This conversation is in Trash. Restore it to reply.</p></div><?php endif; ?>
    <details class="inbox-internal-composer" id="inbox-internal-note"><summary><?php $icon('note'); ?>Add an Internal Note <span>Visible Only to Your Team</span></summary><form method="post" class="inbox-comment-form"><?php $form('inbox_comment',['thread_id'=>$threadId,'parent_id'=>0]); ?><p class="inbox-muted">Notes stay with your team and are never emailed to the sender.</p><p data-inbox-comment-parent hidden></p><?php $rich('','Internal comment'); ?><div class="inbox-actions"><button class="primary">Add Note</button><button data-button="secondary" type="button" data-inbox-comment-cancel hidden>Cancel Note Reply</button></div></form></details>
    <?php endif; ?>
    <?php if ($hasEditableNotes): ?>
    <dialog id="inbox-note-editor" class="inbox-email-dialog" aria-labelledby="inbox-note-editor-title">
        <form method="post" action="<?= $h($noteUrl) ?>">
            <?php $form('inbox_comment_edit',['thread_id'=>$threadId,'message_id'=>0,'version'=>$thread['version']]); ?>
            <div class="dialog-heading"><h2 id="inbox-note-editor-title">Edit Internal Note</h2><button type="button" data-close-dialog aria-label="Close">×</button></div>
            <?php $rich('', 'Note'); ?>
            <p class="inbox-error" role="alert" hidden></p>
            <div class="form-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button data-pending-reminder="inbox-conversation-save-changes" type="submit" class="primary">Save Changes</button></div>
        </form>
    </dialog>
    <?php endif; ?>
</div>
