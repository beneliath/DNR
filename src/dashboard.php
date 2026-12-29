<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/dashboard_helpers.php';
require_once __DIR__ . '/shared/christmas.php';
require_once __DIR__ . '/follow_up_task_helpers.php';
require_once __DIR__ . '/booking_inquiry_helpers.php';
require_once __DIR__ . '/notification_helpers.php';
$conn = applicationDatabaseConnection();
startSecureSession();
requireLogin();
generateCsrfToken();
releaseApplicationSessionLock();

$user_id = (int) ($_SESSION['user_id'] ?? 0);
$user_role = (string) ($_SESSION['role'] ?? '');
$can_manage = in_array($user_role, ['admin', 'editor'], true);
$business_date = applicationBusinessDate();
$dashboard_upcoming_days = applicationWorkflowSetting('dashboard_upcoming_days');
$upcoming_window_end = applicationBusinessDateOffset($dashboard_upcoming_days);
$upcoming_engagements_url = 'engagements.php?' . http_build_query([
    'status' => 'active',
    'lifecycle' => 'active',
    'sort_by' => 'date',
    'date_sort' => 'asc',
    'date_from' => $business_date,
    'date_to' => $upcoming_window_end,
]);
$business_timezone = new DateTimeZone(applicationTimezoneName());
$inquiry_attention_cutoff = applicationBusinessDateOffset(-3, new DateTimeImmutable($business_date, $business_timezone));
$booking_month_start = new DateTimeImmutable(
    substr($business_date, 0, 7) . '-01 00:00:00',
    $business_timezone
);
$booking_next_month_start = $booking_month_start->modify('+1 month');
$booking_month_start_utc = $booking_month_start
    ->setTimezone(new DateTimeZone('UTC'))
    ->format('Y-m-d H:i:s');
$booking_next_month_start_utc = $booking_next_month_start
    ->setTimezone(new DateTimeZone('UTC'))
    ->format('Y-m-d H:i:s');

try {
    $upcoming_engagements = fetchDashboardUpcomingEngagements(
        $conn,
        $business_date,
        $upcoming_window_end
    );

    $readiness_page = max(1, min(1000000, (int)($_GET['readiness_page'] ?? 1)));
    $readiness_items = fetchDashboardUpcomingEngagements($conn, $business_date, $upcoming_window_end, 8, true, ($readiness_page-1)*8);
    if (!$readiness_items && $readiness_page > 1) {
        $readiness_page = 1;
        $readiness_items = fetchDashboardUpcomingEngagements($conn, $business_date, $upcoming_window_end, 8, true);
    }
    $readiness_total = (int)($readiness_items[0]['dashboard_total'] ?? 0);
    $my_tasks = resolveInboxTaskTitles($conn, fetchDashboardMyTasks($conn, $user_id), $user_role);
    $booking_inquiries = fetchDashboardBookingInquiries($conn, $user_id);
    $booking_inquiry_count = fetchDashboardOpenBookingInquiryCount(
        $conn,
        $booking_month_start_utc,
        $booking_next_month_start_utc
    );
    $booking_pipeline_health = fetchDashboardBookingPipelineHealth(
        $conn,
        $business_date,
        applicationBusinessDateOffset(7)
    );
    $financial_closeouts = fetchDashboardFinancialCloseouts($conn, $business_date);
    $request_reminder_counts = fetchTaskReminderCounts(
        $conn, $user_id, $user_role, $business_date,
        $financial_closeouts === [] ? 0 : (int) $financial_closeouts[0]['dashboard_total']
    );
    $all_tasks = $conn->query("SELECT COUNT(*) AS total FROM follow_up_tasks
        WHERE is_archived = 0 AND status IN ('open', 'in_progress', 'waiting')
          AND " . followUpTaskUnarchivedParentSql('follow_up_tasks'));
    $task_summary = [
        'all' => (int) $all_tasks->fetch_assoc()['total'],
        'active' => $request_reminder_counts['active'],
        'overdue' => $request_reminder_counts['dashboard_overdue'],
        'today' => $request_reminder_counts['dashboard_today'],
    ];
    $inbound_review_count = $can_manage
        ? fetchDashboardInboundReviewCount($conn)
        : 0;
} catch (Throwable $exception) {
    applicationLog('error', 'Dashboard loading failed', [
        'user_id' => $user_id,
        'error' => $exception->getMessage(),
    ]);
    abortApplication(503, 'The dashboard is temporarily unavailable.');
}

$financial_closeout_count = $financial_closeouts === []
    ? 0
    : (int) $financial_closeouts[0]['dashboard_total'];
$dashboard_return = 'dashboard.php' . ($readiness_page > 1 ? '?readiness_page=' . $readiness_page : '');
$displayed_upcoming_engagements = array_slice($upcoming_engagements, 0, 8);
$business_date_value = DateTimeImmutable::createFromFormat('!Y-m-d', $business_date);
$business_date_label = $business_date_value instanceof DateTimeImmutable
    ? $business_date_value->format('l, F j, Y')
    : $business_date;
$task_status_labels = followUpTaskStatuses();
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Dashboard'), [
    'styles' => [
        'assets/css/style.min.css',
        'assets/css/modern.min.css',
        'assets/css/pages/dashboard.min.css',
    ],
    'scripts' => ['assets/js/task-attention.min.js'],
]); ?>
<body class="dashboard-body">
<?php include 'templates/header.php'; ?>
<main class="container dashboard-page">
    <div class="dashboard-header">
        <h1 class="dashboard-date">
            <a href="view_calendar.php" aria-label="Open Calendar for <?= htmlspecialchars($business_date_label, ENT_QUOTES, 'UTF-8') ?>">
                <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18"/></svg>
                <time datetime="<?= htmlspecialchars($business_date, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($business_date_label, ENT_QUOTES, 'UTF-8') ?></time>
            </a>
        </h1>
        <?php if ($can_manage): ?>
            <div class="page-heading-actions" id="dashboard-actions">
                <a href="add_inquiry.php" class="button-secondary">+ New Inquiry</a>
                <a href="add_task.php?return_to=dashboard.php" class="button-secondary">+ New Task</a>
                <a href="index.php" class="button-add">+ New Engagement</a>
            </div>
        <?php endif; ?>
    </div>
    <?php include __DIR__ . '/templates/record_shortcuts.php'; ?>
    <section class="dashboard-heading" aria-label="Daily Operations Summary">
        <?php include 'templates/landscape.php'; ?>
        <div class="summary-grid dashboard-summary-grid">
            <a class="summary-card dashboard-summary-card" href="tasks.php?view=all">
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 6h12M9 12h12M9 18h12M3 6h1M3 12h1M3 18h1"/></svg></span>
                <span><small>All Active Tasks</small><strong><?php echo $task_summary['all']; ?></strong></span>
            </a>
            <a class="summary-card dashboard-summary-card" href="tasks.php?view=my">
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 12v6q0 3-3 3H6q-3 0-3-3V6q0-3 3-3h10M8 11l4 4L22 5"/></svg></span>
                <span><small>My Active Tasks</small><strong><?php echo $task_summary['active']; ?></strong></span>
            </a>
            <a class="summary-card dashboard-summary-card summary-danger" href="tasks.php?view=overdue&amp;owner=me">
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3a9 9 0 1 1-0.01 0ZM12 8v5m0 3v.2"/></svg></span>
                <span><small>My Overdue Tasks</small><strong><?php echo $task_summary['overdue']; ?></strong></span>
            </a>
            <a class="summary-card dashboard-summary-card" href="inquiries.php?view=active">
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 4h12v12M20 4 4 20"/></svg></span>
                <span><small>Booking Inquiries</small><strong><?php echo $booking_inquiry_count; ?></strong></span>
            </a>
            <?php if ($financial_closeout_count > 0): ?>
                <a class="summary-card dashboard-summary-card summary-review" href="#financial-closeouts" data-dashboard-highlight="financial-closeouts">
                    <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><ellipse cx="9" cy="6" rx="7" ry="3"/><path d="M2 6v10c0 1.7 3.1 3 7 3M2 11c0 1.7 3.1 3 7 3M16 6v4"/><circle cx="16" cy="16" r="6"/></svg></span>
                    <span><small>Financial Closeouts</small><strong><?php echo $financial_closeout_count; ?></strong></span>
                </a>
            <?php else: ?>
                <div class="summary-card dashboard-summary-card summary-review dashboard-summary-card-disabled" aria-disabled="true">
                    <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><ellipse cx="9" cy="6" rx="7" ry="3"/><path d="M2 6v10c0 1.7 3.1 3 7 3M2 11c0 1.7 3.1 3 7 3M16 6v4"/><circle cx="16" cy="16" r="6"/></svg></span>
                    <span><small>Financial Closeouts</small><strong>0</strong></span>
                </div>
            <?php endif; ?>
            <?php if ($can_manage): ?>
                <a class="summary-card dashboard-summary-card dashboard-summary-mail" href="inbound_mail.php?status=review">
                    <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 5h14q3 0 3 3v8q0 3-3 3H5q-3 0-3-3V8q0-3 3-3ZM3 7l9 6 9-6"/></svg></span>
                    <span><small>Mail for Review</small><strong><?php echo $inbound_review_count; ?></strong></span>
                </a>
            <?php endif; ?>
        </div>
    </section>

    <div class="dashboard-primary-grid">
        <section class="dashboard-panel" id="my-work" aria-labelledby="my-work-heading">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="my-work-heading">My Tasks</h2>
                    <p><?php echo $task_summary['today']; ?> due today, ordered by urgency and due date.</p>
                </div>
                <a href="tasks.php?view=my" class="button-secondary dashboard-panel-button">Open Tasks</a>
            </div>
            <?php if ($my_tasks === []): ?>
                <div class="dashboard-empty-state"><strong>No active assigned work</strong><span>You are caught up.</span></div>
            <?php else: ?>
                <div class="task-focus" role="group" aria-label="Filter Displayed Tasks">
                    <button data-button="toggle" type="button" aria-pressed="true" data-focus-tasks="all">All</button>
                    <button data-button="toggle" type="button" aria-pressed="false" data-focus-tasks="today">Due Today</button>
                    <button data-button="toggle" type="button" aria-pressed="false" data-focus-tasks="overdue">Overdue</button>
                    <span role="status"></span>
                </div>
                <ul class="dashboard-record-list dashboard-task-list">
                    <?php foreach ($my_tasks as $task): ?>
                        <?php
                        $due_state = followUpTaskDueState($task['due_date'], $business_date);
                        $due_presentation = followUpTaskDuePresentation($task['due_date'], $task['status'], $business_date);
                        $needs_overdue_attention = $due_state['key'] === 'overdue'
                            && $due_presentation['days_overdue'] > 3;
                        $subject = followUpTaskSubjectFromRow($task);
                        $inbox_url = followUpTaskInboxUrl($task, $user_role);
                        $task_url = $inbox_url ?? ($can_manage
                            ? 'edit_task.php?' . http_build_query([
                                'id' => (int) $task['id'],
                                'return_to' => 'dashboard.php',
                            ])
                            : $subject['url']);
                        ?>
                        <li class="task-row-<?php echo htmlspecialchars($due_state['key'], ENT_QUOTES, 'UTF-8'); ?><?php echo $needs_overdue_attention ? ' task-row-needs-attention' : ''; ?>">
                            <div class="dashboard-record-main">
                                <a class="record-link" href="<?php echo htmlspecialchars($task_url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $task['title'], ENT_QUOTES, 'UTF-8'); ?></a>
                                <?php if ($inbox_url !== null): ?>
                                    <span>MessageMonkey Inbox</span>
                                <?php else: ?>
                                    <span><a href="<?php echo htmlspecialchars($subject['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($subject['label'], ENT_QUOTES, 'UTF-8'); ?></a></span>
                                <?php endif; ?>
                                <div class="dashboard-record-badges">
                                    <span class="task-priority-legend-item task-priority-<?php echo htmlspecialchars((string) $task['priority'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(followUpTaskPriorities()[$task['priority']] . ' Priority', ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="task-status task-status-<?php echo htmlspecialchars((string) $task['status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($task_status_labels[$task['status']] ?? (string) $task['status'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                            </div>
                            <div class="dashboard-record-meta">
                                <div class="dashboard-due">
                                    <?php if (!empty($task['due_date'])): ?>
                                        <time class="dashboard-due-date" datetime="<?php echo htmlspecialchars($task['due_date'], ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars($task['due_date'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($due_presentation['date_label'], ENT_QUOTES, 'UTF-8'); ?></time>
                                    <?php else: ?>
                                        <span class="dashboard-due-date"><?php echo htmlspecialchars($due_presentation['date_label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if ($due_presentation['detail'] !== ''): ?><small class="dashboard-due-detail"><?php echo htmlspecialchars($due_presentation['detail'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <section class="dashboard-panel" id="upcoming-engagements" aria-labelledby="upcoming-engagements-heading">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="upcoming-engagements-heading">Upcoming Engagements</h2>
                    <p>Scheduled events beginning or continuing during the next <?php echo $dashboard_upcoming_days; ?> days.</p>
                </div>
                <a href="<?php echo htmlspecialchars($upcoming_engagements_url, ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary dashboard-panel-button">View List</a>
            </div>
            <?php if ($displayed_upcoming_engagements === []): ?>
                <div class="dashboard-empty-state"><strong>No upcoming engagements</strong><span>The next <?php echo $dashboard_upcoming_days; ?> days are clear.</span></div>
            <?php else: ?>
                <ul class="dashboard-record-list">
                    <?php foreach ($displayed_upcoming_engagements as $engagement): ?>
                        <?php
                        $issues = dashboardEngagementReadinessIssues($engagement);
                        $readiness_return = $dashboard_return . '#upcoming-engagements';
                        $event_day_url = 'view_engagement.php?' . http_build_query([
                            'id' => $engagement['id'], 'mode' => 'event-day', 'return_to' => $readiness_return,
                        ]);
                        $status_class = str_replace('_', '-', (string) $engagement['confirmation_status']);
                        ?>
                        <li>
                            <?php $tile_date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $engagement['event_start_date']); ?>
                            <?php if ($tile_date): ?><time class="event-date-tile" aria-hidden="true" datetime="<?= $tile_date->format('Y-m-d') ?>"><?= $tile_date->format('M') ?><b><?= $tile_date->format('j') ?></b></time><?php endif; ?>
                            <div class="dashboard-record-main">
                                <a class="record-link" href="view_engagement.php?id=<?php echo (int) $engagement['id']; ?>"><?php echo htmlspecialchars(dashboardEngagementLabel($engagement), ENT_QUOTES, 'UTF-8'); ?></a>
                                <span><?php echo htmlspecialchars((string) $engagement['organization_name'], ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars(dashboardDateRangeLabel($engagement['event_start_date'], $engagement['event_end_date']), ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php include __DIR__ . '/templates/dashboard_readiness.php'; ?>
                            </div>
                            <div class="dashboard-record-meta">
                                <a class="dashboard-event-day<?= $engagement['event_start_date'] <= $business_date ? ' is-today' : '' ?>" href="<?= htmlspecialchars($event_day_url) ?>">Event Day<span class="visually-hidden"> for <?= htmlspecialchars(dashboardEngagementLabel($engagement)) ?></span></a>
                                <span class="dashboard-status dashboard-status-<?php echo htmlspecialchars($status_class, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(dashboardConfirmationStatusLabel($engagement['confirmation_status']), ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

    </div>

    <div class="dashboard-attention-heading">
        <div><h2>Needs Attention</h2><p>Shared team priorities · readiness, routing, and closeouts.</p></div>
    </div>

    <div class="dashboard-attention-grid">
        <section class="dashboard-panel" id="event-readiness" aria-labelledby="event-readiness-heading">
            <div class="dashboard-panel-heading">
                <div>
                    <h3 id="event-readiness-heading">Event Readiness</h3>
                    <p>Missing essentials for events in the next <?php echo $dashboard_upcoming_days; ?> days.</p>
                    <?php if ($readiness_total > 8): ?>
                        <nav aria-label="Event Readiness Pages">
                            <?php if ($readiness_page > 1): ?><a href="?readiness_page=<?= $readiness_page-1 ?>#event-readiness">Previous</a><?php endif; ?>
                            <?= ($readiness_page-1)*8+1 ?>–<?= min($readiness_page*8,$readiness_total) ?> of <?= $readiness_total ?>
                            <?php if ($readiness_page*8 < $readiness_total): ?><a href="?readiness_page=<?= $readiness_page+1 ?>#event-readiness">Next</a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($readiness_items === []): ?>
                <div class="dashboard-empty-state dashboard-empty-success"><strong>Upcoming records are ready</strong><span>No missing essentials were found.</span></div>
            <?php else: ?>
                <ul class="dashboard-attention-list">
                    <?php foreach ($readiness_items as $engagement): ?>
                        <li>
                            <a class="record-link" href="<?php echo $can_manage ? 'edit_engagement.php' : 'view_engagement.php'; ?>?id=<?php echo (int) $engagement['id']; ?>"><?php echo htmlspecialchars(dashboardEngagementLabel($engagement), ENT_QUOTES, 'UTF-8'); ?></a>
                            <?php
                            $issues = dashboardEngagementReadinessIssues($engagement);
                            $readiness_return = $dashboard_return . '#event-readiness';
                            include __DIR__ . '/templates/dashboard_readiness.php';
                            ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel" id="financial-closeouts" aria-labelledby="financial-closeouts-heading">
            <div class="dashboard-panel-heading">
                <div>
                    <h3 id="financial-closeouts-heading">Financial Closeouts</h3>
                    <p>Past scheduled events without a finalized financial report.</p>
                </div>
            </div>
            <?php if ($financial_closeouts === []): ?>
                <div class="dashboard-empty-state dashboard-empty-success"><strong>Closeouts are current</strong><span>No completed event is waiting for final figures.</span></div>
            <?php else: ?>
                <ul class="dashboard-attention-list dashboard-closeout-list">
                    <?php foreach ($financial_closeouts as $engagement): ?>
                        <?php $closeout_due = followUpTaskDueState($engagement['closeout_due_date'], $business_date); ?>
                        <li class="task-row-<?php echo htmlspecialchars($closeout_due['key'], ENT_QUOTES, 'UTF-8'); ?>">
                            <div>
                                <a class="record-link" href="<?php echo $can_manage ? 'close_engagement.php' : 'view_engagement.php'; ?>?id=<?php echo (int) $engagement['id']; ?>"><?php echo htmlspecialchars(dashboardEngagementLabel($engagement), ENT_QUOTES, 'UTF-8'); ?></a>
                                <span><?php echo htmlspecialchars((string) $engagement['organization_name'], ENT_QUOTES, 'UTF-8'); ?> · ended <?php echo htmlspecialchars(dashboardDateRangeLabel($engagement['event_end_date'] ?: $engagement['event_start_date'], null), ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <strong>since event: <?php echo (int) $engagement['days_overdue']; ?> day<?php echo (int) $engagement['days_overdue'] === 1 ? '' : 's'; ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
    <details class="dashboard-pipeline-disclosure">
        <summary>Booking Pipeline <span><?php echo $booking_inquiry_count; ?> Active Inquiries · <?php echo $booking_pipeline_health['overdue']; ?> Overdue Next Actions</span></summary>
    <div class="dashboard-inquiry-grid">
    <section class="dashboard-panel" id="booking-inquiries" aria-labelledby="booking-inquiries-heading">
        <div class="dashboard-panel-heading">
            <div><h2 id="booking-inquiries-heading">Inquiry Next Actions</h2><p>Active opportunities owned by you or waiting for an owner.</p></div>
            <a href="inquiries.php?view=active&amp;owner=me" class="button-secondary dashboard-panel-button">Open My Inquiries</a>
        </div>
        <?php if ($booking_inquiries === []): ?>
            <div class="dashboard-empty-state"><strong>No inquiry actions waiting</strong><span>The active pipeline is clear for you.</span></div>
        <?php else: ?>
            <ul class="dashboard-record-list dashboard-task-list">
                <?php foreach ($booking_inquiries as $inquiry): ?>
                    <?php
                    $inquiry_due = followUpTaskDueState($inquiry['next_action_due_date'], $business_date);
                    $inquiry_due_presentation = followUpTaskDuePresentation($inquiry['next_action_due_date'], 'open', $business_date);
                    $inquiry_needs_attention = $inquiry_due['key'] === 'overdue'
                        && $inquiry['next_action_due_date'] < $inquiry_attention_cutoff;
                    ?>
                    <li class="task-row-<?php echo htmlspecialchars($inquiry_due['key'], ENT_QUOTES, 'UTF-8'); ?><?php echo $inquiry_needs_attention ? ' task-row-needs-attention' : ''; ?>">
                        <div class="dashboard-record-main">
                            <a class="record-link" href="view_inquiry.php?id=<?php echo (int) $inquiry['id']; ?>"><?php echo htmlspecialchars(bookingInquiryDisplayLabel($inquiry['title']), ENT_QUOTES, 'UTF-8'); ?></a>
                            <span><?php echo htmlspecialchars((string) ($inquiry['next_action'] ?: 'Set the next action'), ENT_QUOTES, 'UTF-8'); ?></span>
                            <div class="dashboard-record-badges">
                                <span class="task-priority-legend-item task-priority-<?php echo htmlspecialchars($inquiry['priority'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(bookingInquiryPriorities()[$inquiry['priority']] . ' Priority', ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="dashboard-status"><?php echo htmlspecialchars(bookingInquiryStages()[$inquiry['stage']], ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                        </div>
                        <div class="dashboard-record-meta">
                            <div class="dashboard-due">
                                <?php if (!empty($inquiry['next_action_due_date'])): ?>
                                    <time class="dashboard-due-date" datetime="<?php echo htmlspecialchars($inquiry['next_action_due_date'], ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars($inquiry['next_action_due_date'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($inquiry_due_presentation['date_label'], ENT_QUOTES, 'UTF-8'); ?></time>
                                <?php else: ?>
                                    <span class="dashboard-due-date"><?php echo htmlspecialchars($inquiry_due_presentation['date_label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endif; ?>
                                <?php if ($inquiry_due_presentation['detail'] !== ''): ?><small class="dashboard-due-detail"><?php echo htmlspecialchars($inquiry_due_presentation['detail'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="dashboard-panel dashboard-pipeline-health" aria-labelledby="pipeline-health-heading">
        <div class="dashboard-panel-heading">
            <div><h2 id="pipeline-health-heading">Pipeline Health</h2><p>Active inquiry gaps that need attention.</p></div>
            <a href="inquiries.php?view=active&amp;owner=" class="button-secondary dashboard-panel-button">Review All</a>
        </div>
        <nav class="dashboard-health-list" aria-label="Pipeline Health Filters">
            <a href="inquiries.php?view=active&amp;owner=unassigned"><span>Unassigned Inquiries</span><strong><?php echo $booking_pipeline_health['unassigned']; ?></strong></a>
            <a href="inquiries.php?view=active&amp;timing=overdue"><span>Overdue Next Actions</span><strong><?php echo $booking_pipeline_health['overdue']; ?></strong></a>
            <a href="inquiries.php?view=active&amp;timing=next_7_days"><span>Due in 7 Days</span><strong><?php echo $booking_pipeline_health['due_next_7_days']; ?></strong></a>
            <a href="inquiries.php?view=active&amp;timing=missing_action"><span>Missing Next Action</span><strong><?php echo $booking_pipeline_health['missing_next_action']; ?></strong></a>
        </nav>
    </section>
    </div>

    </details>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>
