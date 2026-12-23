<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/bulk_delete_helpers.php';
$conn = applicationDatabaseConnection();
include 'follow_up_task_helpers.php';
include 'notification_helpers.php';
include 'two_factor_helpers.php';
startSecureSession();
requireLogin();
requireFollowUpTaskSchema($conn);

$user_role = $_SESSION['role'] ?? '';
$current_user_id = (int) $_SESSION['user_id'];
$can_manage_tasks = canManageFollowUpTasks($user_role);
$task_upcoming_days = applicationWorkflowSetting('task_upcoming_days');

$subject_filter_type = \Dnr\Http\RequestInput::string($_GET, 'subject_type');
$subject_filter_id = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);
$has_subject_filter = in_array(
    $subject_filter_type,
    ['engagement', 'organization', 'contact', 'inquiry'],
    true
) && $subject_filter_id;
$queue_state = followUpTaskQueueState($_GET, (bool) $has_subject_filter);
$view = $queue_state['view'];
$scope = $queue_state['scope'];
$scope_labels = ['mine' => 'My Tasks', 'everyone' => 'Everyone’s Tasks', 'unassigned' => 'Unassigned Tasks'];
$search = \Dnr\Http\RequestInput::string($_GET, 'q', '', 100);
$fulltext_query = fulltextSearchQuery($search);
if ($fulltext_query === '') {
    $search = '';
}
$page_size = followUpTaskPageSizePreference($scope, $current_user_id, $_GET['per_page'] ?? null);
$cursor_keys = in_array($view, ['completed', 'archived'], true)
    ? ['updated_at', 'id']
    : ['due_date', 'priority_rank', 'id'];
$cursor_value = \Dnr\Http\RequestInput::string($_GET, 'cursor');
$cursor = decodePaginationCursor($cursor_value, $cursor_keys);

$selected_task_id = max(0, (int) filter_input(INPUT_GET, 'task_id', FILTER_VALIDATE_INT));
$queue_parameters = [
    'view' => $view,
    'scope' => $scope,
    'per_page' => $page_size,
];
if ($search !== '') {
    $queue_parameters['q'] = $search;
}
if ($has_subject_filter) {
    $queue_parameters['subject_type'] = $subject_filter_type;
    $queue_parameters['subject_id'] = (int) $subject_filter_id;
}
if ($selected_task_id > 0) $queue_parameters['task_id'] = $selected_task_id;
$task_return_parameters = $queue_parameters;
if ($cursor_value !== '' && $cursor !== null) {
    $task_return_parameters['cursor'] = $cursor_value;
}
$task_return_to = 'tasks.php?' . http_build_query($task_return_parameters);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    if (!$can_manage_tasks) {
        http_response_code(403);
        exit('Forbidden.');
    }

    $return_to = safeFollowUpTaskReturnUrl($_POST['return_to'] ?? 'tasks.php');
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'undo_completion') {
            $undo = $_SESSION['task_completion_undo'] ?? null;
            $token = \Dnr\Http\RequestInput::string($_POST, 'undo_token');
            if (!$undo || !hash_equals($undo['token'], $token)) {
                throw new InvalidArgumentException('This completion is no longer available to undo.');
            }
            undoFollowUpTaskCompletion($conn, $undo, $current_user_id);
            unset($_SESSION['task_completion_undo']);
            $_SESSION['task_action_message'] = 'Task completion undone.';
        } elseif ($action === 'set_status') {
            $task_id = filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT);
            $completionUndo = null;
            setFollowUpTaskStatus(
                $conn,
                $task_id,
                $_POST['status'] ?? '',
                $_POST['task_version'] ?? '',
                $current_user_id,
                $completionUndo
            );
            if ($completionUndo !== null) {
                $_SESSION['task_completion_undo'] = $completionUndo + [
                    'token' => bin2hex(random_bytes(24)), 'return_to' => $return_to,
                ];
            }
            $_SESSION['task_action_message'] = $completionUndo !== null ? 'Task completed.' : 'Task status updated.';
        } elseif ($action === 'archive' || $action === 'restore') {
            setFollowUpTaskArchived(
                $conn,
                (int) filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT),
                $action === 'archive',
                \Dnr\Http\RequestInput::string($_POST, 'task_version'),
                $current_user_id
            );
            $_SESSION['task_action_message'] = $action === 'archive'
                ? 'Task archived. You can restore it from Archived in the work queue.'
                : 'Task restored.';
        } elseif ($action === 'assign_to_me') {
            $task_id = filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT);
            assignFollowUpTaskToUser(
                $conn,
                $task_id,
                $current_user_id,
                $_POST['task_version'] ?? ''
            );
            $_SESSION['task_action_message'] = 'Task assigned to you.';
        } elseif ($action === 'generate_engagement_checklist') {
            $engagement_id = filter_input(INPUT_POST, 'engagement_id', FILTER_VALIDATE_INT);
            $inserted = generateEngagementFollowUpChecklist(
                $conn,
                $engagement_id,
                $current_user_id,
                $current_user_id
            );
            if ($inserted > 0) {
                $_SESSION['task_action_message'] = $inserted . ' checklist task'
                    . ($inserted === 1 ? '' : 's') . ' added and assigned to you.';
            } else {
                $active_standard_task_count = count(
                    fetchStandardEventTaskTemplates($conn, 'active')
                );
                $_SESSION['task_action_message'] = $active_standard_task_count > 0
                    ? 'The active standard checklist is already present for this engagement.'
                    : 'There are no active standard event tasks to add.';
            }
        } elseif ($action === 'delete') {
            if (!canDeleteEntries($user_role)) {
                http_response_code(403);
                exit('Forbidden.');
            }
            requireRecentAdminElevation($return_to);
            $task_id = filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT);
            if (!$task_id) {
                throw new InvalidArgumentException('Select a valid task.');
            }
            $stmt = $conn->prepare('DELETE FROM follow_up_tasks WHERE id = ?');
            if (!$stmt) {
                throw new RuntimeException('Unable to prepare the task deletion.');
            }
            $stmt->bind_param('i', $task_id);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) {
                $stmt->close();
                throw new RuntimeException('Unable to delete the task.');
            }
            $stmt->close();
            $_SESSION['task_action_message'] = 'Task permanently deleted.';
        } else {
            throw new InvalidArgumentException('Select a valid task action.');
        }
    } catch (Throwable $exception) {
        $_SESSION['task_action_error'] = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'Unable to update the task. Please try again.';
    }
    header('Location: ' . $return_to);
    exit();
}

$action_message = $_SESSION['task_action_message'] ?? '';
$action_error = $_SESSION['task_action_error'] ?? '';
unset($_SESSION['task_action_message'], $_SESSION['task_action_error']);
generateCsrfToken();
releaseApplicationSessionLock();
$business_date = applicationBusinessDate();
$request_reminder_counts = fetchTaskReminderCounts(
    $conn,
    $current_user_id,
    (string) $user_role,
    $business_date,
    badgeOnly: true
);

$where = [];
$bind_types = '';
$bind_values = [];
$parent_active_sql = followUpTaskUnarchivedParentSql();
$active_status_sql = "t.status IN ('open', 'in_progress', 'waiting') AND {$parent_active_sql}";
if ($view === 'overdue') {
    $where[] = $active_status_sql . ' AND t.due_date < ?';
    $bind_types .= 's';
    $bind_values[] = $business_date;
} elseif ($view === 'today') {
    $where[] = $active_status_sql . ' AND t.due_date = ?';
    $bind_types .= 's';
    $bind_values[] = $business_date;
} elseif ($view === 'upcoming') {
    $where[] = $active_status_sql
        . " AND t.due_date > ? AND t.due_date <= DATE_ADD(?, INTERVAL {$task_upcoming_days} DAY)";
    $bind_types .= 'ss';
    $bind_values[] = $business_date;
    $bind_values[] = $business_date;
} elseif ($view === 'waiting') {
    $where[] = "t.status = 'waiting' AND {$parent_active_sql}";
} elseif ($view === 'archived') {
    $where[] = 't.is_archived = 1';
} elseif ($view === 'completed') {
    $where[] = "t.status IN ('completed', 'canceled')";
} else {
    $where[] = $active_status_sql;
}
if ($view !== 'archived') {
    $where[0] = 't.is_archived = 0 AND (' . $where[0] . ')';
}
$view_bind_count = count($bind_values);
if ($scope === 'mine') {
    $where[] = 't.assigned_to = ?';
    $bind_types .= 'i';
    $bind_values[] = $current_user_id;
} elseif ($scope === 'unassigned') {
    $where[] = 't.assigned_to IS NULL';
}

if ($has_subject_filter) {
    $where[] = 't.' . $subject_filter_type . '_id = ?';
    $bind_types .= 'i';
    $bind_values[] = (int) $subject_filter_id;
}
if ($selected_task_id > 0) {
    $where[] = 't.id = ?';
    $bind_types .= 'i';
    $bind_values[] = $selected_task_id;
}
if ($fulltext_query !== '') {
    // Reviewers may see tasks, but cannot search the private Inbox handoff.
    $searchable_task = $can_manage_tasks ? '1=1' : 'reply.task_id IS NULL';
    $where[] = "(
        ($searchable_task AND MATCH(t.title, t.details, t.waiting_on) AGAINST (? IN BOOLEAN MODE))
        OR assignee.username LIKE ?
        OR MATCH(
            e.event_title, e.event_description, e.engagement_notes,
            e.caller_name, e.cancellation_reason
        )
            AGAINST (? IN BOOLEAN MODE)
        OR MATCH(
            eo.organization_name, eo.notes, eo.affiliation, eo.distinctives,
            eo.email, eo.phone, eo.physical_city, eo.physical_state,
            eo.mailing_city, eo.mailing_state
        ) AGAINST (? IN BOOLEAN MODE)
        OR MATCH(
            o.organization_name, o.notes, o.affiliation, o.distinctives,
            o.email, o.phone, o.physical_city, o.physical_state,
            o.mailing_city, o.mailing_state
        ) AGAINST (? IN BOOLEAN MODE)
        OR MATCH(
            c.contact_first_name, c.contact_last_name, c.contact_email,
            c.contact_phone, c.contact_role_other, c.contact_notes
        ) AGAINST (? IN BOOLEAN MODE)
        OR MATCH(
            inquiry.title, inquiry.request_summary, inquiry.source_detail,
            inquiry.event_city, inquiry.event_state
        ) AGAINST (? IN BOOLEAN MODE)
    )";
    $bind_types .= 'sssssss';
    array_push(
        $bind_values,
        $fulltext_query,
        $search . '%',
        $fulltext_query,
        $fulltext_query,
        $fulltext_query,
        $fulltext_query,
        $fulltext_query
    );
}

// Summary filters use the identical owner, related record, and search scope as the list.
$summary_where = array_slice($where, 1);
$summary_where_sql = $summary_where ? implode(' AND ', array_map(static fn($part) => '(' . $part . ')', $summary_where)) : '1 = 1';
$summary_from = substr(followUpTaskSelectSql(), strpos(followUpTaskSelectSql(), 'FROM follow_up_tasks'));
$summary_stmt = $conn->prepare("SELECT
    SUM(t.is_archived = 0 AND {$active_status_sql}) AS all_count,
    SUM(t.is_archived = 0 AND {$active_status_sql} AND t.due_date < ?) AS overdue_count,
    SUM(t.is_archived = 0 AND {$active_status_sql} AND t.due_date = ?) AS today_count,
    SUM(t.is_archived = 0 AND {$active_status_sql} AND t.due_date > ? AND t.due_date <= DATE_ADD(?, INTERVAL {$task_upcoming_days} DAY)) AS upcoming_count,
    SUM(t.is_archived = 0 AND t.status = 'waiting' AND {$parent_active_sql}) AS waiting_count,
    SUM(t.is_archived = 0 AND t.status IN ('completed', 'canceled')) AS completed_count,
    SUM(t.is_archived = 1) AS archived_count
    {$summary_from} WHERE {$summary_where_sql}");
$summary_types = 'ssss' . substr($bind_types, $view_bind_count);
$summary_values = array_merge(array_fill(0, 4, $business_date), array_slice($bind_values, $view_bind_count));
$summary_stmt->bind_param($summary_types, ...$summary_values);
$summary_stmt->execute();
$summary_row = $summary_stmt->get_result()->fetch_assoc() ?: [];
$summary_stmt->close();
$summary = [];
foreach (['all', 'overdue', 'today', 'upcoming', 'waiting', 'completed', 'archived'] as $summary_key) $summary[$summary_key] = (int) ($summary_row[$summary_key . '_count'] ?? 0);

$listCounts = ['active'=>$summary[$view === 'archived' ? 'all' : $view], 'archived'=>$summary['archived']];

$where_sql = implode(' AND ', array_map(
    static fn($clause) => '(' . $clause . ')',
    $where
));
$order_sql = in_array($view, ['completed', 'archived'], true)
    ? 't.updated_at DESC, t.id DESC'
    : "COALESCE(t.due_date, '9999-12-31') ASC,
       FIELD(t.priority, 'urgent', 'high', 'normal', 'low'),
       t.id ASC";
$pagination_types = $bind_types;
$pagination_values = $bind_values;
$cursor_sql = '';
if ($cursor !== null && ctype_digit((string) $cursor['id'])) {
    if (in_array($view, ['completed', 'archived'], true)) {
        $cursor_sql = ' AND (t.updated_at, t.id) < (?, ?)';
        $bind_types .= 'si';
        $bind_values[] = (string) $cursor['updated_at'];
        $bind_values[] = (int) $cursor['id'];
    } elseif (ctype_digit((string) $cursor['priority_rank'])) {
        $cursor_sql = " AND (
            COALESCE(t.due_date, '9999-12-31'),
            FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.id
        ) > (?, ?, ?)";
        $bind_types .= 'sii';
        $bind_values[] = (string) $cursor['due_date'];
        $bind_values[] = (int) $cursor['priority_rank'];
        $bind_values[] = (int) $cursor['id'];
    } else {
        $cursor = null;
    }
} else {
    $cursor = null;
}
$query_limit = $page_size;
$pagination = queryPagination($conn, $summary_from . " WHERE {$where_sql}", $pagination_types, $pagination_values, $page_size, $_GET['page'] ?? null, $cursor_sql, substr($bind_types, strlen($pagination_types)), array_slice($bind_values, count($pagination_values)), $summary[$view]);
$current_page = $pagination['page'];
$page_offset = $pagination['offset'];
$bind_types = $pagination_types;
$bind_values = $pagination_values;
$task_return_to = paginationUrl('tasks.php?' . http_build_query($queue_parameters), $current_page, $page_size);
$task_sql = followUpTaskSelectSql()
    . " WHERE {$where_sql}
        ORDER BY {$order_sql}
        LIMIT {$query_limit} OFFSET {$page_offset}";
$task_stmt = $conn->prepare($task_sql);
if (!$task_stmt) {
    http_response_code(500);
    exit('Unable to load the work queue.');
}
if ($bind_types !== '') {
    $task_bind = [$bind_types];
    foreach ($bind_values as &$bind_value) {
        $task_bind[] = &$bind_value;
    }
    unset($bind_value);
    $task_stmt->bind_param(...$task_bind);
}
$task_stmt->execute();
$tasks = $task_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$task_stmt->close();
$tasks = resolveInboxTaskTitles($conn, $tasks, $user_role);
require_once __DIR__ . '/workflow_task_helpers.php';
$email_follow_up_states = emailFollowUpStatesForTasks($conn, array_column($tasks, 'id'));
$queue_url = static function (array $overrides = []) use ($queue_parameters) {
    $parameters = array_merge($queue_parameters, $overrides);
    if ($parameters['scope'] !== $queue_parameters['scope']) {
        // Restore the destination view's saved size instead of overwriting it.
        unset($parameters['per_page']);
    }
    return 'tasks.php?' . http_build_query($parameters);
};
$subject_filter_record = $has_subject_filter
    ? followUpTaskSubjectRecord($conn, $subject_filter_type, $subject_filter_id)
    : null;
$new_task_parameters = [
    'return_to' => $task_return_to,
];
if ($has_subject_filter) {
    $new_task_parameters['subject_type'] = $subject_filter_type;
    $new_task_parameters['subject_id'] = (int) $subject_filter_id;
}
$new_task_url = 'add_task.php?' . http_build_query($new_task_parameters);
$view_labels = followUpTaskQueueViews();
$view_labels['completed'] = 'Completed or canceled';
$status_labels = followUpTaskStatuses();
$priority_labels = followUpTaskPriorities();
$active_task_statuses = followUpTaskActiveStatuses();
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Tasks'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/tasks.min.css',
  ),
  'scripts' => ['assets/js/task-attention.min.js'],
)); ?>
<body class="tasks-body">
<?php include 'templates/header.php'; ?>
<main class="container tasks-page">
    <div class="page-heading tasks-heading">
        <div>
            <h1>Tasks</h1>
            <p class="page-intro">Make the next action, owner, and due date visible.</p>
        </div>
        <div class="page-heading-actions">
            <a href="standard_tasks.php" class="button-secondary">Standard Event Tasks</a>
            <?php if ($can_manage_tasks): ?>
                <a href="<?php echo htmlspecialchars($new_task_url, ENT_QUOTES, 'UTF-8'); ?>" class="button-add">+ New Task</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($action_message !== ''): ?><p class="success" role="status"><?php echo htmlspecialchars($action_message, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <?php if ($action_error !== ''): ?><p class="error" role="alert"><?php echo htmlspecialchars($action_error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>

    <nav class="dashboard-heading" aria-label="Filters for the Selected Task Ownership">
        <?php include __DIR__ . '/templates/landscape.php'; ?>
        <div class="summary-grid task-summary-grid">
            <?php foreach ([
                'all' => 'M9 6h12M9 12h12M9 18h12M3 6h1M3 12h1M3 18h1',
                'overdue' => 'M12 3a9 9 0 1 1-0.01 0ZM12 8v5m0 3v.2',
                'today' => 'M7 3v4m10-4v4M3 10h18M6 5h12q3 0 3 3v10q0 3-3 3H6q-3 0-3-3V8q0-3 3-3ZM9 15l2 2 4-4',
                'upcoming' => 'M4 12h16m-7-7 7 7-7 7',
                'waiting' => 'M12 3a9 9 0 1 1-0.01 0ZM12 7v5l3 2',
                'completed' => 'M20 12v6q0 3-3 3H6q-3 0-3-3V6q0-3 3-3h10M8 11l4 4L22 5',
            ] as $summary_view => $icon_path): ?>
                <a class="summary-card<?= $view === $summary_view ? ' is-selected' : '' ?>"
                   href="<?= htmlspecialchars($queue_url(['view' => $summary_view]), ENT_QUOTES, 'UTF-8') ?>"<?= $view === $summary_view ? ' aria-current="page"' : '' ?>>
                    <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="<?= $icon_path ?>"/></svg></span>
                    <span><small><?= htmlspecialchars($view_labels[$summary_view], ENT_QUOTES, 'UTF-8') ?></small><strong><?= (int) $summary[$summary_view] ?></strong></span>
                </a>
            <?php endforeach; ?>
        </div>
    </nav>

    <div class="list-controls task-list-controls directory-list-controls">
        <div class="directory-filter-row">
            <?php renderListContextTabs([
                'active' => ['Active', $queue_url(['view' => $view === 'archived' ? 'all' : $view])],
                'archived' => ['Archived', $queue_url(['view' => 'archived'])],
            ], $view === 'archived' ? 'archived' : 'active', 'Task Context', $listCounts); ?>
            <nav class="task-scope-selector control-group" aria-label="Task Ownership">
                <?php foreach ($scope_labels as $scope_value => $scope_label): ?><a class="sort-button<?php echo $scope === $scope_value ? ' active' : ''; ?>" href="<?php echo htmlspecialchars($queue_url(['scope' => $scope_value]), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $scope === $scope_value ? ' aria-current="page"' : ''; ?>><?php echo htmlspecialchars($scope_label, ENT_QUOTES, 'UTF-8'); ?></a><?php endforeach; ?>
            </nav>
            <form method="get" action="tasks.php" class="list-search-form unified-list-filter" role="search">
                <input type="hidden" name="view" value="<?php echo htmlspecialchars($view, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="scope" value="<?php echo htmlspecialchars($scope, ENT_QUOTES, 'UTF-8'); ?>">
                <?php if ($has_subject_filter): ?>
                    <input type="hidden" name="subject_type" value="<?php echo htmlspecialchars($subject_filter_type, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="subject_id" value="<?php echo (int) $subject_filter_id; ?>">
                <?php endif; ?>
                <?php if ($selected_task_id): ?><input type="hidden" name="task_id" value="<?php echo $selected_task_id; ?>"><?php endif; ?>
                <label class="visually-hidden" for="task-search">Search Tasks</label>
                <span class="search-icon" aria-hidden="true">⌕</span>
                <input type="search" id="task-search" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search Tasks" title="Search Tasks, Records, and Assignees">
                <?php if ($search !== ''): ?><a href="<?php echo htmlspecialchars($queue_url(['q' => '']), ENT_QUOTES, 'UTF-8'); ?>" class="clear-search">Clear</a><?php endif; ?>
                <button type="submit" class="button-secondary" data-pending-reminder="list-search">Search</button>
                <a href="tasks.php?scope=everyone" class="button-secondary task-clear-filters">Clear Filters</a>
            </form>
        </div>
    </div>

    <?php if ($subject_filter_record): ?>
        <p class="result-context">Showing tasks for <a href="<?php echo htmlspecialchars($subject_filter_record['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($subject_filter_record['label'], ENT_QUOTES, 'UTF-8'); ?></a>. <a href="<?php echo htmlspecialchars($queue_url(['subject_type' => '', 'subject_id' => '']), ENT_QUOTES, 'UTF-8'); ?>">Clear Record Filter</a></p>
    <?php endif; ?>
    <?php renderPagination($pagination['total'], $current_page, $page_size, $task_return_to, 'tasks', 'Work queue pages'); ?>
    <div class="task-table-pane record-table-pane">
    <?php include 'templates/task_bulk_toolbar.php'; ?>
    <div class="data-table-scroll">
    <table class="task-table data-table mobile-record-table">
        <thead><tr><th>Due</th><th>Task</th><th>Related Record</th><th>Owner</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if (!$tasks): ?><tr><td colspan="6" class="empty-state">No tasks match this work queue.</td></tr><?php endif; ?>
        <?php foreach ($tasks as $task): ?>
            <?php
            $is_archived = !empty($task['is_archived']);
            $due = followUpTaskDueState($task['due_date'], $business_date);
            $due_presentation = followUpTaskDuePresentation($task['due_date'], $task['status'], $business_date, $is_archived);
            $row_due_key = !$is_archived && in_array($task['status'], $active_task_statuses, true)
                ? $due['key']
                : 'none';
            $needs_overdue_attention = $row_due_key === 'overdue'
                && $due_presentation['days_overdue'] > 3;
            $task_due_aria_label = match ($row_due_key) {
                'overdue' => 'Overdue, Due ' . $task['due_date'],
                'today' => 'Due Today, ' . $task['due_date'],
                'upcoming' => $due_presentation['detail'] . ', due ' . $task['due_date'],
                default => !empty($task['due_date'])
                    ? 'Due ' . $task['due_date']
                    : $due['label'],
            };
            $subject = followUpTaskSubjectFromRow($task);
            $task_priority_label = $priority_labels[$task['priority']] . ' Priority';
            $task_edit_url = 'edit_task.php?' . http_build_query([
                'id' => (int) $task['id'],
                'return_to' => $task_return_to,
            ]);
            $inbox_url = followUpTaskInboxUrl($task, $user_role);
            $task_record_url = $inbox_url ?? ($subject['type'] === 'engagement'
                ? $subject['url'] . (in_array($task['status'], $active_task_statuses, true)
                    ? '#follow-up-task-' . (int) $task['id']
                    : '#engagement-tasks')
                : $task_edit_url);
            ?>
            <tr class="task-row task-row-<?php echo htmlspecialchars($row_due_key, ENT_QUOTES, 'UTF-8'); ?><?php echo $needs_overdue_attention ? ' task-row-needs-attention' : ''; ?>">
                <td data-field="Due">
                    <span class="bulk-delete-record">
                    <?php if ($can_manage_tasks): ?><input type="checkbox" form="task-bulk-form" name="selected_ids[]" value="<?php echo (int)$task['id']; ?>" data-task-selection aria-label="<?php echo htmlspecialchars('Select '.$task['title'],ENT_QUOTES,'UTF-8'); ?>"><input type="hidden" form="task-bulk-form" name="versions[<?php echo (int)$task['id']; ?>]" value="<?php echo htmlspecialchars($task['updated_at'],ENT_QUOTES,'UTF-8'); ?>"><?php endif; ?>
                    <span>
                    <?php if (!empty($task['due_date'])): ?>
                        <time class="task-due-date" datetime="<?php echo htmlspecialchars($task['due_date'], ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($task_due_aria_label, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($due_presentation['date_label'], ENT_QUOTES, 'UTF-8'); ?></time>
                    <?php else: ?>
                        <span class="task-due-date"><?php echo htmlspecialchars($due_presentation['date_label'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                    <?php if ($due_presentation['detail'] !== ''): ?><small class="task-due-detail"><?php echo htmlspecialchars($due_presentation['detail'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                    </span>
                    </span>
                </td>
                <td data-field="Task">
                    <?php if ($inbox_url || ($can_manage_tasks && !$is_archived)): ?><a class="record-link" href="<?php echo htmlspecialchars($task_record_url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?></a><?php else: ?><strong><?php echo htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?></strong><?php endif; ?>
                    <div class="task-record-priority"><span class="task-priority-legend-item task-priority-<?php echo htmlspecialchars($task['priority'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($task_priority_label, ENT_QUOTES, 'UTF-8'); ?></span></div>
                    <?php if (($can_manage_tasks || !$task['inbox_reply_task_id']) && (string)$task['details'] !== ''): ?>
                        <small class="task-notes-preview"><?= htmlspecialchars(mb_strimwidth($task['details'], 0, 160, '…'), ENT_QUOTES, 'UTF-8') ?></small>
                    <?php endif; ?>
                    <?php if (isset($email_follow_up_states[(int) $task['id']])): $emailState = $email_follow_up_states[(int) $task['id']]; ?>
                    <small><a href="outbound_mail.php?id=<?php echo $emailState['id']; ?>"><?php echo htmlspecialchars($emailState['label'], ENT_QUOTES, 'UTF-8'); ?></a></small>
                    <?php endif; ?>
                    <?php if ($task['status'] === 'waiting' && !empty($task['waiting_on'])): ?><small class="task-waiting-on">Waiting on: <?php echo htmlspecialchars($task['waiting_on'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                </td>
                <td data-field="Related Record">
                    <?php if ($inbox_url): ?>
                        <a href="<?= htmlspecialchars($inbox_url, ENT_QUOTES, 'UTF-8') ?>">Open Message in MessageMonkey</a>
                    <?php elseif ($task['inbox_reply_task_id'] && $can_manage_tasks): ?>
                        <small>Original Message Unavailable</small>
                    <?php else: ?>
                        <a href="<?= htmlspecialchars($subject['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($subject['label'], ENT_QUOTES, 'UTF-8') ?></a><small><?= htmlspecialchars(ucfirst($subject['type']), ENT_QUOTES, 'UTF-8') ?></small>
                    <?php endif; ?>
                </td>
                <td data-field="Owner"><span class="table-username"><?php echo htmlspecialchars($task['assignee_username'] ?: 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></span></td>
                <td data-field="Status"><?php if ($is_archived): ?><span class="task-status task-status-canceled">Archived</span> <?php endif; ?><span class="task-status task-status-<?php echo htmlspecialchars($task['status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($status_labels[$task['status']], ENT_QUOTES, 'UTF-8'); ?></span></td>
                <td data-field="Actions">
                    <?php if ($can_manage_tasks): ?>
                    <div class="task-actions">
                        <?php if (!$is_archived): ?>
                        <a href="<?php echo htmlspecialchars($task_edit_url, ENT_QUOTES, 'UTF-8'); ?>" class="action-button action-icon-button edit-button" aria-label="Edit Task" title="Edit" data-tooltip="Edit"><?php echo actionIconSvg('edit'); ?></a>
                        <?php if (in_array($task['status'], ['completed', 'canceled'], true)): ?>
                            <form method="post" action="tasks.php"><?php echo csrfInput(); ?><input type="hidden" name="action" value="set_status"><input type="hidden" name="status" value="open"><input type="hidden" name="task_id" value="<?php echo (int) $task['id']; ?>"><input type="hidden" name="task_version" value="<?php echo htmlspecialchars($task['updated_at'], ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="return_to" value="<?php echo htmlspecialchars($task_return_to, ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="action-button action-icon-button restore-button" aria-label="Reopen Task" title="Reopen" data-tooltip="Reopen"><?php echo actionIconSvg('restore'); ?></button></form>
                        <?php else: ?>
                            <?php if ($task['status'] !== 'in_progress'): ?><form method="post" action="tasks.php"><?php echo csrfInput(); ?><input type="hidden" name="action" value="set_status"><input type="hidden" name="status" value="in_progress"><input type="hidden" name="task_id" value="<?php echo (int) $task['id']; ?>"><input type="hidden" name="task_version" value="<?php echo htmlspecialchars($task['updated_at'], ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="return_to" value="<?php echo htmlspecialchars($task_return_to, ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="action-button action-icon-button start-button" aria-label="Start Task" title="Start" data-tooltip="Start"><?php echo actionIconSvg('start'); ?></button></form><?php endif; ?>
                            <form method="post" action="tasks.php"><?php echo csrfInput(); ?><input type="hidden" name="action" value="set_status"><input type="hidden" name="status" value="completed"><input type="hidden" name="task_id" value="<?php echo (int) $task['id']; ?>"><input type="hidden" name="task_version" value="<?php echo htmlspecialchars($task['updated_at'], ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="return_to" value="<?php echo htmlspecialchars($task_return_to, ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="action-button action-icon-button complete-button" aria-label="Complete Task" title="Complete" data-tooltip="Complete"><?php echo actionIconSvg('complete'); ?></button></form>
                        <?php endif; ?>
                        <?php endif; ?>
                        <?php
                        $archive_task = $task;
                        $archive_task_return_to = $task_return_to;
                        include 'templates/task_archive_action.php';
                        ?>
                        <?php if (canDeleteEntries($user_role)): ?>
                            <form method="post" action="tasks.php" data-admin-unlock-required data-confirm="Permanently delete this task?"><?php echo csrfInput(); ?><input type="hidden" name="action" value="delete"><input type="hidden" name="task_id" value="<?php echo (int) $task['id']; ?>"><input type="hidden" name="return_to" value="<?php echo htmlspecialchars($task_return_to, ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="action-button action-icon-button delete-button" aria-label="Delete Task" title="Delete" data-tooltip="Delete"><?php echo actionIconSvg('delete'); ?></button></form>
                        <?php endif; ?>
                        <?php if (!$is_archived && $task['assigned_to'] === null): ?>
                            <form class="task-assign-action" method="post" action="tasks.php"><?php echo csrfInput(); ?><input type="hidden" name="action" value="assign_to_me"><input type="hidden" name="task_id" value="<?php echo (int) $task['id']; ?>"><input type="hidden" name="task_version" value="<?php echo htmlspecialchars($task['updated_at'], ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="return_to" value="<?php echo htmlspecialchars($task_return_to, ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="task-action-button">Assign to Me</button></form>
                        <?php endif; ?>
                    </div>
                    <?php else: ?><span class="task-read-only-label">Read Only</span><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    </div>

    <?php renderPagination($pagination['total'], $current_page, $page_size, $task_return_to, 'tasks', 'Work queue pages'); ?>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>
