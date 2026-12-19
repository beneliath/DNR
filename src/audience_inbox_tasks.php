<?php
declare(strict_types=1);

require_once __DIR__.'/follow_up_task_helpers.php';
require_once __DIR__.'/record_creation_helpers.php';

/** Create the MOED task and its one transactional notification together. */
function assignInboxReplyTask(AudienceStore $store, int $threadId, array $input): int
{
    $messageId = \Dnr\Http\RequestInput::positiveInt($input, 'message_id');
    $assignee = \Dnr\Http\RequestInput::positiveInt($input, 'assigned_to');
    if (!$messageId) throw new InvalidArgumentException('Choose a received email from this conversation.');
    if (!$assignee) throw new InvalidArgumentException('Choose a MOED user to reply.');
    $token = submittedCreationToken($input);

    return $store->transaction(function () use ($store, $threadId, $messageId, $assignee, $token, $input) {
        $existing = beginRecordCreation($store->db, $store->actorId, $token, 'task');
        if ($existing !== null) return $existing;
        $thread = $store->inboxThread($threadId, true);
        if ($thread['status'] === 'trash') throw new InvalidArgumentException('Restore the conversation before assigning a reply.');
        if (!$store->one("SELECT id FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=? AND id=?
                AND direction='inbound' AND email_subject IS NOT NULL", [$store->audienceId, $threadId, $messageId])) {
            throw new InvalidArgumentException('Choose a received email from this conversation.');
        }
        $user = $store->one("SELECT email,role FROM users WHERE id=? AND account_status='active'
            AND email_verified_at IS NOT NULL AND email<>'' FOR SHARE", [$assignee]);
        if (!$user || !canManageFollowUpTasks($user['role'])) {
            throw new InvalidArgumentException('Choose an active editor or administrator with a verified email address.');
        }
        $requirement = audienceInboxSmtpRequirement();
        if ($requirement !== null) throw new InvalidArgumentException($requirement);

        // General tasks are visible outside Inbox. Keep the private email behind Inbox access checks.
        $task = normalizeFollowUpTaskInput($store->db, [
            'title' => 'Reply to MessageMonkey email #'.$messageId,
            'details' => 'audience.php?view=inbox&reply_email='.$messageId,
            'assigned_to' => $assignee,
            'due_date' => audienceText($input, 'due_date', 10),
            'priority' => audienceText($input + ['priority'=>'normal'], 'priority', 12),
        ]);
        $taskId = insertFollowUpTask($store->db, $task, $store->actorId);
        $mailId = '<inbox-reply-task-'.bin2hex(random_bytes(24)).'@message-monkey.invalid>';
        $message = [
            'email' => audienceInboxEmail($user['email']), 'message_id' => $mailId,
            'inbox_reply_task_id' => $taskId, 'inbox_notification_user' => $assignee,
            'inbox_thread_id' => $threadId, 'inbox_email_id' => $messageId,
        ];
        $sealed = \Dnr\Security\ApplicationKey::seal(json_encode(['message'=>$message], JSON_THROW_ON_ERROR));
        $store->write("INSERT INTO marketing_service_mail
            (audience_id,kind,actor_id,actor_label,operation_key,payload_ciphertext,message_id,next_attempt_at,expires_at)
            VALUES (?,'inbox-alert',?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))",
            [$store->audienceId, $store->actorId, $store->actorLabel, hash('sha256','inbox-reply-task:'.$taskId), $sealed, $mailId]);
        completeRecordCreation($store->db, $store->actorId, $token, $taskId);
        return $taskId;
    });
}

/** Resolve the current page rather than freezing a page number when the task is created. */
function inboxReplyEmailLocation(AudienceStore $store, int $messageId, int $size): string
{
    $email = $store->one("SELECT m.thread_id,t.status,
        (SELECT COUNT(*) FROM marketing_inbox_messages newer
            WHERE newer.audience_id=m.audience_id AND newer.thread_id=m.thread_id
            AND (newer.occurred_at,newer.id) > (m.occurred_at,m.id)) AS newer_count
        FROM marketing_inbox_messages m JOIN marketing_inbox_threads t ON t.audience_id=m.audience_id AND t.id=m.thread_id
        WHERE m.audience_id=? AND m.id=? AND m.direction='inbound' AND m.email_subject IS NOT NULL",
        [$store->audienceId, $messageId]);
    if (!$email) throw new InvalidArgumentException('This email is no longer available in Inbox.');
    return 'audience.php?'.http_build_query([
        'view'=>'inbox', 'status'=>$email['status']==='trash'?'trash':'all', 'thread'=>$email['thread_id'],
        'message_size'=>$size, 'message_page'=>1 + intdiv((int)$email['newer_count'], $size),
    ]).'#message-'.$messageId;
}
