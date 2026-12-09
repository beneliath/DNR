<?php
declare(strict_types=1);

const TASK_NOTIFICATION_REVIEW_COLUMNS = 'id,user_id,notification_type,digest_date,status,attempts,smtp_message_id,
    delivery_started_at,sent_at,last_error,updated_at,reconciled_at,reconciled_by,reconciled_by_label,reconciliation_outcome,reconciliation_note';

/** Optimistic concurrency proof for the exact attempt and review shown to the administrator. */
function taskNotificationReviewProof(array $row): string
{
    $values = [];
    foreach (explode(',', str_replace(["\n", ' '], '', TASK_NOTIFICATION_REVIEW_COLUMNS)) as $column) {
        // Prepared and unprepared mysqli results use different numeric PHP types.
        $values[$column] = isset($row[$column]) ? (string) $row[$column] : null;
    }
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
}

function taskNotificationReviewRows(mysqli $db): array
{
    return $db->query('SELECT ' . TASK_NOTIFICATION_REVIEW_COLUMNS . " FROM notification_outbox
        WHERE status='delivery_uncertain' OR reconciled_at IS NOT NULL
        ORDER BY (status='delivery_uncertain' AND reconciled_at IS NULL) DESC,id DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);
}

/** Records evidence only. Unknown outcomes stay uncertain and can later be confirmed accepted. */
function reconcileTaskNotification(mysqli $db, int $id, string $proof, int $actorId,
    string $outcome, string $note, string $providerTime = ''): void
{
    if (isRestrictedDemoSession()) throw new DomainException('Task notification reconciliation requires an unrestricted administrator.');
    $note = trim($note);
    if ($id < 1 || !preg_match('/\A[0-9a-f]{64}\z/D', $proof)) throw new InvalidArgumentException('Reload the notification before reviewing it.');
    if (!in_array($outcome, ['accepted', 'unknown'], true)) throw new InvalidArgumentException('Choose the reviewed delivery outcome.');
    if ($note === '' || mb_strlen($note, 'UTF-8') > 500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $note)) throw new InvalidArgumentException('Enter a review note or provider reference of up to 500 characters.');
    $acceptedAt = null;
    if ($providerTime !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $providerTime, new DateTimeZone('UTC'));
        if ($outcome !== 'accepted' || !$date || $date->format('Y-m-d\TH:i:s') !== $providerTime || $date->getTimestamp() > time() + 300) throw new InvalidArgumentException('Enter a valid provider acceptance time in UTC, or leave it blank.');
        $acceptedAt = $date->format('Y-m-d H:i:s');
    }
    $db->begin_transaction();
    try {
        $actor = $db->execute_query('SELECT username,role,account_status FROM users WHERE id=? FOR SHARE', [$actorId])->fetch_assoc();
        if (!$actor || $actor['role'] !== 'admin' || $actor['account_status'] !== 'active') throw new DomainException('An active administrator must review task notifications.');
        $row = $db->execute_query('SELECT ' . TASK_NOTIFICATION_REVIEW_COLUMNS . ' FROM notification_outbox WHERE id=? FOR UPDATE', [$id])->fetch_assoc();
        if (!$row || $row['status'] !== 'delivery_uncertain' || !hash_equals(taskNotificationReviewProof($row), $proof)) throw new InvalidArgumentException('This notification changed or was already resolved. Reload before reviewing it.');
        if ($outcome === 'unknown' && $row['reconciled_at'] !== null) throw new InvalidArgumentException('This unknown outcome has already been reviewed.');
        if ($acceptedAt !== null && $row['delivery_started_at'] !== null && $acceptedAt < $row['delivery_started_at']) throw new InvalidArgumentException('Provider acceptance cannot precede this delivery attempt.');
        $acceptSql = $outcome === 'accepted' ? "status='sent',sent_at=?,payload_ciphertext=NULL," : '';
        $db->execute_query("UPDATE notification_outbox SET {$acceptSql}
            reconciled_at=UTC_TIMESTAMP(),reconciled_by=?,reconciled_by_label=?,reconciliation_outcome=?,reconciliation_note=? WHERE id=?",
            [...($outcome === 'accepted' ? [$acceptedAt] : []),$actorId,$actor['username'],$outcome,$note,$id]);
        $details = 'Outcome: ' . $outcome . '; Message-ID: ' . ($row['smtp_message_id'] ?? 'unavailable')
            . '; provider time UTC: ' . ($acceptedAt ?? 'not recorded') . '; no resend.';
        $audit = ['event_category'=>'maintenance','event_type'=>'task_notification_reconciled',
            'actor_user_id'=>$actorId,'actor_username'=>$actor['username'],'entity_type'=>'notification_outbox','entity_id'=>$id,
            'entity_label'=>'Daily task digest ' . $row['digest_date']];
        if (!recordAuditEvent($db, $audit + ['details'=>mb_strcut($details,0,255,'UTF-8')])) throw new RuntimeException('The reconciliation audit could not be recorded.');
        // Preserve every evidence byte even if a later receipt supersedes an unknown review.
        // Audit details are limited to 255 bytes by the shared writer.
        for ($part = 1, $remaining = $note; $remaining !== ''; $part++) {
            $chunk = mb_strcut($remaining, 0, 220, 'UTF-8');
            $remaining = substr($remaining, strlen($chunk));
            if (!recordAuditEvent($db, array_replace($audit, ['event_type'=>'task_notification_review_evidence',
                'details'=>'Evidence ' . $part . ': ' . $chunk]))) throw new RuntimeException('The reconciliation evidence could not be recorded.');
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}
