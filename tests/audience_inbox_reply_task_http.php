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
$lookup = static fn() => $ib->all("SELECT * FROM follow_up_tasks WHERE details=?", ['audience.php?view=inbox&reply_email='.$workerMessage]);
audienceHttpExpect(!$lookup(), 'Invalid assignments create no task');
$assigned = $assign();
if ($priorMode !== 'smtp') {
    audienceHttpExpect($assigned['status']===422 && !$lookup(), 'An assignment cannot promise a notification when mail is disabled');
    return;
}
$taskId = (int)(json_decode($assigned['body'],true)['task_id']??0);
audienceHttpExpect($assigned['status']===200 && $taskId>0 && (int)json_decode($assign(['assignment_note'=>'Duplicate'])['body'],true)['task_id']===$taskId,
    'Assigning twice with the same operation token returns the original task');
$tasks = $lookup();
audienceHttpExpect(count($tasks)===1 && (int)$tasks[0]['id']===$taskId && (int)$tasks[0]['assigned_to']===$ids[0]
    && $tasks[0]['status']==='open' && $tasks[0]['priority']==='urgent' && $tasks[0]['due_date']==='2030-06-14',
    'The assigned MOED task uses the selected owner, date and urgency');
$taskPath='tasks.php?view=all&scope=everyone&task_id='.$taskId;
$taskView=$editor($taskPath);
audienceHttpExpect(str_contains($taskView['body'],'href="audience.php?view=inbox&amp;reply_email='.$workerMessage.'"')
    && str_contains($taskView['body'],'Open Message in MessageMonkey')
    && !str_contains($taskView['body'],'SMTP forwarding fixture') && !str_contains($reviewer($taskPath)['body'],'Open Message in MessageMonkey'),
    'The task links to the original email only for Inbox staff without copying private content');
for ($i=1; $i<10; ++$i) $ib->inboxComment($workerThread, '<p>Later note</p>');
$jump = $editor($inboxPath.'&reply_email='.$workerMessage.'&message_size=10');
audienceHttpExpect($jump['status']===302 && str_contains($jump['headers'],'thread='.$workerThread.'&message_size=10&message_page=2#message-'.$workerMessage),
    'The task still finds the correct page when newer messages arrive');
$alerts = $ib->all("SELECT * FROM marketing_service_mail WHERE kind='inbox-alert' AND operation_key=?", [hash('sha256','inbox-reply-task:'.$taskId)]);
audienceHttpExpect(count($alerts)===1 && $alerts[0]['state']==='queued', 'One assignment queues one email');
$alert = $alerts[0];
$payload=json_decode(\Dnr\Security\ApplicationKey::open($alert['payload_ciphertext']),true)['message'];
audienceHttpExpect($payload['inbox_reply_task_note']===str_replace("\r\n","\n",$assignmentNote)
    && !str_contains(json_encode([$tasks, $alert, $taskView['body']]), 'Please confirm the date'),
    'The original note stays inside the encrypted notification and out of general task details');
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
