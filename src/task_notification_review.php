<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/task_notification_reconciliation.php';
startSecureSession();
requireAdmin();
requireDemoAccountConfigurationAccess();
header('Cache-Control: no-store');
$text = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    try {
        if ($text('confirmed') !== '1') throw new InvalidArgumentException('Confirm that you checked the provider evidence before saving.');
        $providerTime = $text('provider_time');
        if (strlen($providerTime) === 16) $providerTime .= ':00';
        reconcileTaskNotification($conn, (int) ($text('id')), $text('proof'), (int) $_SESSION['user_id'],
            $text('outcome'), $text('note'), $providerTime);
        $_SESSION['task_notification_review_message'] = 'Reconciliation saved. No message was sent or retried.';
    } catch (InvalidArgumentException|DomainException $error) {
        $_SESSION['task_notification_review_error'] = $error->getMessage();
    } catch (Throwable $error) {
        applicationLog('error','Task notification reconciliation failed',['exception'=>get_class($error)]);
        $_SESSION['task_notification_review_error'] = 'The review could not be saved. Reload and try again.';
    }
    header('Location: task_notification_review.php', true, 303);
    exit;
}
$rows = taskNotificationReviewRows($conn);
$message = $_SESSION['task_notification_review_message'] ?? '';
$error = $_SESSION['task_notification_review_error'] ?? '';
unset($_SESSION['task_notification_review_message'], $_SESSION['task_notification_review_error']);
$h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Task Notification Review')); ?>
<body>
<?php include __DIR__ . '/templates/header.php'; ?>
<main class="container">
    <div class="page-heading"><div><h1>Task Notification Review</h1><p class="page-intro">Resolve uncertain daily digests using provider evidence.</p></div></div>
    <p><a href="operations.php">Back to Operations</a></p>
    <?php if ($message): ?><p class="alert alert-success" role="status"><?= $h($message) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $h($error) ?></p><?php endif; ?>
    <p>Match the Message-ID against the provider's Sent folder or receipt before confirming acceptance. Provider acceptance does not prove inbox delivery. If the outcome remains unknown, mark it reviewed to acknowledge this alert. Neither action sends or retries mail.</p>
    <p>Showing up to 100 recent records, with notifications awaiting review first. New uncertain notifications continue to alert.</p>
    <?php if (!$rows): ?><p>No uncertain task notifications require review.</p><?php endif; ?>
    <?php foreach ($rows as $row): ?>
    <section class="record-section" aria-labelledby="notification-<?= (int)$row['id'] ?>">
        <h2 id="notification-<?= (int)$row['id'] ?>">Digest <?= $h($row['digest_date']) ?> · Notification #<?= (int)$row['id'] ?></h2>
        <dl class="operations-details">
            <div><dt>Outcome</dt><dd><?= $row['status']==='sent' ? 'Accepted by provider — reconciled' : ($row['reconciled_at']!==null ? 'Reviewed — outcome unknown' : 'Needs review') ?></dd></div>
            <div><dt>Message-ID</dt><dd><code><?= $h($row['smtp_message_id'] ?? 'Unavailable') ?></code></dd></div>
            <div><dt>Attempts</dt><dd><?= (int)$row['attempts'] ?></dd></div>
            <div><dt>Send started</dt><dd><?= $h($row['delivery_started_at'] ? formatUserTimestamp($row['delivery_started_at'],'Y-m-d H:i:s T') : 'Unavailable') ?></dd></div>
            <?php if ($row['reconciliation_outcome']==='accepted'): ?><div><dt>Provider acceptance time</dt><dd><?= $h($row['sent_at'] ? formatUserTimestamp($row['sent_at'],'Y-m-d H:i:s T') : 'Not recorded') ?></dd></div><?php endif; ?>
            <div><dt>Original diagnostic</dt><dd><?= $h($row['last_error'] ?? 'None recorded') ?></dd></div>
            <?php if ($row['reconciled_at']): ?>
            <div><dt>Reviewed</dt><dd><?= $h($row['reconciled_by_label']) ?> · <?= $h(formatUserTimestamp($row['reconciled_at'],'Y-m-d H:i:s T')) ?></dd></div>
            <div><dt>Evidence</dt><dd><?= $h($row['reconciliation_note']) ?></dd></div>
            <?php endif; ?>
        </dl>
        <?php if ($row['status']==='delivery_uncertain'): ?>
        <details><summary><?= $row['reconciled_at'] ? 'Record a later provider receipt' : 'Review this notification' ?></summary>
            <form method="post" class="form-grid">
                <?= csrfInput() ?>
                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                <input type="hidden" name="proof" value="<?= $h(taskNotificationReviewProof($row)) ?>">
                <label>Reviewed outcome<select name="outcome" required><option value="">Choose an outcome</option><option value="accepted">Provider acceptance confirmed</option><?php if (!$row['reconciled_at']): ?><option value="unknown">Reviewed — outcome remains unknown</option><?php endif; ?></select></label>
                <label>Provider reference or review note<textarea name="note" required maxlength="500" rows="3"></textarea></label>
                <label>Provider acceptance time (UTC, optional)<input type="datetime-local" name="provider_time" step="1"></label>
                <label><input type="checkbox" name="confirmed" value="1" required> I checked the provider evidence and understand that this action does not send or retry mail.</label>
                <button type="submit" class="button-primary">Save Reconciliation</button>
            </form>
        </details>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</main>
<?php include __DIR__ . '/templates/footer.php'; ?>
</body></html>
