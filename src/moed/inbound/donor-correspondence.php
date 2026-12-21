<?php
declare(strict_types=1);

use Dnr\Infrastructure\ImapClient;

/** A separate Bridge login, on the same private loopback interface as the label reader. */
function syncProtonDonorMail(mysqli $db, ImapClient $client, string $host, int $port, string $labelUser, int $batchSize): int
{
    $settings = json_decode(configurationSecret('DNR_DONOR_CORRESPONDENCE'), true, 4, JSON_THROW_ON_ERROR);
    $username = normalizeInboundEmailAddress($settings['username'] ?? '');
    $alias = normalizeInboundEmailAddress($settings['alias'] ?? '');
    $password = $settings['password'] ?? null;
    if (($settings['account'] ?? null) !== currentAccountKey() || !$username || !$alias || $username === $alias
        || array_intersect([$username, $alias], [strtolower($labelUser), protonCorrespondenceRecipient()])
        || !is_string($password) || trim($password) === '' || preg_match('/[\r\n\x00]/', $password)) {
        throw new RuntimeException('Invalid private donor correspondence settings.');
    }
    $activity = 0;
    $mailboxes = [PROTON_DONOR_SENT=>'Sent', PROTON_DONOR_INBOX=>'INBOX'];
    $keys = [];
    foreach ($mailboxes as $label=>$folder) {
        $keys[$label] = inboundMailboxKey($host, $port, $username, $label.' / '.$alias);
    }
    try {
        try {
            $client->connect($username, $password, null);
        } catch (Throwable $error) {
            foreach ($keys as $label=>$key) {
                recordInboundMailboxFailure($db, $key, $label, new RuntimeException('Check the donor Bridge login.'));
            }
            throw $error;
        }
        foreach ($mailboxes as $label=>$folder) {
            if (!$client->examineIfPresent($folder)) {
                recordInboundMailboxFailure($db, $keys[$label], $label, new RuntimeException('Donor folder unavailable.'));
                continue;
            }
            $activity += syncInboundMailbox($db, $client, $keys[$label], $label, $batchSize,
                correspondenceLabel: true, donorMailbox: compact('username', 'alias'));
        }
    } finally {
        $client->close();
    }
    return $activity;
}

/**
 * IMAP FROM and TO searches match substrings. Check the parsed addresses before
 * requesting the body, then repeat under the cursor transaction with the full headers.
 * Only an operator can link an unverified sender. Never retain unmatched Sent mail.
 */
function protonDonorTarget(mysqli $db, array $message, array $mailbox, bool $incoming, bool $lock = false): ?array
{
    require_once dirname(__DIR__, 2).'/audience_inbox_runtime.php';
    $headers = $message['raw_headers'];
    $id = '<'.$message['rfc_message_id'].'>';
    $sender = $message['sender_address'];
    $alias = $mailbox['alias'];
    if (count($message['to_addresses']) !== 1 || $message['cc_addresses']
        || ($incoming ? $message['to_addresses'][0] : $sender) !== $alias
        || preg_match('/^(?:Cc|Bcc|Resent-[^:]+):/mi', $headers)
        || preg_match_all('/^From:/mi', $headers) !== 1 || preg_match_all('/^To:/mi', $headers) !== 1
        || preg_match_all('/^Message-ID:/mi', $headers) !== 1 || !str_contains($id, '@')
        || audienceInboxReferences('Message-ID: '.$id) !== [$id] || audienceInboxAutoReply($headers)) {
        return null;
    }
    $email = $incoming ? $sender : $message['to_addresses'][0];
    // A duplicate Message-ID in this mailbox must never consume the shared gateway's receipt.
    $key = hash('sha256', "donor-mail-v1\0".$alias."\0".$message['deduplication_hash'], true);
    if (in_array($email, [$alias, $mailbox['username'], protonCorrespondenceRecipient()], true)
        || str_contains($email, '+mm.') || !protonCorrespondenceEnabled($db)
        || inboundImportWasRecorded($db, $key)) return null;

    $verified = true;
    if ($incoming) {
        $auth = inboundEmailSenderAuthentication($message, true);
        $verified = $auth['trusted'] && in_array($auth['method'], ['proton-internal', 'proton-dmarc'], true);
    }
    $contacts = $verified ? $db->execute_query('SELECT id FROM marketing_contacts WHERE audience_id=1
        AND email=? AND deleted_at IS NULL AND is_archived=0 LIMIT 2'.($lock ? ' FOR SHARE' : ''), [$email])->fetch_all() : [];
    $contact = count($contacts) === 1 ? (int)$contacts[0][0] : null;
    if (!$incoming && !$contact) return null;
    return compact('email', 'contact', 'verified', 'id', 'key');
}

function importProtonDonorMail(mysqli $db, array $message, array $expected, array $mailbox, bool $incoming): bool
{
    $target = protonDonorTarget($db, $message, $mailbox, $incoming, lock: true);
    if (!$target || preg_match(ACCOUNT_MAIL_MARKER_START, accountMailMessageText($message))) return false;
    if ($target['id'] !== $expected['id'] || $target['email'] !== $expected['email']
        || $target['verified'] !== $expected['verified']) return false;
    // The connection may have been added or archived between reads. Use the current, locked match.
    $db->execute_query('INSERT IGNORE INTO inbound_email_import_receipts (deduplication_hash, imported_at)
        VALUES (?,UTC_TIMESTAMP())', [$target['key']]);
    if (!$db->affected_rows) return false;
    [$text, $attachments, $date] = protonCorrespondenceContent($message);
    $store = new AudienceStore($db, 1, 0, 'Proton Mail');
    $store->recordDonorCorrespondence($target, $message, $incoming, $text, $attachments, $date);
    return true;
}
