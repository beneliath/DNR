<?php
require_once __DIR__ . '/bootstrap.php';
include 'follow_up_task_helpers.php';
startSecureSession();
requireLogin();
requireFollowUpTaskSchema($conn);

$user_role = $_SESSION['role'] ?? '';
if (!canManageFollowUpTasks($user_role)) {
    header('Location: tasks.php');
    exit();
}

$task_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$task_id) {
    header('Location: tasks.php');
    exit();
}
$task = fetchFollowUpTask($conn, $task_id);
if (!$task) {
    header('Location: tasks.php');
    exit();
}
if (!empty($task['is_archived']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['task_action_message'] = 'Restore this archived task before updating it.';
    header('Location: tasks.php?view=archived&scope=everyone');
    exit();
}

$task_return_to = safeFollowUpTaskReturnUrl(
    \Dnr\Http\RequestInput::string(
        $_POST,
        'return_to',
        \Dnr\Http\RequestInput::string($_GET, 'return_to', 'tasks.php')
    )
);
$existing_subject_value = followUpTaskSubjectValue($task);
$task_closeout_engagement_id = isFinancialCloseoutTask($task) ? (int) $task['engagement_id'] : 0;
$task_needs_closeout = followUpTaskNeedsFinancialCloseout($task);
$task_completed_before_closeout = $task_needs_closeout && $task['status'] === 'completed';
$task_inbox_url = followUpTaskInboxUrl($task, $user_role);
$task_selected_subject = $existing_subject_value;
$task_form_values = resolveInboxTaskTitles($conn, [$task], $user_role)[0];
if ($task_inbox_url && $task['details'] === null && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $task_form_values['details'] = originalInboxTaskNote($conn, (int)$task_id, (int)$task['inbox_message_id']);
}
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_task'])) {
    requireValidCsrfToken();
    $submitted_version = (string) ($_POST['task_version'] ?? '');
    $task_selected_subject = (string) ($_POST['subject'] ?? 'general');
    $transaction_started = false;
    try {
        $conn->begin_transaction();
        $transaction_started = true;
        $normalized = normalizeFollowUpTaskInput($conn, $_POST, $existing_subject_value);
        // An explicitly cleared Inbox note must stay empty on subsequent edits.
        if ($task['inbox_reply_task_id']) $normalized['details'] ??= '';
        $locked_task = fetchFollowUpTask($conn, $task_id, true);
        if (!$locked_task) {
            throw new InvalidArgumentException('That task is no longer available.');
        }
        requireUnarchivedFollowUpTask($locked_task);
        if ((int) ($locked_task['engagement_id'] ?? 0)
                !== (int) ($task['engagement_id'] ?? 0)
            || followUpTaskSubjectValue($locked_task) !== followUpTaskSubjectValue($task)
        ) {
            throw new InvalidArgumentException(
                'This task changed in another session. Reload it and review the latest version before saving.'
            );
        }
        if ($submitted_version === ''
            || !hash_equals((string) $locked_task['updated_at'], $submitted_version)
        ) {
            throw new InvalidArgumentException('This task changed in another session. Reload it and review the latest version before saving.');
        }

        if (isFinancialCloseoutTask($locked_task) && !empty($locked_task['engagement_id'])
            && followUpTaskSubjectValue($normalized) !== $existing_subject_value) {
            throw new InvalidArgumentException('The financial closeout task must stay linked to its engagement.');
        }

        $completed_by = null;
        $completed_at = null;
        if ($normalized['status'] === 'completed' && $locked_task['status'] === 'completed') {
            // Preserve historical completions when editing notes, ownership, or timing.
            $completed_by = $locked_task['completed_by'];
            $completed_at = $locked_task['completed_at'];
        } elseif ($normalized['status'] === 'completed') {
            requireFollowUpTaskCompletionAllowed($conn, $locked_task);
            $completed_by = (int) $_SESSION['user_id'];
            $completed_at = gmdate('Y-m-d H:i:s');
        }

        $due_date_overridden = !empty($locked_task['due_date_overridden'])
            || ($locked_task['template_key'] !== null
                && (($locked_task['due_date'] ?: null) !== $normalized['due_date']
                    || (string) $locked_task['subject_type'] !== $normalized['subject_type']
                    || (int) ($locked_task['engagement_id'] ?? 0)
                        !== (int) ($normalized['engagement_id'] ?? 0)))
            ? 1
            : 0;

        $stmt = $conn->prepare(
            'UPDATE follow_up_tasks
             SET title = ?, details = ?, status = ?, priority = ?, due_date = ?,
                 waiting_on = ?, subject_type = ?, engagement_id = ?,
                 organization_id = ?, contact_id = ?, inquiry_id = ?, assigned_to = ?,
                 completed_by = ?, completed_at = ?, due_date_overridden = ?
             WHERE id = ?'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare the task update.');
        }
        $stmt->bind_param(
            'sssssssiiiiiisii',
            $normalized['title'],
            $normalized['details'],
            $normalized['status'],
            $normalized['priority'],
            $normalized['due_date'],
            $normalized['waiting_on'],
            $normalized['subject_type'],
            $normalized['engagement_id'],
            $normalized['organization_id'],
            $normalized['contact_id'],
            $normalized['inquiry_id'],
            $normalized['assigned_to'],
            $completed_by,
            $completed_at,
            $due_date_overridden,
            $task_id
        );
        if (!$stmt->execute()) {
            throw new RuntimeException('Unable to update the task.');
        }
        $stmt->close();
        $conn->commit();
        $transaction_started = false;
        $_SESSION['task_action_message'] = 'Task updated.';
        header('Location: ' . $task_return_to);
        exit();
    } catch (Throwable $exception) {
        if ($transaction_started) {
            $conn->rollback();
        }
        $error_message = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'Unable to update the task. Please try again.';
        $task_form_values = array_merge($task, $_POST);
        $task_form_values['updated_at'] = $submitted_version;
        if ($task_closeout_engagement_id) {
            $task_selected_subject = $existing_subject_value;
        }
        if ($task_needs_closeout && $task_form_values['status'] === 'completed') {
            $task_form_values['status'] = $task['status'];
        }
    }
}

$task_users = followUpTaskUsers($conn);
$render_subject_value = $task_selected_subject;
try {
    $current_subject_parts = parseFollowUpTaskSubject($render_subject_value);
} catch (InvalidArgumentException $exception) {
    $render_subject_value = $existing_subject_value;
    $task_selected_subject = $existing_subject_value;
    $current_subject_parts = parseFollowUpTaskSubject($render_subject_value);
}
$current_subject_record = followUpTaskSubjectRecord(
    $conn,
    $current_subject_parts['subject_type'],
    $current_subject_parts['subject_id']
);
$task_selected_record = $current_subject_record;
$task_inactive_subject = $current_subject_record && !$current_subject_record['active']
    ? $current_subject_record
    : null;
$task_form_action = 'edit_task.php?id=' . $task_id;
$task_form_submit_label = 'Save Changes';
$task_duplicate_url = 'add_task.php?' . http_build_query([
    'duplicate_from' => $task_id,
    'return_to' => $task_return_to,
]);
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Edit Task'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
  ),
)); ?>
<body>
<?php include 'templates/header.php'; ?>
<div class="container task-form-page" role="main">
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="tasks.php">Tasks</a><span aria-hidden="true">/</span><span>Edit Task</span><?php $record_ref = 'tasks:' . (int) $task_id; include __DIR__ . '/templates/record_favorite.php'; ?></nav>
    <div class="page-heading form-page-heading">
        <div class="form-heading-content">
            <h1>Edit Task</h1>
            <?php renderFormHeadingSummary('Update the next action, owner, timing, or status.'); ?>
        </div>
    </div>
    <?php if ($error_message !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php include 'templates/follow_up_task_form.php'; ?>
</div>
<?php include 'templates/footer.php'; ?>
</body>
</html>
