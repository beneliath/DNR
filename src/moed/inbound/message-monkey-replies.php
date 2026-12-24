<?php
declare(strict_types=1);

/**
 * Only trusted senders may join conversations. An SPF-only campaign candidate
 * must match both delivery references and goes to a separate, unlinked review.
 * Check before PEEK[] and again in the mailbox checkpoint transaction.
 *
 * @return array{thread:int,campaignRecipient:int,contact:int,key:string,references:list<string>,review?:true}|null
 */
function messageMonkeyReplyTarget(mysqli $db, array $message, bool $lock = false, bool $manual = false): ?array
{
    require_once dirname(__DIR__, 2).'/audience_inbox_runtime.php';
    $address = protonCorrespondenceRecipient();
    $sender = $message['sender_address'];
    $headers = $message['raw_headers'];
    $ownId = '<'.$message['rfc_message_id'].'>';
    if ($address === null || $sender === $address || $message['to_addresses'] !== [$address]
        || $message['cc_addresses'] || preg_match('/^(?:Cc|Bcc|Resent-[^:]+):/mi', $headers)
        || preg_match_all('/^From:/mi', $headers) !== 1 || preg_match_all('/^To:/mi', $headers) !== 1
        || preg_match_all('/^Message-ID:/mi', $headers) !== 1 || !str_contains($ownId, '@')
        || audienceInboxReferences('Message-ID: '.$ownId) !== [$ownId] || audienceInboxAutoReply($headers)) {
        return null;
    }
    $auth = inboundEmailSenderAuthentication($message, true);
    $review = $auth['method'] === 'proton-spf-review';
    if (!$review && (!$auth['trusted'] || !in_array($auth['method'], ['proton-internal','proton-dmarc'], true))) return null;

    // A new reply to unrelated mail must not inherit an old match deeper in the chain.
    $parent = null;
    $parentFields = inboundEmailHeaderValues($headers, 'In-Reply-To');
    if ($parentFields) {
        $parents = audienceInboxReferences('In-Reply-To: '.$parentFields[0], includeMessageId: false);
        if (count($parentFields) !== 1 || count($parents) !== 1) return null;
        $parent = $parents[0];
    }
    $ids = $markers = [];
    foreach (audienceInboxReferences($headers, includeMessageId: false) as $ref) {
        if (preg_match('/^<[a-f0-9]{40}@replies\.message-monkey\.invalid>$/D', $ref)) $markers[$ref] = true;
        if ($ref !== $ownId && preg_match('/^<([a-z0-9-]{1,256})@(?:[a-z0-9-]{1,40}\\.)?amazonses\\.com>$/iD', $ref, $match)) {
            $ids[$ref] = $match[1];
        }
    }
    if (!$ids || ($parent !== null && !isset($ids[$parent]))) return null;
    if ($review) {
        // No ancestor fallback, extra references or relaxed manual-label rules.
        $fields = inboundEmailHeaderValues($headers, 'References');
        if ($parent === null || $parentFields[0] !== $parent || count($fields) !== 1
            || count($ids) !== 1 || count($markers) !== 1) return null;
        $chain = preg_split('/[ \t]+/', $fields[0]);
        $marker = array_key_first($markers);
        if ($chain !== [$marker, $parent] && $chain !== [$marker]) return null;
    }
    $unmarked = !$manual && !$markers;
    if ($unmarked) {
        // A client may drop our marker. Require a single explicit SES parent, never an
        // ancestor alone or a malformed marker skipped by the bounded reference parser.
        $references = inboundEmailHeaderValues($headers, 'References');
        if ($parent === null || $parentFields[0] !== $parent || count($references) > 1
            || stripos($references[0] ?? '', '@replies.message-monkey.invalid') !== false) return null;
    }
    if (!protonCorrespondenceEnabled($db)) return null;
    // An explicit label can claim an untouched general-mail item. Never bypass an
    // earlier filing, manual decision, purge or mismatched message body.
    if (inboundImportWasRecorded($db, $message['deduplication_hash'])
        && !($manual && $review && claimProtonCorrespondence($db, $message))) return null;

    $share = $lock ? ' FOR SHARE' : '';
    $contacts = $db->execute_query('SELECT id,email FROM marketing_contacts WHERE audience_id=1
        AND email=? AND deleted_at IS NULL AND is_archived=0 LIMIT 2'.$share, [$sender])->fetch_all();
    if (count($contacts) !== 1 || ($review && strtolower($contacts[0][1]) !== $sender)) return null;
    $contact = (int)$contacts[0][0];
    $parameters = [$contact, audienceDispatchEmailHash($sender), ...array_values($ids)];
    $slots = implode(',', array_fill(0, count($ids), '?'));
    $personal = $db->execute_query("SELECT t.id AS thread,m.rfc_message_id AS message_id,s.provider_message_id,s.provider_region
        FROM marketing_inbox_threads t
        JOIN marketing_inbox_messages m ON m.audience_id=t.audience_id AND m.thread_id=t.id
        JOIN marketing_service_mail s ON s.audience_id=m.audience_id AND s.id=m.service_mail_id
        JOIN marketing_inbox_routes rt ON rt.audience_id=t.audience_id AND rt.source='thread'
            AND rt.reference_id=t.id AND rt.enabled=1
        WHERE t.audience_id=1 AND t.contact_id=s.contact_id AND s.contact_id=? AND s.recipient_hash=?
            AND s.provider_message_id IN ($slots) AND s.kind='inbox' AND s.state='accepted'
            AND t.sender_email=? AND m.direction='outbound' AND m.sender_email=? AND m.rfc_message_id LIKE '<mm-reply-%'".$share,
        [...$parameters, $sender, $address])->fetch_all(MYSQLI_ASSOC);
    $campaigns = $db->execute_query("SELECT r.id AS recipient,r.message_id,r.provider_message_id,r.provider_region
        FROM marketing_campaign_recipients r
        JOIN marketing_inbox_routes rt ON rt.audience_id=r.audience_id AND rt.source='email'
            AND rt.reference_id=0 AND rt.enabled=1
        WHERE r.audience_id=1 AND r.contact_id=? AND r.email_hash=? AND r.provider_message_id IN ($slots)
            AND r.provider='ses' AND r.state='accepted' AND r.message_id LIKE '<mm-reply-%'".$share,
        $parameters)->fetch_all(MYSQLI_ASSOC);

    if ($review) {
        if ($personal || count($campaigns) !== 1) return null;
        $campaign = $campaigns[0];
        $references = [audienceSesReplyId($campaign['provider_message_id'], (string)$campaign['provider_region']),
            audienceInboxReplyReference($campaign['message_id'])];
        if ($references !== [$parent, $marker]) return null;
        return ['thread'=>0, 'campaignRecipient'=>(int)$campaign['recipient'], 'contact'=>$contact,
            'key'=>$message['deduplication_hash'], 'references'=>$references, 'review'=>true];
    }

    $threads = $newsletters = $matched = [];
    $confirmed = false;
    foreach ([...$personal, ...$campaigns] as $receipt) {
        $id = $receipt['provider_message_id'];
        $region = (string)$receipt['provider_region'];
        $ref = audienceSesReplyId($id, $region);
        if (!isset($ids[$ref]) && $region === 'us-east-1') $ref = '<'.$id.'@amazonses.com>';
        if (!isset($ids[$ref])) continue;
        $matched[$ref] = true;
        if (($parent === null || $ref === $parent)
            && ($manual || $unmarked || isset($markers[audienceInboxReplyReference($receipt['message_id'])]))) {
            if ($unmarked && $confirmed) return null; // More than one receipt for this parent.
            $confirmed = true;
        }
        if (isset($receipt['thread'])) $threads[(int)$receipt['thread']] = true;
        else $newsletters[(int)$receipt['recipient']] = true;
    }
    if (!$confirmed || count($newsletters) > 1 || count($threads) > 1) return null;
    $campaignRecipient = (int)array_key_first($newsletters);
    if ($campaignRecipient) {
        // Repeated replies to the newsletter itself belong to one conversation.
        $existing = $db->execute_query("SELECT id FROM marketing_inbox_threads WHERE audience_id=1
            AND source='email' AND source_ref=? AND contact_id=? AND sender_email=? AND sender_verified=1 LIMIT 2".$share,
            [$campaignRecipient, $contact, $sender])->fetch_all();
        if (!$existing && $threads) return null;
        foreach ($existing as [$thread]) $threads[(int)$thread] = true;
    }
    if (count($threads) > 1) return null;
    return ['thread'=>(int)array_key_first($threads), 'campaignRecipient'=>$campaignRecipient,
        'contact'=>$contact, 'key'=>$message['deduplication_hash'], 'references'=>array_keys(array_intersect_key($ids, $matched))];
}

function importMessageMonkeyReply(mysqli $db, array $message, array $expected): bool
{
    if (preg_match(ACCOUNT_MAIL_MARKER_START, accountMailMessageText($message))
        || messageMonkeyReplyTarget($db, $message, lock: true) !== $expected) return false;
    return storeMessageMonkeyReply($db, $message, $expected);
}

/** Shared with explicit labeling so the two independent cursors cannot produce two copies. */
function storeMessageMonkeyReply(mysqli $db, array $message, array $target): bool
{
    $db->execute_query('INSERT IGNORE INTO inbound_email_import_receipts (deduplication_hash, imported_at)
        VALUES (?,UTC_TIMESTAMP())', [$target['key']]);
    if (!$db->affected_rows) return false;
    [$text, $attachments, $date] = protonCorrespondenceContent($message);
    $store = new AudienceStore($db, 1, 0, 'Inbox gateway');
    $verified = empty($target['review']);
    $store->inboxReceive('email', $target['campaignRecipient'], $message['sender_address'], $message['sender_name'],
        $message['subject'], $text, bin2hex($target['key']), $verified, $target['references'], $target['thread'],
        $attachments, inTransaction: true, rfcMessageId: $verified ? '<'.$message['rfc_message_id'].'>' : '',
        receivedAt: $date, protonReply: true);
    return true;
}
