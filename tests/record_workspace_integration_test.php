<?php

declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable'
    || getenv('DNR_TEST_BASE_URL') === false) {
    echo "Record workspace integration tests skipped (requires disposable database and HTTP test server).\n";
    exit(0);
}
$sourceDirectory = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $sourceDirectory . '/bootstrap.php';
require_once __DIR__ . '/integration_auth_helpers.php';
require_once $sourceDirectory . '/chron_log_helpers.php';
function expectRecordHttp(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function recordHttp(string $path, string $sessionId, ?array $post = null, array $headers = [], array $cookies = []): array {
    $curl = curl_init(rtrim((string) getenv('DNR_TEST_BASE_URL'), '/') . '/' . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIE => 'PHPSESSID=' . $sessionId . ($cookies ? '; ' . http_build_query($cookies, '', '; ') : ''), CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $response = curl_exec($curl);
    if (!is_string($response)) throw new RuntimeException('HTTP test request failed: ' . curl_error($curl));
    $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $result = ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => substr($response, 0, $size), 'body' => substr($response, $size)];
    return $result;
}
function recordTestSession(array $user): array {
    session_start();
    $csrf = bin2hex(random_bytes(32));
    $_SESSION = ['user_id' => (int) $user['id'], 'username' => $user['username'], 'role' => $user['role'],
        'auth_version' => (int) $user['auth_version'], 'auth_complete' => true, '_csrf_token' => $csrf];
        completeIntegrationTestMfaSession();
    $id = session_id();
    session_write_close();
    session_id('');
    return [$id, $csrf];
}
$suffix = bin2hex(random_bytes(5));
$users = $organizations = $contacts = $engagements = $sessions = [];
try {
    foreach (['editor', 'reviewer', 'admin'] as $role) {
        $username = 'record-http-' . $role . '-' . $suffix;
        $password = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        $stmt = $conn->prepare('INSERT INTO users (username, password, role) VALUES (?, ?, ?)');
        $stmt->bind_param('sss', $username, $password, $role); $stmt->execute();
        $users[] = (int) $conn->insert_id;
        $row = $conn->query('SELECT * FROM users WHERE id = ' . end($users))->fetch_assoc();
        $sessions[$role] = recordTestSession($row);
    }
    [$editorSession, $csrf] = $sessions['editor'];
    // Explicit URL filters work; returning without URL state restores Active + Scheduled.
    $preferenceCookie = 'dnr_engagement_lifecycle_' . $users[0];
    foreach (['active' => 'Scheduled', 'postponed' => 'Postponed', 'canceled' => 'Canceled', 'completed' => 'Completed', 'all' => 'All'] as $lifecycle => $label) {
        $selection = recordHttp('engagements.php?lifecycle=' . $lifecycle, $editorSession);
        $dom = new DOMDocument(); @$dom->loadHTML($selection['body']); $xpath = new DOMXPath($dom);
        $selected = $xpath->query('//div[@aria-label="Engagement Lifecycle Filter"]//a[@aria-current="true"]')->item(0);
        expectRecordHttp($selection['status'] === 200
            && $selected instanceof DOMElement && trim($selected->textContent) === $label
            && !str_contains($selection['headers'], $preferenceCookie . '='),
            'Explicit lifecycle selection applies without saving a sticky preference');
        $cookies = [$preferenceCookie => $lifecycle];
        recordHttp('dashboard.php', $editorSession, null, [], $cookies);
        foreach (['engagements.php', 'engagements.php?lifecycle=invalid', 'engagements.php?lifecycle[]=active'] as $returnPath) {
            $returned = recordHttp($returnPath, $editorSession, null, [], $cookies);
            $dom = new DOMDocument(); @$dom->loadHTML($returned['body']); $xpath = new DOMXPath($dom);
            $selected = $xpath->query('//div[@aria-label="Engagement Lifecycle Filter"]//a[@aria-current="true"]')->item(0);
            $visibility = $xpath->query('//nav[@class="list-context-tabs"]/a[@aria-current="page"]/span[1]')->item(0);
            expectRecordHttp($returned['status'] === 200 && $selected instanceof DOMElement
                && trim($selected->textContent) === 'Scheduled'
                && $visibility instanceof DOMElement && trim($visibility->textContent) === 'Active',
                'Returning restores Active + Scheduled and ignores invalid input and legacy cookies');
        }
        $otherUser = recordHttp('engagements.php', $sessions['reviewer'][0], null, [], $cookies);
        $dom = new DOMDocument(); @$dom->loadHTML($otherUser['body']); $xpath = new DOMXPath($dom);
        expectRecordHttp(trim($xpath->query('//div[@aria-label="Engagement Lifecycle Filter"]//a[@aria-current="true"]')->item(0)->textContent) === 'Scheduled',
            'Other users also receive the Scheduled default regardless of legacy cookies');
    }
    $orgName = 'Relationship HTTP ' . $suffix;
    $operationToken = bin2hex(random_bytes(16));
    $inline = recordHttp('create_organization_inline.php', $editorSession, ['csrf_token' => $csrf, 'operation_token' => $operationToken, 'organization_name' => $orgName]);
    $created = json_decode($inline['body'], true);
    expectRecordHttp($inline['status'] === 200 && ($created['id'] ?? 0) > 0, 'Inline name-only organization must be persisted successfully');
    $orgId = $organizations[] = (int) $created['id'];
    $retried = recordHttp('create_organization_inline.php', $editorSession, ['csrf_token' => $csrf, 'operation_token' => $operationToken, 'organization_name' => $orgName]);
    expectRecordHttp($retried['status']===200 && (int)json_decode($retried['body'],true)['id']===$orgId,'An inline save retry returns the original organization');
    expectRecordHttp($conn->query('SELECT organization_name FROM organizations WHERE id = ' . $orgId)->fetch_assoc()['organization_name'] === $orgName, 'Inline name must be stored');
    $invalidCsrf = recordHttp('create_organization_inline.php', $editorSession, ['csrf_token' => 'invalid', 'organization_name' => $orgName . ' invalid']);
    expectRecordHttp($invalidCsrf['status'] === 400, 'Organization creation requires CSRF');
    $reviewerCreate = recordHttp('create_organization_inline.php', $sessions['reviewer'][0], ['csrf_token' => $sessions['reviewer'][1], 'organization_name' => $orgName . ' reviewer']);
    expectRecordHttp($reviewerCreate['status'] === 403, 'Reviewers cannot create organizations');
    $blank = recordHttp('create_organization_inline.php', $editorSession, ['csrf_token' => $csrf, 'organization_name' => '']);
    expectRecordHttp($blank['status'] === 422, 'Name-only intake still rejects an empty name');
    $conn->query("INSERT INTO contacts (organization_id, contact_first_name, contact_last_name, contact_role, contact_email) VALUES ({$orgId}, 'Draft', 'Contact', 'admin', 'record-{$suffix}@example.org')");
    $contactId = $contacts[] = (int) $conn->insert_id;
    $conn->query("INSERT INTO engagements (organization_id, event_title, event_start_date, event_end_date, event_type, confirmation_status) VALUES ({$orgId}, 'Note scope {$suffix}', '2026-09-10', '2026-09-12', 'conference', 'under_review')");
    $eventId = $engagements[] = (int) $conn->insert_id;
    // Delete directly from the engagement while preserving the record/list context.
    $conn->execute_query("INSERT INTO follow_up_tasks (title, subject_type, engagement_id, template_key)
        VALUES (?, 'engagement', ?, 'standard.prepare_materials')", ['Delete task ' . $suffix, $eventId]);
    $taskId = (int) $conn->insert_id;
    $conn->execute_query("INSERT INTO follow_up_tasks (title, subject_type, engagement_id)
        VALUES (?, 'engagement', ?)", ['Keep task ' . $suffix, $eventId]);
    $keepTaskId = (int) $conn->insert_id;
    $taskPath = 'view_engagement.php?id=' . $eventId . '&return_to=' . rawurlencode('engagements.php?search=test&per_page=25');
    $taskReturn = $taskPath . '#follow-up-work';
    $deleteFields = [];
    foreach ($sessions as $role => [$sessionId]) {
        $page = recordHttp($taskPath, $sessionId);
        expectRecordHttp($page['status'] === 200, 'Engagement tasks render for ' . $role);
        $dom = new DOMDocument(); @$dom->loadHTML($page['body']); $xpath = new DOMXPath($dom);
        $forms = $xpath->query('//section[@id="follow-up-work"]//form[input[@name="action" and @value="delete"]]');
        expectRecordHttp($forms->length === ($role === 'admin' ? 2 : 0), 'Only admins see task delete controls on engagements');
        if ($role === 'admin') {
            $form = $xpath->query('//section[@id="follow-up-work"]//form[input[@name="action" and @value="delete"] and input[@name="task_id" and @value="' . $taskId . '"]]')->item(0);
            expectRecordHttp($form instanceof DOMElement && $form->getAttribute('method') === 'post'
                && $form->getAttribute('action') === 'tasks.php'
                && $form->getAttribute('data-confirm-title') === 'Delete Task?'
                && str_contains($form->getAttribute('data-confirm'), 'cannot be undone')
                && $xpath->query('.//button[@type="submit" and @aria-label="Delete Task"]', $form)->length === 1,
                'Task deletion uses a labelled POST control and permanent-deletion confirmation');
            foreach ($xpath->query('.//input', $form) as $input) {
                $deleteFields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            expectRecordHttp(($deleteFields['return_to'] ?? '') === $taskReturn
                && ($deleteFields['csrf_token'] ?? '') === $sessions['admin'][1],
                'Delete form preserves the engagement, Tasks anchor, list filters, and CSRF token');
        }
    }
    foreach (['editor', 'reviewer'] as $role) {
        $forbidden = recordHttp('tasks.php', $sessions[$role][0], array_replace($deleteFields, ['csrf_token' => $sessions[$role][1]]));
        expectRecordHttp($forbidden['status'] === 403, 'Non-admin task deletion is forbidden for ' . $role);
        expectRecordHttp(recordHttp('admin_unlock_status.php', $sessions[$role][0])['status'] === 403,
            'Unlock status requires administrator access');
        expectRecordHttp(recordHttp('admin_lock.php', $sessions[$role][0], ['csrf_token' => $sessions[$role][1]])['status'] === 403,
            'Non-admins cannot use the administrator lock endpoint');
    }
    $lockedStatus = recordHttp('admin_unlock_status.php', $sessions['admin'][0]);
    $lockedState = json_decode($lockedStatus['body'], true);
    expectRecordHttp($lockedStatus['status'] === 200 && $lockedState['unlocked'] === false
        && $lockedState['csrf_token'] === null && stripos($lockedStatus['headers'], 'Cache-Control: no-store') !== false,
        'Locked sessions report fresh locked status without exposing a token');
    expectRecordHttp(recordHttp('admin_unlock_status.php', $sessions['admin'][0], [])['status'] === 405,
        'Unlock status is read-only');
    $invalidDelete = recordHttp('tasks.php', $sessions['admin'][0], array_replace($deleteFields, ['csrf_token' => 'invalid']));
    expectRecordHttp($invalidDelete['status'] === 400, 'Task deletion requires a valid CSRF token');
    $lockedDelete = recordHttp('tasks.php', $sessions['admin'][0], $deleteFields);
    expectRecordHttp($lockedDelete['status'] === 302 && str_contains($lockedDelete['headers'], 'Location: admin_elevation.php?'),
        'Task deletion requires a recent admin unlock');
    expectRecordHttp((int) $conn->query('SELECT COUNT(*) AS total FROM follow_up_tasks WHERE engagement_id = ' . $eventId)->fetch_assoc()['total'] === 2,
        'Rejected delete requests preserve both engagement tasks');
    session_id($sessions['admin'][0]); session_start();
    $_SESSION['_admin_elevated_at'] = time();
    session_write_close(); session_id('');
    $unlockedState = json_decode(recordHttp('admin_unlock_status.php', $sessions['admin'][0])['body'], true);
    expectRecordHttp($unlockedState['unlocked'] === true && $unlockedState['csrf_token'] === $sessions['admin'][1]
        && $unlockedState['expires_at'] > $unlockedState['server_now'], 'Active unlock status includes its current token and deadline');
    $alreadyUnlocked = recordHttp('admin_elevation.php?return=' . rawurlencode($taskReturn), $sessions['admin'][0]);
    expectRecordHttp($alreadyUnlocked['status'] === 302 && str_contains($alreadyUnlocked['headers'], 'Location: ' . $taskReturn),
        'An already unlocked session returns without asking for another password');
    expectRecordHttp(recordHttp('admin_lock.php', $sessions['admin'][0])['status'] === 405,
        'Early locking cannot be triggered with GET');
    expectRecordHttp(recordHttp('admin_lock.php', $sessions['admin'][0], ['csrf_token' => 'invalid'])['status'] === 400,
        'Early locking requires a valid CSRF token');
    expectRecordHttp(json_decode(recordHttp('admin_unlock_status.php', $sessions['admin'][0])['body'], true)['unlocked'] === true,
        'Rejected lock requests do not clear the unlock');
    $sessions['other-admin-session'] = recordTestSession($conn->query('SELECT * FROM users WHERE id = ' . $users[2])->fetch_assoc());
    session_id($sessions['other-admin-session'][0]); session_start();
    $_SESSION['_admin_elevated_at'] = time();
    session_write_close(); session_id('');
    $lockResult = recordHttp('admin_lock.php', $sessions['admin'][0], ['csrf_token' => $sessions['admin'][1]], ['Accept: application/json']);
    expectRecordHttp($lockResult['status'] === 200 && json_decode($lockResult['body'], true)['locked'] === true,
        'The banner can immediately lock administrator actions without navigating');
    expectRecordHttp(json_decode(recordHttp('admin_unlock_status.php', $sessions['admin'][0])['body'], true)['unlocked'] === false
        && json_decode(recordHttp('admin_unlock_status.php', $sessions['other-admin-session'][0])['body'], true)['unlocked'] === true,
        'Early lock clears only the requesting session, including when both sessions belong to the same admin');
    $lockedPage = recordHttp($taskPath, $sessions['admin'][0]);
    expectRecordHttp($lockedPage['status'] === 200 && str_contains($lockedPage['body'], 'data-expires-at="0"'),
        'Early lock preserves login and keeps the banner hidden on subsequent pages');
    $deleteAfterLock = recordHttp('tasks.php', $sessions['admin'][0], $deleteFields);
    expectRecordHttp($deleteAfterLock['status'] === 302 && str_contains($deleteAfterLock['headers'], 'Location: admin_elevation.php?')
        && $conn->query('SELECT id FROM follow_up_tasks WHERE id = ' . $taskId)->num_rows === 1,
        'Early locking immediately blocks a stale tab from deleting a task');
    session_id($sessions['admin'][0]); session_start();
    $_SESSION['_admin_elevated_at'] = time() - 300;
    session_write_close(); session_id('');
    expectRecordHttp(json_decode(recordHttp('admin_unlock_status.php', $sessions['admin'][0])['body'], true)['unlocked'] === false,
        'Expired sessions cannot pass the confirmation preflight');
    session_id($sessions['admin'][0]); session_start();
    $_SESSION['_admin_elevated_at'] = time();
    session_write_close(); session_id('');
    $deleted = recordHttp('tasks.php', $sessions['admin'][0], $deleteFields);
    expectRecordHttp($deleted['status'] === 302 && str_contains($deleted['headers'], 'Location: ' . $taskReturn . "\r\n"),
        'Successful deletion returns directly to the engagement Tasks section and preserves list context');
    $remainingTasks = $conn->query('SELECT id FROM follow_up_tasks WHERE engagement_id = ' . $eventId)->fetch_all(MYSQLI_ASSOC);
    expectRecordHttp(array_map(static fn(array $task): int => (int) $task['id'], $remainingTasks) === [$keepTaskId],
        'Deleting a standard checklist task removes only the selected engagement task');
    $afterDelete = recordHttp($taskReturn, $sessions['admin'][0]);
    expectRecordHttp($afterDelete['status'] === 200 && str_contains($afterDelete['body'], 'Task permanently deleted.')
        && !str_contains($afterDelete['body'], 'Delete task ' . $suffix) && str_contains($afterDelete['body'], 'Keep task ' . $suffix),
        'The refreshed engagement shows deletion feedback and its remaining task');
    foreach (['organization' => $orgId, 'contact' => $contactId, 'engagement' => $eventId] as $type => $id) {
        $note = ucfirst($type) . ' note ' . $suffix;
        $path = 'view_' . $type . '.php?id=' . $id . '&return_to=' . rawurlencode($type === 'engagement' ? 'engagements.php?search=test&per_page=25' : ($type === 'contact' ? 'contacts.php?search=test' : 'organizations.php?search=test'));
        $result = recordHttp($path, $editorSession, ['csrf_token' => $csrf, 'action' => 'add_note', 'new_chron_entry' => $note, 'event_title' => 'Malicious unrelated change', 'contact_email' => 'changed@example.org', 'organization_name' => 'Unrelated change']);
        expectRecordHttp($result['status'] === 302 && str_contains($result['headers'], 'return_to=') && str_contains($result['headers'], '#chron-log'), 'Scoped note save returns to the record activity and preserves list context');
        $entries = fetchEntityChronLogEntries($conn, $type, $id);
        expectRecordHttp(count($entries) === 1 && $entries[0]['entry_text'] === $note, 'Only the selected entity receives its note');
        $get = recordHttp($path, $editorSession);
        expectRecordHttp($get['status'] === 200 && str_contains($get['body'], $note), 'Record workspace renders its saved note: ' . $type . ' status ' . $get['status']);
        expectRecordHttp(!str_contains($get['body'], 'Fatal error'), 'Record workspace must render without PHP errors');
        $reviewer = recordHttp($path, $sessions['reviewer'][0], ['csrf_token' => $sessions['reviewer'][1], 'action' => 'add_note', 'new_chron_entry' => 'Forbidden']);
        expectRecordHttp($reviewer['status'] === 403 && countEntityChronLogEntries($conn, $type, $id) === 1, 'Read-only roles cannot write a scoped note');
        $invalid = recordHttp($path, $editorSession, ['csrf_token' => 'invalid', 'action' => 'add_note', 'new_chron_entry' => 'Forbidden']);
        expectRecordHttp($invalid['status'] === 400 && countEntityChronLogEntries($conn, $type, $id) === 1, 'Scoped notes require valid CSRF');
        $empty = recordHttp($path, $editorSession, ['csrf_token' => $csrf, 'action' => 'add_note', 'new_chron_entry' => '   ']);
        expectRecordHttp($empty['status'] === 200 && countEntityChronLogEntries($conn, $type, $id) === 1, 'Empty notes redisplay validation without inserting');
    }
    expectRecordHttp($conn->query('SELECT organization_name FROM organizations WHERE id = ' . $orgId)->fetch_assoc()['organization_name'] === $orgName, 'Note save cannot mutate organization fields');
    expectRecordHttp($conn->query('SELECT contact_email FROM contacts WHERE id = ' . $contactId)->fetch_assoc()['contact_email'] === 'record-' . $suffix . '@example.org', 'Note save cannot mutate contact fields');
    expectRecordHttp($conn->query('SELECT event_title FROM engagements WHERE id = ' . $eventId)->fetch_assoc()['event_title'] === 'Note scope ' . $suffix, 'Note save cannot mutate engagement fields');
    // Verify the creation return contract consumed by the inquiry draft controls.
    $newOrg = recordHttp('add_organization.php', $editorSession, ['csrf_token' => $csrf, 'operation_token'=>bin2hex(random_bytes(16)), 'save_org' => '1', 'organization_name' => 'Form intake ' . $suffix, 'return_to' => 'edit_inquiry.php?id=999']);
    expectRecordHttp($newOrg['status'] === 302 && preg_match('/Location: edit_inquiry\.php\?id=999&created_organization_id=(\d+)/i', $newOrg['headers'], $createdMatch) === 1, 'Name-only organization form resumes the inquiry with its new ID');
    $organizations[] = (int) $createdMatch[1];
    $newContact = recordHttp('add_contact.php', $editorSession, ['csrf_token' => $csrf, 'operation_token'=>bin2hex(random_bytes(16)), 'save_contact' => '1', 'contact_first_name' => 'One', 'contact_last_name' => 'Email', 'contact_role' => 'admin', 'contact_email' => 'one-' . $suffix . '@example.org', 'organization_id' => $orgId, 'return_to' => 'add_inquiry.php']);
    expectRecordHttp($newContact['status'] === 302 && preg_match('/Location: add_inquiry\.php\?created_contact_id=(\d+)/i', $newContact['headers'], $contactMatch) === 1, 'A single email contact form resumes the inquiry with its new ID');
    $contacts[] = (int) $contactMatch[1];

    // Each filtered list has enough fixtures to traverse a real page boundary.
    $keyword = 'Recordnav' . $suffix;
    $sortOrganizationIds = [];
    for ($n = 1; $n <= 27; $n++) {
        $conn->query("INSERT INTO organizations (organization_name) VALUES ('{$keyword} Organization {$n}')");
        $organizations[] = (int) $conn->insert_id;
        $sortOrganizationIds[$n] = (int) $conn->insert_id;
        $conn->query("INSERT INTO contacts (organization_id, contact_first_name, contact_last_name, contact_role, contact_email) VALUES ({$orgId}, '{$keyword}', 'Contact {$n}', 'admin', 'nav-{$suffix}-{$n}@example.org')");
        $contacts[] = (int) $conn->insert_id;
        $conn->query("INSERT INTO engagements (organization_id, event_title, event_start_date, event_end_date, event_type, confirmation_status) VALUES ({$orgId}, '{$keyword} Event {$n}', '2026-09-10', '2026-09-12', 'conference', 'under_review')");
        $engagements[] = (int) $conn->insert_id;
    }
    foreach (['contacts.php', 'organizations.php', 'engagements.php'] as $list) {
        $first = recordHttp($list . '?q=' . $keyword . '&per_page=20', $editorSession);
        expectRecordHttp($first['status'] === 200, 'First page renders successfully: ' . $list);
        $dom = new DOMDocument(); @$dom->loadHTML($first['body']); $xpath = new DOMXPath($dom);
        $pagers = $xpath->query('//nav[contains(@class,"numbered-pagination")]');
        expectRecordHttp($pagers->length === 2 && $dom->saveHTML($pagers->item(0)) === $dom->saveHTML($pagers->item(1)),
            'Lists have identical pagination controls above and below the records: ' . $list);
        expectRecordHttp($xpath->query('//nav[contains(@class,"pagination")]//a[@rel="prev"]')->length === 0,
            'First page has no enabled Previous link: ' . $list);
        $next = $xpath->query('//nav[contains(@class,"pagination")]//a[@rel="next"]')->item(0);
        expectRecordHttp($next instanceof DOMElement, 'Filtered list should offer Next: ' . $list);
        $secondUrl = $next->getAttribute('href');
        expectRecordHttp(str_contains($secondUrl, 'q=' . $keyword)
            && str_contains($secondUrl, 'page=2'),
            'Next must preserve the filter and page position');
        $second = recordHttp($secondUrl, $editorSession);
        expectRecordHttp($second['status'] === 200, 'Later pages render successfully: ' . $list);
        $dom = new DOMDocument(); @$dom->loadHTML($second['body']); $xpath = new DOMXPath($dom);
        $previousLinks = $xpath->query('//nav[contains(@class,"pagination")]//a[@rel="prev" or normalize-space(.)="Previous"]');
        expectRecordHttp($previousLinks->length === 2, 'Both controls offer Previous on later pages: ' . $list);
        $previous = $previousLinks->item(0);
        expectRecordHttp($previous instanceof DOMElement && !str_contains($previous->getAttribute('href'), 'cursor='), 'Previous from page two reaches filtered page one');
        $recordLink = $xpath->query('//tbody//a[starts-with(@href,"view_")]')->item(0);
        expectRecordHttp($recordLink instanceof DOMElement, 'List rows open record details');
        parse_str((string) parse_url($recordLink->getAttribute('href'), PHP_URL_QUERY), $detailQuery);
        expectRecordHttp(($detailQuery['return_to'] ?? '') === $secondUrl, 'Opening a record retains the exact filtered second page');
        if ($list === 'contacts.php') {
            expectRecordHttp($xpath->query('//nav[@aria-label="Contact pages"]//*[@aria-current="page" and normalize-space(.)="2"]')->length === 2,
                'Contacts identify the current numbered page');
            expectRecordHttp($xpath->query('//nav[@aria-label="Contact pages"]//a[@rel="next"]')->length === 0
                && $xpath->query('//tbody//a[@class="record-link"]')->length === 7,
                'The final contacts page has seven remaining records and a disabled Next control');
            $last = recordHttp($list . '?q=' . $keyword . '&per_page=20&page=999999', $editorSession);
            expectRecordHttp($last['status'] === 200 && str_contains($last['body'], 'Showing 21–27 of 27 contacts'),
                'Out-of-range page numbers clamp to the last matching page');
            foreach (['page=0', 'page=-2', 'page[]=2', 'page=invalid'] as $invalidPage) {
                $invalid = recordHttp($list . '?q=' . $keyword . '&per_page=20&' . $invalidPage, $editorSession);
                expectRecordHttp($invalid['status'] === 200 && str_contains($invalid['body'], 'Showing 1–20 of 27 contacts'),
                    'Invalid page input falls back to the first page');
            }
            $empty = recordHttp($list . '?q=NoContact' . $suffix . '&page=5', $editorSession);
            expectRecordHttp($empty['status'] === 200 && !str_contains($empty['body'], 'numbered-pagination')
                && !str_contains($empty['body'], 'rel="next"') && !str_contains($empty['body'], 'rel="prev"'),
                'Empty searches have no enabled page navigation');
            $larger = recordHttp($list . '?q=' . $keyword . '&per_page=50&page=2', $editorSession);
            expectRecordHttp($larger['status'] === 200 && str_contains($larger['body'], 'Showing 1–27 of 27 contacts'),
                'Changing the page size keeps the request within the available pages');
        }
    }
    // Receipt sorts must use all four finalized categories across the whole result set.
    $addFinancialEvent = static function (int $organizationId, string $date, ?array $receipts, int $archived = 0) use ($conn, &$engagements): int {
        $conn->execute_query("INSERT INTO engagements (organization_id, event_title, event_start_date, event_end_date,
            event_type, confirmation_status, lifecycle_status, is_deleted)
            VALUES (?, 'Financial sort fixture', ?, ?, 'conference', 'confirmed', 'completed', ?)",
            [$organizationId, $date, $date, $archived]);
        $id = $engagements[] = (int) $conn->insert_id;
        if ($receipts !== null) {
            $conn->execute_query("INSERT INTO engagement_financial_reports
                (engagement_id, giving_income_received, lodging_received, travel_received, book_table_received, closed_at)
                VALUES (?, ?, ?, ?, ?, ?)", [$id, ...$receipts, $archived ? '2026-09-01 12:00:00' : '2026-08-21 12:00:00']);
        }
        return $id;
    };
    $givingKeyword = 'Givingsort' . $suffix;
    foreach ($sortOrganizationIds as $n => $id) {
        $conn->execute_query('UPDATE organizations SET organization_name = ? WHERE id = ?', [$givingKeyword . ' Organization ' . $n, $id]);
        if ($n === 27) continue; // No finalized report is distinct from confirmed zero.
        $receipts = ['0.00', '0.00', '0.00', '0.00'];
        $receipts[($n - 1) % 4] = (string) ($n === 26 ? 0 : min($n, 24) * 100);
        $addFinancialEvent($id, '2026-08-20', $receipts);
    }
    $addFinancialEvent($sortOrganizationIds[1], '2026-01-01', ['9000.00', '0.00', '0.00', null], 1);
    // Same event dates use the newer event ID, including cents in the ordering.
    $addFinancialEvent($sortOrganizationIds[3], '2026-08-20', ['1.01', '2.02', '3.03', '19.19']);
    $draftId = $addFinancialEvent($sortOrganizationIds[2], '2026-08-30', null);
    $conn->execute_query('INSERT INTO engagement_financial_drafts
        (engagement_id, giving_income_received, lodging_received, travel_received, book_table_received, updated_by)
        VALUES (?, ?, ?, ?, ?, ?)', [$draftId, '99999.99', '99999.99', '99999.99', '99999.99', $users[0]]);
    $givingCases = [
        ['last_giving', 'desc', [24, 25, ...range(23, 4), 2, 1, 3, 26, 27]],
        ['last_giving', 'asc', [26, 3, 1, 2, ...range(4, 23), 24, 25, 27]],
        ['lifetime_giving', 'desc', [1, 24, 25, ...range(23, 4), 3, 2, 26, 27]],
        ['lifetime_giving', 'asc', [26, 27, 2, 3, ...range(4, 23), 24, 25, 1]],
    ];
    foreach ($givingCases as [$column, $direction, $expectedPositions]) {
        $url = 'organizations.php?' . http_build_query(['q' => $givingKeyword, 'per_page' => 20, 'sort_by' => $column, $column . '_sort' => $direction]);
        $foundIds = [];
        for ($page = 1; $page <= 2; $page++) {
            $response = recordHttp($url . '&page=' . $page, $editorSession);
            expectRecordHttp($response['status'] === 200, 'Financial organization sort renders');
            $dom = new DOMDocument(); @$dom->loadHTML($response['body']); $xpath = new DOMXPath($dom);
            expectRecordHttp($xpath->evaluate('normalize-space(//thead/tr/th[4]/a/text())') === 'Last Receipts'
                && $xpath->evaluate('normalize-space(//thead/tr/th[5]/a/text())') === 'Lifetime Receipts',
                'Organization columns identify combined receipts');
            foreach ($xpath->query('//tbody//a[@class="record-link"]') as $link) {
                parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
                $foundIds[] = (int) $query['id'];
                $position = array_search((int) $query['id'], $sortOrganizationIds, true);
                expectRecordHttp($position !== false, 'Receipt rows belong to the test fixtures');
                $lastExpected = match ($position) {
                    3 => '25.25', 26 => '0.00', 27 => '—',
                    default => sprintf('%d.00', min($position, 24) * 100),
                };
                $lifetimeExpected = match ($position) {
                    1 => '9100.00', 3 => '325.25', 26, 27 => '0.00',
                    default => sprintf('%d.00', min($position, 24) * 100),
                };
                expectRecordHttp(str_replace(['$', ','], '', trim($xpath->evaluate('string(ancestor::tr[1]/td[4])', $link))) === $lastExpected
                    && str_replace(['$', ','], '', trim($xpath->evaluate('string(ancestor::tr[1]/td[5])', $link))) === $lifetimeExpected,
                    'Displayed receipts combine all categories with exact cents, latest-event ordering, legacy book-table values, and empty/zero distinctions');
                parse_str((string) parse_url($query['return_to'], PHP_URL_QUERY), $returnQuery);
                expectRecordHttp($returnQuery['sort_by'] === $column && $returnQuery[$column . '_sort'] === $direction,
                    'Opening a record preserves the giving sort');
            }
            foreach ($xpath->query('//nav[contains(@class,"numbered-pagination")]//a') as $link) {
                parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
                expectRecordHttp($query['sort_by'] === $column && $query[$column . '_sort'] === $direction && $query['q'] === $givingKeyword,
                    'Both pagination controls preserve the giving sort and search');
            }
            expectRecordHttp($xpath->query('//form[@role="search"]//input[@name="sort_by" and @value="' . $column . '"]')->length === 1,
                'Search retains the financial sort');
            $activeSort = $xpath->query('//th[@aria-sort="' . ($direction === 'asc' ? 'ascending' : 'descending') . '"]/a[@class="table-sort-link"]')->item(0);
            expectRecordHttp($activeSort instanceof DOMElement, 'The active giving sort is identified');
            parse_str((string) parse_url($activeSort->getAttribute('href'), PHP_URL_QUERY), $toggleQuery);
            expectRecordHttp($toggleQuery[$column . '_sort'] === ($direction === 'asc' ? 'desc' : 'asc') && !isset($toggleQuery['page']),
                'Toggling a giving sort reverses direction and returns to page one');
        }
        expectRecordHttp($foundIds === array_map(static fn(int $n): int => $sortOrganizationIds[$n], $expectedPositions),
            'Financial sort order is numeric, stable across pages, excludes drafts, and includes archived event history: ' . $column . ' ' . $direction
            . '; found fixture positions ' . json_encode(array_map(static fn(int $id) => array_search($id, $sortOrganizationIds, true), $foundIds)));
    }
    $organizationPageTwo = recordHttp('view_organization.php?id=' . $orgId . '&events_page=2', $editorSession);
    expectRecordHttp($organizationPageTwo['status'] === 200 && substr_count($organizationPageTwo['body'], 'aria-label="Organization engagement pages"') === 2 && str_contains($organizationPageTwo['body'], 'Showing 21–28 of 28 engagements'), 'Organization history includes a reachable second page of related engagements');

    $conn->query('UPDATE organizations SET is_deleted = 1 WHERE id = ' . $orgId);
    $archived = recordHttp('view_contact.php?id=' . $contactId, $editorSession, ['csrf_token' => $csrf, 'action' => 'add_note', 'new_chron_entry' => 'Forbidden archived organization']);
    expectRecordHttp($archived['status'] === 200 && countEntityChronLogEntries($conn, 'contact', $contactId) === 1, 'Contacts on an archived organization remain read-only');
    $conn->query('UPDATE organizations SET is_deleted = 0 WHERE id = ' . $orgId);
    foreach (['contact' => $contactId, 'organization' => $orgId, 'engagement' => $eventId] as $type => $id) {
        $table = $type === 'organization' ? 'organizations' : ($type === 'contact' ? 'contacts' : 'engagements');
        $conn->query("UPDATE {$table} SET is_deleted = 1 WHERE id = {$id}");
        $archived = recordHttp('view_' . $type . '.php?id=' . $id, $editorSession, ['csrf_token' => $csrf, 'action' => 'add_note', 'new_chron_entry' => 'Forbidden archived record']);
        expectRecordHttp($archived['status'] === 200 && countEntityChronLogEntries($conn, $type, $id) === 1, 'Archived records remain read-only');
    }
    echo "Record workspace HTTP integration tests passed.\n";
} finally {
    foreach (['engagements' => $engagements, 'contacts' => $contacts, 'organizations' => $organizations, 'users' => $users] as $table => $ids) {
        foreach ($ids as $id) {
            // Web fixtures obey financial retention; the disposable database
            // owns final removal of their closed reports and parent records.
            if ($table === 'engagements' && $conn->execute_query('SELECT 1 FROM engagement_financial_reports WHERE engagement_id=?',[$id])->fetch_row()) continue;
            if ($table === 'organizations' && $conn->execute_query('SELECT 1 FROM engagements WHERE organization_id=? LIMIT 1',[$id])->fetch_row()) continue;
            $conn->query("DELETE FROM {$table} WHERE id = " . (int) $id);
        }
    }
    foreach ($sessions as [$id]) {
        $sessionPath = rtrim((string) ini_get('session.save_path'), '/') . '/sess_' . $id;
        if (is_file($sessionPath)) unlink($sessionPath);
    }
}
