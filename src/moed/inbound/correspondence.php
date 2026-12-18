<?php
declare(strict_types=1);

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
    $references = $verified ? audienceInboxReferences($message['raw_headers']) : [];
    $rfc = '<'.$message['rfc_message_id'].'>';
    $parts = array_map(static fn(array $part): array => [
        'filename' => $part['filename'], 'content' => base64_decode($part['data_base64'], true)
    ], $message['_inbox_attachments']);
    [$text, $attachments] = audienceInboxInboundContent($message['body_text'], $message['attachment_names'], $parts);
    if (strlen($text) > AUDIENCE_INBOX_TEXT_BYTES) {
        $notice = "\n\n[Long message shortened here. The full text is available in Proton Mail.]";
        $text = mb_strcut($text, 0, AUDIENCE_INBOX_TEXT_BYTES - strlen($notice), 'UTF-8').$notice;
    }
    $date = $message['sent_at'];
    if ($date === null || strlen($date) !== 19 || $date < '1000-01-01' || $date > $message['received_at']) $date = $message['received_at'];
    $hash = $message['deduplication_hash'];
    $store = new AudienceStore($db, 1, 0, 'Inbox gateway');
    $thread = $store->inboxReceive('direct', AUDIENCE_INBOX_PROTON_LABEL, $message['sender_address'],
        $message['sender_name'], $message['subject'], $text, bin2hex($hash), $verified, $references,
        attachments: $attachments, inTransaction: true, rfcMessageId: in_array($rfc, $references, true) ? $rfc : '',
        receivedAt: $date);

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
