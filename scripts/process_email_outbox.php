<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "The account-email worker is available only from the CLI.\n");
    exit(1);
}

require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/worker_health_helpers.php';
require_once '/var/www/html/email_helpers.php';
require_once '/var/www/html/notification_helpers.php';
require_once '/var/www/html/engagement_email_helpers.php';
require_once '/var/www/html/reimbursement_email_helpers.php';
require_once '/var/www/html/audience_delivery_worker.php';
require_once '/var/www/html/audience_dispatch_worker.php';
require_once '/var/www/html/audience_store.php';
require_once '/var/www/html/audience_flow_runtime.php';
require_once '/var/www/html/audience_ses_inbox.php';
require_once '/var/www/html/audience_inbox_runtime.php';
require_once '/var/www/html/audience_notification_runtime.php';
require_once '/var/www/html/audience_ses_alerts.php';
$reimbursementsOnly = in_array('--reimbursements-only', $argv, true);
$limitedQueues = $reimbursementsOnly || in_array('--account-and-reimbursements', $argv, true);

$loop = in_array('--loop', $argv, true);
$batchSize = max(1, min(100, (int) (getenv('DNR_EMAIL_OUTBOX_BATCH_SIZE') ?: 20)));
$notificationBatchSize = max(
    1,
    min(100, (int) (getenv('DNR_NOTIFICATION_OUTBOX_BATCH_SIZE') ?: 20))
);
$engagementBatchSize = max(
    1,
    min(100, (int) (getenv('DNR_ENGAGEMENT_EMAIL_OUTBOX_BATCH_SIZE') ?: 20))
);
$idleSeconds = max(5, min(300, (int) (getenv('DNR_EMAIL_OUTBOX_IDLE_SECONDS') ?: 15)));
$scheduleInterval = max(
    60,
    min(3600, (int) (getenv('DNR_NOTIFICATION_SCHEDULE_INTERVAL_SECONDS') ?: 300))
);
$lastScheduleCheck = 0;
$lockPath = sys_get_temp_dir() . '/dnr-email-outbox-worker.lock';
$lock = fopen($lockPath, 'c+');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another account-email worker is already running.\n");
    exit(0);
}
$sourceHashes = [];
if ($loop) {
    foreach (get_included_files() as $sourceFile) {
        $sourceHashes[$sourceFile] = hash_file('sha256', $sourceFile);
    }
}

do {
    if ($loop) {
        foreach ($sourceHashes as $sourceFile => $originalHash) {
            if (!is_file($sourceFile) || hash_file('sha256', $sourceFile) !== $originalHash) {
                fwrite(STDERR, "Mail worker source changed; restarting before claiming another delivery.\n");
                exit(75);
            }
        }
    }
    $pass_succeeded = true;
    $processed = 0;
    $smtpSession = null;
    try {
        if (accountOutboundMailHeld()) {
            // Leave leases, schedules and payloads alone until the operator reconciles recovery.
            recordWorkerHeartbeat('mail-dispatch', true);
            if (!$loop) break;
            sleep($idleSeconds);
            continue;
        }
    } catch (Throwable $exception) {
        applicationLog('error', 'Unable to verify account recovery mail controls');
        recordWorkerHeartbeat('mail-dispatch', false);
        if (!$loop) exit(1);
        sleep($idleSeconds);
        continue;
    }
    if (!$limitedQueues && (!$loop || time() - $lastScheduleCheck >= $scheduleInterval)) {
        try {
            $processed += queueDueDailyTaskDigests($conn);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to schedule daily work digests', [
                'error' => $exception->getMessage(),
            ]);
        }
        $lastScheduleCheck = time();
    }

    $businessDate = applicationBusinessDate();
    $queues = $limitedQueues ? [] : [
        'account email' => static fn() => maintainQueuedAccountEmail($conn),
        'SES status alert' => static fn() => maintainQueuedAudienceSesAlerts($conn),
        'notification email' => static fn() => maintainQueuedNotificationEmail($conn, $businessDate),
        'engagement email' => static fn() => maintainQueuedEngagementEmail($conn),
    ];
    if (!$reimbursementsOnly) $queues['account email'] = static fn() => maintainQueuedAccountEmail($conn);
    $queues['reimbursement email'] = static fn() => maintainQueuedReimbursementEmail($conn);
    foreach ($queues as $queueName => $maintainQueue) {
        try {
            // Sweep invalid or abandoned leases once per bounded worker cycle,
            // rather than repeating table-wide maintenance before every claim.
            $maintainQueue();
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to maintain outbound queue leases', [
                'queue' => $queueName,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    if (!$reimbursementsOnly) {
        try {
            // A campaign pass can generate a send and a delivery event for each recipient.
            $processed += processAudienceSnsInbox($conn, 250);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to process MessageMonkey SNS inbox', [
                'exception' => get_class($exception),
            ]);
        }
        // Capture an existing outage before an automatic recovery check clears it.
        try { queueAudienceSesFailureAlerts($conn); }
        catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to queue SES failure alert', ['exception' => get_class($exception)]);
        }
        try { $processed += processAudienceSesSetup($conn, 1); }
        catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to process MessageMonkey SES setup', ['exception' => get_class($exception)]);
        }
        try { queueAudienceSesFailureAlerts($conn); }
        catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to queue SES failure alert', ['exception' => get_class($exception)]);
        }
        try { queueAudienceSesRecoveryAlerts($conn); }
        catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to queue SES recovery alert', ['exception' => get_class($exception)]);
        }
    }

    for ($index = 0; $index < ($limitedQueues ? 0 : $batchSize); $index++) {
        $queued = claimQueuedAudienceSesAlert($conn);
        if ($queued === null) break;
        $accepted = false;
        try {
            $message = audienceSesAlertMessage($queued['payload_ciphertext']);
            startEmailDelivery($conn, 'marketing_ses_alert_outbox', $queued['id'], $queued['claim_token']);
            deliverApplicationEmailWithSession(
                $smtpSession, $message['recipient'], $message['subject'], $message['body'],
                messageId: $queued['smtp_message_id'], budgetDb: $conn,
                progress: smtpDeliveryProgress($conn, 'marketing_ses_alert_outbox', $queued['id'], $queued['claim_token'])
            );
            $accepted = true;
            completeQueuedAudienceSesAlert($conn, $queued['id'], $queued['claim_token']);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            try {
                failQueuedAudienceSesAlert(
                    $conn, $queued['id'], $queued['claim_token'],
                    $accepted ? new SmtpUncertainDeliveryException('Delivery accepted but completion could not be recorded.', 0, $exception) : $exception,
                    $exception instanceof DomainException
                );
            } catch (Throwable $recordException) {
                applicationLog('error', 'Unable to record SES alert delivery failure', [
                    'outbox_id' => $queued['id'], 'error' => $recordException->getMessage(),
                ]);
            }
            applicationLog('error', 'Queued SES alert delivery failed', [
                'outbox_id' => $queued['id'], 'exception' => get_class($exception),
            ]);
        }
        recordWorkerHeartbeat('mail-dispatch', $pass_succeeded);
        $processed++;
    }

    for ($index = 0; $index < ($reimbursementsOnly ? 0 : $batchSize); $index++) {
        $queued = claimQueuedAccountEmail($conn, 600, false);
        if ($queued === null) {
            break;
        }
        $accepted = false;
        try {
            if (strtotime($queued['expires_at'] . ' UTC') <= time()) {
                throw new DomainException('The queued account link expired before delivery.');
            }
            $message = decryptQueuedAccountEmail($queued['payload_ciphertext']);
            startEmailDelivery($conn, 'email_outbox', $queued['id'], $queued['claim_token']);
            deliverApplicationEmailWithSession(
                $smtpSession,
                $message['recipient'],
                $message['subject'],
                $message['body'],
                messageId: $queued['smtp_message_id'], budgetDb: $conn,
                progress: smtpDeliveryProgress($conn, 'email_outbox', $queued['id'], $queued['claim_token'])
            );
            $accepted = true;
            $conn->begin_transaction();
            try {
                completeQueuedAccountEmail(
                    $conn,
                    $queued['token_id'],
                    $queued['user_id'],
                    $queued['purpose'],
                    $queued['claim_token']
                );
                $conn->commit();
            } catch (Throwable $exception) {
            $pass_succeeded = false;
                $conn->rollback();
                throw $exception;
            }
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            try {
                failQueuedAccountEmail(
                    $conn,
                    $queued['id'],
                    $queued['token_id'],
                    $accepted ? new SmtpUncertainDeliveryException('Delivery accepted but completion could not be recorded.', 0, $exception) : $exception,
                    $exception instanceof DomainException,
                    $queued['claim_token']
                );
            } catch (Throwable $recordException) {
            $pass_succeeded = false;
                applicationLog('error', 'Unable to record account-email delivery failure', [
                    'outbox_id' => $queued['id'],
                    'error' => $recordException->getMessage(),
                ]);
            }
            applicationLog('error', 'Queued account-email delivery failed', [
                'outbox_id' => $queued['id'],
                'purpose' => $queued['purpose'],
                'error' => $exception->getMessage(),
            ]);
        }
        recordWorkerHeartbeat('mail-dispatch', $pass_succeeded);
        $processed++;
    }

    for ($index = 0; $index < ($limitedQueues ? 0 : $notificationBatchSize); $index++) {
        $queued = claimQueuedNotificationEmail($conn, $businessDate, 600, false);
        if ($queued === null) {
            break;
        }
        $accepted = false;
        try {
            $message = decryptQueuedNotificationEmail($queued['payload_ciphertext']);
            startEmailDelivery($conn, 'notification_outbox', $queued['id'], $queued['claim_token']);
            deliverApplicationEmailWithSession(
                $smtpSession,
                $message['recipient'],
                $message['subject'],
                $message['body'],
                '',
                is_string($message['html_body'] ?? null) ? $message['html_body'] : null,
                messageId: $queued['smtp_message_id'],
                attachments: $message['inline_images'], budgetDb: $conn,
                progress: smtpDeliveryProgress($conn, 'notification_outbox', $queued['id'], $queued['claim_token'])
            );
            $accepted = true;
            completeQueuedNotificationEmail($conn, $queued['id'], $queued['claim_token']);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            try {
                failQueuedNotificationEmail(
                    $conn,
                    $queued['id'],
                    $accepted ? new SmtpUncertainDeliveryException('Delivery accepted but completion could not be recorded.', 0, $exception) : $exception,
                    $exception instanceof DomainException,
                    $queued['claim_token']
                );
            } catch (Throwable $recordException) {
            $pass_succeeded = false;
                applicationLog('error', 'Unable to record notification delivery failure', [
                    'outbox_id' => $queued['id'],
                    'error' => $recordException->getMessage(),
                ]);
            }
            applicationLog('error', 'Queued notification delivery failed', [
                'outbox_id' => $queued['id'],
                'notification_type' => $queued['notification_type'],
                'error' => $exception->getMessage(),
            ]);
        }
        recordWorkerHeartbeat('mail-dispatch', $pass_succeeded);
        $processed++;
    }

    for ($index = 0; $index < ($limitedQueues ? 0 : $engagementBatchSize); $index++) {
        $queued = claimQueuedEngagementEmail($conn, 600, false);
        if ($queued === null) {
            break;
        }
        $accepted = false;
        try {
            $message = decryptQueuedEngagementEmail($queued['payload_ciphertext']);
            startEmailDelivery($conn, 'engagement_email_deliveries', $queued['id'], $queued['claim_token']);
            deliverApplicationEmailWithSession(
                $smtpSession,
                $message['recipient'],
                $message['subject'],
                $message['body'],
                $message['reply_to'],
                visibleRecipients: $message['visible_recipients'],
                messageId: $queued['smtp_message_id'], budgetDb: $conn,
                progress: smtpDeliveryProgress($conn, 'engagement_email_deliveries', $queued['id'], $queued['claim_token'])
            );
            $accepted = true;
            completeQueuedEngagementEmail($conn, $queued['id'], $queued['claim_token']);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            try {
                failQueuedEngagementEmail(
                    $conn,
                    $queued['id'],
                    $queued['attempts'],
                    $accepted ? new SmtpUncertainDeliveryException('Delivery accepted but completion could not be recorded.', 0, $exception) : $exception,
                    $exception instanceof DomainException,
                    $queued['claim_token']
                );
            } catch (Throwable $recordException) {
            $pass_succeeded = false;
                applicationLog('error', 'Unable to record engagement-email delivery failure', [
                    'delivery_id' => $queued['id'],
                    'error' => $recordException->getMessage(),
                ]);
            }
            applicationLog('error', 'Queued engagement-email delivery failed', [
                'delivery_id' => $queued['id'],
                'message_id' => $queued['message_id'],
                'error' => $exception->getMessage(),
            ]);
        }
        recordWorkerHeartbeat('mail-dispatch', $pass_succeeded);
        $processed++;
    }

    for ($index = 0; $index < (accountMailTransport() === 'smtp' ? $batchSize : 0); $index++) {
        $queued = claimQueuedReimbursementEmail($conn, 600, false);
        if ($queued === null) {
            break;
        }
        $accepted = false;
        try {
            $message = decryptQueuedReimbursementEmail($queued['payload_ciphertext']);
            $attachments = reimbursementEmailAttachments($conn, $queued, $message);
            startEmailDelivery($conn, 'reimbursement_email_deliveries', $queued['id'], $queued['claim_token']);
            deliverApplicationEmailWithSession(
                $smtpSession,
                $message['recipient'],
                $message['subject'],
                $message['body'],
                $message['reply_to'],
                htmlBody: $message['html_body'],
                visibleRecipients: $message['visible_recipients'],
                messageId: $queued['smtp_message_id'],
                attachments: [...$attachments, ...$message['inline_images']], budgetDb: $conn,
                progress: smtpDeliveryProgress($conn, 'reimbursement_email_deliveries', $queued['id'], $queued['claim_token'])
            );
            $accepted = true;
            completeQueuedReimbursementEmail($conn, $queued['id'], $queued['claim_token']);
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            try {
                failQueuedReimbursementEmail(
                    $conn,
                    $queued['id'],
                    $queued['attempts'],
                    $accepted ? new SmtpUncertainDeliveryException('Delivery accepted but completion could not be recorded.', 0, $exception) : $exception,
                    $exception instanceof DomainException,
                    $queued['claim_token']
                );
            } catch (Throwable $recordException) {
            $pass_succeeded = false;
                applicationLog('error', 'Unable to record reimbursement-email delivery failure', [
                    'delivery_id' => $queued['id'],
                    'error' => $recordException->getMessage(),
                ]);
            }
            applicationLog('error', 'Queued reimbursement-email delivery failed', [
                'delivery_id' => $queued['id'],
                'error' => $exception->getMessage(),
            ]);
        }
        recordWorkerHeartbeat('mail-dispatch', $pass_succeeded);
        $processed++;
    }

    // Account and operational mail keeps priority over each bounded marketing batch.
    if (!$reimbursementsOnly) {
        try {
            $processed += processAudienceFlows($conn, 25);
            queueAudienceInboxAlerts($conn, 10);
            queueAudienceChangeAlerts($conn, 100);
            $processed += processAudienceServiceMail($conn, 5);
            $lastCampaignProgress=0;
            $processed += processAudienceCampaignDelivery($conn, 100, null, null, static function()use(&$lastCampaignProgress,$pass_succeeded):void{
                if(time()-$lastCampaignProgress>=5){recordWorkerHeartbeat('mail-dispatch',$pass_succeeded);$lastCampaignProgress=time();}
            });
        } catch (Throwable $exception) {
            $pass_succeeded = false;
            applicationLog('error', 'Unable to process MessageMonkey campaign delivery', [
                'exception' => get_class($exception),
            ]);
        }
    }

    if ($smtpSession instanceof SmtpSession) {
        $smtpSession->close();
        $smtpSession = null;
    }

    recordWorkerHeartbeat('mail-dispatch', $pass_succeeded);

    if ($loop && $processed === 0) {
        sleep($idleSeconds);
    }
} while ($loop);

flock($lock, LOCK_UN);
fclose($lock);
