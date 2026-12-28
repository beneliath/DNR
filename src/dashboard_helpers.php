<?php

declare(strict_types=1);

require_once __DIR__ . '/task_visibility_helpers.php';
require_once __DIR__ . '/engagement_location_helpers.php';

/**
 * @param array<string, mixed> $engagement
 * @return list<string>
 */
function dashboardEngagementReadinessIssues(array $engagement): array
{
    $issues = [];
    if (($engagement['confirmation_status'] ?? '') !== 'confirmed') {
        $issues[] = 'Not Confirmed';
    }

    if (!engagementHasVenueLocation($engagement)) {
        $issues[] = 'Venue Address Missing';
    }
    if (empty($engagement['presentation_not_required']) && (int) ($engagement['active_presentation_count'] ?? 0) < 1) {
        $issues[] = 'No Presentations';
    }
    if ((int) ($engagement['assigned_contact_count'] ?? 0) < 1) {
        $issues[] = 'No Event Contacts Assigned';
    }

    return $issues;
}

/** @return array{label: string, href: string} */
function dashboardReadinessAction(int $id, string $issue, bool $canManage, string $return): array
{
    [$label, $fragment] = match ($issue) {
        'Not Confirmed' => ['Confirmation', ''],
        'Venue Address Missing' => ['Venue Address', $canManage ? '#event_address_line_1' : '#engagement-overview'],
        'No Presentations' => ['Presentations', $canManage ? '#presentations-container' : '#engagement-presentations'],
        'No Event Contacts Assigned' => ['Contacts', $canManage ? '#engagement-contact-selector' : '#engagement-contacts'],
        default => throw new InvalidArgumentException('Unknown event readiness item'),
    };
    $params = ['id' => $id, 'return_to' => $return];
    if ($canManage && $issue === 'Not Confirmed') {
        // A fragment would scroll the sticky toolbar to the top and hide the page heading.
        $params['highlight'] = 'confirmation_status';
    }
    $href = ($canManage ? 'edit_engagement.php?' : 'view_engagement.php?')
        . http_build_query($params) . $fragment;
    return ['label' => $label, 'href' => $href];
}

/** @param array<string, mixed> $session */
function dashboardGreetingName(array $session): string
{
    $first_name = trim((string) ($session['profile_first_name'] ?? ''));
    if ($first_name !== '') {
        return $first_name;
    }

    $display_name = trim((string) ($session['profile_display_name'] ?? ''));
    if ($display_name !== '') {
        $parts = preg_split('/\s+/u', $display_name, 2);
        if (is_array($parts) && $parts[0] !== '') {
            return (string) $parts[0];
        }
    }

    $username = trim((string) ($session['username'] ?? ''));
    return $username !== '' ? $username : 'there';
}

/** @param array<string, mixed> $engagement */
function dashboardEngagementLabel(array $engagement): string
{
    $event_title = trim((string) ($engagement['event_title'] ?? ''));
    if ($event_title !== '') {
        return $event_title;
    }
    $organization_name = trim((string) ($engagement['organization_name'] ?? ''));
    return $organization_name !== '' ? $organization_name : 'Untitled Engagement';
}

function dashboardDateRangeLabel(mixed $start_date, mixed $end_date): string
{
    $start_value = trim((string) $start_date);
    $end_value = trim((string) $end_date);
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $start_value);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $end_value);

    if (!$start instanceof DateTimeImmutable) {
        return $start_value !== '' ? $start_value : 'Date Not Set';
    }
    if (!$end instanceof DateTimeImmutable || $end < $start) {
        $end = $start;
    }
    if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
        return $start->format('M j, Y');
    }
    if ($start->format('Y') === $end->format('Y')) {
        return $start->format('M j') . ' – ' . $end->format('M j, Y');
    }
    return $start->format('M j, Y') . ' – ' . $end->format('M j, Y');
}

function dashboardConfirmationStatusLabel(mixed $status): string
{
    $status = trim((string) $status);
    return match ($status) {
        'work_in_progress' => 'Work in Progress',
        'under_review' => 'Under Review',
        'confirmed' => 'Confirmed',
        default => 'Status Not Set',
    };
}

/** @return list<array<string, mixed>> */
function fetchDashboardUpcomingEngagements(
    mysqli $conn,
    string $window_start,
    string $window_end,
    int $limit = 8,
    bool $needsAttention = false,
    int $offset = 0
): array {
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);
    // Count and sort narrow keys first. The schedule only needs the two
    // relationship checks for rows it displays. Readiness also checks them
    // while filtering, before counting or applying the page boundary.
    $hasPresentation = "EXISTS(SELECT 1 FROM presentations presentation
        WHERE presentation.engagement_id = e.id AND presentation.is_archived = 0)";
    $hasContact = "EXISTS(SELECT 1 FROM engagement_contacts event_contact
        INNER JOIN contacts contact ON contact.id = event_contact.contact_id AND contact.is_deleted = 0
        INNER JOIN contact_organizations affiliation ON affiliation.contact_id = contact.id
            AND affiliation.organization_id = e.organization_id
        WHERE event_contact.engagement_id = e.id)";
    $filter = $needsAttention ? "AND (COALESCE(e.confirmation_status,'') <> 'confirmed'
        OR NOT REGEXP_LIKE(CONCAT_WS('',e.event_address_line_1,e.event_address_line_2,e.event_city,e.event_state,e.event_zipcode),'[^[:space:]]')
        OR (COALESCE(e.presentation_not_required,0)=0 AND NOT $hasPresentation)
        OR NOT $hasContact)" : '';
    $stmt = $conn->prepare(
        "SELECT e.id, e.event_title, e.event_start_date, e.event_end_date,
                e.confirmation_status, e.presentation_not_required,
                e.event_address_line_1, e.event_address_line_2,
                e.event_city, e.event_state, e.event_zipcode, e.event_country,
                o.organization_name, upcoming.dashboard_total,
                $hasPresentation AS active_presentation_count,
                $hasContact AS assigned_contact_count
         FROM (
             SELECT e.id, COUNT(*) OVER() AS dashboard_total
             FROM engagements e
             INNER JOIN organizations o ON o.id = e.organization_id
             WHERE e.is_deleted = 0 AND e.lifecycle_status = 'active'
               AND e.event_end_date >= ? AND e.event_start_date <= ?
               {$filter}
             ORDER BY e.event_start_date, e.id
             LIMIT {$limit} OFFSET {$offset}
         ) upcoming
         INNER JOIN engagements e ON e.id = upcoming.id
         INNER JOIN organizations o ON o.id = e.organization_id
         ORDER BY e.event_start_date, e.id"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare upcoming dashboard engagements.');
    }
    $stmt->bind_param('ss', $window_start, $window_end);
    $stmt->execute();
    $engagements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $engagements;
}

/** @return array{all: int, active: int, overdue: int, today: int} */
function fetchDashboardTaskSummary(mysqli $conn, int $user_id, string $business_date): array
{
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS all_active_count,
                COALESCE(SUM(assigned_to = ?), 0) AS active_count,
                COALESCE(SUM(assigned_to = ? AND due_date < ?), 0) AS overdue_count,
                COALESCE(SUM(assigned_to = ? AND due_date = ?), 0) AS today_count
         FROM follow_up_tasks
         WHERE status IN ('open', 'in_progress', 'waiting') AND is_archived = 0
           AND " . followUpTaskUnarchivedParentSql('follow_up_tasks')
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dashboard task totals.');
    }
    $stmt->bind_param(
        'iisis',
        $user_id,
        $user_id,
        $business_date,
        $user_id,
        $business_date
    );
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    return [
        'all' => (int) ($row['all_active_count'] ?? 0),
        'active' => (int) ($row['active_count'] ?? 0),
        'overdue' => (int) ($row['overdue_count'] ?? 0),
        'today' => (int) ($row['today_count'] ?? 0),
    ];
}

/** @return list<array<string, mixed>> */
function fetchDashboardMyTasks(mysqli $conn, int $user_id, int $limit = 8): array
{
    $limit = max(1, min(50, $limit));
    $stmt = $conn->prepare(
        "SELECT t.id, t.title, t.status, t.priority, t.due_date,
                t.subject_type, t.engagement_id, t.organization_id, t.contact_id,
                t.inquiry_id, reply.task_id AS inbox_reply_task_id,
                CASE WHEN reply.audience_id = 1 THEN reply.message_id END AS inbox_message_id,
                COALESCE(NULLIF(TRIM(e.event_title), ''), eo.organization_name)
                    AS engagement_label,
                o.organization_name AS organization_label,
                CONCAT(c.contact_last_name, ', ', c.contact_first_name) AS contact_label,
                inquiry.title AS inquiry_label
         FROM follow_up_tasks t
         LEFT JOIN marketing_inbox_reply_tasks reply ON reply.task_id = t.id
         LEFT JOIN engagements e ON e.id = t.engagement_id
         LEFT JOIN organizations eo ON eo.id = e.organization_id
         LEFT JOIN organizations o ON o.id = t.organization_id
         LEFT JOIN contacts c ON c.id = t.contact_id
         LEFT JOIN booking_inquiries inquiry ON inquiry.id = t.inquiry_id
         WHERE t.assigned_to = ?
           AND t.status IN ('open', 'in_progress', 'waiting') AND t.is_archived = 0
           AND " . followUpTaskUnarchivedParentSql() . "
         ORDER BY COALESCE(t.due_date, '9999-12-31'),
                  FIELD(t.priority, 'urgent', 'high', 'normal', 'low'),
                  t.id
         LIMIT {$limit}"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dashboard tasks.');
    }
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $tasks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $tasks;
}

/** @return list<array<string, mixed>> */
function fetchDashboardBookingInquiries(
    mysqli $conn,
    int $userId,
    int $limit = 8
): array {
    $limit = max(1, min(50, $limit));
    $stmt = $conn->prepare(
        "SELECT inquiry.id, inquiry.title, inquiry.stage, inquiry.priority,
                inquiry.next_action, inquiry.next_action_due_date,
                inquiry.preferred_start_date, inquiry.preferred_end_date,
                organization.organization_name, owner.username AS owner_username,
                COUNT(*) OVER() AS dashboard_total
         FROM booking_inquiries inquiry
         LEFT JOIN organizations organization ON organization.id = inquiry.organization_id
         LEFT JOIN users owner ON owner.id = inquiry.owner_user_id
         WHERE inquiry.archived_at IS NULL AND inquiry.stage IN (
            'new', 'contacted', 'qualified', 'awaiting_details', 'proposal_sent'
         )
           AND (inquiry.owner_user_id = ? OR inquiry.owner_user_id IS NULL)
         ORDER BY
            (inquiry.next_action_due_date IS NULL), inquiry.next_action_due_date,
            FIELD(inquiry.priority, 'urgent', 'high', 'normal', 'low'), inquiry.id
         LIMIT {$limit}"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dashboard inquiries.');
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $inquiries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $inquiries;
}

function fetchDashboardOpenBookingInquiryCount(
    mysqli $conn,
    string $monthStartUtc,
    string $nextMonthStartUtc
): int {
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS total
         FROM booking_inquiries inquiry
         WHERE inquiry.archived_at IS NULL AND (inquiry.stage IN (
            'new', 'contacted', 'qualified', 'awaiting_details', 'proposal_sent'
         )
            OR (
                inquiry.stage = 'booked'
                AND inquiry.converted_at >= ?
                AND inquiry.converted_at < ?
            ))"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dashboard booking inquiry count.');
    }
    $stmt->bind_param('ss', $monthStartUtc, $nextMonthStartUtc);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    return (int) ($row['total'] ?? 0);
}

/** @return array{unassigned: int, overdue: int, due_next_7_days: int, missing_next_action: int} */
function fetchDashboardBookingPipelineHealth(
    mysqli $conn,
    string $businessDate,
    string $sevenDayWindowEnd
): array {
    $stmt = $conn->prepare(
        "SELECT
            COALESCE(SUM(inquiry.owner_user_id IS NULL), 0) AS unassigned_count,
            COALESCE(SUM(inquiry.next_action_due_date < ?), 0) AS overdue_count,
            COALESCE(SUM(inquiry.next_action_due_date BETWEEN ? AND ?), 0)
                AS due_next_7_days_count,
            COALESCE(SUM(
                inquiry.next_action IS NULL OR TRIM(inquiry.next_action) = ''
            ), 0) AS missing_next_action_count
         FROM booking_inquiries inquiry
         WHERE inquiry.archived_at IS NULL AND inquiry.stage IN (
            'new', 'contacted', 'qualified', 'awaiting_details', 'proposal_sent'
         )"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dashboard pipeline health.');
    }
    $stmt->bind_param('sss', $businessDate, $businessDate, $sevenDayWindowEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    return [
        'unassigned' => (int) ($row['unassigned_count'] ?? 0),
        'overdue' => (int) ($row['overdue_count'] ?? 0),
        'due_next_7_days' => (int) ($row['due_next_7_days_count'] ?? 0),
        'missing_next_action' => (int) ($row['missing_next_action_count'] ?? 0),
    ];
}

/** @return list<array<string, mixed>> */
function fetchDashboardFinancialCloseouts(
    mysqli $conn,
    string $business_date,
    int $limit = 8
): array {
    $limit = max(1, min(50, $limit));
    $stmt = $conn->prepare(
        "SELECT e.id, e.event_title, e.event_start_date, e.event_end_date,
                o.organization_name,
                CASE WHEN closeout_task.id IS NOT NULL THEN closeout_task.due_date
                     ELSE DATE_ADD(
                         CASE WHEN closeout_template.due_anchor = 'event_start'
                              THEN e.event_start_date ELSE e.event_end_date END,
                         INTERVAL COALESCE(closeout_template.due_offset_days, 7) DAY
                     ) END AS closeout_due_date,
                DATEDIFF(?, e.event_end_date) AS days_overdue,
                COUNT(*) OVER() AS dashboard_total
         FROM engagements e
         INNER JOIN organizations o ON o.id = e.organization_id
         LEFT JOIN engagement_financial_reports report
                ON report.engagement_id = e.id
         LEFT JOIN follow_up_tasks closeout_task
                ON closeout_task.engagement_id = e.id
               AND closeout_task.template_key = 'standard.financial_closeout'
         LEFT JOIN standard_event_tasks closeout_template
                ON closeout_template.template_key = 'standard.financial_closeout'
         WHERE e.is_deleted = 0
           AND e.lifecycle_status IN ('active', 'completed')
           AND e.event_end_date < ?
           AND report.engagement_id IS NULL
         ORDER BY e.event_end_date DESC, e.id DESC
         LIMIT {$limit}"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dashboard financial closeouts.');
    }
    $stmt->bind_param('ss', $business_date, $business_date);
    $stmt->execute();
    $closeouts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $closeouts;
}

function fetchDashboardInboundReviewCount(mysqli $conn): int
{
    $result = $conn->query(
        "SELECT COUNT(*) AS review_count
         FROM inbound_email_messages
         WHERE status = 'review'"
    );
    if (!$result) {
        throw new RuntimeException('Unable to load the inbound-mail review total.');
    }
    return (int) ($result->fetch_assoc()['review_count'] ?? 0);
}
