<?php
declare(strict_types=1);

// Run through the authenticated editor/reviewer clients in the Audience HTTP suite.
$givingStore = new AudienceStore($conn, 1, $clientUserIds['editor'], 'Giving HTTP fixture');
$conn->execute_query('UPDATE users SET display_timezone=? WHERE id=?', ['America/Chicago', $clientUserIds['editor']]);
$givingPerson = $givingStore->savePerson(['email'=>'giving-http-'.$suffix.'@example.invalid', 'email_status'=>'non-subscribed']);
$givingPath = 'audience.php?view=contact&id='.$givingPerson.'&tab=giving';
$givingPage = $editor($givingPath);
$givingToken = audienceHttpCsrf($givingPage);
audienceHttpExpect($givingPage['status'] === 200 && str_contains($givingPage['body'], 'All-Time Giving') && str_contains($givingPage['body'], 'No donations recorded') && !str_contains($givingPage['body'], 'name="giving_size"'), 'Empty giving profile renders without pagination');
audienceHttpExpect((bool)preg_match('/>Notes <span class="list-count-badge">0<\/span>.*>Correspondence <span class="list-count-badge">0<\/span>.*>Giving <span class="list-count-badge">0<\/span>.*>Settings</s', $givingPage['body']),
    'Empty profiles show zero counts on Notes, Correspondence and Giving in order');
$givingPost = ['csrf_token'=>$givingToken, 'action'=>'save_donation', 'id'=>$givingPerson, 'donation_date'=>'2026-12-03 10:15:30 -0600', 'donation_timezone'=>'America/Chicago', 'donation_amount'=>'$125.10'];
audienceHttpExpect($editor($givingPath, $givingPost)['status'] === 302, 'Editor can add a completed donation');
$givingGift = $givingStore->one('SELECT * FROM marketing_donations WHERE contact_id=?', [$givingPerson]);
audienceHttpExpect($givingGift['donated_at'] === '2026-12-03 16:15:30.000000' && $givingGift['amount'] === '125.10', 'Manual entry preserves the exact instant and amount');
$givingLocalPage = $editor($givingPath);
audienceHttpExpect(str_contains($givingLocalPage['body'], 'Dec 3, 2026, 10:15:30 AM CST') && str_contains($givingLocalPage['body'], '2026-12-03 10:15:30.000000-06:00'), 'Giving display and edit values use the profile timezone while storage remains UTC');
$conn->execute_query('UPDATE users SET display_timezone=? WHERE id=?', ['Asia/Kolkata', $clientUserIds['editor']]);
audienceHttpExpect(str_contains($editor($givingPath)['body'], 'Dec 3, 2026, 9:45:30 PM IST'), 'Changing the profile timezone converts the same stored donation for display');
$conn->execute_query('UPDATE users SET display_timezone=? WHERE id=?', ['America/Chicago', $clientUserIds['editor']]);
$duplicateGift = $editor($givingPath, $givingPost);
audienceHttpExpect(str_contains($duplicateGift['body'], 'already exists') && str_contains($duplicateGift['body'], 'data-reopen-dialog'), 'Duplicate submission reopens the editor with a validation error');
$givingPost['donation_id'] = $givingGift['id'];
$givingPost['version'] = 1;
$givingPost['donation_amount'] = '200.25';
audienceHttpExpect($editor($givingPath, $givingPost)['status'] === 302, 'Editor can edit a donation');
audienceHttpExpect(str_contains($editor($givingPath, $givingPost)['body'], 'Reload before editing'), 'Stale donation changes are rejected');
$givingRead = $reviewer($givingPath);
audienceHttpExpect(str_contains($givingRead['body'], '>Giving <span class="list-count-badge">1</span>'), 'Giving counts the edited gift once for a reviewer');
audienceHttpExpect($givingRead['status'] === 200 && str_contains($givingRead['body'], '$200.25') && !str_contains($givingRead['body'], 'data-donation-edit'), 'Reviewer can read giving without editing controls');
$givingReviewerToken = audienceHttpCsrf($givingRead);
audienceHttpExpect($reviewer($givingPath, array_replace($givingPost, ['csrf_token'=>$givingReviewerToken]))['status'] === 403, 'Reviewer cannot change giving through direct requests');
$givingExport = $editor('audience.php?export=person&id='.$givingPerson);
$givingData = json_decode($givingExport['body'], true, flags: JSON_THROW_ON_ERROR);
audienceHttpExpect($givingData['donations'][0]['amount'] === '200.25' && $givingData['donation_currency'] === 'USD', 'Connection export includes its giving history');
for ($givingIndex = 1; $givingIndex <= 11; $givingIndex++) {
    $givingStore->saveDonation($givingPerson, ['donated_at'=>'2026-11-'.str_pad((string)$givingIndex, 2, '0', STR_PAD_LEFT).' 12:00:00', 'amount'=>'1.00']);
}
$givingShort = $editor($givingPath.'&giving_size=10&giving_page=999');
audienceHttpExpect($givingShort['status'] === 200 && substr_count($givingShort['body'], 'data-donation-edit=') === 13 && !str_contains($givingShort['body'], 'name="giving_size"'), 'All 12 donations remain editable without pagination even with a smaller saved size');
audienceHttpExpect(!str_contains($givingShort['body'], 'data-donation-delete') && !str_contains($givingShort['body'], 'id="donation-delete"'), 'Editors see donation editing without deletion controls');
$givingRunningValues = static function(array $response): array {
    $document = new DOMDocument();@$document->loadHTML($response['body']);
    return array_map(static fn($node)=>trim($node->textContent), iterator_to_array((new DOMXPath($document))->query('//td[@data-giving-running-total]')));
};
audienceHttpExpect($givingRunningValues($editor($givingPath.'&giving_size=10&giving_direction=invalid'))[0] === '$211.25', 'Invalid giving sort direction safely defaults to newest-first');
$givingDelete = ['csrf_token'=>$givingToken, 'action'=>'delete_donation', 'id'=>$givingPerson, 'donation_id'=>$givingGift['id'], 'version'=>2];
audienceHttpExpect($editor($givingPath, $givingDelete)['status'] === 403, 'Editors cannot bypass administrator-only donation deletion');
audienceHttpExpect($reviewer($givingPath, array_replace($givingDelete, ['csrf_token'=>$givingReviewerToken]))['status'] === 403, 'Reviewers cannot delete donations through direct requests');
$givingAdminPage = $admin($givingPath);
$givingAdminDelete = array_replace($givingDelete, ['csrf_token'=>audienceHttpCsrf($givingAdminPage)]);
$givingDocument = new DOMDocument();@$givingDocument->loadHTML($givingAdminPage['body']);$givingXpath = new DOMXPath($givingDocument);
audienceHttpExpect($givingXpath->query('//button[@data-donation-edit and contains(@class,"action-icon-button") and @aria-label="Edit Donation" and @data-tooltip="Edit"]/*[name()="svg"]')->length === 12, 'Giving edit actions use the shared accessible icon');
audienceHttpExpect($givingXpath->query('//button[@data-donation-delete and contains(@class,"action-icon-button") and @data-admin-unlock-required and @aria-label="Delete Donation"]/*[name()="svg"]')->length === 12, 'Giving delete actions use the shared icon and Admin Unlock');
audienceHttpExpect($givingXpath->query('//form[@data-donation-delete-form and @data-admin-unlock-required]//button[@type="submit" and @data-admin-unlock-required]')->length === 1, 'Deletion confirmation rechecks Admin Unlock on submission');
audienceHttpExpect($givingXpath->query('//div[contains(@class,"person-giving-history")]/nav[contains(@class,"mm-pagination")]')->length === 0, 'Short Giving History has no pagination bar');
$givingAdminSessionName = $givingAdminSessionId = '';
foreach (file($cookies[0], FILE_IGNORE_NEW_LINES) as $line) {
    $parts = explode("\t", $line);
    if (count($parts) === 7 && ($parts[5] === session_name() || str_starts_with($parts[5], 'MOED_'))) { $givingAdminSessionName = $parts[5]; $givingAdminSessionId = $parts[6]; }
}
audienceHttpExpect($givingAdminSessionId !== '', 'Giving administrator fixture has a session cookie');
$setGivingElevation = static function(?int $at) use ($givingAdminSessionName, $givingAdminSessionId): void {
    session_name($givingAdminSessionName);session_id($givingAdminSessionId);startSecureSession();
    unset($_SESSION['_admin_elevated_at'], $_SESSION['_admin_elevation_expires_at']);
    if ($at !== null) $_SESSION['_admin_elevated_at'] = $at;
    session_write_close();
};
try {
    foreach ([null, time()-3600] as $givingElevation) {
        $setGivingElevation($givingElevation);
        $givingBlocked = $admin($givingPath, $givingAdminDelete);
        audienceHttpExpect($givingBlocked['status'] === 302 && str_contains($givingBlocked['headers'], 'admin_elevation.php') && $givingStore->givingSummary($givingPerson)['amount'] === '211.25', 'Locked or expired Admin Unlock prevents donation deletion');
        preg_match('/^Location: (.+)$/mi', $givingBlocked['headers'], $givingLocation);
        parse_str(parse_url(trim($givingLocation[1]), PHP_URL_QUERY), $givingReturn);
        audienceHttpExpect(str_contains($givingReturn['return'] ?? '', 'id='.$givingPerson) && str_contains($givingReturn['return'] ?? '', 'tab=giving'), 'Admin Unlock returns to the same giving profile');
    }
    $setGivingElevation(time());
    audienceHttpExpect($admin($givingPath, array_replace($givingAdminDelete, ['csrf_token'=>'invalid']))['status'] === 400, 'Unlocked donation deletion still requires CSRF protection');
    $givingDeleted = $admin($givingPath, $givingAdminDelete);
    audienceHttpExpect($givingDeleted['status'] === 302 && !str_contains($givingDeleted['headers'], 'admin_elevation.php'), 'An unlocked administrator can delete through the donation confirmation dialog');
} finally { $setGivingElevation(null); }
audienceHttpExpect($givingStore->givingSummary($givingPerson)['amount'] === '11.00', 'Donation deletion updates the total');
$givingMap = $givingStore->createImport(['headers'=>['Email','Date','Amount','Status'], 'rows'=>[['mapping@example.invalid','2026-12-03','25','paid']]], 'Giving mapping fixture');
$givingMappingPage = $editor('audience.php?view=import&id='.$givingMap.'&step=match');
audienceHttpExpect($givingMappingPage['status'] === 200 && str_contains($givingMappingPage['body'], 'Donation Date / Timestamp') && str_contains($givingMappingPage['body'], 'Donation Amount (USD)') && str_contains($givingMappingPage['body'], 'Donation Status'), 'Import wizard exposes optional giving mappings');
$givingWindow = ['period'=>'between','start_date'=>'2026-11-01','end_date'=>'2026-11-11','timezone'=>'America/Chicago'];
$givingRules = ['match'=>'all','rules'=>[
    ['field'=>'email','operator'=>'is','value'=>$givingStore->person($givingPerson)['email']],
    ['field'=>'giving:date','operator'=>'between','value'=>'2026-11-01','end_date'=>'2026-11-11','timezone'=>'America/Chicago'],
    ['field'=>'giving:total','operator'=>'gte','value'=>'11'],
    ['field'=>'giving:period_total','operator'=>'is','value'=>'11'] + $givingWindow,
    ['field'=>'giving:count','operator'=>'is','value'=>'11'],
    ['field'=>'giving:first','operator'=>'is','value'=>'2026-11-01','timezone'=>'America/Chicago'],
    ['field'=>'giving:last','operator'=>'is','value'=>'2026-11-11','timezone'=>'America/Chicago'],
    ['field'=>'giving:largest','operator'=>'is','value'=>'1'],
    ['field'=>'giving:change','operator'=>'increased'] + $givingWindow,
    ['field'=>'giving:history','operator'=>'ever'],
]];
$givingSegmentPost = ['csrf_token'=>$givingToken,'action'=>'preview_segment','rules'=>json_encode($givingRules)];
$givingPreview = $editor('audience.php', $givingSegmentPost);
audienceHttpExpect($givingPreview['status'] === 200 && json_decode($givingPreview['body'], true)['count'] === 1, 'Preview combines all giving criteria with existing connection filters');
$givingSegmentName = 'Giving history '.$suffix;
audienceHttpExpect($editor('audience.php', array_replace($givingSegmentPost, ['action'=>'save_segment','name'=>$givingSegmentName]))['status'] === 302, 'Giving segment can be saved through the editor');
$givingSegment = $givingStore->one('SELECT id,filters_json FROM marketing_segments WHERE name=?', [$givingSegmentName]);
audienceHttpExpect(audienceJson($givingSegment['filters_json']) == $givingRules, 'Saved giving conditions preserve dates, amounts and timezone');
$givingSegmentsPage = $editor('audience.php?view=segments');
preg_match('/<script type="application\/json" id="audience-config">(.*?)<\/script>/s', $givingSegmentsPage['body'], $givingConfigMatch);
$givingConfig = json_decode($givingConfigMatch[1], true, flags: JSON_THROW_ON_ERROR);
audienceHttpExpect($givingConfig['catalog']['giving:date']['default_timezone'] === 'America/Chicago' && isset($givingConfig['operators']['giving_change']['increased']), 'Segment builder uses the profile timezone and exposes giving operators');
$manualDonors = ['match'=>'all','rules'=>[['field'=>'giving:manual_recurring','operator'=>'as_of','value'=>'2026-12-15','timezone'=>'America/Chicago']]];
$manualList = $editor('audience.php?view=contacts&archived=all&rules='.rawurlencode(json_encode($manualDonors)));
audienceHttpExpect($manualList['status']===200 && str_contains($manualList['body'],'Manually recurring donors · Monthly · Dec 2025 – Nov 2026')
    && isset($givingConfig['operators']['giving_manual_recurring']['as_of']), 'Connections shows the manual donation window and the filter is editable');
$manualDonors['rules'][0]['operator']='annually';
$annualList=$editor('audience.php?view=contacts&archived=all&rules='.rawurlencode(json_encode($manualDonors)));
audienceHttpExpect($annualList['status']===200 && str_contains($annualList['body'],'Manually recurring donors · Annually · Dec 2024 – Nov 2026')
    && count($givingConfig['operators']['giving_manual_recurring'])===3,'Manual giving frequency is editable and the annual test uses two years');
$givingFilteredPage = $editor('audience.php?segment='.$givingSegment['id']);
audienceHttpExpect($givingFilteredPage['status'] === 200 && str_contains($givingFilteredPage['body'], $givingStore->person($givingPerson)['email']), 'Saved giving segment lists its matching connection');
$givingInvalidRules = $givingRules;
$givingInvalidRules['rules'][1]['end_date'] = '2026-10-01';
audienceHttpExpect($editor('audience.php', array_replace($givingSegmentPost, ['rules'=>json_encode($givingInvalidRules)]))['status'] === 422, 'Reversed giving date windows return a useful validation response');
for ($givingIndex = 12; $givingIndex <= 25; $givingIndex++) {
    $givingStore->saveDonation($givingPerson, ['donated_at'=>"2026-11-$givingIndex 12:00:00", 'amount'=>'1.00']);
}
$givingAtLimit = $editor($givingPath.'&giving_size=10&giving_page=2');
audienceHttpExpect(count($givingRunningValues($givingAtLimit)) === 25 && !str_contains($givingAtLimit['body'], 'name="giving_size"'), 'Exactly 25 donations fit without a pager');
$givingStore->saveDonation($givingPerson, ['donated_at'=>'2026-11-26 12:00:00', 'amount'=>'1.00']);
$givingLast = $editor($givingPath.'&giving_page=999');
audienceHttpExpect(str_contains($givingLast['body'], '>Giving <span class="list-count-badge">26</span>'), 'Giving badge counts all donations across pages');
// Follow a card to a gift outside the first page, using the viewer's saved size.
$oldestGiftId=(int)$givingStore->one('SELECT id FROM marketing_donations WHERE contact_id=? ORDER BY donated_at,id LIMIT 1',[$givingPerson])['id'];
$givingTarget=$editor($givingPath.'&donation='.$oldestGiftId);
audienceHttpExpect($givingRunningValues($givingTarget)===$givingRunningValues($givingLast)
    && substr_count($givingTarget['body'],'class="activity-donation-match"')===1
    && preg_match('/class="activity-donation-match">\s*<td>Nov 1, 2026,/', $givingTarget['body']),
    'Activity opens the exact donation on the correct Giving page');
audienceHttpExpect(!str_contains($givingLast['body'],'activity-donation-match')
    && !str_contains($editor($givingPath.'&donation='.$givingGift['id'])['body'],'activity-donation-match'),
    'Normal Giving visits and removed gifts do not select unrelated rows');
$activityPath='audience.php?view=contact&id='.$givingPerson.'&activity_days=0&activity_size=10&activity_page=2';
$activityQuery=['activity_type'=>['donation_added','donation_updated']];
$activityBody=html_entity_decode($editor($activityPath.'&'.http_build_query($activityQuery))['body'],ENT_QUOTES,'UTF-8');
$activityDocument=new DOMDocument();@$activityDocument->loadHTML($activityBody);
$activityXpath=new DOMXPath($activityDocument);
audienceHttpExpect($activityXpath->query('//input[@name="activity_type[]" and @checked]')->length===2
    && $activityXpath->query('//div[@class="audience-timeline"]/article')->length>=26
    && $activityXpath->query('//nav[@aria-label="Connection Activity Pages"]')->length===0
    && preg_match('/&tab=giving&donation=\d+"/', $activityBody) && !str_contains($activityBody,'#activity-donation'),
    'Old paged links show the full filtered timeline with both types checked and links to specific gifts');
audienceHttpExpect(str_contains($givingLast['body'], 'name="giving_size"') && $givingRunningValues($givingLast) === ['$6.00','$5.00','$4.00','$3.00','$2.00','$1.00'], 'At 26 donations the saved size returns and the last page retains running totals');
$givingOldest = $editor($givingPath.'&giving_size=10&giving_direction=asc');
audienceHttpExpect($givingRunningValues($givingOldest) === array_map(static fn($n)=>'$'.$n.'.00',range(1,10)) && str_contains($givingOldest['body'],'aria-sort="ascending"'), 'Oldest-first giving shows chronological cumulative totals');
$givingOldestLast = $editor($givingPath.'&giving_size=10&giving_page=3&giving_direction=asc');
audienceHttpExpect($givingRunningValues($givingOldestLast) === array_map(static fn($n)=>'$'.$n.'.00',range(21,26)) && str_contains($givingOldestLast['body'],'name="giving_direction" value="asc"'), 'Giving date direction is preserved through pagination');
$givingLargePage = $editor($givingPath.'&giving_size=50');
audienceHttpExpect(count($givingRunningValues($givingLargePage)) === 26 && str_contains($givingLargePage['body'], 'name="giving_size"'), 'Above 25 donations pagination remains available even with a larger page size');
// Imported gifts have a later audit timestamp. A synced gift can have no add event at all.
$givingStore->saveDonation($givingPerson, ['donated_at'=>'2020-07-15 14:30:00', 'amount'=>'3.00'], 0, 0, true);
$conn->execute_query("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label)
    VALUES (?, '2020-08-10 14:30:00', 1234.50, 'Subsplash', 'Subsplash Sync')", [$givingPerson]);
$syncedGiftId=(int)$conn->insert_id;
$giftDetails=$editor('audience.php?view=analytics&section=giving&api=trend_gifts&range=custom&start=2020-08-10&end=2020-08-10&bin=2020-08-10&trend_basis=net&scope=audience');
$giftRows=json_decode($giftDetails['body'],true,flags:JSON_THROW_ON_ERROR)['gifts'];
$giftRow=array_values(array_filter($giftRows,static fn($gift)=>$gift['donation_id']===$syncedGiftId))[0];
audienceHttpExpect($giftRow['contact_id']===$givingPerson && $giftRow['net']==='$1,234.50' && $giftRow['lifetime']==='$1,263.50'
    && $giftRow['timestamp']==='Aug 10, 2020, 9:30:00 AM CDT','The gift dialog reports the matched connection, local timestamp and full posted history.');
$profileFromTrend=$editor('audience.php?view=contact&id='.$giftRow['contact_id'].'&tab=giving&donation='.$giftRow['donation_id']);
audienceHttpExpect(str_contains($profileFromTrend['body'],'id="giving-gift-'.$syncedGiftId.'" class="activity-donation-match"')
    && substr_count($profileFromTrend['body'],'class="activity-donation-match"')===1,
    'The gift dialog selects the exact synced donation even beyond the first Giving History page.');
$giftActivityPath='audience.php?view=contact&id='.$givingPerson.'&activity_type=donation_added';
$allGiftActivity=$editor($giftActivityPath.'&activity_range=0')['body'];
audienceHttpExpect(str_contains($allGiftActivity,'name="activity_range" value="0" checked')
    && str_contains($allGiftActivity,'28 events') && str_contains($allGiftActivity,'value="year:2020"'),
    'All Time counts each current gift once, including older gifts');
$oldestGiftActivity=$editor($giftActivityPath.'&activity_range=0&activity_direction=asc')['body'];
preg_match_all('/&amp;tab=giving&amp;donation=(\d+)"/',$allGiftActivity,$newestIds);
preg_match_all('/&amp;tab=giving&amp;donation=(\d+)"/',$oldestGiftActivity,$oldestIds);
audienceHttpExpect(count($newestIds[1])===28 && $oldestIds[1]===array_reverse($newestIds[1])
    && str_contains($oldestGiftActivity,'name="activity_direction" value="asc" checked')
    && str_contains($allGiftActivity,'name="activity_direction" value="desc" checked'),
    'Chronological order reverses the full newest-first timeline, including gifts with identical timestamps');
$giftYear=html_entity_decode($editor($giftActivityPath.'&activity_range=year:2020')['body'],ENT_QUOTES,'UTF-8');
audienceHttpExpect(str_contains($giftYear,'name="activity_range" value="year:2020" checked')
    && substr_count($giftYear,'&tab=giving&donation=')===2
    && str_contains($giftYear,'>Donation added: $1,234.50 USD</a>')
    && str_contains($giftYear,'>Donation added: $3 USD</a>')
    && preg_match('/Aug 10, 2020 · 9:30 AM CDT.*&donation='.$syncedGiftId.'".*Jul 15, 2020 · 9:30 AM CDT/s', $giftYear),
    'Gift cards filter, sort and display by the donation date, including synced gifts without add events');
$conn->execute_query('UPDATE users SET display_timezone=NULL WHERE id=?', [$clientUserIds['editor']]);
echo "Authenticated giving dialogs, permissions, export, pagination, and import mappings passed.\n";
