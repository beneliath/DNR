<?php

declare(strict_types=1);

require_once __DIR__ . '/../../engagement_view_helpers.php';
require_once __DIR__ . '/../../global_search_helpers.php';
require_once __DIR__ . '/../inquiries/policy.php';

const RELATIONSHIP_HISTORY_SIZE = 10;

/** Keep date-only event dates intact. Convert timestamps to the same local day as their source record. */
function relationshipEntry(string $when, string $kind, string $title, string $url): array
{
    $instant = userDisplayInstant($when);
    $date = $instant?->format('Y-m-d') ?? $when;
    $sort = $date . ' ' . ($instant?->format('H:i:s.u') ?? '00:00:00');
    $text = trim((string) preg_replace('/\s+/u', ' ', $title));
    $title = mb_strlen($text) > 156 ? rtrim(mb_substr($text, 0, 155)) . '…' : $text;
    return compact('date', 'sort', 'kind', 'title', 'url');
}

/** The Chron log already has one entry per email for this record. Never display recipient lists or bodies here. */
function relationshipChronEntries(array $entries, string $firstPage): array
{
    $items = [];
    foreach (array_slice($entries, 0, RELATIONSHIP_HISTORY_SIZE) as $row) {
        $url = $firstPage . '#chron-log-entry-' . (int) $row['id'];
        $kind = 'Chron Note';
        $title = $row['entry_text'];
        if (!empty($row['inbound_email_message_id']) || !empty($row['outbound_email_message_id'])) {
            $kind = !empty($row['inbound_email_message_id']) ? 'Incoming Email' : 'Outgoing Email';
            $title = preg_match('/^Subject:[ \t]*([^\r\n]+)/mi', $title, $subject) ? $subject[1] : 'View Email';
        }
        $items[] = relationshipEntry($row['created_at'], $kind, $title, $url);
    }
    return $items;
}

/** A unique address suggests a connection, never a record merge. Do not cross shared mailboxes. */
function relationshipConnection(mysqli $db, int $contact, string $email, array &$items): ?string
{
    $email = strtolower(trim($email));
    if (!hasRole(['admin', 'editor']) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;

    $matches = $db->execute_query("SELECT m.id, m.email FROM marketing_contacts m
        WHERE m.audience_id=1 AND m.is_archived=0 AND m.deleted_at IS NULL AND m.email=?
          AND NOT EXISTS (SELECT 1 FROM contacts c WHERE c.is_deleted=0 AND c.id<>? AND LOWER(TRIM(c.contact_email))=?)
          AND NOT EXISTS (SELECT 1 FROM organizations o WHERE o.is_deleted=0 AND LOWER(TRIM(o.email))=?)
        LIMIT 2", [$email, $contact, $email, $email])->fetch_all(MYSQLI_ASSOC);
    if (count($matches) !== 1 || strtolower($matches[0]['email']) !== $email) return null;

    require_once __DIR__ . '/../../audience_store.php';
    $store = new AudienceStore($db, 1, (int) $_SESSION['user_id'], (string) $_SESSION['username']);
    $person = (int) $matches[0]['id'];
    $profile = 'audience.php?view=contact&id=' . $person;
    $notes = $store->all("SELECT id, created_at, LEFT(body, 512) body FROM marketing_notes
        WHERE contact_id=? AND body NOT LIKE 'AI Connection Briefing — %'
        ORDER BY created_at DESC, id DESC LIMIT ?", [$person, RELATIONSHIP_HISTORY_SIZE]);
    foreach ($notes as $note) {
        $items[] = relationshipEntry($note['created_at'], 'MessageMonkey Note', $note['body'],
            $profile . '&tab=notes#note-' . (int) $note['id']);
    }
    foreach ($store->relationshipMessages($person, RELATIONSHIP_HISTORY_SIZE) as $message) {
        $kind = $message['direction'] === 'inbound' ? 'MessageMonkey Inbox' : 'MessageMonkey Reply';
        $items[] = relationshipEntry($message['sent_at'], $kind, $message['subject'] ?: '(No subject)',
            'audience.php?view=inbox&reply_email=' . (int) $message['id']);
    }
    return $profile;
}

/** Include work on linked events and inquiries, without pulling in every task at a contact's organization. */
function relationshipWork(mysqli $db, string $entity, int $id, string $events, string $inquiries, array &$history): ?array
{
    $direct = $entity === 'contact' ? 'contact_id' : 'organization_id';
    $visibility = canManageFollowUpTasks($_SESSION['role'] ?? '') ? ''
        : ' AND NOT EXISTS (SELECT 1 FROM marketing_inbox_reply_tasks r WHERE r.task_id=t.id)';
    // Use the three subject indexes independently. Each task has exactly one subject.
    $tasks = "FROM (
            SELECT id FROM follow_up_tasks WHERE $direct=?
            UNION ALL SELECT t.id FROM follow_up_tasks t JOIN engagements e ON e.id=t.engagement_id WHERE $events
            UNION ALL SELECT t.id FROM follow_up_tasks t JOIN booking_inquiries i ON i.id=t.inquiry_id WHERE $inquiries
        ) linked JOIN follow_up_tasks t ON t.id=linked.id
        WHERE t.is_archived=0 AND t.status<>'canceled' $visibility";
    $rows = $db->execute_query("SELECT t.id, t.title, t.status, COALESCE(t.completed_at,t.created_at) occurred
        $tasks ORDER BY occurred DESC,t.id DESC LIMIT ?", [$id, $id, $id, RELATIONSHIP_HISTORY_SIZE]);
    foreach ($rows as $row) {
        $kind = $row['status'] === 'completed' ? 'Task Completed' : 'Task Added';
        $history[] = relationshipEntry($row['occurred'], $kind, $row['title'], globalRecordUrl('tasks.php', $row));
    }

    // Choose across all open work, even when an old promise falls outside the recent history.
    $action = $db->execute_query("SELECT work.*, u.username FROM (
            SELECT t.id, t.title, t.status, t.assigned_to, t.due_date, t.priority, 'task' source
            $tasks AND t.status IN ('open','in_progress','waiting')
            UNION ALL SELECT i.id, i.next_action, i.stage, i.owner_user_id, i.next_action_due_date, i.priority, 'inquiry'
            FROM booking_inquiries i WHERE $inquiries AND i.stage NOT IN ('booked','declined')
                AND NULLIF(TRIM(i.next_action),'') IS NOT NULL
        ) work LEFT JOIN users u ON u.id=work.assigned_to
        ORDER BY due_date IS NULL, due_date, FIELD(priority,'urgent','high','normal','low'), source, work.id LIMIT 1",
        [$id, $id, $id, $id])->fetch_assoc();
    if ($action) {
        $action['url'] = globalRecordUrl($action['source'] === 'task' ? 'tasks.php' : 'view_inquiry.php', $action);
        $due = followUpTaskDueState($action['due_date']);
        $action['due_label'] = $due['label'];
        if ($action['due_date']) {
            $action['due_label'] = str_replace($action['due_date'],
                engagementViewDate($action['due_date'])?->format('M j, Y') ?? $action['due_date'], $due['label']);
        }
    }
    return $action;
}

function fetchRelationshipBriefing(
    mysqli $db, string $entity, int $id, string $recordUrl, int $chronPage, int $chronSize, array $chronEntries,
    string $email = ''
): array {
    $today = applicationBusinessDate();
    $isContact = $entity === 'contact';
    $events = "e.is_deleted=0 AND e.lifecycle_status IN ('active','completed') AND " . ($isContact
        ? 'EXISTS (SELECT 1 FROM engagement_contacts ec WHERE ec.engagement_id=e.id AND ec.contact_id=?)
           AND EXISTS (SELECT 1 FROM organizations o WHERE o.id=e.organization_id AND o.is_deleted=0)'
        : 'e.organization_id=?');
    $inquiries = 'i.archived_at IS NULL AND ' . ($isContact
        ? 'i.primary_contact_id=? AND NOT EXISTS (SELECT 1 FROM organizations o WHERE o.id=i.organization_id AND o.is_deleted=1)'
        : 'i.organization_id=?');

    $firstPage = recordUrlWithQuery($recordUrl, ['chron_page' => 1, 'chron_per_page' => $chronSize]);
    if ($chronPage !== 1) {
        $chronEntries = fetchEntityChronLogEntries($db, $entity, $id, false, RELATIONSHIP_HISTORY_SIZE);
    }
    $history = relationshipChronEntries($chronEntries, $firstPage);
    $profile = $isContact ? relationshipConnection($db, $id, $email, $history) : null;
    $rows = $db->execute_query("SELECT i.id, i.title, i.stage, i.created_at FROM booking_inquiries i
        WHERE $inquiries ORDER BY i.created_at DESC,i.id DESC LIMIT ?", [$id, RELATIONSHIP_HISTORY_SIZE]);
    foreach ($rows as $row) {
        $history[] = relationshipEntry($row['created_at'], 'Inquiry · ' . bookingInquiryStages()[$row['stage']],
            $row['title'], globalRecordUrl('view_inquiry.php', $row));
    }
    $newestFirst = static fn(array $a, array $b): int => $b['sort'] <=> $a['sort'];
    usort($history, $newestFirst);
    $latest = $history[0] ?? null;

    $columns = 'e.id, e.event_title, e.event_start_date, e.event_end_date, e.confirmation_status, e.lifecycle_status';
    $end = 'COALESCE(e.event_end_date,e.event_start_date)';
    $past = $db->execute_query("SELECT $columns, $end ended, COUNT(*) OVER () total, MIN(e.event_start_date) OVER () first_date
        FROM engagements e WHERE $events AND $end < ?
        ORDER BY ended DESC,e.id DESC LIMIT ?", [$id, $today, RELATIONSHIP_HISTORY_SIZE])->fetch_all(MYSQLI_ASSOC);
    $next = $db->execute_query("SELECT $columns FROM engagements e
        WHERE $events AND e.lifecycle_status='active' AND $end >= ? ORDER BY e.event_start_date,e.id LIMIT 1",
        [$id, $today])->fetch_assoc();
    $eventUrl = static fn(array $row): string => recordUrlWithQuery(globalRecordUrl('view_engagement.php', $row),
        ['return_to' => $recordUrl . '#relationship-briefing']);
    foreach ($past as $row) {
        $kind = $row['lifecycle_status'] === 'completed' ? 'Completed Engagement' : 'Past Engagement';
        $history[] = relationshipEntry($row['ended'], $kind, $row['event_title'] ?: 'Untitled Engagement', $eventUrl($row));
    }
    $last = $past[0] ?? null;
    if ($last) $last['url'] = $eventUrl($last);
    if ($next) {
        $next['url'] = $eventUrl($next);
        $next['confirmation'] = \Dnr\Domain\ReferenceData::label($next['confirmation_status'] ?: 'Not Confirmed');
    }

    $action = relationshipWork($db, $entity, $id, $events, $inquiries, $history);
    usort($history, $newestFirst);
    $history = array_slice($history, 0, RELATIONSHIP_HISTORY_SIZE);
    return compact('today', 'last', 'next', 'latest', 'action', 'history', 'profile');
}

function relationshipElapsed(string $end, string $today): string
{
    $elapsed = (new DateTimeImmutable($end))->diff(new DateTimeImmutable($today));
    $months = $elapsed->y * 12 + $elapsed->m;
    if ($months > 0) return $months === 1 ? '1 month ago' : "$months months ago";
    return $elapsed->days === 1 ? 'Yesterday' : $elapsed->days . ' days ago';
}
