<?php

declare(strict_types=1);

use Dnr\Infrastructure\ImapClient;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "The inbound mail worker is available only from the CLI.\n");
    exit(1);
}

require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/worker_health_helpers.php';
require_once '/var/www/html/inbound_ingestion_helpers.php';
if (accountsEnabled() && !accountIsPrimary()) {
    fwrite(STDERR, "Only the primary service may poll the shared mailbox.\n");
    exit(1);
}

$loop = in_array('--loop', $argv, true);
$correspondenceOnly = in_array('--correspondence-only', $argv, true);
$worker = $correspondenceOnly ? 'correspondence-ingest' : 'mail-ingest';
$host = trim((string) (getenv('DNR_IMAP_HOST') ?: ''));
$security = strtolower(trim((string) (getenv('DNR_IMAP_SECURITY') ?: 'starttls')));
$port = (int) (getenv('DNR_IMAP_PORT') ?: ($security === 'tls' ? 993 : 1143));
$credentials = $correspondenceOnly ? 'DNR_CORRESPONDENCE_IMAP' : 'DNR_IMAP';
$username = trim((string) (getenv($credentials . '_USERNAME') ?: ''));
$password = configurationSecret($credentials . '_PASSWORD');
$mailbox = $correspondenceOnly ? PROTON_CORRESPONDENCE_MAILBOX : trim((string) (getenv('DNR_IMAP_MAILBOX') ?: 'INBOX'));
$verifyPeerSetting = getenv('DNR_IMAP_VERIFY_PEER');
$verifyPeer = ($verifyPeerSetting === false ? '1' : trim($verifyPeerSetting)) !== '0';
$batchSize = max(1, min(100, (int) (getenv('DNR_INBOUND_BATCH_SIZE') ?: 20)));
$idleSeconds = max(5, min(300, (int) (getenv('DNR_INBOUND_IDLE_SECONDS') ?: 30)));
$lockPath = sys_get_temp_dir() . ($correspondenceOnly ? '/dnr-correspondence-worker.lock' : '/dnr-inbound-mail-worker.lock');

if ($host === '' || $username === '' || $password === '') {
    fwrite(STDERR, "DNR_IMAP_HOST, {$credentials}_USERNAME, and an IMAP password value or file are required.\n");
    exit(1);
}

$lock = fopen($lockPath, 'c+');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another inbound mail worker is already running.\n");
    exit(0);
}

setDatabaseAuditContext($conn, null, $correspondenceOnly ? 'Proton Correspondence' : 'Email Gateway');

do {
    $pass_succeeded = true;
    $activity = 0;
    $client = new ImapClient(
        $host,
        $port,
        $security,
        $verifyPeer,
        15,
        inboundEmailMaximumRawBytes()
    );
    $synchronizing = false;
    $mailboxKey = inboundMailboxKey($host, $port, $username, $mailbox);
    $mailboxLabel = $correspondenceOnly ? $mailbox : $username . ' / ' . $mailbox;
    try {
        if (!$correspondenceOnly || protonCorrespondenceEnabled($conn)) {
            // The correspondence login must never open the account's ordinary Inbox.
            $client->connect($username, $password, $correspondenceOnly ? null : $mailbox);
            if (!$correspondenceOnly || $client->examineIfPresent($mailbox)) {
                $synchronizing = true;
                $activity += syncInboundMailbox($conn, $client, $mailboxKey, $mailboxLabel, $batchSize, $correspondenceOnly);
                $synchronizing = false;
            }
            // Only the correspondence Bridge can see the optional Proton filter's label.
            $originalKey = $mailboxKey;
            if ($correspondenceOnly) {
                $mailboxLabel = PROTON_CORRESPONDENCE_REPLIES_MAILBOX;
                $mailboxKey = inboundMailboxKey($host, $port, $username, $mailboxLabel);
                if ($client->examineIfPresent($mailboxLabel)) {
                    $synchronizing = true;
                    $activity += syncInboundMailbox($conn, $client, $mailboxKey, $mailboxLabel, $batchSize, correspondenceLabel: true);
                    $synchronizing = false;
                }
            }
            // Drain labeled originals first so a reply cannot cross the Sent cursor before its parent.
            if ($correspondenceOnly && protonHasCorrespondenceThreads($conn)
                && !inboundSyncRow($conn, 'SELECT 1 FROM inbound_mailbox_state WHERE mailbox_key=? AND scanned_uid<observed_uid', [$originalKey])) {
                $mailboxLabel = PROTON_CORRESPONDENCE_SENT_MAILBOX;
                $mailboxKey = inboundMailboxKey($host, $port, $username, $mailboxLabel);
                if (!$client->examineIfPresent($mailboxLabel)) {
                    throw new RuntimeException('The correspondence Bridge could not open Sent read-only.');
                }
                $synchronizing = true;
                $activity += syncInboundMailbox($conn, $client, $mailboxKey, $mailboxLabel, $batchSize, correspondenceLabel: true);
            }
        }
    } catch (Throwable $exception) {
        $pass_succeeded = false;
        if (!$synchronizing) {
            try {
                recordInboundMailboxFailure($conn, $mailboxKey, $mailboxLabel, $exception);
            } catch (Throwable $stateException) {
                applicationLog('error', 'Unable to record mailbox failure', ['error' => $stateException->getMessage()]);
            }
        }
        applicationLog('error', 'Inbound IMAP polling failed', ['worker' => $worker, 'error' => $exception->getMessage()]);
    } finally {
        $client->close();
    }

    // Only the original gateway delivers platform mail or claims the general inbound queue.
    if ($correspondenceOnly) {
        if (getenv('DNR_DONOR_CORRESPONDENCE_FILE')) {
            try {
                if (protonCorrespondenceEnabled($conn)) {
                    $donorClient = new ImapClient($host, $port, $security, $verifyPeer, 15, inboundEmailMaximumRawBytes());
                    $activity += syncProtonDonorMail($conn, $donorClient, $host, $port, $username, $batchSize);
                }
            } catch (Throwable) {
                // An optional mailbox outage must not fail the existing correspondence health check.
                applicationLog('error', 'Donor correspondence polling failed. Check the private configuration and Bridge login.');
            }
        }
        recordWorkerHeartbeat($worker, $pass_succeeded);
        if ($loop && $activity === 0) sleep($idleSeconds);
        continue;
    }

    if (accountMailEnabled() && accountIsPrimary()) {
        try { $activity += deliverPlatformInboundMail($conn, $batchSize); }
        catch (Throwable $error) { $pass_succeeded = false; applicationLog('error', 'Shared mail delivery queue unavailable'); }
    }
    for ($index = 0; $index < $batchSize; $index++) {
        $messageId = claimInboundEmailMessage($conn);
        if ($messageId === null) {
            break;
        }
        try {
            processInboundEmailMessage($conn, $messageId);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            try {
                failInboundEmailMessage($conn, $messageId, $exception);
            } catch (Throwable $recordException) {
                $pass_succeeded = false;
                applicationLog('error', 'Unable to record inbound email failure', [
                    'message_id' => $messageId,
                    'error' => $recordException->getMessage(),
                ]);
            }
            applicationLog('error', 'Inbound email routing failed', [
                'message_id' => $messageId,
                'error' => $exception->getMessage(),
            ]);
        }
        recordWorkerHeartbeat('mail-ingest', $pass_succeeded);
        $activity++;
    }

    recordWorkerHeartbeat('mail-ingest', $pass_succeeded);

    if ($loop && $activity === 0) {
        sleep($idleSeconds);
    }
} while ($loop);

flock($lock, LOCK_UN);
fclose($lock);
