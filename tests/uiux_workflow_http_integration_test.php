<?php

declare(strict_types=1);

// Requires an independently started HTTP server configured for the SAME disposable
// database. No mail worker is needed; these endpoints never send correspondence.
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    echo "UI/UX workflow HTTP integration tests skipped (requires a disposable database and HTTP server).\n";
    exit(0);
}
$sourceDirectory = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $sourceDirectory . '/config.php';
require_once __DIR__ . '/integration_auth_helpers.php';
require_once $sourceDirectory . '/functions.php';
require_once $sourceDirectory . '/financial_report_helpers.php';

function expectUiuxHttp(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException('UI/UX HTTP integration failed: ' . $message); }
}
function uiuxHidden(string $html, string $name): string
{
    preg_match('/name="' . preg_quote($name, '/') . '"[^>]*value="([^"]*)"/', $html, $match);
    expectUiuxHttp(isset($match[1]), 'Missing form field ' . $name);
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

$baseUrl = rtrim((string) (getenv('DNR_TEST_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
expectUiuxHttp(in_array(parse_url($baseUrl, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true),
    'Use a loopback HTTP server connected to the disposable database');
$cookieFile = tempnam(sys_get_temp_dir(), 'dnr-uiux-cookie-');
$request = static function (string $path, ?array $post = null) use ($baseUrl, $cookieFile): array {
    $curl = curl_init($baseUrl . '/' . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $cookieFile, CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $response = curl_exec($curl);
    expectUiuxHttp(is_string($response), 'HTTP request failed: ' . curl_error($curl));
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $result = ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'headers' => substr($response, 0, $headerSize), 'body' => substr($response, $headerSize)];
    unset($curl);
    return $result;
};
$suffix = bin2hex(random_bytes(6));
$userId = $organizationId = 0;
try {
    $username = 'uiux-http-' . $suffix;
    $password = bin2hex(random_bytes(16));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'editor')");
    $stmt->bind_param('ss', $username, $hash);
    $stmt->execute();
    $userId = (int) $conn->insert_id;
    $organizationName = 'UIUX HTTP ' . $suffix;
    $stmt = $conn->prepare('INSERT INTO organizations (organization_name) VALUES (?)');
    $stmt->bind_param('s', $organizationName);
    $stmt->execute();
    $organizationId = (int) $conn->insert_id;

    require_once $sourceDirectory.'/dashboard_helpers.php';
    require_once $sourceDirectory.'/notification_helpers.php';
    $conn->begin_transaction();
    try {
        $conn->execute_query("INSERT INTO contacts(organization_id,contact_first_name,contact_last_name,contact_role,contact_email)
            VALUES (?, 'Ready','Host','pastor','host@example.test')",[$organizationId]);
        $host = (int)$conn->insert_id;
        $window = '2098-07-01';
        for ($i=1; $i<=49; $i++) {
            $conn->execute_query("INSERT INTO engagements(organization_id,event_title,event_start_date,event_end_date,event_type,
                confirmation_status,presentation_not_required,event_city) VALUES (?,?,?,?,'conference','confirmed',1,'Chicago')",
                [$organizationId,"Readiness $i",$window,$window]);
            $event=(int)$conn->insert_id;
            if ($i<=40) $conn->execute_query("INSERT INTO engagement_contacts(engagement_id,contact_id,contact_role)
                VALUES (?,?,'primary_host')",[$event,$host]);
            if ($i===40 || $i===41) {
                $issues=fetchDashboardUpcomingEngagements($conn,$window,$window,8,true);
                expectUiuxHttp(count($issues)===$i-40,'Readiness filters before limiting the panel');
            }
        }
        $conn->execute_query("INSERT INTO engagements(organization_id,event_title,event_start_date,event_end_date,event_type,
            confirmation_status,lifecycle_status,cancellation_reason) VALUES (?, 'Canceled event',?,?,'conference','confirmed','canceled','Fixture')",
            [$organizationId,$window,$window]);
        $digest=fetchDailyTaskDigestSharedDashboardData($conn,$window);
        $later=fetchDashboardUpcomingEngagements($conn,$window,$window,8,true,8);
        expectUiuxHttp($digest['upcoming_count']===49 && $digest['readiness_count']===9 && count($digest['readiness_items'])===8
            && $digest['readiness_items'][0]['readiness_issues']===['No Event Contacts Assigned']
            && $later[0]['event_title']==='Readiness 49','Digest and dashboard account for every incomplete event');
    } finally {
        $conn->rollback();
    }
    $login = $request('login.php');
    expectUiuxHttp($login['status'] === 200, 'Login form should render');
    $login = $request('login.php', ['csrf_token' => uiuxHidden($login['body'], 'csrf_token'),
        'username' => $username, 'password' => $password]);
        $login = finishIntegrationTestEnrollment($request, $login);
    expectUiuxHttp($login['status'] === 302 && str_contains($login['headers'], 'dashboard.php'),
        'Editor login should authenticate against the disposable fixture database');

    $conn->query("INSERT INTO engagements (organization_id, event_title, event_start_date, event_end_date,
        event_type, confirmation_status) VALUES ({$organizationId}, 'HTTP receipt fixture', '2026-01-01',
        '2026-01-02', 'conference', 'confirmed')");
    $engagementId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO presentations (engagement_id, topic_title, presentation_date, speaker_id, is_archived, archived_at)
        VALUES (?, 'Final presentation', '2026-01-02', (SELECT MIN(id) FROM speakers), 1, UTC_TIMESTAMP())", [$engagementId]);
    $presentationId = (int) $conn->insert_id;
    $presentationKey = 'custom.' . bin2hex(random_bytes(16));
    $conn->execute_query('INSERT INTO standard_event_tasks (template_key, title, created_by) VALUES (?, ?, ?)',
        [$presentationKey, EVENT_PRESENTATION_TASK_TITLE, $userId]);
    $conn->execute_query("INSERT INTO follow_up_tasks (title, subject_type, engagement_id, created_by, template_key)
        VALUES ('Restore speaker session', 'engagement', ?, ?, ?)", [$engagementId, $userId, $presentationKey]);
    $restorationPath = 'restore_presentations.php?engagement_id=' . $engagementId;
    $restorationForm = $request($restorationPath);
    $restored = $request($restorationPath, ['csrf_token' => uiuxHidden($restorationForm['body'], 'csrf_token'),
        'restore_selected' => '1', 'presentation_ids' => [$presentationId]]);
    expectUiuxHttp($restored['status'] === 302 && $conn->execute_query('SELECT status FROM follow_up_tasks
        WHERE engagement_id=? AND template_key=?', [$engagementId, $presentationKey])->fetch_column() === 'completed',
        'Restoring the first active presentation must complete its associated task');
    $conn->query("INSERT INTO follow_up_tasks (title, status, due_date, subject_type, engagement_id, created_by)
        VALUES ('Canceled closeout prerequisite', 'canceled', '2026-01-02', 'engagement', {$engagementId}, {$userId})");
    $blockerId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO follow_up_tasks (title, status, waiting_on, due_date, subject_type, engagement_id, created_by, template_key)
        VALUES ('Closeout with overridden due date', 'waiting', 'Receipts', '2026-01-02', 'engagement', ?, ?, ?)",
        [$engagementId, $userId, EVENT_CLOSEOUT_TASK_KEY]);
    $closeoutTaskId = (int) $conn->insert_id;
    $readCloseoutTask = static fn() => $conn->execute_query('SELECT status, waiting_on, completed_by, completed_at, updated_at
        FROM follow_up_tasks WHERE id = ?', [$closeoutTaskId])->fetch_assoc();
    $pendingTask = $readCloseoutTask();
    $path = 'close_engagement.php?id=' . $engagementId;
    $form = $request($path);
    expectUiuxHttp($form['status'] === 200 && str_contains($form['body'], 'Canceled closeout prerequisite'),
        'Closeout form should expose the canceled prerequisite');
    $fields = ['csrf_token' => uiuxHidden($form['body'], 'csrf_token'), 'draft_version' => '',
        'report_version' => '', 'giving_income_received' => '123.45', 'lodging_received' => '',
        'travel_received' => '0', 'book_table_received' => '', 'notes' => 'Awaiting lodging'];
    $saved = $request($path, $fields + ['action' => 'save_draft']);
    expectUiuxHttp($saved['status'] === 302 && $readCloseoutTask() === $pendingTask,
        'Partial receipt drafts must leave the closeout task pending');

    $queuePath = 'tasks.php?scope=everyone&subject_type=engagement&subject_id=' . $engagementId;
    $engagementPath = 'view_engagement.php?id=' . $engagementId;
    foreach ([$queuePath, $engagementPath] as $taskPath) {
        $page = $request($taskPath);
        expectUiuxHttp($page['status'] === 200 && str_contains($page['body'], 'Closeout with overridden due date')
            && str_contains($page['body'], 'href="' . $engagementPath . '#financial-closeout"')
            && !str_contains($page['body'], 'aria-label="Complete Task"'),
            'The only active task should link to financial closeout instead of offering manual completion on ' . $taskPath);
    }
    $editPath = 'edit_task.php?id=' . $closeoutTaskId;
    $edit = $request($editPath);
    expectUiuxHttp($edit['status'] === 200 && !str_contains($edit['body'], '<option value="completed"')
        && str_contains($edit['body'], 'href="' . $engagementPath . '#financial-closeout"')
        && uiuxHidden($edit['body'], 'subject') === 'engagement:' . $engagementId,
        'The edit form should explain automatic completion and preserve the linked engagement');
    $taskPost = ['csrf_token' => uiuxHidden($edit['body'], 'csrf_token'),
        'task_version' => $pendingTask['updated_at'], 'status' => 'completed'];
    $completionError = 'Finalize the financial report for this engagement';
    $quick = $request('tasks.php', $taskPost + ['action' => 'set_status', 'task_id' => $closeoutTaskId]);
    expectUiuxHttp($quick['status'] === 302 && str_contains($request($queuePath)['body'], $completionError)
        && $readCloseoutTask() === $pendingTask, 'A direct completion request must leave the waiting reminder untouched');
    $editPost = $taskPost + ['save_task' => '1', 'title' => 'Edited title', 'subject' => 'engagement:' . $engagementId,
        'template_key' => '', 'financial_report_finalized' => '1'];
    $rejected = $request($editPath, $editPost);
    expectUiuxHttp($rejected['status'] === 200 && str_contains($rejected['body'], $completionError)
        && $readCloseoutTask() === $pendingTask, 'Task edits must use the stored template and final report');
    $rejected = $request($editPath, array_replace($editPost, ['subject' => 'general', 'status' => 'open']));
    expectUiuxHttp($rejected['status'] === 200 && str_contains($rejected['body'], 'must stay linked')
        && $readCloseoutTask() === $pendingTask, 'The closeout reminder must stay with its engagement');

    $conn->execute_query("INSERT INTO follow_up_tasks (title, subject_type, engagement_id, created_by)
        VALUES ('Complete the event financial closeout', 'engagement', ?, ?)", [$engagementId, $userId]);
    $ordinaryTaskId = (int) $conn->insert_id;
    $ordinaryVersion = $conn->execute_query('SELECT updated_at FROM follow_up_tasks WHERE id=?', [$ordinaryTaskId])->fetch_column();
    $preview = $request('task_bulk.php', ['csrf_token' => $taskPost['csrf_token'], 'operation' => 'complete',
        'selected_ids' => [$closeoutTaskId, $ordinaryTaskId],
        'versions' => [$closeoutTaskId => $pendingTask['updated_at'], $ordinaryTaskId => $ordinaryVersion]]);
    expectUiuxHttp(substr_count($preview['body'], 'Skipped until the financial report is finalized') === 1,
        'Bulk preview should identify only the built-in closeout task');
    $applied = $request('task_bulk.php', ['csrf_token' => $taskPost['csrf_token'], 'action' => 'apply',
        'token' => uiuxHidden($preview['body'], 'token')]);
    expectUiuxHttp(str_contains($applied['body'], $completionError) && $readCloseoutTask() === $pendingTask
        && $conn->execute_query('SELECT status FROM follow_up_tasks WHERE id=?', [$ordinaryTaskId])->fetch_column() === 'completed',
        'Mixed bulk completion should skip the reminder and complete ordinary tasks regardless of title');

    $draft = fetchEngagementFinancialDraft($conn, $engagementId);
    expectUiuxHttp($draft !== null && $draft['giving_income_received'] === '123.45'
        && $draft['lodging_received'] === null && $draft['travel_received'] === '0.00' && $draft['book_table_received'] === null,
        'The submitted form should persist blank as NULL and confirmed zero as 0.00');
    expectUiuxHttp(fetchOrganizationFinancialSummary($conn, $organizationId)['closed_event_count'] === 0,
        'Draft receipts should be excluded from finalized organization totals');
    $fields['draft_version'] = $draft['updated_at'];
    $fields['lodging_received'] = '15';
    $fields['book_table_received'] = '7.55';
    $held = $request($path, $fields + ['action' => 'finalize', 'confirm_final' => 'yes']);
    expectUiuxHttp($held['status'] === 200 && str_contains($held['body'], 'must be marked completed')
        && fetchEngagementFinancialReport($conn, $engagementId) === null && $readCloseoutTask() === $pendingTask,
        'A forged enabled finalize submission should still respect the canceled-task blocker');
    $conn->query("UPDATE follow_up_tasks SET status='completed', completed_by={$userId},
        completed_at=UTC_TIMESTAMP() WHERE id={$blockerId}");
    // Tasks manually completed before this protection retain their history on unrelated edits.
    $conn->execute_query("UPDATE follow_up_tasks SET status='completed', waiting_on=NULL, completed_by=?,
        completed_at=UTC_TIMESTAMP() WHERE id=?", [$userId, $closeoutTaskId]);
    $historical = $readCloseoutTask();
    $historicalForm = $request($editPath);
    expectUiuxHttp(str_contains($historicalForm['body'], '<option value="completed" selected>')
        && str_contains($historicalForm['body'], 'still pending'), 'An earlier completion must show its actual status and pending report');
    $notes = $request($editPath, ['csrf_token' => $taskPost['csrf_token'], 'save_task' => '1',
        'task_version' => $historical['updated_at'], 'subject' => 'engagement:' . $engagementId,
        'title' => 'Closeout with overridden due date', 'details' => 'Review receipts', 'due_date' => '2026-01-02',
        'status' => 'completed']);
    $afterNotes = $readCloseoutTask();
    expectUiuxHttp($notes['status'] === 302 && $afterNotes['status'] === 'completed'
        && $afterNotes['completed_at'] === $historical['completed_at'] && $afterNotes['completed_by'] === $historical['completed_by'],
        'Saving notes must not reopen a previously completed reminder or change its completion history');
    $conn->execute_query("UPDATE follow_up_tasks SET status='canceled', completed_by=NULL, completed_at=NULL WHERE id=?", [$closeoutTaskId]);
    $canceledCloseout = $request($path, $fields + ['action' => 'finalize', 'confirm_final' => 'yes']);
    expectUiuxHttp($canceledCloseout['status'] === 200 && str_contains($canceledCloseout['body'], 'must be marked completed')
        && $readCloseoutTask()['status'] === 'canceled', 'An explicitly canceled prerequisite must still hold finalization');
    $conn->execute_query("UPDATE follow_up_tasks SET status='waiting', waiting_on='Receipts' WHERE id=?", [$closeoutTaskId]);
    $missing = $fields;
    $missing['lodging_received'] = '';
    $rejected = $request($path, $missing + ['action' => 'finalize', 'confirm_final' => 'yes']);
    expectUiuxHttp($rejected['status'] === 200 && fetchEngagementFinancialReport($conn, $engagementId) === null,
        'Finalization should reject a missing amount after prerequisites are satisfied');
    $unconfirmed = $request($path, $fields + ['action' => 'finalize']);
    expectUiuxHttp($unconfirmed['status'] === 200 && str_contains($unconfirmed['body'], 'Confirm that these are the final'),
        'All four entered amounts still require explicit final confirmation');
    $missingBookTable = $fields;
    unset($missingBookTable['book_table_received']);
    $rejected = $request($path, $missingBookTable + ['action' => 'finalize', 'confirm_final' => 'yes']);
    expectUiuxHttp($rejected['status'] === 200 && str_contains($rejected['body'], 'Book Table Received is required')
        && fetchEngagementFinancialReport($conn, $engagementId) === null,
        'A submission bypassing the browser must still supply Book Table Received');
    $stale = $fields;
    $stale['draft_version'] = '';
    $rejected = $request($path, $stale + ['action' => 'finalize', 'confirm_final' => 'yes']);
    expectUiuxHttp($rejected['status'] === 200 && fetchEngagementFinancialReport($conn, $engagementId) === null,
        'Finalization must reject an obsolete draft version');
    $final = $request($path, $fields + ['action' => 'finalize', 'confirm_final' => 'yes']);
    $report = fetchEngagementFinancialReport($conn, $engagementId);
    $completedTask = $readCloseoutTask();
    expectUiuxHttp($completedTask['status'] === 'completed' && $completedTask['waiting_on'] === null
        && $completedTask['completed_at'] !== null && (int) $completedTask['completed_by'] === $userId,
        'Finalizing must complete its own task even when that task is due by the last presentation');
    expectUiuxHttp(!str_contains($request($queuePath)['body'], 'Closeout with overridden due date')
        && str_contains($request($editPath)['body'], '<option value="completed" selected>'),
        'The finalized reminder should leave the active queue and display its completed status');
    $lifecycle = $conn->query("SELECT lifecycle_status FROM engagements WHERE id={$engagementId}")->fetch_assoc();
    expectUiuxHttp($final['status'] === 302 && $report !== null
        && $report['giving_income_received'] === '123.45' && $report['lodging_received'] === '15.00'
        && $report['travel_received'] === '0.00' && $report['book_table_received'] === '7.55'
        && financialReportTotal($report) === '146.00' && fetchEngagementFinancialDraft($conn, $engagementId) === null
        && $lifecycle['lifecycle_status'] === 'completed',
        'Finalization should atomically create the confirmed report, remove the draft, and complete the event');
    $summary = fetchOrganizationFinancialSummary($conn, $organizationId);
    expectUiuxHttp($summary['closed_event_count'] === 1 && $summary['lifetime_giving'] === '123.45' && $summary['lifetime_book_table'] === '7.55',
        'Finalized amounts should enter organization analytics exactly once');
    $correction=array_replace($fields,['report_version'=>$report['updated_at'],'book_table_received'=>'0','action'=>'finalize','confirm_final'=>'yes']);
    $rejected=$request($path,$correction);
    expectUiuxHttp($rejected['status']===200 && str_contains($rejected['body'],'Enter a correction reason'),'Financial correction requires a reason');
    $corrected=$request($path,$correction+['correction_reason'=>'Confirmed no book-table receipts']);
    expectUiuxHttp($corrected['status']===302 && count(fetchEngagementFinancialRevisions($conn,$engagementId))===2
        && fetchEngagementFinancialReport($conn,$engagementId)['book_table_received']==='0.00'
        && $readCloseoutTask() === $completedTask, 'Correction preserves both revisions, confirmed zero book-table receipts, and task completion history');
    $stale = array_replace($correction, ['giving_income_received'=>'234.56', 'book_table_received'=>'7.55']);
    foreach (['', 'Updated giving', 'Retry'] as $reason) {
        $blocked = $request($path, array_replace($stale, ['correction_reason'=>$reason]));
        $stale['report_version'] = uiuxHidden($blocked['body'], 'report_version');
        $stale['csrf_token'] = uiuxHidden($blocked['body'], 'csrf_token');
        expectUiuxHttp($blocked['status']===200 && $stale['report_version']===$report['updated_at']
            && str_contains($blocked['body'], 'Reload Current Report')
            && fetchEngagementFinancialReport($conn,$engagementId)['book_table_received']==='0.00'
            && count(fetchEngagementFinancialRevisions($conn,$engagementId))===2, 'Retry must not accept stale financial values');
    }
    $revisions=fetchEngagementFinancialRevisions($conn,$engagementId);
    expectUiuxHttp($revisions[0]['book_table_received']==='0.00' && $revisions[1]['book_table_received']==='7.55', 'Book-table-only corrections retain the original amount in revision history');

    foreach ([0, 1, 2] as $moveCount) {
        $decision = $moveCount === 0 ? 'resolved' : 'carry_forward';
        $action = 'Preserve next action ' . $moveCount;
        $stmt = $conn->prepare("INSERT INTO booking_inquiries (title, organization_id, preferred_start_date,
            preferred_end_date, next_action, next_action_due_date, owner_user_id, created_by, priority)
            VALUES (?, ?, '2099-01-01', '2099-01-02', ?, '2098-12-31', ?, ?, 'high')");
        $stmt->bind_param('sisii', $action, $organizationId, $action, $userId, $userId);
        $stmt->execute();
        $inquiryId = (int) $conn->insert_id;
        if ($moveCount === 0) {
            $editForm = $request('edit_inquiry.php?id=' . $inquiryId);
            $originalVersion = uiuxHidden($editForm['body'], 'inquiry_version');
            $conn->query("UPDATE booking_inquiries SET request_summary='Newer edit by another user',
                updated_at=DATE_ADD(updated_at, INTERVAL 1 SECOND) WHERE id={$inquiryId}");
            $staleEdit = ['id' => $inquiryId, 'save_inquiry' => '1',
                'csrf_token' => uiuxHidden($editForm['body'], 'csrf_token'), 'inquiry_version' => $originalVersion,
                'title' => 'Stale local draft', 'organization_id' => $organizationId,
                'event_type' => 'conference', 'source' => 'phone', 'priority' => 'high',
                'preferred_start_date' => '2099-01-01', 'preferred_end_date' => '2099-01-02'];
            $conflict = $request('edit_inquiry.php', $staleEdit);
            expectUiuxHttp($conflict['status'] === 200
                && uiuxHidden($conflict['body'], 'inquiry_version') === $originalVersion,
                'A stale inquiry save should preserve its original version after the conflict');
            $staleEdit['inquiry_version'] = uiuxHidden($conflict['body'], 'inquiry_version');
            $conflict = $request('edit_inquiry.php', $staleEdit);
            $current = $conn->query("SELECT title, request_summary FROM booking_inquiries WHERE id={$inquiryId}")->fetch_assoc();
            expectUiuxHttp($conflict['status'] === 200 && $current['title'] === $action
                && $current['request_summary'] === 'Newer edit by another user',
                'Repeated submission after a draft-return conflict must not overwrite another user’s changes');
        }
        $taskIds = [];
        for ($index = 0; $index < 2; $index++) {
            $assignee = $index === 0 ? (string) $userId : 'NULL';
            $conn->query("INSERT INTO follow_up_tasks (title, status, subject_type, inquiry_id, created_by, assigned_to)
                VALUES ('Movable {$suffix} task {$index}', 'open', 'inquiry', {$inquiryId}, {$userId}, {$assignee})");
            $taskIds[] = (int) $conn->insert_id;
        }
        if ($moveCount === 0) {
            foreach (['mine' => 1, 'everyone' => 2, 'unassigned' => 1] as $scope => $expectedCount) {
                $queue = $request('tasks.php?' . http_build_query(['scope' => $scope, 'view' => 'all',
                    'q' => $suffix, 'subject_type' => 'inquiry', 'subject_id' => $inquiryId]));
                preg_match('/class="summary-card is-selected"[^>]*>.*?<strong>([0-9]+)<\/strong>/s', $queue['body'], $count);
                $dom = new DOMDocument(); @$dom->loadHTML($queue['body']); $xpath = new DOMXPath($dom);
                expectUiuxHttp($queue['status'] === 200 && (int) ($count[1] ?? -1) === $expectedCount
                    && $xpath->query('//table[contains(@class,"task-table")]/tbody/tr[td[@data-field="Task"]]')->length === $expectedCount,
                    'Task summary and rows should share the ' . $scope . ' owner, record, and search filters');
            }
        }
        $form = $request('convert_inquiry.php?id=' . $inquiryId);
        expectUiuxHttp($form['status'] === 200, 'Conversion form should render');
        $post = ['id' => $inquiryId, 'convert_inquiry' => '1', 'csrf_token' => uiuxHidden($form['body'], 'csrf_token'),
            'inquiry_version' => uiuxHidden($form['body'], 'inquiry_version'), 'acknowledge_conflicts' => '1', 'conflict_key'=>uiuxHidden($form['body'],'conflict_key'),
            'next_action_decision' => $decision, 'next_action_reason' => $decision === 'resolved' ? 'Confirmed during booking' : ''];
        // An unchecked checkbox group is absent entirely in a browser POST.
        if ($moveCount > 0) { $post['task_ids'] = array_slice($taskIds, 0, $moveCount); }
        if ($moveCount === 0) {
            $unresolved = $post;
            $unresolved['next_action_decision'] = '';
            $rejected = $request('convert_inquiry.php', $unresolved);
            expectUiuxHttp($rejected['status'] === 200
                && $conn->query("SELECT stage FROM booking_inquiries WHERE id={$inquiryId}")->fetch_assoc()['stage'] === 'new',
                'Conversion must require explicit reconciliation before clearing the next action');
        }
        if ($moveCount === 1) {
            $conn->execute_query("INSERT INTO engagements(organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status)
                VALUES (?, 'Late schedule change','2099-01-01','2099-01-02','conference','confirmed')",[$organizationId]);
            $again = $request('convert_inquiry.php',$post);
            expectUiuxHttp($again['status']===200 && str_contains($again['body'],'Late schedule change')
                && !str_contains($again['body'],'name="acknowledge_conflicts" value="1" checked')
                && uiuxHidden($again['body'],'conflict_key')!==$post['conflict_key'],'New overlaps require a fresh acknowledgement');
            $post['conflict_key']=uiuxHidden($again['body'],'conflict_key');
        }
        $converted = $request('convert_inquiry.php', $post);
        expectUiuxHttp($converted['status'] === 302, 'Conversion should accept none, some, or all task selections');
        $inquiry = $conn->query("SELECT * FROM booking_inquiries WHERE id={$inquiryId}")->fetch_assoc();
        $bookedId = (int) $inquiry['converted_engagement_id'];
        $taskList = implode(',', $taskIds);
        $moved = (int) $conn->query("SELECT COUNT(*) AS total FROM follow_up_tasks WHERE id IN ({$taskList})
            AND engagement_id={$bookedId} AND inquiry_id IS NULL")->fetch_assoc()['total'];
        $remaining = (int) $conn->query("SELECT COUNT(*) AS total FROM follow_up_tasks WHERE id IN ({$taskList})
            AND inquiry_id={$inquiryId} AND engagement_id IS NULL")->fetch_assoc()['total'];
        expectUiuxHttp($bookedId > 0 && $inquiry['stage'] === 'booked' && $moved === $moveCount
            && $remaining === 2 - $moveCount, 'Only explicitly selected tasks should move from the inquiry');
        $history = $conn->query("SELECT reason FROM booking_inquiry_stage_history WHERE booking_inquiry_id={$inquiryId}
            AND to_stage='booked'")->fetch_assoc()['reason'];
        $chron = $conn->query("SELECT entry_text FROM engagement_chron_entries WHERE engagement_id={$bookedId}")->fetch_assoc()['entry_text'];
        expectUiuxHttp(str_contains($history, $action) && str_contains($chron, $action)
            && str_contains($history, '2098-12-31') && str_contains($chron, '2098-12-31')
            && ($decision !== 'resolved' || (str_contains($history, 'Confirmed during booking')
                && str_contains($chron, 'Confirmed during booking'))),
            'Inquiry history and engagement Activity should preserve the action, due date, and resolution reason');
        $carried = $conn->query("SELECT title, due_date, assigned_to, priority FROM follow_up_tasks
            WHERE engagement_id={$bookedId} AND title='Preserve next action {$moveCount}'")->fetch_all(MYSQLI_ASSOC);
        expectUiuxHttp($decision === 'resolved' ? $carried === [] : (count($carried) === 1
            && $carried[0]['due_date'] === '2098-12-31' && (int) $carried[0]['assigned_to'] === $userId
            && $carried[0]['priority'] === 'high'),
            'Carry-forward should create one owned task preserving due date and priority; resolution should create none');
    }
    echo "UI/UX workflow HTTP integration tests passed (draft/finalize, canceled hold, NULL/zero, queue scope, stale inquiry edits, none/some/all conversion, action history).\n";
} finally {
    if ($userId > 0) { $conn->query("DELETE FROM follow_up_tasks WHERE created_by={$userId}"); }
    if (isset($presentationKey)) { $conn->execute_query('DELETE FROM standard_event_tasks WHERE template_key=?', [$presentationKey]); }
    if ($organizationId > 0) {
        $conn->query("DELETE FROM booking_inquiries WHERE organization_id={$organizationId}");
        // The web account must respect financial retention even in fixtures.
        // Retained synthetic parents disappear with the disposable test database.
        $conn->query("DELETE FROM engagements WHERE organization_id={$organizationId} AND NOT EXISTS (SELECT 1 FROM engagement_financial_reports f WHERE f.engagement_id=engagements.id)");
        if (!$conn->query("SELECT 1 FROM engagements WHERE organization_id={$organizationId} LIMIT 1")->fetch_row()) {
            $conn->query("DELETE FROM organizations WHERE id={$organizationId}");
        }
    }
    if ($userId > 0) { $conn->query("DELETE FROM users WHERE id={$userId}"); }
    if (is_string($cookieFile)) { @unlink($cookieFile); }
}
