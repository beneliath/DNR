<?php

declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    echo "Workflow improvement HTTP tests skipped (requires disposable database).\n";
    exit(0);
}
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/config.php';
require_once $source . '/functions.php';
require_once $source . '/follow_up_task_helpers.php';
require_once $source . '/global_search_helpers.php';
require_once __DIR__ . '/integration_auth_helpers.php';
restore_exception_handler(); // Surface failed assertions in the disposable CLI suite.
function workflowExpect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function workflowHidden(string $html, string $name): string {
    preg_match('/name="' . preg_quote($name, '/') . '"[^>]*value="([^"]*)"/', $html, $matches);
    workflowExpect(isset($matches[1]), 'Missing field: ' . $name);
    return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
}
$base = rtrim(getenv('DNR_TEST_BASE_URL') ?: 'http://127.0.0.1', '/');
workflowExpect(in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true), 'Use loopback HTTP');
$cookies = tempnam(sys_get_temp_dir(), 'workflow-http-');
$request = static function (string $path, ?array $post = null) use ($base, $cookies): array {
    $curl = curl_init($base . '/' . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $cookies, CURLOPT_COOKIEJAR => $cookies, CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false]);
    if ($post !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    $raw = curl_exec($curl);
    workflowExpect(is_string($raw), 'HTTP request failed');
    $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $headerSize), 'body' => substr($raw, $headerSize)];
};
$contactId = $sharedId = $inquiryId = $followUpId = 0;
$eventId = $personId = $speakerId = $uid = $taskId = $orgId = 0;
$suffix = 'workflow-' . bin2hex(random_bytes(5));
try {
    workflowExpect($request('search.php?q=private')['status'] === 302, 'Search requires authentication');
    $password = bin2hex(random_bytes(16));
    $conn->execute_query("INSERT INTO users (username,password,role) VALUES (?,?,'editor')", [$suffix, password_hash($password, PASSWORD_DEFAULT)]);
    $uid = (int) $conn->insert_id;
    $login = $request('login.php');
    $login = $request('login.php', ['csrf_token' => workflowHidden($login['body'], 'csrf_token'), 'username' => $suffix, 'password' => $password]);
    $login = finishIntegrationTestEnrollment($request, $login);
    workflowExpect($login['status'] === 302, 'Fixture editor authenticates normally');
    for ($n = 0; $n < 22; $n++) {
        $conn->execute_query('INSERT INTO organizations (organization_name) VALUES (?)', [$suffix . ' <sample> ' . sprintf('%02d', $n)]);
        $orgId = (int) $conn->insert_id;
    }
    $conn->execute_query("INSERT INTO engagements(organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status,event_address_line_1)
        VALUES (?,?,CURRENT_DATE,CURRENT_DATE,'conference','under_review','1 Front & Main')", [$orgId,$suffix]);
    $eventId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO speakers (name,email,phone) VALUES (?,?,'+19494002892')", [$suffix,$suffix.'@example.test']);
    $speakerId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO presentations(engagement_id,topic_title,presentation_date,presentation_time,speaker_id)
        VALUES (?,'First session',CURRENT_DATE,'10:30:00',?)", [$eventId,$speakerId]);
    $conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes)
        VALUES (1,?,?,'subscribed','')", [$suffix.'@example.test',$suffix]);
    $personId = (int) $conn->insert_id;
    $detail = $request('view_engagement.php?id='.$eventId);
    workflowExpect($detail['status'] === 200 && str_contains($detail['body'],'<details class="engagement-routing-card">')
        && str_contains($detail['body'],'mode=event-day'), 'An engagement offers Event Day Mode and collapsible routing');
    $event = $request('view_engagement.php?id='.$eventId.'&mode=event-day');
    workflowExpect($event['status'] === 200 && str_contains($event['body'],'1%20Front%20%26%20Main')
        && str_contains($event['body'],'First session') && str_contains($event['body'],'#actual_attendance_1')
        && str_contains($event['body'],'id="follow-up-work"') && !str_contains($event['body'],'Email Routing Marker'),
        'Event Day shows directions, the presentation and post-event actions');
    $lookup = 'search.php?' . http_build_query(['user'=>currentAccountKey().':'.$uid,'records'=>"engagements:$eventId,connections:$personId,other:3"]);
    $resolved = json_decode($request($lookup)['body'],true,8,JSON_THROW_ON_ERROR);
    workflowExpect(count($resolved)===2 && isset($resolved["engagements:$eventId"],$resolved["connections:$personId"]),
        'Saved IDs are resolved by type under the active account');
    workflowExpect($request('search.php?user=other&records=contacts:1')['status']===403, 'Recheck the user for each shortcut request');
    $quick = $request('audience.php?api=workspace_search&q='.$suffix);
    workflowExpect($quick['status']===200 && str_contains($quick['body'],'view_engagement.php?id='.$eventId)
        && str_contains($quick['body'],'view=contact'), 'MessageMonkey search includes MOED and connection results');
    $groups = fetchGlobalSearchResults($conn, $suffix);
    workflowExpect(count($groups['organizations']['rows']) === 5 && $groups['organizations']['more'], 'Grouped search has bounded results and a more link');
    $pageTwo = fetchGlobalSearchResults($conn, $suffix, 'organizations', 2);
    workflowExpect(count($pageTwo['organizations']['rows']) === 2 && !$pageTwo['organizations']['more'], 'Search pagination reaches every matching record');
    workflowExpect(fetchGlobalSearchResults($conn, '%') === [], 'Short queries cannot scan everything');
    workflowExpect(fetchGlobalSearchResults($conn, $suffix . '%')['organizations']['rows'] === [], 'Percent characters are literal search text');
    $html = $request('search.php?q=' . rawurlencode($suffix));
    workflowExpect($html['status'] === 200 && str_contains($html['body'], '&lt;sample&gt;') && !str_contains($html['body'], '<sample>'), 'Search results escape record names');
    workflowExpect(str_contains($html['body'],'view_engagement.php?id='.$eventId)
        && str_contains($html['body'],'audience.php?view=contact&amp;id='.$personId), 'MOED search includes both workspaces');
    $briefingFor = static function (string $url) use ($request): string {
        $page = $request($url);
        workflowExpect($page['status'] === 200, 'The relationship record opens');
        preg_match('/<section class="relationship-briefing".*?<\/section>/s', $page['body'], $match);
        return $match[0] ?? '';
    };
    $contactSql = "INSERT INTO contacts (organization_id,contact_first_name,contact_last_name,contact_email)
        VALUES (?, 'Avery', ?, ?)";
    $conn->execute_query($contactSql, [$orgId,$suffix,$suffix.'@example.test']);
    $contactId = (int) $conn->insert_id;
    $contactUrl = 'view_contact.php?id=' . $contactId;
    $orgUrl = 'view_organization.php?id=' . $orgId;
    $initial = $briefingFor($contactUrl);
    workflowExpect(str_contains($initial, 'No activity recorded yet') && !str_contains($initial, 'view_engagement.php')
        && str_contains($initial, 'view=contact&amp;id='.$personId), 'A contact does not inherit every organization engagement');
    $conn->execute_query($contactSql, [$orgId,$suffix.'-shared',strtoupper($suffix).'@example.test']);
    $sharedId = (int) $conn->insert_id;
    workflowExpect(!str_contains($briefingFor($contactUrl), 'Email Match'), 'Shared mailboxes never join two people');
    $conn->execute_query('DELETE FROM contacts WHERE id=?', [$sharedId]);
    $conn->execute_query("INSERT INTO booking_inquiries (organization_id,primary_contact_id,title,next_action,next_action_due_date,owner_user_id)
        VALUES (?,?, 'Return visit', 'Call about dates',CURRENT_DATE,?)", [$orgId,$contactId,$uid]);
    $inquiryId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO follow_up_tasks (subject_type,organization_id,title,due_date,created_at)
        VALUES ('organization',?,'Old commitment',CURRENT_DATE + INTERVAL 5 DAY,UTC_TIMESTAMP() - INTERVAL 90 DAY)", [$orgId]);
    $followUpId = (int) $conn->insert_id;
    for ($entry = 1; $entry <= 21; ++$entry) {
        $conn->execute_query("INSERT INTO organization_chron_entries (organization_id,entry_text)
            VALUES (?,?)", [$orgId, 'Conversation <sample> ' . $entry]);
    }
    $entryId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO organization_chron_entries (organization_id,entry_text,is_archived)
        VALUES (?, 'Archived conversation',1)", [$orgId]);
    $later = $briefingFor($orgUrl.'&chron_page=2&chron_per_page=20');
    workflowExpect(str_contains($later, 'chron_page=1&amp;chron_per_page=20') && str_contains($later, '#chron-log-entry-'.$entryId)
        && str_contains($later, 'Conversation &lt;sample&gt; 21') && !str_contains($later, 'Archived conversation')
        && substr_count($later, '<time ') === 10, 'Recent history is escaped, bounded, and independent of Chron pagination');
    workflowExpect(str_contains($later, 'Call about dates') && str_contains($briefingFor($contactUrl), 'Call about dates'),
        'The earliest inquiry action appears for the organization and its primary contact');
    $conn->execute_query("UPDATE booking_inquiries SET stage='declined', decline_reason='Unavailable',
        archived_at=UTC_TIMESTAMP(), archived_by=? WHERE id=?", [$uid,$inquiryId]);
    $afterArchive = $briefingFor($orgUrl);
    workflowExpect(!str_contains($afterArchive, 'Call about dates') && str_contains($afterArchive, 'task_id='.$followUpId),
        'Old open tasks remain actionable outside the history window');
    $conn->execute_query("UPDATE follow_up_tasks SET status='completed', completed_at=UTC_TIMESTAMP() WHERE id=?", [$followUpId]);
    workflowExpect(!str_contains($briefingFor($orgUrl), 'Next Follow-Up'), 'Completed tasks leave the follow-up slot');
    $conn->execute_query('UPDATE marketing_contacts SET is_archived=1 WHERE id=?',[$personId]);
    workflowExpect(count(json_decode($request($lookup)['body'],true,8,JSON_THROW_ON_ERROR))===1, 'An archived connection leaves saved records');
    workflowExpect(!str_contains($briefingFor($contactUrl), 'Email Match'), 'Archived connections stay out of the briefing');
    $conn->execute_query('UPDATE organizations SET is_deleted=1 WHERE id=?', [$orgId]);
    workflowExpect($briefingFor($orgUrl) === '' && $briefingFor($contactUrl) === '', 'Archived relationships have no active briefing');
    workflowExpect(count(fetchGlobalSearchResults($conn, $suffix, 'organizations', 2)['organizations']['rows']) === 1, 'Archived records are excluded');
    $conn->execute_query("INSERT INTO follow_up_tasks (title,status,waiting_on,subject_type,assigned_to,created_by) VALUES (?,'waiting','Host reply','general',?,?)", [$suffix, $uid, $uid]);
    $taskId = (int) $conn->insert_id;
    $task = fetchFollowUpTask($conn, $taskId);
    $queue = $request('tasks.php?scope=everyone');
    $csrf = workflowHidden($queue['body'], 'csrf_token');
    $complete = ['csrf_token' => $csrf, 'action' => 'set_status', 'task_id' => $taskId,
        'status' => 'completed', 'task_version' => $task['updated_at'], 'return_to' => 'tasks.php?scope=everyone&view=completed'];
    workflowExpect($request('tasks.php', $complete)['status'] === 302, 'Task completes in one request');
    $queue = $request('tasks.php?scope=everyone&view=completed');
    $undo = ['csrf_token' => $csrf, 'action' => 'undo_completion', 'undo_token' => workflowHidden($queue['body'], 'undo_token'), 'return_to' => 'tasks.php'];
    workflowExpect($request('tasks.php', $undo)['status'] === 302, 'Undo follows normal CSRF-protected POST');
    $restored = fetchFollowUpTask($conn, $taskId);
    workflowExpect($restored['status'] === 'waiting' && $restored['waiting_on'] === 'Host reply', 'Undo restores the original waiting state and reason');
    $complete['task_version'] = $restored['updated_at'];
    $request('tasks.php', $complete);
    $queue = $request('tasks.php?view=completed&scope=everyone');
    $undo['undo_token'] = workflowHidden($queue['body'], 'undo_token');
    $conn->execute_query('UPDATE follow_up_tasks SET details=? WHERE id=?', ['Concurrent edit', $taskId]);
    $request('tasks.php', $undo);
    workflowExpect(fetchFollowUpTask($conn, $taskId)['status'] === 'completed', 'Undo cannot overwrite a concurrent edit');
    $queue = $request('tasks.php?scope=everyone&view=completed&task_id=' . $taskId);
    workflowExpect($queue['status'] === 200 && str_contains($queue['body'], $suffix), 'Search task destination reaches a completed task');
    foreach (['engagements.php', 'contacts.php', 'organizations.php', 'speakers.php', 'inquiries.php', 'inbound_mail.php', 'reimbursements.php'] as $route) {
        $response = $request($route);
        workflowExpect($response['status'] === 200 && !preg_match('/(?:Fatal error|Warning:|Undefined variable)/', $response['body']), 'List renders cleanly: ' . $route);
    }
    $receipt = null;
    $conn->execute_query("UPDATE follow_up_tasks SET status='open',completed_at=NULL,completed_by=NULL WHERE id=?", [$taskId]);
    $task = fetchFollowUpTask($conn, $taskId);
    setFollowUpTaskStatus($conn, $taskId, 'completed', $task['updated_at'], $uid, $receipt);
    $receipt['expires'] = time() - 1;
    try { undoFollowUpTaskCompletion($conn, $receipt, $uid); throw new RuntimeException('Expired undo was accepted'); }
    catch (InvalidArgumentException $expected) {}
    $receipt['expires'] = time() + 60;
    try { undoFollowUpTaskCompletion($conn, $receipt, $uid + 1); throw new RuntimeException('Wrong actor was accepted'); }
    catch (InvalidArgumentException $expected) {}
    echo "Workflow improvements HTTP integration tests passed.\n";
} finally {
    if ($inquiryId) $conn->execute_query('DELETE FROM booking_inquiries WHERE id=?', [$inquiryId]);
    if ($followUpId) $conn->execute_query('DELETE FROM follow_up_tasks WHERE id=?', [$followUpId]);
    if ($contactId) $conn->execute_query('DELETE FROM contacts WHERE id IN (?,?)', [$contactId,$sharedId]);
    if ($eventId) {
        $conn->execute_query('DELETE FROM presentations WHERE engagement_id=?', [$eventId]);
        $conn->execute_query('DELETE FROM engagements WHERE id=?', [$eventId]);
    }
    if ($personId) $conn->execute_query('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE id=?', [$personId]);
    if ($speakerId) $conn->execute_query('DELETE FROM speakers WHERE id=?', [$speakerId]);
    if ($taskId) $conn->execute_query('DELETE FROM follow_up_tasks WHERE id=?', [$taskId]);
    $conn->execute_query('DELETE FROM organizations WHERE organization_name LIKE ?', [$suffix . '%']);
    if ($uid) $conn->execute_query('DELETE FROM users WHERE id=?', [$uid]);
    unlink($cookies);
}
