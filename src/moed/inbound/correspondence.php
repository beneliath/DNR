<?php
declare(strict_types=1);
require_once __DIR__.'/message-monkey-replies.php';

/** The operator selects mail in Proton. An email header can never select this source. */
function protonCorrespondenceEnabled(mysqli $db): bool
{
    if (protonCorrespondenceRecipient() === null) return false;
    require_once dirname(__DIR__, 2) . '/audience_inbox.php';
    return audienceInboxInstalled($db)
        && (bool) $db->query('SELECT gateway_confirmed FROM marketing_inbox_settings WHERE audience_id=1')->fetch_column();
}

/**
 * An original may have reached Incoming Mail before someone applied the label.
 * Only take over the matching, untouched IMAP item. Other receipts (including
 * purged messages and manual dispositions) are permanent replay barriers.
 */
function claimProtonCorrespondence(mysqli $db, array $message): bool
{
    $hash = $message['deduplication_hash'];
    $receipt = inboundSyncRow($db, 'SELECT ignored_at,purged_at FROM inbound_email_import_receipts
        WHERE deduplication_hash=? FOR UPDATE', [$hash]);
    if (!$receipt) return true;
    if ($receipt['ignored_at'] !== null || $receipt['purged_at'] !== null) return false;

    if (accountMailEnabled()) {
        $row = inboundSyncRow($db, "SELECT attempts,payload FROM platform_inbound_mail
            WHERE deduplication_hash=? AND transport='imap' AND status='review' AND reviewed_by IS NULL
            AND account_key IS NULL AND payload IS NOT NULL FOR UPDATE", [$hash]);
        if (!$row) return false;
        $payload = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        if (isset($payload['manual_routing']) || platformMailDeliveryHasStarted($row, $payload)) return false;
        $original = $payload['message'];
    } else {
        $original = inboundSyncRow($db, "SELECT sender_address,subject,body_text,to_addresses,cc_addresses
            FROM inbound_email_messages WHERE deduplication_hash=? AND transport='imap'
            AND status IN ('pending','review') AND processed_by IS NULL AND processed_at IS NULL FOR UPDATE", [$hash]);
        if (!$original) return false;
        foreach (['to_addresses', 'cc_addresses'] as $field) {
            $original[$field] = inboundEmailDecodeAddressList($original[$field]);
        }
    }
    // A Message-ID collision alone cannot supersede another sender's mail.
    foreach (['sender_address', 'subject', 'body_text', 'to_addresses', 'cc_addresses'] as $field) {
        if (($original[$field] ?? null) !== $message[$field]) return false;
    }
    return true;
}

// Standard Inbox correspondence retains supported files and reports unsupported ones.
function protonCorrespondenceContent(array $message): array
{
    require_once dirname(__DIR__, 2) . '/audience_inbox_runtime.php';
    $parts = array_map(static fn(array $part): array => [
        'filename' => $part['filename'], 'content' => base64_decode($part['data_base64'], true)
    ], $message['_inbox_attachments']);
    [$message['body_text'], $attachments] = audienceInboxInboundContent($message['body_text'], $message['attachment_names'], $parts);
    [$text, $date] = protonCorrespondenceTextAndDate($message);
    return [$text, $attachments, $date];
}

function protonCorrespondenceTextAndDate(array $message): array
{
    $text = $message['body_text'];
    if (strlen($text) > AUDIENCE_INBOX_TEXT_BYTES) {
        $notice = "\n\n[Long message shortened here. The full text is available in Proton Mail.]";
        $text = mb_strcut($text, 0, AUDIENCE_INBOX_TEXT_BYTES - strlen($notice), 'UTF-8').$notice;
    }
    $date = $message['sent_at'];
    if ($date === null || strlen($date) !== 19 || $date < '1000-01-01' || $date > $message['received_at']) $date = $message['received_at'];
    return [$text, $date];
}

/** Called inside the mailbox cursor transaction, only for the separate, read-only label. */
function importProtonCorrespondence(mysqli $db, array $message): bool
{
    require_once dirname(__DIR__, 2) . '/audience_inbox_runtime.php';
    $recipient = protonCorrespondenceRecipient();
    $recipients = array_merge($message['to_addresses'], $message['cc_addresses']);
    if ($recipient === null || !in_array($recipient, $recipients, true) || $message['sender_address'] === $recipient
        || audienceInboxAutoReply($message['raw_headers'])
        || str_contains(implode(' ', $recipients), '+mm.')
        || preg_match(ACCOUNT_MAIL_MARKER_START, accountMailMessageText($message))
        || !claimProtonCorrespondence($db, $message)) {
        return false;
    }

    $auth = inboundEmailSenderAuthentication($message, true);
    $verified = $auth['trusted'] && in_array($auth['method'], ['proton-internal', 'proton-dmarc'], true);
    // A reader may apply the manual label before the automatic one has been polled.
    $target = ($verified || $auth['method'] === 'proton-spf-review')
        ? messageMonkeyReplyTarget($db, $message, lock: true, manual: true) : null;
    if ($verified && $target !== null) {
        return storeMessageMonkeyReply($db, $message, $target);
    }
    // A review still completes the manual claim below if the general mailbox
    // already retained the same original. Keep all unverified headers out.
    $review = !empty($target['review']);
    $references = $review ? $target['references'] : ($verified ? audienceInboxReferences($message['raw_headers']) : []);
    $rfc = '<'.$message['rfc_message_id'].'>';
    [$text, $attachments, $date] = protonCorrespondenceContent($message);
    $hash = $message['deduplication_hash'];
    $store = new AudienceStore($db, 1, 0, 'Inbox gateway');
    $thread = $store->inboxReceive($review ? 'email' : 'direct',
        $review ? $target['campaignRecipient'] : AUDIENCE_INBOX_PROTON_LABEL, $message['sender_address'],
        $message['sender_name'], $message['subject'], $text, bin2hex($hash), $verified, $references,
        attachments: $attachments, inTransaction: true, rfcMessageId: $verified && in_array($rfc, $references, true) ? $rfc : '',
        receivedAt: $date, protonReply: $review);

    $db->execute_query('INSERT INTO inbound_email_import_receipts (deduplication_hash, imported_at)
        VALUES (?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE imported_at=COALESCE(imported_at,UTC_TIMESTAMP())', [$hash]);
    if (accountMailEnabled()) {
        $db->execute_query("UPDATE platform_inbound_mail SET status='delivered',account_key=?,payload=NULL,
            delivered_at=UTC_TIMESTAMP(),review_reason='' WHERE deduplication_hash=? AND status='review'",
            [currentAccountKey(), $hash]);
    } else {
        $details = inboundEmailJson(['message_monkey_inbox'=>$thread, 'account'=>currentAccountKey()]);
        $db->execute_query("UPDATE inbound_email_messages SET status='processed',routing_details=?,review_reason=NULL,
            processed_at=UTC_TIMESTAMP(),last_error=NULL WHERE deduplication_hash=? AND status IN ('pending','review')",
            [$details, $hash]);
    }
    return true;
}

/** Avoid opening Sent at all until this account has a linked, trusted Proton conversation. */
function protonHasCorrespondenceThreads(mysqli $db): bool
{
    return (bool)$db->execute_query("SELECT 1 FROM marketing_inbox_threads t
        JOIN marketing_contacts c ON c.audience_id=t.audience_id AND c.id=t.contact_id
        WHERE t.audience_id=1 AND t.source='direct' AND t.source_ref=? AND t.sender_verified=1
        AND c.deleted_at IS NULL AND c.is_archived=0 AND c.email=t.sender_email LIMIT 1",
        [AUDIENCE_INBOX_PROTON_LABEL])->fetch_column();
}

/**
 * Sent is a shared mailbox. Require a one-to-one reply to a real message in exactly
 * one linked conversation. A subject, address or quoted reference alone is insufficient.
 * @return array{thread:int,references:list<string>,key:string}|null
 */
function protonSentReplyTarget(mysqli $db, array $message, bool $lock = false): ?array
{
    $from = protonCorrespondenceRecipient();
    $headers = $message['raw_headers'];
    $id = '<'.$message['rfc_message_id'].'>';
    if ($from === null || $message['sender_address'] !== $from
        || count($message['to_addresses']) !== 1 || $message['to_addresses'][0] === $from
        || $message['cc_addresses'] || preg_match('/^(?:Cc|Bcc|Resent-[^:]+):/mi', $headers)
        || preg_match_all('/^From:/mi', $headers) !== 1 || preg_match_all('/^To:/mi', $headers) !== 1
        || preg_match_all('/^Message-ID:/mi', $headers) !== 1 || !str_contains($id, '@')
        || audienceInboxReferences('Message-ID: '.$id) !== [$id] || audienceInboxAutoReply($headers)) {
        return null;
    }
    // Bridge can append its own internal Message-ID to References for mail clients.
    $references = array_values(array_diff(audienceInboxReferences($headers, includeMessageId: false), [$id]));
    if (!$references || inboundImportWasRecorded($db, $message['deduplication_hash'])) return null;

    $email = $message['to_addresses'][0];
    $contacts = $db->execute_query('SELECT id FROM marketing_contacts WHERE audience_id=1 AND LOWER(email)=?
        AND deleted_at IS NULL AND is_archived=0 LIMIT 2', [$email])->fetch_all();
    if (count($contacts) !== 1) return null;

    // Match stored Message-IDs only. References supplied by another sender cannot create a link.
    $slots = implode(',', array_fill(0, count($references), '?'));
    $threads = $db->execute_query("SELECT t.id FROM marketing_inbox_threads t
        WHERE t.audience_id=1 AND t.source='direct' AND t.source_ref=? AND t.sender_verified=1
        AND t.contact_id=? AND LOWER(t.sender_email)=?
        AND EXISTS (SELECT 1 FROM marketing_inbox_messages m
            WHERE m.audience_id=t.audience_id AND m.thread_id=t.id AND m.direction<>'comment'
            AND CAST(m.rfc_message_id AS BINARY) IN ($slots))
        LIMIT 2".($lock ? ' FOR UPDATE' : ''), [AUDIENCE_INBOX_PROTON_LABEL, $contacts[0][0], $email, ...$references])->fetch_all();
    if (count($threads) !== 1) return null;
    return ['thread'=>(int)$threads[0][0], 'references'=>$references, 'key'=>$message['deduplication_hash']];
}

/** Perform both IMAP reads outside the database transaction. Transport errors must be retried. */
function fetchProtonReply(mysqli $db, Dnr\Infrastructure\ImapClient $mailbox, int $uid, bool $incoming, ?array $donorMailbox = null): ?array
{
    $headers = $mailbox->fetchReplyHeaders($uid, $incoming, $donorMailbox !== null);
    try {
        $envelope = parseInboundEmail($headers);
    } catch (Throwable) {
        return null;
    }
    $target = $donorMailbox !== null ? protonDonorTarget($db, $envelope, $donorMailbox, $incoming)
        : ($incoming ? messageMonkeyReplyTarget($db, $envelope) : protonSentReplyTarget($db, $envelope));
    if ($target === null) return null;

    $raw = $mailbox->fetchRawMessage($uid);
    try {
        $message = $donorMailbox === null
            ? parseInboundEmail($raw, retainInboxAttachments: true)
            : parseInboundEmail($raw, textOnly: true);
        return ['target'=>$target, 'message'=>$message];
    } catch (Throwable) {
        return null;
    }
}

/** Only matched replies get a receipt. Unrelated Sent mail never enters an inbound queue or review. */
function importProtonSentReply(mysqli $db, array $message, array $expected): bool
{
    $target = protonSentReplyTarget($db, $message, lock: true);
    if ($target === null || $target !== $expected
        || preg_match(ACCOUNT_MAIL_MARKER_START, accountMailMessageText($message))) return false;

    $db->execute_query('INSERT IGNORE INTO inbound_email_import_receipts (deduplication_hash, imported_at)
        VALUES (?,UTC_TIMESTAMP())', [$target['key']]);
    if (!$db->affected_rows) return false;
    [$text, $attachments, $date] = protonCorrespondenceContent($message);
    $store = new AudienceStore($db, 1, 0, 'Proton Mail');
    $store->inboxRecordProtonReply($target['thread'], $message, $target['references'], $text, $attachments, $date);
    return true;
}
