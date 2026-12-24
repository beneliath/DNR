<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable suite required.\n");

// The forwarding fixture provides an editor, a reviewer, and an unverified editor.
$taskPage = $editor($inboxPath.'&thread='.$workerThread);
preg_match('/<dialog id="inbox-reply-task-dialog".*?<\/dialog>/s', $taskPage['body'], $dialog);
preg_match('/name="operation_token" value="([a-f0-9]{32})"/', $dialog[0] ?? '', $token);
audienceHttpExpect(isset($token[1]) && str_contains($dialog[0], $addresses[0]) && !str_contains($dialog[0], $addresses[1])
    && !str_contains($dialog[0], $addresses[2]), 'Only verified Inbox staff can receive a reply assignment');
audienceHttpExpect(str_contains($dialog[0], 'name="assignment_note"') && str_contains($dialog[0], 'maxlength="'.AUDIENCE_INBOX_INTERNAL_NOTE_MAX.'"'),
    'The reply assignment dialog accepts a limited optional note');
if ($priorMode === 'smtp') {
    audienceHttpExpect(str_contains($dialog[0], 'Your team can see the assignment and note'),
        'The dialog explains who can read the assignment note before submission');
}
$assignmentNote = "Please confirm the date & time.\r\nAsk about <accessibility>.";
$assignment = ['action'=>'inbox_assign_reply', 'csrf_token'=>$inboxCsrf, 'format'=>'json', 'operation_token'=>$token[1],
    'assignment_note'=>$assignmentNote,
    'thread_id'=>$workerThread, 'message_id'=>$workerMessage, 'assigned_to'=>$ids[0], 'due_date'=>'2030-06-14', 'priority'=>'urgent'];
$assign = static fn(array $changes=[]) => $editor($inboxPath, array_replace($assignment,$changes));
audienceHttpExpect($reviewer($inboxPath, $assignment)['status']===403 && $assign(['csrf_token'=>'bad'])['status']===400,
    'Assignment requires Inbox access and CSRF');
$commentId = $ib->inboxComment($workerThread, '<p>Private task fixture note</p>');
foreach ([['assigned_to'=>''],['assigned_to'=>$ids[1]],['assigned_to'=>$ids[2]],['assigned_to'=>[$ids[0]]],
          ['assignment_note'=>['invalid']],['assignment_note'=>str_repeat('x', AUDIENCE_INBOX_INTERNAL_NOTE_MAX+1)],
          ['message_id'=>$commentId],['thread_id'=>$thread],['due_date'=>'2030-02-30'],['priority'=>'critical'],['operation_token'=>'bad']] as $bad) {
    audienceHttpExpect($assign($bad)['status']===422, 'Reject invalid assignee, message, due date, priority or save token');
}
$lookup = static fn() => $ib->all("SELECT t.* FROM follow_up_tasks t JOIN marketing_inbox_reply_tasks r ON r.task_id=t.id
    WHERE r.audience_id=? AND r.message_id=?", [$ib->audienceId,$workerMessage]);
$assignmentComments = static fn() => $ib->all("SELECT id,actor_id,body_text FROM marketing_inbox_messages
    WHERE audience_id=? AND thread_id=? AND direction='comment' AND id>?", [$ib->audienceId,$workerThread,$commentId]);
audienceHttpExpect(!$lookup() && !$assignmentComments(), 'Invalid assignments create no task or internal note');
$assigned = $assign();
if ($priorMode !== 'smtp') {
    audienceHttpExpect($assigned['status']===422 && !$lookup() && !$assignmentComments(), 'Disabled mail leaves no task or internal note');
    return;
}
$taskId = (int)(json_decode($assigned['body'],true)['task_id']??0);
audienceHttpExpect($assigned['status']===200 && $taskId>0 && (int)json_decode($assign(['assignment_note'=>'Duplicate'])['body'],true)['task_id']===$taskId,
    'Assigning twice with the same operation token returns the original task');
$comments = $assignmentComments();
$threadAfter = $ib->inboxThread($workerThread);
audienceHttpExpect(count($comments)===1 && (int)$comments[0]['actor_id']===$ib->actorId
    && (int)$threadAfter['last_message_id']===(int)$comments[0]['id'] && (int)$threadAfter['last_inbound_id']===$workerMessage
    && $comments[0]['body_text']==="Reply task assigned to forward-editor-$suffix.\nDue date: Friday, June 14, 2030 · Urgency: Urgent\n".str_replace("\r\n","\n",$assignmentNote),
    'Retrying creates one internal note with the original assignee, due date, urgency and instructions');
$history = $editor($inboxPath.'&thread='.$workerThread)['body'];
audienceHttpExpect(str_contains($history,'class="inbox-message inbox-message-comment" id="message-'.$comments[0]['id'].'"')
    && str_contains($history, 'Reply task assigned to <strong>forward-editor-'.$suffix.'</strong>.<br>Due date: Friday, June 14, 2030 · Urgency: Urgent')
    && str_contains($history, 'Please confirm the date &amp; time.<br>Ask about &lt;accessibility&gt;.'),
    'The conversation displays the assignment details and preserves multiline instructions with literal markup');
$commentAlert = $ib->one("SELECT email_checked_at FROM marketing_inbox_notifications
    WHERE audience_id=? AND message_id=? AND user_id=? AND kind='comment'", [$ib->audienceId,$comments[0]['id'],$ids[0]]);
audienceHttpExpect(!empty($commentAlert['email_checked_at']), 'The automatic comment does not queue an extra email');
$tasks = $lookup();
audienceHttpExpect($tasks[0]['title'] === $expectedTitle, 'A reply task uses the linked connection name instead of the email display name');
audienceHttpExpect(count($tasks)===1 && (int)$tasks[0]['id']===$taskId && (int)$tasks[0]['assigned_to']===$ids[0]
    && $tasks[0]['status']==='open' && $tasks[0]['priority']==='urgent' && $tasks[0]['due_date']==='2030-06-14',
    'The assigned MOED task uses the selected owner, date and urgency');
$taskPath='tasks.php?view=all&scope=everyone&task_id='.$taskId;
$taskView=$editor($taskPath);
$messageHref='href="audience.php?view=inbox&amp;reply_email='.$workerMessage.'"';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/dashboard_helpers.php';
$dashboardTasks = fetchDashboardMyTasks($ib->db, $ids[0]);
audienceHttpExpect((int)($dashboardTasks[0]['id'] ?? 0) === $taskId
    && (int)($dashboardTasks[0]['inbox_message_id'] ?? 0) === $workerMessage,
    'The assigned dashboard task keeps its original Inbox message ID');
$reviewerView=$reviewer($taskPath)['body'];
audienceHttpExpect(str_contains($taskView['body'],'class="record-link" '.$messageHref)
    && str_contains($taskView['body'], $expectedTitle) && !str_contains($reviewerView, 'Taylor Rivera')
    && str_contains($taskView['body'],'href="edit_task.php?id='.$taskId.'&amp;return_to=')
    && str_contains($taskView['body'],'Open Message in MessageMonkey')
    && str_contains($taskView['body'],'Please confirm the date &amp; time.')
    && !str_contains($taskView['body'],'SMTP forwarding fixture')
    && !str_contains($reviewerView,'reply_email=') && !str_contains($reviewerView,'Please confirm the date'),
    'Inbox staff get a message row link, a separate edit action and an assignment preview');
for ($i=1; $i<10; ++$i) $ib->inboxComment($workerThread, '<p>Later note</p>', $i===9 ? $commentId : 0);
$replyHistory = $editor($inboxPath.'&thread='.$workerThread.'&message_size=10')['body'];
audienceHttpExpect(preg_match('~class="inbox-note-parent"><a href="[^"]*message_page=2&amp;message_size=10[^"]*#message-'.$commentId.'">Re Internal Note on <time~', $replyHistory) === 1,
    'Replies to a note on an older page link to that page and its original timestamp');
$jump = $editor($inboxPath.'&reply_email='.$workerMessage.'&message_size=10');
audienceHttpExpect($jump['status']===302 && str_contains($jump['headers'],'thread='.$workerThread.'&message_size=10&message_page=2#message-'.$workerMessage),
    'The task still finds the correct page when newer messages arrive');
$alerts = $ib->all("SELECT * FROM marketing_service_mail WHERE kind='inbox-alert' AND operation_key=?", [hash('sha256','inbox-reply-task:'.$taskId)]);
audienceHttpExpect(count($alerts)===1 && $alerts[0]['state']==='queued', 'One assignment queues one email');
$alert = $alerts[0];
$payload=json_decode(\Dnr\Security\ApplicationKey::open($alert['payload_ciphertext']),true)['message'];
audienceHttpExpect($payload['inbox_reply_task_note']===str_replace("\r\n","\n",$assignmentNote)
    && $tasks[0]['details']===$payload['inbox_reply_task_note'] && !str_contains(json_encode($alert), 'Please confirm the date'),
    'The task starts with the assignment note and the notification copy remains encrypted');
$editPath='edit_task.php?id='.$taskId;
$noteField=static function(string $html): ?string {
    preg_match('/<textarea id="task-details"[^>]*>(.*?)<\/textarea>/s', $html, $field);
    return isset($field[1]) ? html_entity_decode($field[1], ENT_QUOTES, 'UTF-8') : null;
};
$editPage=$editor($editPath);
audienceHttpExpect($noteField($editPage['body'])===$tasks[0]['details'] && str_contains($editPage['body'],$messageHref)
    && str_contains($editPage['body'],'Original Message'), 'Edit separates the original message from the editable note');
$ib->write('UPDATE follow_up_tasks SET details=NULL,title=? WHERE id=?',['Reply to MessageMonkey email #'.$workerMessage,$taskId]);
audienceHttpExpect(str_contains($editor($taskPath)['body'], $expectedTitle)
    && str_contains($editor($editPath)['body'], 'value="'.$expectedTitle.'"'), 'Existing generated email titles show the connection name on the task list and edit form');
audienceHttpExpect($noteField($editor($editPath)['body'])===$tasks[0]['details'], 'A migrated task can recover its original assignment note');
foreach (['audience.php?view=inbox&reply_email='.$commentId, ''] as $editedNote) {
    $saved=$editor($editPath, ['csrf_token'=>$inboxCsrf, 'task_version'=>$lookup()[0]['updated_at'], 'save_task'=>'1',
        'title'=>'Renamed task', 'status'=>'open', 'subject'=>'general', 'assigned_to'=>$ids[0], 'due_date'=>'2030-06-14',
        'priority'=>'urgent', 'details'=>$editedNote, 'inbox_message_id'=>$commentId]);
    $afterEdit=$editor($editPath)['body'];
    audienceHttpExpect($saved['status']===302 && $lookup()[0]['details']===$editedNote && $noteField($afterEdit)===$editedNote
        && str_contains($afterEdit, 'value="Renamed task"') && str_contains($editor($taskPath)['body'], '>Renamed task</a>')
        && str_contains($afterEdit,$messageHref) && str_contains($editor($taskPath)['body'],'class="record-link" '.$messageHref)
        && $assignmentComments()[0]===$comments[0], 'Editing or clearing Notes cannot redirect the row or change the original Internal Note');
}
$rendered=audienceInboxServiceReady($ib->db, $alert, $payload);
audienceHttpExpect(str_contains($rendered['text'], $payload['inbox_reply_task_note'])
    && str_contains($rendered['html'], 'Ask about &lt;accessibility&gt;.'), 'The worker includes the assignment note in both email formats');
$legacy = $payload;
unset($legacy['inbox_reply_task_note']);
$previous=audienceInboxServiceReady($ib->db, $alert, $legacy);
audienceHttpExpect(!str_contains($previous['html'], 'Assignment Note') && !str_contains($previous['text'], 'Assignment note'),
    'Notifications queued without a note still work');
audienceHttpExpect($rendered['email']===$addresses[0] && str_contains($rendered['html'],'task_id='.$taskId)
    && str_contains($rendered['text'],'June 14, 2030') && str_contains($rendered['text'],'Urgent')
    && !str_contains($rendered['html'].$rendered['text'],'Original SMTP fixture body'), 'Task notification is personalized without including the audience email');
$ib->write('UPDATE follow_up_tasks SET assigned_to=NULL WHERE id=?',[$taskId]);
$stale=false;
try { audienceInboxServiceReady($ib->db,$alert,$payload); } catch (DomainException) { $stale=true; }
audienceHttpExpect($stale,'A removed assignment cannot notify the previous owner');
$ib->write('UPDATE follow_up_tasks SET assigned_to=? WHERE id=?',[$ids[0],$taskId]);
$ib->write('UPDATE marketing_service_mail SET next_attempt_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?',[$alert['id']]);
