<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') exit("Donation storage tests require a disposable database.\n");
require_once __DIR__.'/audience_giving_test.php';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/bootstrap.php';
$db = applicationDatabaseConnection();
$store = new AudienceStore($db, 1, 1, 'Donation test');
$suffix = bin2hex(random_bytes(5));
$email = 'giving-'.$suffix.'@example.invalid';
$person = $store->savePerson(['email'=>$email, 'email_status'=>'unsubscribed', 'first_name'=>'Original']);
$rows = [
    [$email, '2026-12-03', '16:33:42 -0600 CST', '$20.00', 'paid'],
    [$email, '2026-12-03', '22:33:42 +0000 UTC', '20', 'batched'],
    [$email, '2026-12-03', '16:34:42 -0600 CST', '$20', 'batched'],
    [$email, '2026-12-03', '16:33:42 -0600 CST', '$30', 'paid'],
];
foreach (['failed','pending','refunded','disputed',''] as $status) $rows[] = [$email, 'invalid date', '', '$400', $status];
$params = ['mapping'=>['email','donation_date','donation_time','donation_amount','donation_status'], 'donation_timezone'=>'America/Chicago'];
$import = function(array $rows, array $options, string $name = 'Fictional giving regression') use ($store): array {
    $job = $store->createImport(['headers'=>['Email','Date','Time','Amount','Status'], 'rows'=>$rows], $name);
    $store->configureImport($job, $options, true);
    do { $result = $store->processJob($job, 2); } while ($result['state'] !== 'complete');
    return $result;
};
$job = $import($rows, $params);
givingExpect((int)$job['errors'] === 0, 'Excluded payment statuses must not fail on their unused giving data.');
givingExpect($store->givingSummary($person)['amount'] === '70.00', 'Every distinct concluded donation for an existing email must import, without profile updates enabled.');
givingExpect($store->person($person)['email_status'] === 'unsubscribed' && $store->person($person)['first_name'] === 'Original', 'Giving must preserve existing profile and subscription state.');
$import($rows, $params);
givingExpect((int)$store->givingSummary($person)['total'] === 3, 'Repeated files must not add duplicate gifts.');
$overlapEmail = 'giving-overlap-'.$suffix.'@example.invalid';
$import([
    [$overlapEmail,'2026-11-01','10:00:00 -0600 CST','$25.00','paid'],
    [$overlapEmail,'2026-11-02','10:00:00 -0600 CST','$30.00','Transfer Pending'],
], $params, 'Fictional November export.csv');
$overlapPerson = (int)$store->one('SELECT id FROM marketing_contacts WHERE email=?', [$overlapEmail])['id'];
givingExpect($store->givingSummary($overlapPerson)['amount'] === '55.00', 'Transfer Pending counts before Paid appears in a later file.');
$overlapRows = [
    [$overlapEmail,'2026-11-02','16:00:00 +0000 UTC','30','paid'],
    [$overlapEmail,'2026-11-03','10:00:00 -0600 CST','$40','batched'],
];
$overlapJob = $import($overlapRows, $params, 'Fictional overlapping November and December export.csv');
givingExpect((int)$overlapJob['errors'] === 0 && (int)$store->givingSummary($overlapPerson)['total'] === 3 && $store->givingSummary($overlapPerson)['amount'] === '95.00', 'An overlapping export adds only new gifts, independent of file name, amount format, status or timezone spelling.');
$import($overlapRows, $params, 'Fictional repeated overlapping export.csv');
givingExpect((int)$store->givingSummary($overlapPerson)['total'] === 3, 'Replaying an overlapping export remains idempotent across import jobs.');
foreach (['subscribed','unsubscribed','cleaned','pending','non-subscribed'] as $existingStatus) {
    $statusEmail = 'giving-'.$existingStatus.'-'.$suffix.'@example.invalid';
    $statusPerson = $store->savePerson(['email'=>$statusEmail, 'email_status'=>'non-subscribed']);
    $store->write('UPDATE marketing_contacts SET email_status=?,is_archived=1 WHERE id=?', [$existingStatus, $statusPerson]);
    foreach (['subscribed','unsubscribed'] as $importStatus) {
        $import([[$statusEmail,'2026-12-03','','2.00','paid']], $params + ['update_existing'=>'1','import_status'=>$importStatus,'consent_note'=>'Fictional permission for new connections only','permission_confirmed'=>'1']);
        $statusContact = $store->person($statusPerson);
        givingExpect($statusContact['email_status'] === $existingStatus && (int)$statusContact['is_archived'] === 1, 'Donation imports must preserve every existing subscription status and archived flag.');
    }
}
$newEmail = 'giving-new-'.$suffix.'@example.invalid';
$newRows = array_map(static fn($row)=>array_replace($row, [0=>$newEmail]), array_slice($rows, 0, 4));
$newJob = $import($newRows, $params);
$newPerson = (int)$store->one('SELECT id FROM marketing_contacts WHERE email=?', [$newEmail])['id'];
givingExpect($store->givingSummary($newPerson)['amount'] === '70.00', 'New connections retain subsequent distinct gifts across worker batches.');
givingExpect($store->undoImport((int)$newJob['id'])['undone'] === 1, 'All rows from the same donation import belong to its Undo version.');
$subscriberEmail = 'giving-subscriber-'.$suffix.'@example.invalid';
$import([[$subscriberEmail,'2026-12-03','','5.50','paid']], $params + ['import_status'=>'subscribed','consent_note'=>'Fictional signed subscription permission','permission_confirmed'=>'1']);
$subscriber = $store->one('SELECT id,email_status FROM marketing_contacts WHERE email=?', [$subscriberEmail]);
givingExpect($subscriber['email_status'] === 'subscribed' && $store->givingSummary((int)$subscriber['id'])['amount'] === '5.50', 'New connections follow normal subscription consent while receiving mapped giving.');
$badRows = [['giving-bad-'.$suffix.'@example.invalid','bad date','','20','paid']];
$bad = $import($badRows, $params);
givingExpect((int)$bad['errors'] === 1 && !$store->one('SELECT id FROM marketing_contacts WHERE email=?', [$badRows[0][0]]), 'Invalid donations must roll back the entire source row.');
$draft = $store->createImport(['headers'=>['Email','Date','Time','Amount','Status'], 'rows'=>$rows], 'Mapping validation');
givingReject(fn()=>$store->configureImport($draft, ['mapping'=>['email','donation_date','skip','skip','skip']], true));
givingReject(fn()=>$store->configureImport($draft, ['mapping'=>['email','donation_date','skip','donation_amount','skip']], true));
$noStatus = $params;
$noStatus['mapping'][4] = 'skip';
$noStatus['donations_concluded'] = '1';
$import([[$email,'2026-12-02','','1.01','']], $noStatus);
givingExpect($store->givingSummary($person)['amount'] === '71.01', 'Explicit confirmation supports completed donations without a status column.');
$gift = ['donated_at'=>'2026-12-01 12:34:56.000000','amount'=>'12.34'];
$store->saveDonation($person, $gift);
givingReject(fn()=>$store->saveDonation($person, $gift));
$saved = $store->one('SELECT * FROM marketing_donations WHERE contact_id=? AND amount=12.34', [$person]);
$store->saveDonation($person, array_replace($gift, ['amount'=>'15.67']), (int)$saved['id'], 1);
givingReject(fn()=>$store->saveDonation($person, $gift, (int)$saved['id'], 1));
givingReject(fn()=>$store->deleteDonation($person, (int)$saved['id'], 1));
givingReject(fn()=>$store->deleteDonation($newPerson, (int)$saved['id'], 2));
$store->deleteDonation($person, (int)$saved['id'], 2);
givingExpect($store->givingSummary($person)['amount'] === '71.01', 'Edits and deletion must update all-time totals exactly.');
$store->write("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Giving isolation',JSON_OBJECT())");
$other = new AudienceStore($db, (int)$db->insert_id, 1, 'Other audience');
givingReject(fn()=>$other->givingSummary($person));
givingReject(fn()=>$other->saveDonation($person, $gift));
givingReject(fn()=>$other->deleteDonation($person, (int)$saved['id'], 2));
$store->mutatePerson($person, (int)$store->person($person)['version'], 'delete');
givingExpect((int)$store->one('SELECT COUNT(*) n FROM marketing_donations WHERE contact_id=?', [$person])['n'] === 0, 'Permanent connection erasure must remove giving data.');
echo "Donation import replay, batching, identity, manual changes, concurrency versions, totals, and erasure passed.\n";
