<?php
// Runs in the disposable HTTP suite with its authenticated clients.
(static function () use ($conn, $clients, $clientUserIds): void {
    $prefix = 'CountFixture' . bin2hex(random_bytes(4));
    $admin = $clients['admin'];
    $editor = $clients['editor'];
    $readCounts = static function (callable $client, string $path, string $label): array {
        $response = $client($path);
        audienceHttpExpect($response['status'] === 200 && !preg_match('/(?:Warning|Fatal error|Notice):/', $response['body']), 'Count tabs render cleanly: ' . $path);
        $document = new DOMDocument();
        @$document->loadHTML($response['body']);
        $xpath = new DOMXPath($document);
        $tabs = $xpath->query('//nav[@aria-label="' . $label . '"]/a[span[@class="list-count-badge"]]');
        audienceHttpExpect($tabs->length >= 2, 'Both status tabs have badges: ' . $label);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        if (in_array($query['view'] ?? '', ['tags','groups','segments','surveys','preferences'], true)) {
            $titleNav = $xpath->query('//div[contains(@class,"audience-page-heading")]//nav[@aria-label="' . $label . '"]');
            audienceHttpExpect($tabs->length === 2 && $titleNav->length === 1, 'One status switch in the title bar: ' . $label);
            audienceHttpExpect($xpath->query('a[@aria-current="page"]', $titleNav->item(0))->length === 1, 'One selected list: ' . $label);
        }
        $counts = [];
        foreach ($tabs as $tab) {
            $badge = $xpath->query('span[@class="list-count-badge"]', $tab)->item(0);
            audienceHttpExpect((bool) preg_match('/^\d[\d,]*$/D', $badge->textContent), 'A status count is a number, including zero.');
            $counts[] = (int) str_replace(',', '', $badge->textContent);
        }
        return $counts;
    };
    // Cover every list family, including both Campaign Manager layouts and all form kinds.
    foreach ([
        ['contacts.php', 'Contact Status'], ['organizations.php', 'Organization Status'],
        ['engagements.php', 'Engagement Status'], ['tasks.php', 'Task Context'],
        ['inquiries.php', 'Inquiry Context'], ['standard_tasks.php', 'Standard Event Task Status'],
        ['email_templates.php', 'Email Template Status'], ['reimbursements.php', 'Expense Status'],
        ['reimbursement_requests.php', 'Request Status'], ['reimbursement_cost_centers.php', 'Account Status'],
        ['audience.php?view=contacts', 'Connection Status'], ['audience.php?view=tags', 'Tags Status'],
        ['audience.php?view=groups', 'Groups Status'], ['audience.php?view=segments', 'Segment Status'],
        ['audience.php?view=campaigns', 'Campaign Lists'],
        ['audience.php?view=campaign-manager&planner_layout=list', 'Campaign Plan Status'],
        ['audience.php?view=campaign-manager&planner_layout=agenda', 'Touchpoint Status'],
        ['audience.php?view=automations', 'Flow Lists'], ['audience.php?view=automations&tab=classic', 'Flow Lists'],
        ['audience.php?view=forms', 'Form Views'], ['audience.php?view=surveys', 'Form Views'],
        ['audience.php?view=landing-pages', 'Form Views'], ['audience.php?view=preferences', 'Preference Center Views'],
        ['audience.php?view=templates', 'Template Views'],
        ['audience.php?view=inbox&panel=templates', 'Message Template Status'],
        ['audience.php?view=analytics&section=reports', 'Custom Report Lists'],
    ] as [$path, $label]) $readCounts($admin, $path, $label);

    $store = new AudienceStore($conn, 1, $clientUserIds['editor'], 'Count qualification');
    $people = [];
    $campaigns = [];
    $organizations = [];
    for ($i = 0; $i < 30; $i++) {
        $archived = $i >= 28;
        $name = $prefix . ' ' . $i;
        $people[] = $store->savePerson(['email'=>strtolower($prefix).$i.'@example.test', 'first_name'=>$name, 'email_status'=>'non-subscribed']);
        $campaigns[] = $store->createCampaign(['name'=>$name, 'campaign_type'=>'plain-text']);
        $conn->execute_query('UPDATE marketing_contacts SET is_archived=? WHERE id=?', [(int)$archived, end($people)]);
        if ($archived) $conn->execute_query('UPDATE marketing_campaigns SET deleted_at=UTC_TIMESTAMP() WHERE id=?', [end($campaigns)]);
        $conn->execute_query('INSERT INTO organizations(organization_name,is_deleted) VALUES (?,?)', [$name, (int)$archived]);
        $organizations[] = (int)$conn->insert_id;
    }
    // A permanently deleted campaign and a connection in another audience must not inflate the badges.
    $deletedCampaign = $store->createCampaign(['name'=>$prefix.' deleted', 'campaign_type'=>'plain-text']);
    $conn->execute_query("UPDATE marketing_campaigns SET deleted_at=UTC_TIMESTAMP(),draft_json=JSON_SET(draft_json,'$._permanently_deleted',true) WHERE id=?", [$deletedCampaign]);
    $conn->execute_query("INSERT INTO marketing_audiences(name,settings_json) VALUES (?,'{}')", [$prefix]);
    $foreign = new AudienceStore($conn, (int)$conn->insert_id, $clientUserIds['editor'], 'Count qualification');
    $foreign->savePerson(['email'=>strtolower($prefix).'foreign@example.test', 'first_name'=>$prefix, 'email_status'=>'non-subscribed']);
    foreach ([
        ['organizations.php?q='.$prefix.'&per_page=20&page=2', 'Organization Status'],
        ['organizations.php?q='.$prefix.'&status=archived', 'Organization Status'],
        ['audience.php?view=contacts&q='.$prefix.'&per_page=25&page_size_change=per_page&page=2', 'Connection Status'],
        ['audience.php?view=contacts&q='.$prefix.'&archived=1', 'Connection Status'],
        ['audience.php?view=contacts&q='.$prefix.'&archived=all&per_page=25&page_size_change=per_page&page=2', 'Connection Status'],
        ['audience.php?view=campaigns&search='.$prefix.'&per_page=25&page_size_change=per_page&page=2', 'Campaign Lists'],
        ['audience.php?view=campaigns&search='.$prefix.'&trash=1', 'Campaign Lists'],
    ] as [$path, $label]) audienceHttpExpect($readCounts($editor, $path, $label) === [28, 2], 'Filtered full totals survive pagination and visibility changes: ' . $label);
    audienceHttpExpect($readCounts($editor, 'audience.php?view=contacts&q='.$prefix.'absent', 'Connection Status') === [0, 0], 'Empty searches show zero in both tabs.');
    $allConnections = $editor('audience.php?view=contacts&q='.$prefix.'&archived=all&per_page=25&page_size_change=per_page&page=2');
    $document = new DOMDocument(); @$document->loadHTML($allConnections['body']);
    audienceHttpExpect((new DOMXPath($document))->query('//*[@data-person-select]')->length === 5, 'Combined active and archived pagination includes all 30 matching connections.');

    // Archive and restore through the real HTTP action; both badges must update on reload.
    $requestPath = 'reimbursement_requests.php?start_date=2040-01-01&end_date=2040-01-31';
    $requests = [];
    $conn->execute_query('INSERT INTO reimbursement_cost_centers(coa_number,description) VALUES (?,?)', [substr($prefix,0,20),$prefix]);
    $center = (int)$conn->insert_id;
    foreach (['editor','reviewer'] as $role) foreach ([0,1] as $archived) {
        $conn->execute_query("INSERT INTO reimbursement_requests(request_hash,user_id,start_date,end_date,is_archived) VALUES (?,?,'2040-01-01','2040-01-31',?)", [bin2hex(random_bytes(8)),$clientUserIds[$role],$archived]);
        $requests[$role][$archived] = (int)$conn->insert_id;
        $conn->execute_query("INSERT INTO reimbursement_expenses(user_id,expense_date,merchant,amount_cents,cost_center_id,is_archived) VALUES (?,'2040-01-15',?,100,?,?)", [$clientUserIds[$role],$prefix,$center,$archived]);
    }
    $expensePath = 'reimbursements.php?start_date=2040-01-01&end_date=2040-01-31&q='.$prefix;
    audienceHttpExpect($readCounts($editor, $requestPath, 'Request Status') === [1,1], 'Request counts exclude another user’s records.');
    audienceHttpExpect($readCounts($admin, $requestPath, 'Request Status') === [2,2], 'Administrators see both owners in request counts.');
    audienceHttpExpect($readCounts($editor, $expensePath.'&owner_id=0', 'Expense Status') === [1,1], 'Expense counts retain authorization even when all owners is requested.');
    audienceHttpExpect($readCounts($admin, $expensePath.'&owner_id=0', 'Expense Status') === [2,2], 'Authorized expense counts include all selected owners.');
    foreach (['archive'=>[0,2], 'restore'=>[1,1]] as $action=>$expected) {
        $response = $editor($requestPath);
        audienceHttpExpect($editor($requestPath, ['csrf_token'=>audienceHttpCsrf($response),'action'=>$action,'id'=>$requests['editor'][0]])['status'] === 302, 'Request '.$action.' succeeds.');
        audienceHttpExpect($readCounts($editor, $requestPath, 'Request Status') === $expected, 'Both badges reflect '.$action.'.');
    }

    // Inquiry tabs use a lifecycle predicate with parameters before the shared owner/search parameters.
    foreach (['new','booked','declined','archived'] as $stage) {
        $conn->execute_query('INSERT INTO booking_inquiries(title,stage,owner_user_id,converted_at,decline_reason,archived_at) VALUES (?,?,?,?,?,?)', [$prefix, $stage==='archived'?'declined':$stage, $clientUserIds['editor'], $stage==='booked'?gmdate('Y-m-d H:i:s'):null, in_array($stage,['declined','archived'],true)?'Host declined':null, $stage==='archived'?gmdate('Y-m-d H:i:s'):null]);
    }
    foreach (['active'=>[2,1], 'booked'=>[1,1], 'declined'=>[1,1], 'all'=>[3,1], 'archived'=>[2,1]] as $view=>$expected) {
        audienceHttpExpect($readCounts($editor, 'inquiries.php?view='.$view.'&owner=me&q='.$prefix, 'Inquiry Context') === $expected, 'Inquiry counts follow the destination lifecycle and shared search/owner filters: '.$view);
    }

    // Private archived reports remain private, and search/favorites scope both tabs.
    $settings = audienceJson($conn->query('SELECT settings_json FROM marketing_audiences WHERE id=1')->fetch_row()[0]);
    foreach ([['editor',false,false],['editor',true,false],['reviewer',false,false],['reviewer',true,false],['reviewer',false,true]] as [$role,$deleted,$shared]) {
        $settings['analytics_reports'][] = ['key'=>bin2hex(random_bytes(16)), 'name'=>$prefix, 'owner'=>$clientUserIds[$role], 'deleted'=>$deleted, 'shared'=>$shared, 'favorites'=>$role==='editor'?[(string)$clientUserIds['editor']]:[], 'definition'=>['dataset'=>'email'], 'version'=>1, 'updated_at'=>gmdate('Y-m-d H:i:s')];
    }
    $conn->execute_query('UPDATE marketing_audiences SET settings_json=? WHERE id=1', [json_encode($settings,JSON_THROW_ON_ERROR)]);
    $reportPath = 'audience.php?view=analytics&section=reports&report_search='.$prefix;
    audienceHttpExpect($readCounts($editor, $reportPath, 'Custom Report Lists') === [2,1], 'Report counts include owned/shared active reports and only owned archives.');
    audienceHttpExpect($readCounts($editor, $reportPath.'&removed=1', 'Custom Report Lists') === [2,1], 'Viewing archived reports preserves both permission-filtered counts.');
    audienceHttpExpect($readCounts($editor, $reportPath.'&favorites=1', 'Custom Report Lists') === [1,1], 'Favorites filter applies to both report badges.');
    audienceHttpExpect($readCounts($admin, $reportPath, 'Custom Report Lists') === [3,2], 'Administrator report counts include all authorized reports.');
})();
