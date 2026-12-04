<?php

declare(strict_types=1);

require_once __DIR__ . '/reimbursement_record_helpers.php';
require_once __DIR__ . '/reimbursement_void_message.php';

/** Atomically preserve history, queue the void notices, and release the expenses. */
function voidReimbursementRequest(mysqli $conn, int $id, int $userId, bool $isAdmin, string $reason, bool $confirmed): int
{
    $reason = reimbursementSubmissionNote($reason);
    if ($reason === '') throw new InvalidArgumentException('Enter the reason for voiding this request. Everyone on the original distribution will receive it.');
    if (!$confirmed) throw new InvalidArgumentException('Confirm that this request should be voided and its expenses made available for a future request.');
    $conn->begin_transaction();
    try {
        $request = $conn->execute_query('SELECT * FROM reimbursement_requests WHERE id=? FOR UPDATE', [$id])->fetch_assoc();
        if (!$request || ((int) $request['user_id'] !== $userId && !$isAdmin)) throw new InvalidArgumentException('Only the request owner or an Admin can void this request.');
        if ((int) $request['is_archived']) throw new InvalidArgumentException('Restore this request to Active from the Requests page before voiding it.');
        // A repeated/stale confirmation must not queue duplicate notices or release a new batch.
        if ($request['status'] === 'voided') { $conn->commit(); return 0; }
        if ($request['status'] !== 'submitted') throw new InvalidArgumentException('Only a submitted request can be voided.');
        $record = reimbursementRecord($conn, $id);
        if (!$record) throw new InvalidArgumentException('The original email distribution is no longer available. This request cannot be voided automatically; contact the bookkeeper to coordinate a correction.');
        $context = $record['context'];
        $recipients = $record['recipients'];
        $seen = [];
        foreach (['to','cc','bcc'] as $type) {
            $addresses = $recipients[$type] ?? [];
            $recipients[$type] = [];
            foreach ($addresses as $address) {
                $address = normalizeAccountEmail($address);
                if (!isset($seen[$address])) { $recipients[$type][] = $address; $seen[$address] = true; }
            }
        }
        $ownerEmail = normalizeAccountEmail($context['owner']['email']);
        if (!isset($seen[$ownerEmail])) $recipients['cc'][] = $ownerEmail;
        if (!$recipients['to']) throw new InvalidArgumentException('The original request distribution is incomplete. Nothing was changed.');
        $deliveries = $conn->execute_query("SELECT id,status,delivery_started_at FROM reimbursement_email_deliveries WHERE request_id=? AND message_kind='submission' ORDER BY id FOR UPDATE", [$id])->fetch_all(MYSQLI_ASSOC);
        foreach ($deliveries as $delivery) {
            if (in_array($delivery['status'], ['pending','retry','processing'], true) && $delivery['delivery_started_at'] !== null) {
                throw new InvalidArgumentException('An original email is currently being sent. Wait for its delivery status to settle, then try voiding again.');
            }
        }
        // The SMTP-start gate checks the claim and status. A cancelled claim cannot send.
        $conn->execute_query("UPDATE reimbursement_email_deliveries SET status='cancelled',payload_ciphertext=NULL,processing_started_at=NULL,claim_token=NULL,last_error='Original request voided before this email began sending.' WHERE request_id=? AND message_kind='submission' AND status IN ('pending','retry','processing') AND delivery_started_at IS NULL", [$id]);
        $actor = reimbursementOwner($conn, $userId)['display_name'];
        $now = $conn->query('SELECT UTC_TIMESTAMP()')->fetch_row()[0];
        $message = reimbursementVoidMessage($context, $reason, $actor, formatUserTimestamp($now, 'M j, Y g:i A'));
        $notices = [];
        foreach ($recipients as $type => $addresses) foreach ($addresses as $address) {
            $approved = [...$message, 'recipient' => $address, 'reply_to' => $ownerEmail,
                'visible_recipients' => ['to' => $recipients['to'], 'cc' => $recipients['cc']]];
            $conn->execute_query("INSERT INTO reimbursement_email_deliveries (request_id,request_hash,recipient_hash,recipient_type,message_kind,attachment_key,payload_ciphertext) VALUES (?,?,?,?,'void',NULL,?)",
                [$id, $request['request_hash'], hash('sha256', $address, true), $type, \Dnr\Security\ApplicationKey::seal(json_encode($approved, JSON_THROW_ON_ERROR))]);
            $notices[(string) $conn->insert_id] = $approved;
        }
        $conn->execute_query('UPDATE reimbursement_submissions SET record_ciphertext=?,void_notice_ciphertext=? WHERE id=?',
            [\Dnr\Security\ApplicationKey::seal(json_encode($record, JSON_THROW_ON_ERROR)), \Dnr\Security\ApplicationKey::seal(json_encode(['deliveries' => $notices], JSON_THROW_ON_ERROR)), $id]);
        $conn->execute_query("UPDATE reimbursement_requests SET status='voided',voided_at=?,voided_by=?,voided_by_label=?,void_reason=?,void_expense_count=?,void_receipt_count=?,void_total_cents=? WHERE id=?",
            [$now, $userId, mb_substr($actor, 0, 160), $reason, count($context['items']), count($context['receipts']), array_sum(array_column($context['items'], 'amount_cents')), $id]);
        $conn->execute_query('DELETE FROM reimbursement_request_items WHERE request_id=?', [$id]);
        reimbursementEvent($conn, 'request', $id, 'voided', $reason, $userId);
        reimbursementEvent($conn, 'request', $id, 'void_notices_queued', count($notices) . ' notices queued to the original distribution, including the request owner. Expenses released for rebatching.', $userId);
        $conn->commit();
        return count($notices);
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
}
