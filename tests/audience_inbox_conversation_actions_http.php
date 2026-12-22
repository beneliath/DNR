<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable suite required.\n");

// Reuse the linked connection and verified editor from the SMTP forwarding fixture.
foreach (['direct', 'survey', 'contact', 'sent-only'] as $case) {
    $title = 'Conversation fixture '.$case;
    $target = $ib->inboxReceive($case === 'sent-only' ? 'direct' : $case, 0, $sender, 'Connection', $title,
        'Selected message content', hash('sha256', $title.$suffix), true);
    $messageId = (int)$ib->inboxThread($target)['last_inbound_id'];
    if ($case === 'direct') {
        $ib->write('UPDATE marketing_inbox_messages SET email_subject=NULL WHERE id=?', [$messageId]);
        $ib->inboxRecordProtonReply($target, [
            'deduplication_hash'=>random_bytes(32), 'rfc_message_id'=>'team-'.$suffix.'@example.test',
            'sender_address'=>'team@example.test', 'sender_name'=>'Team', 'subject'=>'Later reply',
        ], [], 'Outgoing response', [], gmdate('Y-m-d H:i:s',time()+10));
    } elseif ($case === 'sent-only') {
        $footer = "\n\nStop receiving one-to-one messages: https://example.test/audience_inbox_optout.php?token=".str_repeat('a',64);
        $ib->write("UPDATE marketing_inbox_messages SET direction='outbound',email_subject=NULL,sender_email='team@example.test',
            body_text=CONCAT(body_text,?) WHERE id=?", [$footer,$messageId]);
        $ib->write('UPDATE marketing_inbox_threads SET last_inbound_id=0 WHERE id=?', [$target]);
    } elseif ($case === 'contact') {
        $ib->inboxThreadOperation($target,(int)$ib->inboxThread($target)['version'],'done');
    }
    $path = $inboxPath.'&thread='.$target;
    $html = $editor($path)['body'];
    preg_match('/name="forward_key" value="([a-f0-9]{32})"/', $html, $forwardToken);
    preg_match('/<dialog id="inbox-reply-task-dialog".*?name="operation_token" value="([a-f0-9]{32})"/s', $html, $taskToken);
    audienceHttpExpect(isset($forwardToken[1], $taskToken[1]) && str_contains($html, 'data-open-dialog="inbox-forward-dialog"')
        && str_contains($html, 'data-open-dialog="inbox-reply-task-dialog"'), "Both actions are available for a linked $case conversation");
    if ($case === 'direct') {
        audienceHttpExpect(substr_count($html, 'value="'.$messageId.'" selected>Received')===2 && substr_count($html,'>Sent · ')===2,
            'Both dialogs distinguish directions and default to the received message even after a sent reply');
    }
    $selection = ['thread_id'=>$target, 'message_id'=>$messageId];
    $forward = $selection + ['forward_key'=>$forwardToken[1], 'recipient_ids'=>[$ids[0]]];
    $task = $selection + ['operation_token'=>$taskToken[1], 'assignment_note'=>'', 'due_date'=>'', 'priority'=>'normal'];
    if ($priorMode !== 'smtp') continue;
    $result = $assign($task);
    $newTask = (int)(json_decode($result['body'],true)['task_id']??0);
    audienceHttpExpect($result['status']===200 && $newTask && $post($forward)['status']===200, "Both actions submit for $case");
    $linkedTask = $ib->one("SELECT t.title,t.details,r.message_id FROM follow_up_tasks t JOIN marketing_inbox_reply_tasks r ON r.task_id=t.id
        WHERE t.id=? AND r.audience_id=?", [$newTask,$ib->audienceId]);
    audienceHttpExpect($linkedTask['title']===$expectedTitle && $linkedTask['details']==='' && (int)$linkedTask['message_id']===$messageId,
        "A $case assignment without a note leaves Notes blank and links the selected message");
    $activity = $ib->one("SELECT body_text FROM marketing_inbox_messages
        WHERE audience_id=? AND thread_id=? AND direction='comment'", [$ib->audienceId,$target]);
    audienceHttpExpect(($activity['body_text']??'')==="Reply task assigned to forward-editor-$suffix.\nNo due date · Urgency: Normal",
        "A $case assignment without a deadline or instructions still records the assignee and urgency");
    $jump = $editor($inboxPath.'&reply_email='.$messageId);
    $expectedFolder = $case === 'contact' ? 'all' : 'todo';
    audienceHttpExpect($jump['status']===302 && str_contains($jump['headers'],'status='.$expectedFolder.'&')
        && str_contains($jump['headers'],'thread='.$target.'&') && str_contains($jump['headers'],'#message-'.$messageId),
        "The $case task opens its message in To Do when available and All Conversations when done");
    $copy = $ib->one('SELECT s.* FROM marketing_inbox_forwards f JOIN marketing_service_mail s ON s.id=f.service_mail_id WHERE f.message_id=?', [$messageId]);
    $notice = $ib->one('SELECT * FROM marketing_service_mail WHERE operation_key=?', [hash('sha256','inbox-reply-task:'.$newTask)]);
    $prepare = static fn(array $job) => audienceInboxServiceReady($ib->db, $job,
        json_decode(\Dnr\Security\ApplicationKey::open($job['payload_ciphertext']),true)['message']);
    $mail = $prepare($copy);
    $notification = $prepare($notice);
    audienceHttpExpect($mail['subject']==='Fwd: '.$title && str_contains($mail['text'],'Selected message content')
        && !str_contains($mail['text'],'Outgoing response') && !str_contains($mail['text'],'audience_inbox_optout')
        && !str_contains($mail['text'], $activity['body_text'])
        && ($case!=='sent-only' || str_contains($mail['text'],'To: '.$sender))
        && str_contains($notification['text'],'task_id='.$newTask) && !str_contains($notification['text'],'Selected message content'),
        "The $case forward uses the selected body and conversation subject while the assignment keeps it private");
    if ($case === 'survey') {
        $ib->write('UPDATE marketing_inbox_threads SET contact_id=NULL WHERE id=?', [$target]);
        $unlinked = $editor($path)['body'];
        audienceHttpExpect(!str_contains($unlinked,'data-open-dialog="inbox-forward-dialog"')
            && !str_contains($unlinked,'data-open-dialog="inbox-reply-task-dialog"')
            && $post($selection+['forward_key'=>bin2hex(random_bytes(16))])['status']===422
            && $assign($selection+['operation_token'=>bin2hex(random_bytes(16))])['status']===422,
            'Unlinked conversations reject both actions even from stale forms');
        foreach ([$copy,$notice] as $job) {
            $blocked = false;
            try { $prepare($job); } catch (DomainException) { $blocked = true; }
            audienceHttpExpect($blocked, 'Dispatch rechecks the linked connection');
        }
    }
    // The loopback worker below uses its own isolated pending jobs.
    $ib->write("UPDATE marketing_service_mail SET state='accepted',delivery_started_at=UTC_TIMESTAMP() WHERE id IN (?,?)", [$copy['id'],$notice['id']]);
    audienceHttpExpect(str_contains($editor($path)['body'],'class="inbox-message-forwards"'), "Forward history appears on $case messages");
}
