<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/record_workspace_helpers.php';
require_once __DIR__ . '/chron_log_helpers.php';
require_once __DIR__ . '/presentation_export_helpers.php';
require_once __DIR__ . '/engagement_contact_helpers.php';
require_once __DIR__ . '/engagement_lifecycle_helpers.php';
require_once __DIR__ . '/financial_report_helpers.php';
require_once __DIR__ . '/presentation_helpers.php';
require_once __DIR__ . '/follow_up_task_helpers.php';
require_once __DIR__ . '/engagement_email_helpers.php';
require_once __DIR__ . '/engagement_view_helpers.php';
require_once __DIR__ . '/engagement_location_helpers.php';
require_once __DIR__ . '/two_factor_helpers.php';
startSecureSession();
requireLogin();

// Get user role from session
$user_role = $_SESSION['role'] ?? '';

$engagement_id = \Dnr\Http\RequestInput::positiveInt($_GET, 'id');
if ($engagement_id === null) {
    header("Location: engagements.php");
    exit();
}

// Fetch engagement details with organization name and contacts
$query = "SELECT e.*, COALESCE(caller.username, e.caller_name) AS caller_name,
                 o.organization_name, o.id as org_id
          FROM engagements e
          LEFT JOIN organizations o ON e.organization_id = o.id
          LEFT JOIN users caller ON caller.id = e.caller_user_id
          WHERE e.id = ?";

$stmt = $conn->prepare($query);
if ($stmt === false) abortApplication(503, 'The engagement details are temporarily unavailable.', ['error' => $conn->error]);

$stmt->bind_param("i", $engagement_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    header("Location: engagements.php");
    exit();
}

$engagement = $result->fetch_assoc();
$is_archived = !empty($engagement['is_deleted']);
$record_list_return = safeRecordReturnUrl($_GET['return_to'] ?? null, 'engagements.php' . ($is_archived ? '?status=archived' : ''));
$record_view_url = 'view_engagement.php?' . http_build_query(['id' => $engagement_id, 'return_to' => $record_list_return]);
$record_note_url = $record_view_url;
$record_note_entity = 'engagement';
$record_can_add_note = !$is_archived && in_array($user_role, ['admin', 'editor'], true);
$record_note_error = handleRecordAddNote($conn, 'engagement', (int) $engagement_id, $record_view_url);
$record_note_message = (string) ($_SESSION['record_note_message'] ?? '');
unset($_SESSION['record_note_message']);

$can_manage_engagement = !$is_archived && in_array($user_role, ['admin', 'editor'], true);
$chron_view_query = ['id' => $engagement_id, 'return_to' => $record_list_return];
$chron_view_query['chron_per_page'] = paginationPageSizePreference('view_engagement_chron', $_GET['chron_per_page'] ?? null);
$requested_chron_page = \Dnr\Http\RequestInput::positiveInt($_GET, 'chron_page');
if ($requested_chron_page !== null && $requested_chron_page > 1) {
    $chron_view_query['chron_page'] = $requested_chron_page;
}
$chron_view_url = 'view_engagement.php?' . http_build_query($chron_view_query);
$chron_edit_id = $can_manage_engagement
    ? \Dnr\Http\RequestInput::positiveInt($_GET, 'edit_chron') : null;
$chron_action_error = '';
$chron_edit_draft = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'add_note') {
    requireValidCsrfToken();
    if (!$can_manage_engagement) {
        http_response_code(403);
        exit('Forbidden.');
    }
    $chron_action = is_scalar($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
    if ($chron_action === 'delete_chron') {
        if ($user_role !== 'admin') {
            http_response_code(403);
            exit('Forbidden.');
        }
        requireRecentAdminElevation($chron_view_url . '#chron-log');
    }
    $chron_entry_id = \Dnr\Http\RequestInput::positiveInt($_POST, 'chron_entry_id');
    $chron_transaction_started = false;
    try {
        if ($chron_entry_id === null
            || !in_array($chron_action, ['edit_chron', 'archive_chron', 'delete_chron'], true)
        ) {
            throw new InvalidArgumentException('Select a valid Chron Log Entry action.');
        }
        $conn->begin_transaction();
        $chron_transaction_started = true;
        $chron_parent_stmt = $conn->prepare('SELECT is_deleted FROM engagements WHERE id = ? FOR UPDATE');
        $chron_parent_stmt->bind_param('i', $engagement_id);
        $chron_parent_stmt->execute();
        $chron_parent = $chron_parent_stmt->get_result()->fetch_assoc();
        $chron_parent_stmt->close();
        if (!$chron_parent || !empty($chron_parent['is_deleted'])) {
            $is_archived = true;
            $engagement['is_deleted'] = 1;
            $can_manage_engagement = false;
            throw new InvalidArgumentException('Archived engagements cannot be changed.');
        }
        if ($chron_action === 'edit_chron') {
            $chron_text = normalizeChronLogEntryText($_POST['chron_entry'] ?? null);
            $chron_versions = normalizeSubmittedChronLogVersions([
                $chron_entry_id => $_POST['chron_entry_version'] ?? null,
            ]);
            updateEntityChronLogEntries(
                $conn, 'engagement', $engagement_id,
                [$chron_entry_id => $chron_text], $chron_versions, (int) $_SESSION['user_id']
            );
            $chron_message = 'Chron Log Entry updated.';
        } elseif ($chron_action === 'archive_chron') {
            archiveEntityChronLogEntry($conn, 'engagement', $engagement_id, $chron_entry_id, (int) $_SESSION['user_id']);
            $chron_message = 'Chron Log Entry archived.';
        } else {
            deleteEntityChronLogEntry($conn, 'engagement', $engagement_id, $chron_entry_id);
            $chron_message = 'Chron Log Entry permanently deleted.';
        }
        $conn->commit();
        $_SESSION['engagement_action_message'] = $chron_message;
        header('Location: ' . $chron_view_url . '#chron-log');
        exit();
    } catch (Throwable $exception) {
        if ($chron_transaction_started) {
            $conn->rollback();
        }
        $chron_action_error = $exception instanceof InvalidArgumentException
            ? $exception->getMessage() : 'Unable to update the Chron Log Entry. Please try again.';
        if ($chron_action === 'edit_chron' && $chron_entry_id !== null) {
            $chron_edit_id = $chron_entry_id;
            $chron_edit_draft = [
                'text' => is_scalar($_POST['chron_entry'] ?? null) ? (string) $_POST['chron_entry'] : '',
                'version' => is_scalar($_POST['chron_entry_version'] ?? null) ? (string) $_POST['chron_entry_version'] : '',
            ];
        }
    }
}
$financial_report_message = (string) ($_SESSION['financial_report_message'] ?? '');
$engagement_action_message = (string) ($_SESSION['engagement_action_message'] ?? '');
unset($_SESSION['financial_report_message'], $_SESSION['engagement_action_message']);
generateCsrfToken();
releaseApplicationSessionLock();

$source_inquiry_stmt = $conn->prepare(
    'SELECT id, title FROM booking_inquiries WHERE converted_engagement_id = ? LIMIT 1'
);
$source_inquiry_stmt->bind_param('i', $engagement_id);
$source_inquiry_stmt->execute();
$source_inquiry = $source_inquiry_stmt->get_result()->fetch_assoc() ?: null;
$source_inquiry_stmt->close();

try {
    $financial_report = fetchEngagementFinancialReport($conn, $engagement_id);
    $financial_draft = $financial_report === null ? fetchEngagementFinancialDraft($conn, $engagement_id) : null;
} catch (Throwable $exception) {
    abortApplication(503, 'The engagement financial report is temporarily unavailable.', [
        'engagement_id' => $engagement_id,
        'error' => $exception->getMessage(),
    ]);
}

try {
    $contacts = fetchEngagementContacts($conn, $engagement_id);
    $contact_history = fetchEngagementContactHistory($conn, $engagement_id);
    $financial_revisions = fetchEngagementFinancialRevisions($conn, $engagement_id);
} catch (Throwable $exception) {
    abortApplication(503, 'The engagement contacts are temporarily unavailable.', [
        'engagement_id' => $engagement_id,
        'error' => $exception->getMessage(),
    ]);
}
try {
    $rescheduled_target = fetchEngagementRescheduleTarget($conn, $engagement_id);
    $rescheduled_sources = fetchEngagementRescheduleSources($conn, $engagement_id);
} catch (Throwable $exception) {
    abortApplication(503, 'The engagement lifecycle links are temporarily unavailable.', [
        'engagement_id' => $engagement_id,
        'error' => $exception->getMessage(),
    ]);
}
if ($rescheduled_target !== null) {
    $engagement['rescheduled_event_label'] = engagementReferenceLabel($rescheduled_target);
}
$financial_closeout_applicable = !in_array(
    (string) ($engagement['lifecycle_status'] ?? 'active'),
    ['postponed', 'canceled'],
    true
);
$engagement_marker = applicationInboundMarker($engagement_id);

// Fetch presentations associated with this engagement.
$presentation_stmt = $conn->prepare(
    "SELECT p.id, p.speaker_id, p.topic_title, p.presentation_date, p.presentation_time, s.name AS speaker_name, p.duration_minutes,
            p.expected_attendance, p.actual_attendance,
            EXISTS (SELECT 1 FROM presentation_notes n WHERE n.presentation_id = p.id AND n.speaker_id = p.speaker_id AND (n.storage_key IS NOT NULL OR n.pdf IS NOT NULL)) AS has_speaker_notes,
            EXISTS (SELECT 1 FROM presentation_slidedecks d WHERE d.presentation_id = p.id AND d.speaker_id = p.speaker_id AND d.storage_key IS NOT NULL) AS has_ppt_slidedeck,
            p.speaker_notes_qr_image IS NOT NULL AS has_speaker_notes_qr,
            p.speaker_website_qr_image IS NOT NULL AS has_speaker_website_qr,
            p.speaker_donation_qr_image IS NOT NULL AS has_speaker_donation_qr
     FROM presentations p
         INNER JOIN speakers s ON s.id = p.speaker_id
     WHERE p.engagement_id = ? AND p.is_archived = 0
     ORDER BY p.presentation_date, p.presentation_time, p.id"
);
if ($presentation_stmt === false) abortApplication(503, 'The engagement presentations are temporarily unavailable.', ['error' => $conn->error]);
$presentation_stmt->bind_param("i", $engagement_id);
$presentation_stmt->execute();
$presentations_result = $presentation_stmt->get_result();
$presentations = $presentations_result->fetch_all(MYSQLI_ASSOC);

try {
    $engagement_email_messages = fetchEngagementEmailMessages($conn, $engagement_id, 10);
} catch (Throwable $exception) {
    abortApplication(503, 'The engagement correspondence is temporarily unavailable.', [
        'engagement_id' => $engagement_id,
        'error' => $exception->getMessage(),
    ]);
}

try {
    $chron_page_size = $chron_view_query['chron_per_page'];
    $chron_entry_count = countActiveChronLogEntries($conn, $engagement_id);
    $chron_total_pages = max(1, (int) ceil($chron_entry_count / $chron_page_size));
    $chron_page = min(
        (\Dnr\Http\RequestInput::positiveInt($_GET, 'chron_page') ?? 1),
        $chron_total_pages
    );
    $chron_entries = fetchChronLogEntries(
        $conn,
        $engagement_id,
        false,
        $chron_page_size,
        ($chron_page - 1) * $chron_page_size
    );
    $archived_chron_count = (!$is_archived && canArchiveEntries($user_role))
        ? countArchivedChronLogEntries($conn, $engagement_id)
        : 0;
    $archived_presentation_count = (!$is_archived && canArchiveEntries($user_role))
        ? countArchivedEngagementPresentations($conn, $engagement_id)
        : 0;
} catch (Throwable $exception) {
    http_response_code(503);
    exit('The engagement details are temporarily unavailable while ' . applicationBrandName() . ' is being upgraded.');
}

$chron_edit_entry_found = false;
if ($can_manage_engagement && $chron_edit_id !== null) {
    foreach ($chron_entries as $chron_entry) {
        if ((int) $chron_entry['id'] === $chron_edit_id) {
            $chron_edit_entry_found = true;
            break;
        }
    }
    if (!$chron_edit_entry_found && $chron_action_error === '') {
        $chron_action_error = 'This Chron Log Entry is no longer available on this page.';
    }
}

$event_address_parts = [];
foreach (['event_address_line_1', 'event_address_line_2'] as $address_field) {
    if (!empty($engagement[$address_field])) {
        $event_address_parts[] = $engagement[$address_field];
    }
}
$event_city_line = trim(implode(', ', array_filter([
    $engagement['event_city'] ?? '',
    $engagement['event_state'] ?? ''
])));
if (!empty($engagement['event_zipcode'])) {
    $event_city_line = trim($event_city_line . ' ' . $engagement['event_zipcode']);
}
if ($event_city_line !== '') {
    $event_address_parts[] = $event_city_line;
}
if (!empty($engagement['event_country'])) {
    $event_address_parts[] = $engagement['event_country'];
}

// Close statements
$stmt->close();
$presentation_stmt->close();

$engagement_progress = engagementViewProgress($engagement);
$engagement_readiness = engagementViewReadiness($engagement, $contacts, $presentations);
$event_type_label = $engagement['event_type'] === 'other' && !empty($engagement['event_type_other'])
    ? $engagement['event_type_other'] : $engagement['event_type'];
$confirmation_label = \Dnr\Domain\ReferenceData::label((string) $engagement['confirmation_status']);
$engagement_title = (string) ($engagement['event_title'] ?: $engagement['organization_name']);

$event_day_available = !$is_archived && $financial_closeout_applicable;
$event_day = $event_day_available && ($_GET['mode'] ?? '') === 'event-day' && $_SERVER['REQUEST_METHOD'] === 'GET';
$event_day_url = recordUrlWithQuery($record_view_url, ['mode' => 'event-day']);
$active_contacts = array_values(array_filter($contacts, static fn(array $person): bool => empty($person['historical_affiliation'])));
$lead_contact = $active_contacts[0] ?? null;
$has_location = engagementHasVenueLocation($engagement);
$venue = $has_location ? implode(', ', $event_address_parts) : 'Location not recorded';

// Render the existing task controls once and reuse their loaded tasks in the sidebar.
$context_task_subject_type = 'engagement';
$context_task_subject_id = $engagement_id;
$context_task_subject_active = !$is_archived
    && (string) ($engagement['lifecycle_status'] ?? 'active') !== 'canceled';
$context_task_allow_checklist = !$is_archived
    && (string) ($engagement['lifecycle_status'] ?? 'active') === 'active';
$context_task_return_to = ($event_day ? $event_day_url : $record_view_url) . '#follow-up-work';

ob_start();
try {
    include 'templates/follow_up_task_section.php';
    $engagement_task_html = (string) ob_get_contents();
} finally {
    ob_end_clean();
}
$next_task = $context_tasks[0] ?? null;
$next_task_edit_url = $next_task === null ? '' : 'edit_task.php?' . http_build_query([
    'id' => (int) $next_task['id'],
    'return_to' => $context_task_return_to,
]);
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle($event_day ? 'Event Day Mode' : 'View Engagement'), ['styles' => [
    'assets/css/style.min.css',
    'assets/css/modern.min.css',
    'assets/css/pages/record_workspace.min.css',
    'assets/css/pages/engagement_contacts.min.css',
    'assets/css/pages/engagement_lifecycle.min.css',
    'assets/css/pages/engagement_email.min.css',
    'assets/css/pages/booking_inquiries.min.css',
    'assets/css/pages/view_engagement.min.css',
]]); ?>
<body class="view-engagement-body">
<?php include 'templates/header.php'; ?>
<main class="view-container view-engagement-page">
    <?php if ($record_note_message !== ''): ?><p class="success" role="status"><?php echo htmlspecialchars($record_note_message, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="<?php echo htmlspecialchars($record_list_return, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(recordReturnLabel($record_list_return), ENT_QUOTES, 'UTF-8'); ?></a><span aria-hidden="true">/</span><span><?php echo htmlspecialchars($engagement_title); ?></span><?php $record_ref = $is_archived ? null : 'engagements:' . (int) $engagement_id; include __DIR__ . '/templates/record_favorite.php'; ?></nav>
    <header class="page-heading record-page-heading view-engagement-heading">
        <div>
            <?php if ($event_day): ?><strong class="event-day-label">Event Day Mode</strong><?php endif; ?>
            <h1><?php echo htmlspecialchars($engagement_title); ?></h1>
            <p class="engagement-title-meta">
                <a href="view_organization.php?id=<?php echo (int) $engagement['org_id']; ?>"><?php echo htmlspecialchars($engagement['organization_name']); ?></a>
                <span class="status-<?php echo htmlspecialchars(str_replace('_', '-', (string) $engagement['confirmation_status']), ENT_QUOTES, 'UTF-8'); ?>">Confirmation: <?php echo htmlspecialchars($confirmation_label); ?></span>
                <span class="lifecycle-badge lifecycle-<?php echo htmlspecialchars((string) ($engagement['lifecycle_status'] ?? 'active'), ENT_QUOTES, 'UTF-8'); ?>">Lifecycle: <?php echo htmlspecialchars(engagementLifecycleLabel($engagement['lifecycle_status'] ?? 'active')); ?></span>
                <?php if ($is_archived): ?><span class="archive-status">Archived</span><?php endif; ?>
            </p>
        </div>
        <div class="page-heading-actions">
            <?php if ($event_day): ?>
                <a class="button-secondary" href="<?= htmlspecialchars($record_view_url) ?>">Full Engagement</a>
            <?php elseif ($event_day_available): ?>
                <a data-button="secondary" class="button-add" href="<?= htmlspecialchars($event_day_url) ?>">Event Day Mode</a>
            <?php endif; ?>
            <?php if (!$event_day && $can_manage_engagement): ?>
                <a href="#add-note" class="button-add">Add Chron Log Entry</a>
                <a href="compose_engagement_email.php?id=<?php echo $engagement_id; ?>" class="button-secondary">Send Email</a>
                <a href="<?php echo htmlspecialchars(recordUrlWithQuery('edit_engagement.php?id=' . $engagement_id, ['return_to' => $record_view_url]), ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary">Edit Engagement</a>
            <?php endif; ?>
        </div>
    </header>
    <?php include __DIR__ . '/templates/engagement_overview.php'; ?>
    <?php if ($event_day): ?>
        <?php include __DIR__ . '/templates/event_day.php'; ?>
    <?php else: ?>
    <?php if ($financial_report_message !== ''): ?><p class="success" role="status"><?php echo htmlspecialchars($financial_report_message, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <?php if ($engagement_action_message !== ''): ?><p class="success" role="status"><?php echo htmlspecialchars($engagement_action_message, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <?php if ($chron_action_error !== ''): ?><p class="error" role="alert"><?php echo htmlspecialchars($chron_action_error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <?php if ($source_inquiry): ?><div class="inquiry-terminal-banner inquiry-booked-banner"><div><strong>Booked from Inquiry #<?php echo (int) $source_inquiry['id']; ?></strong><span>The pre-booking history remains on the read-only source record.</span></div><a href="view_inquiry.php?id=<?php echo (int) $source_inquiry['id']; ?>" class="button-secondary">Open Source Inquiry</a></div><?php endif; ?>

    <details class="engagement-routing-card">
        <summary>Email Routing Marker</summary>
        <div class="detail-value engagement-email-marker">
            <span class="engagement-email-marker-control">
                <code><?php echo htmlspecialchars($engagement_marker, ENT_QUOTES, 'UTF-8'); ?></code>
                <button
                    type="button"
                    class="action-icon-button engagement-marker-copy"
                    data-copy-text="<?php echo htmlspecialchars($engagement_marker, ENT_QUOTES, 'UTF-8'); ?>"
                    data-copy-status="engagement-marker-copy-status"
                    data-tooltip="Copy Marker"
                    aria-label="Copy Email Routing Marker"
                    title="Copy Email Routing Marker"
                >
                    <svg class="action-icon engagement-marker-copy-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24"><rect x="8" y="8" width="11" height="11" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/></svg>
                    <svg class="action-icon engagement-marker-copied-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></svg>
                </button>
            </span>
            <span class="engagement-email-marker-help">Keep this marker in the email subject or plain-text body to route the message to this Engagement’s Chron log.</span>
            <span id="engagement-marker-copy-status" class="visually-hidden" role="status" aria-live="polite"></span>
        </div>
    </details>

    <div class="engagement-planning-summary">
            <section class="engagement-card engagement-workflow-card" id="workflow-controls">
                <h2>Workflow</h2>
                <dl class="engagement-detail-list"><div><dt>Confirmation</dt><dd><?php echo htmlspecialchars($confirmation_label); ?></dd></div></dl>
        <div class="detail-value">
            <span class="lifecycle-badge lifecycle-<?php echo htmlspecialchars((string) ($engagement['lifecycle_status'] ?? 'active'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(engagementLifecycleLabel($engagement['lifecycle_status'] ?? 'active'), ENT_QUOTES, 'UTF-8'); ?></span>
            <?php if (!empty($engagement['cancellation_reason'])): ?>
                <p class="lifecycle-reason"><strong>Cancellation reason:</strong> <?php echo htmlspecialchars((string) $engagement['cancellation_reason'], ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <?php if ($rescheduled_target !== null || $rescheduled_sources !== []): ?>
                <div class="lifecycle-links">
                    <?php if ($rescheduled_target !== null): ?>
                        <span><strong>Rescheduled as:</strong> <a href="view_engagement.php?id=<?php echo (int) $rescheduled_target['id']; ?>"><?php echo htmlspecialchars(engagementReferenceLabel($rescheduled_target), ENT_QUOTES, 'UTF-8'); ?></a></span>
                    <?php endif; ?>
                    <?php foreach ($rescheduled_sources as $rescheduled_source): ?>
                        <span><strong>Rescheduled from:</strong> <a href="view_engagement.php?id=<?php echo (int) $rescheduled_source['id']; ?>"><?php echo htmlspecialchars(engagementReferenceLabel($rescheduled_source), ENT_QUOTES, 'UTF-8'); ?></a></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
                <?php if ($can_manage_engagement): ?><a href="<?php echo htmlspecialchars(recordUrlWithQuery('edit_engagement.php?id=' . $engagement_id, ['return_to' => $record_view_url . '#workflow-controls']), ENT_QUOTES, 'UTF-8'); ?>#lifecycle_status" class="button-secondary engagement-card-action">Update Status</a><?php endif; ?>
                <a href="#financial-closeout" class="button-secondary engagement-card-action">View Financial Closeout</a>
            </section>
            <section class="engagement-card engagement-readiness-card">
                <h2>Readiness</h2>
                <ul>
                    <?php foreach ($engagement_readiness as $item): ?>
                        <li<?php echo $item['ready'] ? ' class="is-ready"' : ''; ?>><span><?php if (!$item['ready'] && $can_manage_engagement): ?><a href="<?php echo htmlspecialchars(recordUrlWithQuery('edit_engagement.php?id=' . $engagement_id, ['return_to' => $record_view_url]) . '#' . $item['target'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($item['action']); ?></a><?php else: ?><?php echo htmlspecialchars($item['label']); ?><?php endif; ?></span><strong aria-label="<?php echo $item['ready'] ? 'Recorded' : 'Not recorded'; ?>"><?php echo $item['ready'] ? '✓' : '!'; ?></strong></li>
                    <?php endforeach; ?>
                </ul>
                <p class="engagement-card-empty">Details can be added as planning progresses.</p>
                <?php if ($context_task_can_manage && $context_task_subject_active): ?><a href="<?php echo htmlspecialchars($context_task_add_url, ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary engagement-card-action">Add Task</a><?php endif; ?>
            </section>
            <section class="engagement-card engagement-next-action-card">
                <h2>Next Action</h2>
                <div class="engagement-next-action-content">
                    <span class="engagement-next-action-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/></svg></span>
                    <div>
                        <strong><?php echo htmlspecialchars($next_task['title'] ?? 'No open follow-up tasks'); ?></strong>
                        <?php if ($next_task !== null): ?>
                            <?php $next_task_due = followUpTaskDueState($next_task['due_date']); ?>
                            <p class="task-due task-due-<?php echo htmlspecialchars($next_task_due['key'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(empty($next_task['due_date']) ? 'No Due Date' : 'Due ' . engagementViewDateRange($next_task['due_date'], $next_task['due_date'])); ?></p>
                            <p>Owner <b><?php echo htmlspecialchars($next_task['assignee_username'] ?: 'Unassigned'); ?></b></p>
                            <?php if ($next_task['status'] === 'waiting' && !empty($next_task['waiting_on'])): ?><p>Waiting on <?php echo htmlspecialchars($next_task['waiting_on']); ?></p><?php endif; ?>
                        <?php else: ?><p>The next open task will appear here.</p><?php endif; ?>
                    </div>
                </div>
                <?php if ($next_task !== null && $context_task_can_manage): ?>
                    <a href="<?php echo htmlspecialchars($next_task_edit_url, ENT_QUOTES, 'UTF-8'); ?>" class="button-add engagement-card-action">Update Next Action</a>
                <?php elseif ($context_task_can_manage && $context_task_subject_active): ?>
                    <a href="<?php echo htmlspecialchars($context_task_add_url, ENT_QUOTES, 'UTF-8'); ?>" class="button-add engagement-card-action">Add Task</a>
                <?php else: ?><a href="#follow-up-work" class="button-secondary engagement-card-action">View Tasks</a><?php endif; ?>
            </section>
    </div>

    <div class="engagement-detail-layout">
        <div class="engagement-detail-main">
            <section class="engagement-card engagement-workspace" id="engagement-workspace" data-record-tabs>
                <div class="engagement-tab-list" role="tablist" aria-label="Engagement Work">
                    <button data-button="toggle" type="button" role="tab" id="engagement-activity-tab" aria-controls="chron-log" aria-selected="true">Activity <span><?php echo $chron_entry_count; ?></span></button>
                    <button data-button="toggle" type="button" role="tab" id="engagement-correspondence-tab" aria-controls="correspondence" aria-selected="false">Correspondence <span><?php echo count($engagement_email_messages) === 10 ? '10+' : count($engagement_email_messages); ?></span></button>
                    <button data-button="toggle" type="button" role="tab" id="engagement-tasks-tab" aria-controls="engagement-tasks" aria-selected="false">Tasks <span><?php echo count($context_tasks); ?></span></button>
                    <button data-button="toggle" type="button" role="tab" id="engagement-presentations-tab" aria-controls="engagement-presentations" aria-selected="false">Presentations <span><?php echo count($presentations); ?></span></button>
                    <button data-button="toggle" type="button" role="tab" id="engagement-contacts-tab" aria-controls="engagement-contacts" aria-selected="false">Contacts <span><?php echo count($contacts); ?></span></button>
                    <button data-button="toggle" type="button" role="tab" id="engagement-logistics-tab" aria-controls="engagement-logistics" aria-selected="false">Logistics</button>
                    <button data-button="toggle" type="button" role="tab" id="engagement-financials-tab" aria-controls="financial-closeout" aria-selected="false">Financials</button>
                </div>
    <section class="chron-log-section engagement-tab-panel" id="chron-log" role="tabpanel" aria-labelledby="engagement-activity-tab" tabindex="0">
        <div class="chron-log-heading">
            <div>
                <h2>Activity</h2>
                <p>Chron Log Entries and engagement updates, newest first.</p>
            </div>
            <?php if ($archived_chron_count > 0): ?>
                <a href="restore_chron_entries.php?engagement_id=<?php echo $engagement_id; ?>" class="restore-button">Restore Archived Entries (<?php echo $archived_chron_count; ?>)</a>
            <?php endif; ?>
        </div>

        <?php if ($chron_edit_draft !== null && !$chron_edit_entry_found): ?>
            <div class="chron-view-editor">
                <label for="engagement-unsaved-chron">Your Unsaved Chron Edit</label>
                <p>This entry cannot be edited here. Copy your draft before leaving this page.</p>
                <textarea id="engagement-unsaved-chron" rows="6" readonly><?php echo htmlspecialchars($chron_edit_draft['text'], ENT_QUOTES, 'UTF-8'); ?></textarea>
            </div>
        <?php endif; ?>
        <?php include __DIR__ . '/templates/record_add_note.php'; ?>
        <?php renderPagination($chron_entry_count, $chron_page, $chron_page_size, ($record_view_url) . '#chron-log', 'entries', 'Chron log pages', 'chron_page', 'chron_per_page'); ?>
        <div class="chron-entry-list">
            <?php foreach ($chron_entries as $chron_entry): ?>
                <?php
                $created_timestamp = chronLogTimestampDetails($chron_entry['created_at']);
                $updated_timestamp = chronLogTimestampDetails($chron_entry['updated_at']);
                $entry_author = $chron_entry['created_by_username']
                    ?: (!empty($chron_entry['legacy_engagement_note']) ? 'Migrated legacy note' : 'System');
                $was_edited = (string) $chron_entry['updated_at'] !== (string) $chron_entry['created_at'];
                ?>
                <article class="chron-entry-card" id="chron-log-entry-<?php echo (int) $chron_entry['id']; ?>">
                    <span class="engagement-chron-icon" aria-hidden="true">✎</span>
                    <div class="chron-entry-meta">
                        <div>
                            <time datetime="<?php echo htmlspecialchars($created_timestamp['iso']); ?>"><?php echo htmlspecialchars($created_timestamp['display']); ?></time>
                            <span>by <?php echo htmlspecialchars($entry_author); ?></span>
                        </div>
                        <?php if ($was_edited): ?>
                            <small>Last updated <time datetime="<?php echo htmlspecialchars($updated_timestamp['iso']); ?>"><?php echo htmlspecialchars($updated_timestamp['display']); ?></time><?php if (!empty($chron_entry['updated_by_username'])): ?> by <?php echo htmlspecialchars($chron_entry['updated_by_username']); ?><?php endif; ?></small>
                        <?php endif; ?>
                        <?php if (!empty($chron_entry['outbound_email_message_id'])): ?>
                            <small><a href="outbound_mail.php?id=<?php echo (int) $chron_entry['outbound_email_message_id']; ?>">View Outbound Message</a></small>
                        <?php endif; ?>
                    </div>
                    <?php if ($can_manage_engagement && $chron_edit_id === (int) $chron_entry['id']): ?>
                        <form method="post" action="<?php echo htmlspecialchars($chron_view_url . '#chron-log-entry-' . (int) $chron_entry['id'], ENT_QUOTES, 'UTF-8'); ?>" class="chron-view-editor">
                            <?php echo csrfInput(); ?>
                            <input type="hidden" name="action" value="edit_chron">
                            <input type="hidden" name="chron_entry_id" value="<?php echo (int) $chron_entry['id']; ?>">
                            <input type="hidden" name="chron_entry_version" value="<?php echo htmlspecialchars($chron_edit_draft['version'] ?? (string) $chron_entry['updated_at'], ENT_QUOTES, 'UTF-8'); ?>">
                            <label for="chron-entry-edit-<?php echo (int) $chron_entry['id']; ?>">Edit Chron Log Entry</label>
                            <textarea id="chron-entry-edit-<?php echo (int) $chron_entry['id']; ?>" name="chron_entry" rows="5" maxlength="100000" required><?php echo htmlspecialchars($chron_edit_draft['text'] ?? (string) $chron_entry['entry_text'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            <div class="chron-view-editor-actions">
                                <a data-button="tertiary" href="<?php echo htmlspecialchars($chron_view_url . '#chron-log-entry-' . (int) $chron_entry['id'], ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary">Cancel</a>
                                <button type="submit" class="save-button" data-pending-reminder="chron-note">Save Chron Log Entry</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="chron-entry-text"><?php echo renderChronLogEntryHtml($chron_entry['entry_text']); ?></div>
                    <?php endif; ?>
                    <?php if ($can_manage_engagement): ?>
                        <div class="chron-view-actions" role="group" aria-label="Chron Log Entry Actions">
                            <a href="<?php echo htmlspecialchars($chron_view_url . '&edit_chron=' . (int) $chron_entry['id'] . '#chron-log-entry-' . (int) $chron_entry['id'], ENT_QUOTES, 'UTF-8'); ?>" class="action-button action-icon-button edit-button" aria-label="Edit Chron Log Entry" title="Edit" data-tooltip="Edit"><?php echo actionIconSvg('edit'); ?></a>
                            <form method="post" action="<?php echo htmlspecialchars($chron_view_url . '#chron-log', ENT_QUOTES, 'UTF-8'); ?>" data-confirm="Archive this Chron Log Entry?">
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="action" value="archive_chron">
                                <input type="hidden" name="chron_entry_id" value="<?php echo (int) $chron_entry['id']; ?>">
                                <button type="submit" class="action-button action-icon-button archive-button" aria-label="Archive Chron Log Entry" title="Archive" data-tooltip="Archive"><?php echo actionIconSvg('archive'); ?></button>
                            </form>
                            <?php if ($user_role === 'admin'): ?>
                                <form method="post" action="<?php echo htmlspecialchars($chron_view_url . '#chron-log', ENT_QUOTES, 'UTF-8'); ?>" data-admin-unlock-required data-confirm="Permanently delete this Chron Log Entry? This cannot be undone.">
                                    <?php echo csrfInput(); ?>
                                    <input type="hidden" name="action" value="delete_chron">
                                    <input type="hidden" name="chron_entry_id" value="<?php echo (int) $chron_entry['id']; ?>">
                                    <button type="submit" class="action-button action-icon-button delete-button" aria-label="Delete Chron Log Entry" title="Delete" data-tooltip="Delete"><?php echo actionIconSvg('delete'); ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
            <?php if (!$chron_entries): ?>
                <p class="chron-empty-state">No Chron Log Entries have been added yet.</p>
            <?php endif; ?>
        </div>
        <?php renderPagination($chron_entry_count, $chron_page, $chron_page_size, ($record_view_url) . '#chron-log', 'entries', 'Chron log pages', 'chron_page', 'chron_per_page'); ?>
        <?php if ($can_manage_engagement): ?>
        <?php endif; ?>
    </section>
    <section class="engagement-correspondence engagement-tab-panel" id="correspondence" role="tabpanel" aria-labelledby="engagement-correspondence-tab" tabindex="0" hidden>
        <div class="engagement-correspondence-heading">
            <div>
                <h2>Correspondence</h2>
                <p>Recent tracked outbound email for this engagement.</p>
            </div>
            <?php if (!$is_archived && in_array($user_role, ['admin', 'editor'], true)): ?>
                <a href="compose_engagement_email.php?id=<?php echo $engagement_id; ?>" class="button-add">Send Message</a>
            <?php endif; ?>
        </div>
        <div class="engagement-email-history">
            <?php foreach ($engagement_email_messages as $email_message): ?>
                <?php
                $email_status = engagementEmailAggregateStatus($email_message);
                $email_status_labels = [
                    'sent' => 'Sent',
                    'failed' => 'Failed',
                    'partial' => 'Partially Sent',
                    'pending' => 'Pending',
                    'delivery_uncertain' => 'Delivery Uncertain',
                ];
                ?>
                <article class="engagement-email-history-item">
                    <a href="outbound_mail.php?id=<?php echo (int) $email_message['id']; ?>"><?php echo htmlspecialchars(emailSubjectPreview((string) $email_message['subject']), ENT_QUOTES, 'UTF-8'); ?></a>
                    <span class="email-status email-status-<?php echo htmlspecialchars($email_status, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($email_status_labels[$email_status], ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="engagement-email-history-meta"><?php echo htmlspecialchars(formatUserTimestamp($email_message['created_at'], 'M j, Y g:i A T'), ENT_QUOTES, 'UTF-8'); ?><?php if (!empty($email_message['created_by_username'])): ?> · <?php echo htmlspecialchars((string) $email_message['created_by_username'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?></span>
                    <span class="engagement-email-history-recipients"><?php echo htmlspecialchars((string) ($email_message['recipients'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
                </article>
            <?php endforeach; ?>
            <?php if ($engagement_email_messages === []): ?><p class="chron-empty-state">No outbound correspondence has been recorded yet.</p><?php endif; ?>
        </div>
    </section>


                <div class="engagement-tab-panel" id="engagement-tasks" role="tabpanel" aria-labelledby="engagement-tasks-tab" tabindex="0" hidden><?php echo $engagement_task_html; ?></div>
    <section class="engagement-card engagement-tab-panel" id="engagement-presentations" role="tabpanel" aria-labelledby="engagement-presentations-tab" tabindex="0" hidden>
        <div class="engagement-card-heading"><h2>Presentations <span class="engagement-section-count"><?php echo count($presentations); ?></span></h2>
            <?php if ($can_manage_engagement): ?><a class="button-secondary edit-presentations-button" href="<?php echo htmlspecialchars(recordUrlWithQuery('edit_engagement.php?id=' . $engagement_id, ['return_to' => $record_view_url . '#engagement-presentations']), ENT_QUOTES, 'UTF-8'); ?>#presentations-container">Edit Presentations</a><?php endif; ?>
        </div>
        <div class="detail-value">
            <?php foreach ($presentations as $presentation_index => $presentation): ?>
            <div class="presentation-item" id="presentation-<?php echo (int) $presentation['id']; ?>">
                <h3 class="presentation-entry-heading">Presentation <?php echo $presentation_index + 1; ?></h3>
                <div class="presentation-item-heading">
                <div>
                <strong><?php echo htmlspecialchars(trim((string) $presentation['topic_title']) ?: 'Presentation'); ?></strong>
                <?php if (!empty($presentation['speaker_name'])): ?>
                <div>Speaker: <a href="view_speaker.php?id=<?php echo (int) $presentation['speaker_id']; ?>"><?php echo htmlspecialchars($presentation['speaker_name']); ?></a></div>
                <?php endif; ?>
                <?php if (!empty($presentation['presentation_date']) || !empty($presentation['presentation_time'])): ?>
                <div>
                    <?php echo htmlspecialchars(trim((!empty($presentation['presentation_date']) ? engagementViewDateRange($presentation['presentation_date'], $presentation['presentation_date']) : '') . ' ' . formatPresentationTime($presentation['presentation_time'] ?? ''))); ?>
                </div>
                <?php endif; ?>
                <?php if ($presentation['duration_minutes'] !== null): ?>
                <div>Duration: <?php echo (int) $presentation['duration_minutes']; ?> minutes</div>
                <?php endif; ?>
                <?php if ($presentation['expected_attendance'] !== null): ?>
                <div>Expected attendance: <?php echo (int) $presentation['expected_attendance']; ?></div>
                <?php endif; ?>
                <?php if ($presentation['actual_attendance'] !== null): ?>
                <div>Actual attendance: <?php echo (int) $presentation['actual_attendance']; ?></div>
                <?php endif; ?>
                </div>
                <a class="button-secondary presentation-combined-stats" href="short_links.php?presentation_id=<?php echo (int) $presentation['id']; ?>">Statistics</a>
                <a class="button-add" href="presentation_qr_pdf_view.php?presentation_id=<?php echo (int) $presentation['id']; ?>" data-qr-pdf-presentation-id="<?php echo (int) $presentation['id']; ?>" aria-haspopup="dialog" aria-controls="presentation-qr-pdf-dialog" target="_blank" rel="noopener">Download Selected QR Codes</a>
                </div>
                <p class="presentation-readiness">Speaker notes: <?php echo !empty($presentation['has_speaker_notes']) ? 'Ready' : 'Not uploaded'; ?> · Slidedeck: <?php echo !empty($presentation['has_ppt_slidedeck']) ? 'Ready' : 'Not uploaded'; ?></p>
                <details class="presentation-resources" open><summary>Files and QR Codes</summary><div class="presentation-view-assets">
                    <div class="presentation-file-actions">
                    <?php if (!empty($presentation['has_speaker_notes'])): ?>
                        <a class="presentation-view-pdf" href="presentation_asset.php?id=<?php echo (int) $presentation['id']; ?>&amp;type=notes" target="_blank" rel="noopener">View PDF Speaker Notes</a>
                    <?php endif; ?>
                    <?php if (!empty($presentation['has_ppt_slidedeck'])): ?>
                        <a class="presentation-view-pdf" href="presentation_asset.php?id=<?php echo (int) $presentation['id']; ?>&amp;type=slidedeck" target="_blank" rel="noopener">Download PPT Slidedeck</a>
                    <?php endif; ?>
                    </div>
                    <?php
                    $short_link_presentation_id = (int) $presentation['id'];
                    $short_link_show_pdf_action = false;
                    $short_link_show_stats_action = false;
                    include __DIR__ . '/templates/presentation_short_links.php';
                    unset($short_link_show_pdf_action, $short_link_show_stats_action);
                    ?>
                </div>
                </details>
                <?php include __DIR__ . '/templates/presentation_export_actions.php'; ?>
            </div>
            <?php endforeach; ?>
            <?php if (!$presentations): ?>
                <p class="engagement-card-empty"><?php echo !empty($engagement['presentation_not_required']) ? 'No presentation required for this event.' : 'No presentations added yet. Details can be filled in later.'; ?></p>
            <?php endif; ?>
            <?php if ($archived_presentation_count > 0): ?>
                <div class="form-row">
                    <a href="restore_presentations.php?engagement_id=<?php echo $engagement_id; ?>" class="restore-button">Restore Archived Presentations (<?php echo $archived_presentation_count; ?>)</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

            <section class="engagement-card engagement-tab-panel" id="engagement-contacts" role="tabpanel" aria-labelledby="engagement-contacts-tab" tabindex="0" hidden>
                <div class="engagement-card-heading"><h2>Event Contacts <span class="engagement-section-count"><?php echo count($contacts); ?></span></h2>
                    <?php if ($can_manage_engagement): ?><a href="<?php echo htmlspecialchars(recordUrlWithQuery('edit_engagement.php?id=' . $engagement_id, ['return_to' => $record_view_url . '#engagement-contacts']), ENT_QUOTES, 'UTF-8'); ?>#engagement-contact-selector">Edit Contacts</a><?php endif; ?>
                </div>
        <div class="contacts-list">
            <?php if ($contacts): ?>
                <?php foreach ($contacts as $contact): ?>
            <div class="contact-item">
                <div><strong><a href="view_contact.php?id=<?php echo (int) $contact['id']; ?>"><?php echo htmlspecialchars(
                    trim($contact['contact_first_name'] . ' ' . $contact['contact_last_name']),
                    ENT_QUOTES,
                    'UTF-8'
                ); ?></a></strong></div>
                <?php if (!empty($contact['historical_affiliation'])): ?><p class="field-help">Historical assignment; this contact is no longer active at the event organization.</p><?php endif; ?>
                <div class="event-contact-roles" aria-label="Event Roles">
                    <?php foreach ((array) ($contact['engagement_contact_roles'] ?? []) as $event_contact_role): ?>
                        <span><?php echo htmlspecialchars(engagementContactRoleLabel($event_contact_role), ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if (!empty($contact['contact_role'])): ?>
                <div class="contact-title">
                    Organization role: <?php echo htmlspecialchars(organizationContactRoleLabel($contact), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($contact['contact_email'])): ?>
                <div>Email: <a href="mailto:<?php echo htmlspecialchars($contact['contact_email']); ?>"><?php echo htmlspecialchars($contact['contact_email']); ?></a></div>
                <?php endif; ?>
                <?php if (!empty($contact['contact_phone'])): ?>
                <div>Phone: <a href="tel:<?php echo htmlspecialchars($contact['contact_phone'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(formatPhoneNumberForDisplay($contact['contact_phone']), ENT_QUOTES, 'UTF-8'); ?></a></div>
                <?php endif; ?>
            </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="engagement-contacts-empty">No event contacts have been assigned.</p>
            <?php endif; ?>
        </div>
                <?php if ($contact_history): ?><details><summary>Previous Contact Assignments</summary>
                <p>Most recent 100 assignments removed from this event. Contact details reflect the assignment snapshot.</p>
                <ul><?php foreach ($contact_history as $entry): ?><li>
                <?php echo htmlspecialchars(trim($entry['contact_first_name_snapshot'].' '.$entry['contact_last_name_snapshot']), ENT_QUOTES, 'UTF-8'); ?> —
                <?php echo htmlspecialchars(engagementContactRoleLabel($entry['contact_role']), ENT_QUOTES, 'UTF-8'); ?>;
                ended <?php echo htmlspecialchars(formatUserTimestamp($entry['ended_at'], 'Y-m-d H:i T'), ENT_QUOTES, 'UTF-8'); ?>
                </li><?php endforeach; ?></ul></details><?php endif; ?>
            </section>
            <section class="engagement-card engagement-tab-panel" id="engagement-logistics" role="tabpanel" aria-labelledby="engagement-logistics-tab" tabindex="0" hidden>
                <div class="engagement-card-heading"><h2>Event Logistics</h2></div>
                <dl class="engagement-detail-list">
                    <div><dt>Book Table Provided</dt><dd><?php echo !empty($engagement['book_table']) ? 'Yes' : 'No'; ?></dd></div>
                    <div><dt>Brochures Permitted</dt><dd><?php echo !empty($engagement['brochures']) ? 'Yes' : 'No'; ?></dd></div>
                    <div><dt>All Travel Covered</dt><dd><?php echo htmlspecialchars(ucfirst($engagement['travel_covered'] ?? 'unknown')); ?></dd></div>
                </dl>
    <?php if (!empty($engagement['compensation_type'])): ?>
    <div class="engagement-compensation">
        <h3>Compensation &amp; Lodging</h3>
        <div class="detail-value">
            <div><strong>Type:</strong> <?php echo htmlspecialchars($engagement['compensation_type']); ?></div>
            <?php if (!empty($engagement['other_compensation'])): ?>
            <div><strong>Details:</strong> <?php echo htmlspecialchars($engagement['other_compensation']); ?></div>
            <?php endif; ?>
            <?php if ($engagement['travel_amount'] !== null): ?>
            <div><strong>Travel Amount:</strong> <?php echo formatFinancialAmount($engagement['travel_amount']); ?></div>
            <?php endif; ?>
            <?php if ($engagement['housing_amount'] !== null): ?>
            <div><strong>Lodging Amount:</strong> <?php echo formatFinancialAmount($engagement['housing_amount']); ?></div>
            <?php endif; ?>
            <?php if (!empty($engagement['housing_type'])): ?>
            <div><strong>Lodging Type:</strong> <?php echo htmlspecialchars($engagement['housing_type']); ?></div>
            <?php endif; ?>
            <?php if (!empty($engagement['other_housing'])): ?>
            <div><strong>Lodging Details:</strong> <?php echo htmlspecialchars($engagement['other_housing']); ?></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>


            </section>
    <section class="engagement-card financial-closeout engagement-tab-panel" id="financial-closeout" role="tabpanel" aria-labelledby="engagement-financials-tab" tabindex="0" hidden>
        <div class="financial-closeout-heading">
            <div>
                <h2>Financial Closeout</h2>
                <p>Actual receipts recorded after the event; planning estimates above remain unchanged.</p>
            </div>
            <span class="financial-status <?php echo $financial_report ? 'is-finalized' : ($financial_closeout_applicable ? 'is-open' : 'is-not-applicable'); ?>">
                <?php echo $financial_report ? 'Finalized' : ($financial_draft !== null ? 'Receipt Draft' : ($financial_closeout_applicable ? 'Open' : 'Not Applicable')); ?>
            </span>
        </div>

        <?php if ($financial_report): ?>
            <div class="financial-amount-grid">
                <div><small>Giving Received</small><strong><?php echo formatFinancialAmount($financial_report['giving_income_received']); ?></strong></div>
                <div><small>Lodging received</small><strong><?php echo formatFinancialAmount($financial_report['lodging_received']); ?></strong></div>
                <div><small>Travel received</small><strong><?php echo formatFinancialAmount($financial_report['travel_received']); ?></strong></div>
                <div><small>Book Table Received</small><strong><?php echo $financial_report['book_table_received'] === null ? 'Not Recorded' : formatFinancialAmount($financial_report['book_table_received']); ?></strong></div>
                <div class="financial-total"><small>Total Received</small><strong><?php echo formatFinancialAmount(financialReportTotal($financial_report)); ?></strong></div>
            </div>
            <?php
            $closed_timestamp = chronLogTimestampDetails($financial_report['closed_at']);
            $was_corrected = (string) $financial_report['updated_at'] !== (string) $financial_report['closed_at'];
            $updated_timestamp = $was_corrected
                ? chronLogTimestampDetails($financial_report['updated_at'])
                : null;
            ?>
            <p class="financial-meta">
                Finalized <time datetime="<?php echo htmlspecialchars($closed_timestamp['iso'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($closed_timestamp['display'], ENT_QUOTES, 'UTF-8'); ?></time>
                <?php if (!empty($financial_report['closed_by_username'])): ?>
                    by <?php echo htmlspecialchars((string) $financial_report['closed_by_username'], ENT_QUOTES, 'UTF-8'); ?>
                <?php endif; ?>.
                <?php if ($updated_timestamp !== null): ?>
                    Last corrected <time datetime="<?php echo htmlspecialchars($updated_timestamp['iso'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($updated_timestamp['display'], ENT_QUOTES, 'UTF-8'); ?></time><?php if (!empty($financial_report['updated_by_username'])): ?> by <?php echo htmlspecialchars((string) $financial_report['updated_by_username'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>.
                <?php endif; ?>
            </p>
            <?php if (!empty($financial_report['notes'])): ?>
                <div class="financial-notes"><strong>Closeout notes</strong><p><?php echo renderTextWithLinks($financial_report['notes']); ?></p></div>
            <?php endif; ?>
            <details><summary>Financial Revision History</summary><p>Completed reports and revisions are retained indefinitely.</p>
                <table class="data-table"><thead><tr><th>Date / Actor</th><th>Giving</th><th>Lodging</th><th>Travel</th><th>Book Table</th><th>Reason</th></tr></thead><tbody>
                <?php foreach ($financial_revisions as $revision): ?><tr>
                <td><?php echo htmlspecialchars(formatUserTimestamp($revision['recorded_at'],'Y-m-d H:i T').' · '.($revision['actor_name'] ?? 'Former user'),ENT_QUOTES,'UTF-8'); ?></td>
                <?php foreach (['giving_income_received','lodging_received','travel_received','book_table_received'] as $amount): ?><td><?php echo $revision[$amount] === null ? 'Not Recorded' : formatFinancialAmount($revision[$amount]); ?></td><?php endforeach; ?>
                <td><?php echo htmlspecialchars($revision['correction_reason'],ENT_QUOTES,'UTF-8'); ?></td></tr><?php endforeach; ?>
                </tbody></table><p>Most recent 100 revisions.</p></details>
            <?php if (!$is_archived && in_array($user_role, ['admin', 'editor'], true)): ?>
                <a href="close_engagement.php?id=<?php echo $engagement_id; ?>" class="action-button edit-button">Correct Final Report</a>
            <?php endif; ?>
        <?php elseif ($financial_closeout_applicable): ?>
            <p class="financial-empty">No actual received amounts have been finalized for this event.</p>
            <?php if ($financial_draft !== null): ?>
                <h3>Draft Received Amounts</h3><div class="financial-amount-grid">
                <?php foreach (['giving_income_received' => 'Giving Received', 'lodging_received' => 'Lodging', 'travel_received' => 'Travel', 'book_table_received' => 'Book Table'] as $draft_field => $draft_label): ?><div><small><?php echo $draft_label; ?></small><strong><?php echo $financial_draft[$draft_field] === null ? 'Not entered' : formatFinancialAmount($financial_draft[$draft_field]); ?></strong></div><?php endforeach; ?>
                </div><p>Draft receipts are excluded from finalized giving history.</p>
            <?php endif; ?>
            <?php if (!$is_archived && in_array($user_role, ['admin', 'editor'], true)): ?>
                <a href="close_engagement.php?id=<?php echo $engagement_id; ?>" class="action-button save-button"><?php echo $financial_draft !== null ? 'Continue Receipt Draft' : 'Record Receipts'; ?></a>
            <?php endif; ?>
        <?php else: ?>
            <p class="financial-empty">Financial closeout is unavailable while this engagement is <?php echo htmlspecialchars(strtolower(engagementLifecycleLabel($engagement['lifecycle_status'] ?? 'active')), ENT_QUOTES, 'UTF-8'); ?>.</p>
        <?php endif; ?>
    </section>

            </section>
        </div>
    </div>
    <?php endif; ?>
    <div class="action-buttons"><a href="<?php echo htmlspecialchars($record_list_return, ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary">Back to <?php echo htmlspecialchars(recordReturnLabel($record_list_return), ENT_QUOTES, 'UTF-8'); ?></a></div>
</main>
<?php renderScript('assets/js/record-workspace.min.js'); ?>
<?php include 'templates/footer.php'; ?>
</body>
</html>
