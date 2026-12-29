<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/chron_log_helpers.php';
require_once __DIR__ . '/engagement_view_helpers.php';
require_once __DIR__ . '/financial_report_helpers.php';
require_once __DIR__ . '/engagement_lifecycle_helpers.php';

use Dnr\Domain\FinancialReportInput;
use Dnr\Http\RequestInput;

startSecureSession();
requireLogin();

$user_role = (string) ($_SESSION['role'] ?? '');
if (!in_array($user_role, ['admin', 'editor'], true)) {
    http_response_code(403);
    exit('Forbidden.');
}

$engagement_id = RequestInput::positiveInt($_GET, 'id');
if ($engagement_id === null) {
    header('Location: engagements.php');
    exit();
}

$conn = applicationDatabaseConnection();
$engagement_stmt = $conn->prepare(
    'SELECT engagement.id, engagement.event_title, engagement.event_start_date,
            engagement.event_end_date, engagement.confirmation_status,
            engagement.lifecycle_status,
            organization.organization_name
     FROM engagements engagement
     INNER JOIN organizations organization ON organization.id = engagement.organization_id
     WHERE engagement.id = ? AND engagement.is_deleted = 0'
);
if (!$engagement_stmt) {
    abortApplication(503, 'The engagement closeout is temporarily unavailable.', [
        'error' => $conn->error,
    ]);
}
$engagement_stmt->bind_param('i', $engagement_id);
$engagement_stmt->execute();
$engagement = $engagement_stmt->get_result()->fetch_assoc();
$engagement_stmt->close();
if (!$engagement) {
    header('Location: engagements.php');
    exit();
}

try {
    $financial_report = fetchEngagementFinancialReport($conn, $engagement_id);
    $financial_draft = $financial_report ? null : fetchEngagementFinancialDraft($conn, $engagement_id);
} catch (Throwable $exception) {
    abortApplication(503, 'The engagement closeout is temporarily unavailable.', [
        'engagement_id' => $engagement_id,
        'error' => $exception->getMessage(),
    ]);
}
if ($financial_report === null
    && in_array((string) $engagement['lifecycle_status'], ['postponed', 'canceled'], true)
) {
    http_response_code(409);
    exit('Postponed or canceled engagements cannot be financially closed.');
}

$form_values = $financial_report ?: $financial_draft ?: [
    'giving_income_received' => null,
    'lodging_received' => null,
    'travel_received' => null,
    'book_table_received' => null,
    'notes' => '',
];
$form_error = '';
// Keep every failed POST bound to the revision whose values the user saw.
$submitted_version = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (is_string($_POST['report_version'] ?? null) ? trim($_POST['report_version']) : '')
    : (string) ($financial_report['updated_at'] ?? '');
$draft_message = (string) ($_SESSION['financial_draft_message'] ?? '');
unset($_SESSION['financial_draft_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    $form_values = array_merge($form_values, array_filter(array_intersect_key($_POST, array_flip(['giving_income_received', 'lodging_received', 'travel_received', 'book_table_received', 'notes'])), 'is_scalar'));
    try {
        if (($_POST['action'] ?? '') === 'save_draft') {
            saveEngagementFinancialDraft($conn, $engagement_id, $_POST,
                is_scalar($_POST['draft_version'] ?? null) ? (string) $_POST['draft_version'] : '', (int) $_SESSION['user_id']);
            $_SESSION['financial_draft_message'] = 'Receipt draft saved. The event is not financially finalized.';
            header('Location: close_engagement.php?id=' . $engagement_id);
            exit();
        }
        $submitted = FinancialReportInput::normalize($_POST);
        $form_values = $submitted;
        $confirmed_final = isset($_POST['confirm_final']) && $_POST['confirm_final'] === 'yes';
        $current_user_id = (int) ($_SESSION['user_id'] ?? 0);
        if ($current_user_id < 1) {
            throw new RuntimeException('The current user is unavailable.');
        }

        $conn->begin_transaction();
        try {
            // Every closeout writer locks the parent first. This also serializes
            // the first insert, when no report row exists yet to lock.
            $lock_engagement_stmt = $conn->prepare(
                'SELECT id, lifecycle_status
                 FROM engagements WHERE id = ? AND is_deleted = 0 FOR UPDATE'
            );
            if (!$lock_engagement_stmt) {
                throw new RuntimeException('Unable to prepare the engagement closeout.');
            }
            $lock_engagement_stmt->bind_param('i', $engagement_id);
            $lock_engagement_stmt->execute();
            $locked_engagement = $lock_engagement_stmt->get_result()->fetch_assoc();
            $lock_engagement_stmt->close();
            if (!$locked_engagement) {
                throw new InvalidArgumentException('That engagement is no longer active.');
            }

            $lock_report_stmt = $conn->prepare(
                'SELECT updated_at
                 FROM engagement_financial_reports
                 WHERE engagement_id = ?
                 FOR UPDATE'
            );
            if (!$lock_report_stmt) {
                throw new RuntimeException('Unable to prepare the financial report.');
            }
            $lock_report_stmt->bind_param('i', $engagement_id);
            $lock_report_stmt->execute();
            $locked_report = $lock_report_stmt->get_result()->fetch_assoc();
            $lock_report_stmt->close();
            if (!$locked_report
                && in_array(
                    (string) $locked_engagement['lifecycle_status'],
                    ['postponed', 'canceled'],
                    true
                )
            ) {
                throw new InvalidArgumentException(
                    'Postponed or canceled engagements cannot be financially closed.'
                );
            }

            $notes = $submitted['notes'] === '' ? null : $submitted['notes'];
            $giving_received = $submitted['giving_income_received'];
            $lodging_received = $submitted['lodging_received'];
            $travel_received = $submitted['travel_received'];
            $book_table_received = $submitted['book_table_received'];
            if ($locked_report) {
                $correctionReason = is_string($_POST['correction_reason'] ?? null) ? trim($_POST['correction_reason']) : '';
                if ($correctionReason === '' || mb_strlen($correctionReason) > 1000) {
                    throw new InvalidArgumentException('Enter a correction reason of 1–1000 characters.');
                }
                $conn->execute_query('SET @dnr_financial_correction_reason=?', [$correctionReason]);
                if ($submitted_version === ''
                    || !hash_equals((string) $locked_report['updated_at'], $submitted_version)
                ) {
                    throw new InvalidArgumentException(
                        'This financial report changed after you opened it. Reload the page before saving so newer figures are not overwritten.'
                    );
                }
                $save_stmt = $conn->prepare(
                    'UPDATE engagement_financial_reports
                     SET giving_income_received = ?, lodging_received = ?,
                         travel_received = ?, book_table_received = ?, notes = ?, updated_by = ?,
                         updated_at = UTC_TIMESTAMP(6)
                     WHERE engagement_id = ?'
                );
                if (!$save_stmt) {
                    throw new RuntimeException('Unable to prepare the financial report correction.');
                }
                $save_stmt->bind_param(
                    'sssssii',
                    $giving_received,
                    $lodging_received,
                    $travel_received,
                    $book_table_received,
                    $notes,
                    $current_user_id,
                    $engagement_id
                );
                $success_message = 'Final financial report corrected.';
            } else {
                requireFinancialDraftVersion(fetchEngagementFinancialDraft($conn, $engagement_id, true),
                    is_scalar($_POST['draft_version'] ?? null) ? (string) $_POST['draft_version'] : '');
                $task_readiness = fetchEngagementCloseoutTaskReadiness(
                    $conn,
                    $engagement_id,
                    true
                );
                $task_hold_message = engagementCloseoutTaskHoldMessage($task_readiness);
                if ($task_hold_message !== '') {
                    throw new InvalidArgumentException($task_hold_message);
                }
                if ($submitted_version !== '') {
                    throw new InvalidArgumentException(
                        'This engagement closeout changed after you opened it. Reload the page before saving.'
                    );
                }
                if (!$confirmed_final) {
                    throw new InvalidArgumentException(
                        'Confirm that these are the final received amounts before closing the event.'
                    );
                }
                $save_stmt = $conn->prepare(
                    'INSERT INTO engagement_financial_reports
                        (engagement_id, giving_income_received, lodging_received,
                         travel_received, book_table_received, notes, closed_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                if (!$save_stmt) {
                    throw new RuntimeException('Unable to prepare the financial report.');
                }
                $save_stmt->bind_param(
                    'isssssii',
                    $engagement_id,
                    $giving_received,
                    $lodging_received,
                    $travel_received,
                    $book_table_received,
                    $notes,
                    $current_user_id,
                    $current_user_id
                );
                $success_message = 'Event closed with a final financial report.';
            }

            if (!$save_stmt->execute() || $save_stmt->affected_rows !== 1) {
                $save_stmt->close();
                throw new RuntimeException('Unable to save the financial report.');
            }
            $save_stmt->close();
            completePerformedStandardEventTasks($conn, $engagement_id, $current_user_id);
            $delete_draft = $conn->prepare('DELETE FROM engagement_financial_drafts WHERE engagement_id = ?');
            $delete_draft->bind_param('i', $engagement_id);
            $delete_draft->execute();
            $delete_draft->close();
            if (!$locked_report
                && (string) $locked_engagement['lifecycle_status'] !== 'completed'
            ) {
                $complete_stmt = $conn->prepare(
                    "UPDATE engagements
                     SET lifecycle_status = 'completed',
                         cancellation_reason = NULL,
                         rescheduled_to_engagement_id = NULL,
                         lifecycle_changed_by = ?,
                         lifecycle_changed_at = UTC_TIMESTAMP(6),
                         updated_at = CURRENT_TIMESTAMP(6)
                     WHERE id = ?"
                );
                if (!$complete_stmt) {
                    throw new RuntimeException('Unable to complete the engagement lifecycle.');
                }
                $complete_stmt->bind_param('ii', $current_user_id, $engagement_id);
                if (!$complete_stmt->execute() || $complete_stmt->affected_rows !== 1) {
                    $complete_stmt->close();
                    throw new RuntimeException('Unable to complete the engagement lifecycle.');
                }
                $complete_stmt->close();
                $success_message = 'Event completed with a final financial report.';
            }
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->query('SET @dnr_financial_correction_reason=NULL');
            $conn->rollback();
            throw $exception;
        }

        $conn->query('SET @dnr_financial_correction_reason=NULL');
        $_SESSION['financial_report_message'] = $success_message;
        header('Location: view_engagement.php?id=' . $engagement_id . '#financial-closeout');
        exit();
    } catch (Throwable $exception) {
        if ($exception instanceof InvalidArgumentException) {
            $form_error = $exception->getMessage();
        } else {
            applicationLog('error', 'Unable to save an engagement financial report', [
                'engagement_id' => $engagement_id,
                'error' => $exception->getMessage(),
            ]);
            $form_error = 'Unable to save the financial report. Please try again.';
        }
    }
}

$is_correction = $financial_report !== null;
$task_readiness = [
    'last_presentation_date' => null,
    'blocking_tasks' => [],
];
if (!$is_correction) {
    try {
        $task_readiness = fetchEngagementCloseoutTaskReadiness($conn, $engagement_id);
    } catch (Throwable $exception) {
        abortApplication(503, 'The engagement closeout tasks are temporarily unavailable.', [
            'engagement_id' => $engagement_id,
            'error' => $exception->getMessage(),
        ]);
    }
}
$task_hold_message = engagementCloseoutTaskHoldMessage($task_readiness);
$closeout_is_held = $task_hold_message !== '';
if ($closeout_is_held && $form_error === $task_hold_message) {
    $form_error = '';
}
try {
    $receipt_summary = normalizeFinancialDraftInput($form_values);
    $receipt_total_label = 'Total entered: ' . formatFinancialAmount($receipt_summary['total_received']);
    $receipt_entered_count = count(array_filter(array_intersect_key($receipt_summary, array_flip(['giving_income_received', 'lodging_received', 'travel_received', 'book_table_received'])), static fn($value) => $value !== null));
} catch (InvalidArgumentException $exception) {
    $receipt_total_label = 'Check Receipt Amounts';
    $receipt_entered_count = 0;
}
$closed_timestamp = $is_correction
    ? chronLogTimestampDetails($financial_report['closed_at'])
    : null;
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle(($is_correction ? 'Correct' : 'Close') . ' Event'), [
    'styles' => [
        'assets/css/style.min.css',
        'assets/css/modern.min.css',
        'assets/css/pages/close_engagement.min.css',
    ],
]); ?>
<body>
<?php include 'templates/header.php'; ?>
<div class="container closeout-container" role="main">
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a href="engagements.php">Engagements</a><span aria-hidden="true">/</span>
        <a href="view_engagement.php?id=<?php echo $engagement_id; ?>">Engagement Details</a><span aria-hidden="true">/</span>
        <span><?php echo $is_correction ? 'Correct Financial Report' : 'Financial Closeout'; ?></span>
    </nav>

    <div class="page-heading">
        <div>
            <h1><?php echo $is_correction ? 'Correct Final Financial Report' : 'Close Out Event'; ?></h1>
            <p class="page-intro">
                <?php echo htmlspecialchars((string) $engagement['event_title'], ENT_QUOTES, 'UTF-8'); ?>
                · <?php echo htmlspecialchars((string) $engagement['organization_name'], ENT_QUOTES, 'UTF-8'); ?>
            </p>
        </div>
    </div>

    <?php if ($is_correction && $closed_timestamp !== null): ?>
        <p class="closeout-status">
            Finalized <time datetime="<?php echo htmlspecialchars($closed_timestamp['iso'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($closed_timestamp['display'], ENT_QUOTES, 'UTF-8'); ?></time>
            <?php if (!empty($financial_report['closed_by_username'])): ?>
                by <?php echo htmlspecialchars((string) $financial_report['closed_by_username'], ENT_QUOTES, 'UTF-8'); ?>
            <?php endif; ?>.
            Saving here records a correction without changing the original close date.
        </p>
    <?php elseif ($closeout_is_held): ?>
        <section class="closeout-task-hold" aria-labelledby="closeout-task-hold-title">
            <h2 id="closeout-task-hold-title">Finalization Prerequisites</h2>
            <p>You can save receipt drafts now. Finalizing completes the outstanding financial closeout task. Resolve the tasks listed below before finalizing, including any canceled tasks.</p>
            <p class="error" role="alert"><?php echo htmlspecialchars($task_hold_message, ENT_QUOTES, 'UTF-8'); ?></p>
            <ul class="closeout-blocking-task-list">
                <?php foreach ($task_readiness['blocking_tasks'] as $blocking_task): ?>
                    <?php
                    $task_edit_url = 'edit_task.php?' . http_build_query([
                        'id' => (int) $blocking_task['id'],
                        'return_to' => 'close_engagement.php?id=' . $engagement_id,
                    ]);
                    $task_status_label = \Dnr\Domain\ReferenceData::label(str_replace('_', ' ', (string) $blocking_task['status']));
                    ?>
                    <li>
                        <a href="<?php echo htmlspecialchars($task_edit_url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $blocking_task['title'], ENT_QUOTES, 'UTF-8'); ?></a>
                        <span>Due <?php echo htmlspecialchars(engagementViewDateRange($blocking_task['due_date'], $blocking_task['due_date']), ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars($task_status_label, ENT_QUOTES, 'UTF-8'); ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="form-actions">
                <a href="view_engagement.php?id=<?php echo $engagement_id; ?>#follow-up-work" class="action-button back-button">Back to Event Tasks</a>
            </div>
        </section>
    <?php else: ?>
        <p class="closeout-status">
            Enter actual amounts received. Planning estimates on the engagement are not copied into this final report.
        </p>
    <?php endif; ?>

    <?php if ($form_error !== ''): ?>
        <p class="error" role="alert"><?php echo htmlspecialchars($form_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <?php if ($draft_message !== ''): ?><p class="success" role="status"><?php echo htmlspecialchars($draft_message, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <?php if ($financial_draft): ?><p class="closeout-status">Receipt draft saved <?php echo htmlspecialchars(formatUserTimestamp($financial_draft['updated_at'], 'M j, Y g:i A T'), ENT_QUOTES, 'UTF-8'); ?>. Draft amounts are excluded from finalized financial totals.</p><?php endif; ?>
    <?php $stale_report = $is_correction && $submitted_version !== (string) $financial_report['updated_at']; ?>
    <?php if ($stale_report): ?>
        <section role="alert" class="closeout-status">
            <strong>Current saved figures</strong>
            <p>Compare these amounts with your unsaved entries below. Reload the report before making a new correction.</p>
            <?php foreach (['giving_income_received'=>'Giving','lodging_received'=>'Lodging','travel_received'=>'Travel','book_table_received'=>'Book Table'] as $key=>$label): ?>
                <p><?= $label ?>: <?= $financial_report[$key] === null ? 'Not entered' : '$'.htmlspecialchars((string)$financial_report[$key], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endforeach; ?>
            <a href="close_engagement.php?id=<?= $engagement_id ?>">Reload Current Report</a>
        </section>
    <?php endif; ?>
    <form method="post" action="close_engagement.php?id=<?php echo $engagement_id; ?>" class="closeout-form">
        <?php echo csrfInput(); ?>
        <input type="hidden" name="draft_version" value="<?php echo htmlspecialchars((string) ($_SERVER['REQUEST_METHOD'] === 'POST' && is_scalar($_POST['draft_version'] ?? null) ? $_POST['draft_version'] : ($financial_draft['updated_at'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
        <?php if ($is_correction): ?>
        <div class="form-field"><label for="correction_reason" class="required">Correction Reason *</label>
            <textarea id="correction_reason" name="correction_reason" rows="2" maxlength="1000" required><?php echo htmlspecialchars(is_string($_POST['correction_reason'] ?? null) ? $_POST['correction_reason'] : '', ENT_QUOTES, 'UTF-8'); ?></textarea></div>
        <?php endif; ?>
        <input type="hidden" name="report_version" value="<?php echo htmlspecialchars($submitted_version, ENT_QUOTES, 'UTF-8'); ?>">

        <fieldset>
            <legend>Actual Receipts</legend>
            <p class="field-help">Leave an amount blank when it is not known yet. Enter 0 only when you have confirmed no amount was received. Every category must be entered before finalizing.</p>
            <div class="financial-fields">
                <?php foreach ([
                    'giving_income_received' => 'Giving Received',
                    'lodging_received' => 'Lodging Received',
                    'travel_received' => 'Travel Received',
                    'book_table_received' => 'Book Table Received',
                ] as $field_name => $field_label): ?>
                    <div class="form-group">
                        <label for="<?php echo $field_name; ?>"><?php echo $field_label; ?> <span class="required" aria-hidden="true">*</span></label>
                        <div class="money-field">
                            <span aria-hidden="true">$</span>
                            <input type="number" id="<?php echo $field_name; ?>" name="<?php echo $field_name; ?>"
                                   min="0" max="9999999999.99" step="0.01" inputmode="decimal" placeholder="Not entered" required data-receipt-amount
                                   value="<?php echo htmlspecialchars((string) ($form_values[$field_name] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <div class="receipt-draft-total" role="status"><strong data-receipt-total><?php echo htmlspecialchars($receipt_total_label, ENT_QUOTES, 'UTF-8'); ?></strong><span data-receipt-completion><?php echo $receipt_entered_count; ?> of 4 categories entered</span></div>
        <div class="form-group">
            <label for="notes">Closeout Notes</label>
            <textarea id="notes" name="notes" rows="6" placeholder="Optional context, payment references, or correction reason"><?php echo htmlspecialchars((string) ($form_values['notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
        </div>

        <?php if (!$is_correction): ?>
            <label class="final-confirmation">
                <input type="checkbox" name="confirm_final" value="yes" required>
                <span>I confirm these are the final received amounts and this event is ready to be financially closed.</span>
            </label>
        <?php endif; ?>

        <div class="form-actions">
            <a data-button="tertiary" href="view_engagement.php?id=<?php echo $engagement_id; ?>#financial-closeout" class="action-button back-button">Cancel</a>
            <?php if (!$is_correction): ?><button data-pending-reminder="close_engagement-edit" type="submit" name="action" value="save_draft" formnovalidate class="button-secondary">Save Draft</button><?php endif; ?>
            <button type="submit" name="action" value="finalize" class="action-button save-button"<?php echo ($closeout_is_held || $stale_report) ? ' disabled' : ''; ?>><?php echo $is_correction ? 'Save Correction' : 'Finalize and Close Event'; ?></button>
        </div>
    </form>
</div>
<?php renderScript('assets/js/financial-draft.min.js'); ?>
<?php include 'templates/footer.php'; ?>
</body>
</html>
