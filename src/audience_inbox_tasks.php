<?php
declare(strict_types=1);

require_once __DIR__.'/follow_up_task_helpers.php';
require_once __DIR__.'/record_creation_helpers.php';

/** Capture the assignment as it was made, independently of later task edits. */
function inboxReplyTaskNoteHtml(string $username, ?string $dueDate, string $priority, string $note): string
{
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $due = $escape(inboxReplyTaskDueLabel($dueDate));
    $urgency = $escape(followUpTaskPriorities()[$priority]);
    $html = '<p>Reply task assigned to <strong>'.$escape($username).'</strong>.<br>'
        .($dueDate ? 'Due date: ' : '').$due.' · Urgency: '.$urgency.'</p>';
    if ($note !== '') $html .= '<p>'.str_replace("\n", '<br>', $escape($note)).'</p>';
    return $html;
}

/** Save the MOED task, its notification and the conversation note together. */
function assignInboxReplyTask(AudienceStore $store, int $threadId, array $input): int
{
    $messageId = \Dnr\Http\RequestInput::positiveInt($input, 'message_id');
    $assignee = \Dnr\Http\RequestInput::positiveInt($input, 'assigned_to');
    if (!$messageId) throw new InvalidArgumentException('Choose a message from this conversation.');
    if (!$assignee) throw new InvalidArgumentException('Choose a MOED user to reply.');
    $token = submittedCreationToken($input);

    return $store->transaction(function () use ($store, $threadId, $messageId, $assignee, $token, $input) {
        $existing = beginRecordCreation($store->db, $store->actorId, $token, 'task');
        if ($existing !== null) return $existing;
        $thread = $store->inboxThread($threadId, true);
        $store->inboxActionMessage($thread, $messageId);
        $user = $store->one("SELECT username,email,role FROM users WHERE id=? AND account_status='active'
            AND email_verified_at IS NOT NULL AND email<>'' FOR SHARE", [$assignee]);
        if (!$user || !canManageFollowUpTasks($user['role'])) {
            throw new InvalidArgumentException('Choose an active editor or administrator with a verified email address.');
        }
        $requirement = audienceInboxSmtpRequirement();
        if ($requirement !== null) throw new InvalidArgumentException($requirement);
        $note = audienceInboxInternalNote($input['assignment_note'] ?? '');

        // Store only the handoff in Notes. The original message stays behind Inbox access checks.
        $task = normalizeFollowUpTaskInput($store->db, [
            'title' => inboxReplyTaskTitle($thread['contact']),
            'details' => $note,
            'assigned_to' => $assignee,
            'due_date' => audienceText($input, 'due_date', 10),
            'priority' => audienceText($input + ['priority'=>'normal'], 'priority', 12),
        ]);
        $taskId = insertInboxReplyTask($store, $task, $messageId);
        $mailId = '<inbox-reply-task-'.bin2hex(random_bytes(24)).'@message-monkey.invalid>';
        $message = [
            'email' => audienceInboxEmail($user['email']), 'message_id' => $mailId,
            'inbox_reply_task_id' => $taskId, 'inbox_notification_user' => $assignee,
            'inbox_thread_id' => $threadId, 'inbox_email_id' => $messageId,
        ];
        // The notification and conversation keep the original text even after task edits.
        if ($note !== '') $message['inbox_reply_task_note'] = $note;
        $sealed = \Dnr\Security\ApplicationKey::seal(json_encode(['message'=>$message], JSON_THROW_ON_ERROR));
        $store->write("INSERT INTO marketing_service_mail
            (audience_id,kind,actor_id,actor_label,operation_key,payload_ciphertext,message_id,next_attempt_at,expires_at)
            VALUES (?,'inbox-alert',?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))",
            [$store->audienceId, $store->actorId, $store->actorLabel, hash('sha256','inbox-reply-task:'.$taskId), $sealed, $mailId]);

        $comment = inboxReplyTaskNoteHtml($user['username'], $task['due_date'], $task['priority'], $note);
        // The assignment already queues its own email. Only notify the team in Inbox.
        $store->inboxComment($threadId, $comment, inAppOnly: true);
        completeRecordCreation($store->db, $store->actorId, $token, $taskId);
        return $taskId;
    });
}

/** The caller validates the selected message and holds its thread lock until commit. */
function insertInboxReplyTask(AudienceStore $store, array $task, int $messageId): int
{
    // NULL is reserved for migrated tasks whose original note may still be in their notification.
    $task['details'] ??= '';
    $taskId = insertFollowUpTask($store->db, $task, $store->actorId);
    $store->write('INSERT INTO marketing_inbox_reply_tasks (task_id,audience_id,message_id) VALUES (?,?,?)',
        [$taskId,$store->audienceId,$messageId]);
    return $taskId;
}

function inboxReplyEmailLocation(AudienceStore $store, int $messageId, int $size, int $perPage): string
{
    $email = $store->inboxReplyEmailPosition($messageId);
    return 'audience.php?'.http_build_query([
        'view'=>'inbox', 'status'=>$email['status'],
        'per_page'=>$perPage, 'page'=>1 + intdiv($email['newer_threads'], $perPage),
        'thread'=>$email['thread_id'], 'message_size'=>$size, 'message_page'=>1 + intdiv($email['newer_messages'], $size),
    ]).'#message-'.$messageId;
}
