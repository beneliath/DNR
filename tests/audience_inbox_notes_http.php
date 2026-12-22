<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') exit("Disposable suite required.\n");

// The editor also authored the outgoing email in this conversation.
$noteThread = (int)$queued['thread_id'];
$notePath = $inboxPath.'&source=direct&thread='.$noteThread.'&message_size=10&message_page=1';
$original = $ib->inboxMessages($noteThread)[0];
$ownNote = $ib->inboxComment($noteThread, '<p>Before correction</p>');
$noteVersion = fn() => (int)$ib->inboxThread($noteThread)['version'];
$noteAlerts = fn(int $id) => $ib->all('SELECT id FROM marketing_inbox_notifications WHERE audience_id=1 AND message_id=? ORDER BY id', [$id]);
$alertsBefore = $noteAlerts($ownNote);
$noteInput = ['message_id'=>$ownNote,'version'=>$noteVersion(),'thread_id'=>$noteThread,'csrf_token'=>$inboxCsrf,
    'body_html'=>'<p><strong>Corrected note</strong><script>bad()</script></p>'];
$noteMarkup = $editor($notePath)['body'];
$otherEditor = $clients['queue-editor'];
$otherView = $otherEditor($notePath);
$authorLabel = '<strong>audience-editor-'.$suffix.'</strong>';
audienceHttpExpect(str_contains($noteMarkup, 'data-inbox-comment-edit="'.$ownNote.'"')
    && substr_count($noteMarkup, 'value="inbox_comment_delete"') === 1
    && str_contains($noteMarkup, 'Internal note by') && str_contains($noteMarkup, $authorLabel)
    && str_contains($admin($notePath)['body'], 'data-inbox-comment-edit="'.$ownNote.'"')
    && !str_contains($otherView['body'], 'data-inbox-comment-edit')
    && !str_contains($otherView['body'], 'value="inbox_comment_delete"')
    && str_contains($otherView['body'], 'data-inbox-comment-reply'),
    'The author is identified and only the author and administrators get the note controls');
foreach (['inbox_comment_edit','inbox_comment_delete'] as $noteAction) {
    $request = ['action'=>$noteAction,'format'=>'json'] + $noteInput;
    audienceHttpExpect($otherEditor($notePath, ['csrf_token'=>audienceHttpCsrf($otherView),'actor_id'=>$actor,'role'=>'admin'] + $request)['status'] === 422,
        'Another editor cannot claim authorship or admin privileges');
    audienceHttpExpect($admin($notePath, ['csrf_token'=>$adminInboxCsrf,'message_id'=>$original['id']] + $request)['status'] === 422,
        'Even administrators cannot edit or delete emails as notes');
    audienceHttpExpect($editor($notePath, ['message_id'=>$original['id']] + $request)['status'] === 422,
        'An author cannot change their own outgoing email as a note');
    audienceHttpExpect($editor($inboxPath, ['thread_id'=>$tid,'version'=>$ib->inboxThread($tid)['version']] + $request)['status'] === 422,
        'Notes cannot be changed through another conversation');
    audienceHttpExpect($editor($notePath, ['csrf_token'=>'invalid'] + $request)['status'] === 400, 'Note changes require CSRF');
}
$editNote = ['action'=>'inbox_comment_edit'] + $noteInput;
audienceHttpExpect($editor($notePath, ['format'=>'json','body_html'=>'<p>&nbsp;<br></p>'] + $editNote)['status'] === 422,
    'Blank edits are rejected');
$savedNote = $editor($notePath, $editNote);
$edited = $ib->inboxMessages($noteThread)[1];
audienceHttpExpect($savedNote['status'] === 302 && str_contains($savedNote['headers'], 'source=direct')
    && str_contains($savedNote['headers'], 'message_size=10') && str_contains($savedNote['headers'], '#message-'.$ownNote)
    && (int)$edited['id'] === $ownNote && $edited['body_text'] === 'Corrected note'
    && $edited['body_html'] === '<p><strong>Corrected note</strong></p>' && $alertsBefore && $noteAlerts($ownNote) === $alertsBefore,
    'Editing keeps the note in place, sanitizes rich text and updates search without new notifications');
audienceHttpExpect($editor($notePath, ['format'=>'json'] + $editNote)['status'] === 422
    && $editor($notePath, ['format'=>'json','action'=>'inbox_comment_delete'] + $noteInput)['status'] === 422,
    'An older tab cannot overwrite or delete a revised note');
$adminEdit = $admin($notePath, ['csrf_token'=>$adminInboxCsrf,'version'=>$noteVersion(),'body_html'=>'<p>Admin correction</p>'] + $editNote);
$revised = $ib->inboxMessages($noteThread)[1];
audienceHttpExpect($adminEdit['status'] === 302 && $revised['body_text'] === 'Admin correction' && (int)$revised['actor_id'] === $actor
    && str_contains($editor($notePath)['body'], $authorLabel), 'An administrator can correct another user’s note without taking credit for it');
$adminReply = $admin($notePath, ['action'=>'inbox_comment','csrf_token'=>$adminInboxCsrf,'thread_id'=>$noteThread,
    'body_html'=>'<p>Another author</p>','parent_id'=>$ownNote]);
$childNote = (int)$ib->inboxThread($noteThread)['last_message_id'];
$replyHistory = $editor($notePath)['body'];
$parentInstant = str_replace(' ', 'T', $revised['occurred_at']).'Z';
audienceHttpExpect(str_contains($replyHistory, 'href="#message-'.$ownNote.'">Re Internal Note on <time datetime="'.$parentInstant.'"')
    && preg_match('~class="inbox-note-parent".*?class="inbox-date".*?class="inbox-clock"><svg.*?</time></a>~', $replyHistory),
    'A note reply links to the parent using its original date, clock and time');
$deleteNote = ['action'=>'inbox_comment_delete','version'=>$noteVersion()] + $noteInput;
audienceHttpExpect($adminReply['status'] === 302 && $childNote !== $ownNote
    && $editor($notePath, $deleteNote)['status'] === 302, 'The author can delete a note with replies');
$remaining = $ib->inboxMessages($noteThread);
audienceHttpExpect(count($remaining) === 2 && (int)$remaining[1]['id'] === $childNote && $remaining[1]['parent_id'] === null
    && $remaining[1]['body_text'] === 'Another author' && !$noteAlerts($ownNote) && $noteAlerts($childNote)
    && !str_contains($editor($notePath)['body'], 'class="inbox-note-parent"'),
    'Deleting a parent only removes its own notifications and keeps the other author’s reply');
$moderated = $ib->inboxComment($noteThread, '<p>Additional note</p>');
$adminDelete = $admin($notePath, ['csrf_token'=>$adminInboxCsrf,'message_id'=>$moderated,'version'=>$noteVersion()] + $deleteNote);
audienceHttpExpect($adminDelete['status'] === 302 && !$noteAlerts($moderated)
    && (int)$ib->inboxThread($noteThread)['last_message_id'] === $childNote, 'An administrator can delete another user’s note');
$removed = $admin($notePath, ['csrf_token'=>$adminInboxCsrf,'message_id'=>$childNote,'version'=>$noteVersion()] + $deleteNote);
$afterNotes = $ib->inboxThread($noteThread);
$afterHistory = $editor($notePath)['body'];
audienceHttpExpect($removed['status'] === 302 && (int)$afterNotes['last_message_id'] === (int)$original['id']
    && $afterNotes['last_activity_at'] === $original['occurred_at'] && $ib->inboxMessages($noteThread) === [$original]
    && str_contains($afterHistory, 'data-inbox-history-count>1 message</span>')
    && str_contains($afterHistory, 'id="inbox-notes-count">0</span>')
    && str_contains($afterHistory, 'id="inbox-email-count">1</span>'),
    'Deleting the latest note restores the preceding preview, time and count without changing the email');
