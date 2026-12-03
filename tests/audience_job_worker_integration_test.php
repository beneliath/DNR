<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    exit("Audience worker integration tests skipped (requires a disposable database).\n");
}
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/bootstrap.php';
require_once $source . '/audience_job_worker.php';
require_once $source . '/queue_health_helpers.php';
function jobWorkerExpect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function jobWorkerConnection(): mysqli {
    $db = new mysqli(getenv('DB_HOST') ?: 'db', getenv('MYSQL_USER') ?: 'dnruser',
        trim((string) file_get_contents((string) getenv('MYSQL_PASSWORD_FILE'))), getenv('MYSQL_DATABASE') ?: 'dnr');
    $db->set_charset('utf8mb4');
    return $db;
}
$db = applicationDatabaseConnection();
$suffix = bin2hex(random_bytes(6));
$db->execute_query("INSERT INTO users(username,password,role,account_status) VALUES (?,?,'editor','active')", ['job-worker-' . $suffix, password_hash($suffix, PASSWORD_DEFAULT)]);
$actor = (int) $db->insert_id;
$db->query("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Worker fixture',JSON_OBJECT())");
$audience = (int) $db->insert_id;
$store = new AudienceStore($db, $audience, $actor, 'Worker fixture');
$other = jobWorkerConnection();
$child = null;
$queue = static function (string $prefix, int $rows = 3) use ($store, $suffix): int {
    $csv = "Email,First Name\n";
    for ($i = 0; $i < $rows; ++$i) $csv .= "$prefix-$i-$suffix@example.test,Original\n";
    $id = $store->createImport(audienceParseImport($csv), 'Worker fixture');
    $store->configureImport($id, ['mapping' => ['email', 'first_name'], 'import_status' => 'non-subscribed'], true);
    return $id;
};
try {
    $queueBefore = array_column(applicationQueueHealth($db)['queues'], null, 'key')['audience_jobs'];
    $blankEmail = $store->createImport(audienceParseImport("First Name,Email\nMissing,\nWhitespace,\" \t \"\nValid,blank-email-$suffix@example.test\n"), 'Blank email fixture');
    $store->configureImport($blankEmail, ['mapping' => ['first_name', 'email'], 'import_status' => 'non-subscribed'], true);
    processAudienceJobs($db, 2, 1, $audience);
    $blankJob = $store->job($blankEmail);
    jobWorkerExpect($blankJob['state'] === 'processing' && (int) $blankJob['processed'] === 2
        && (int) $blankJob['skipped'] === 2 && (int) $blankJob['errors'] === 0,
        'Empty and whitespace-only mapped emails commit as skipped rows within a bounded batch');
    processAudienceJobs($db, 2, 1, $audience);
    $blankJob = $store->job($blankEmail);
    jobWorkerExpect($blankJob['state'] === 'complete' && (int) $blankJob['processed'] === 3
        && (int) $blankJob['added'] === 1 && (int) $blankJob['skipped'] === 2 && (int) $blankJob['errors'] === 0,
        'Valid contacts are imported after skipped blank-email rows and the import completes');
    $blankItems = $store->all('SELECT state,contact_id,error_message FROM marketing_job_items WHERE job_id=? ORDER BY source_row LIMIT 2', [$blankEmail]);
    foreach ($blankItems as $item) {
        jobWorkerExpect($item['state'] === 'skipped' && $item['contact_id'] === null && $item['error_message'] === '',
            'Blank-email rows have no contact assignment or validation error');
    }
    $queueAfter = array_column(applicationQueueHealth($db)['queues'], null, 'key')['audience_jobs'];
    jobWorkerExpect($queueAfter['partial'] === $queueBefore['partial'] && $queueAfter['issues'] === $queueBefore['issues'],
        'An import containing blank-email skips adds no queue-health issue for email or Gatus alerts');

    $onlyBlanks = $store->createImport(audienceParseImport("Email,First Name\n,Missing\n\" \t \",Whitespace\n"), 'All blank email fixture');
    $store->configureImport($onlyBlanks, ['mapping' => ['email', 'first_name'], 'import_status' => 'non-subscribed'], true);
    processAudienceJobs($db, 2, 1, $audience);
    $blankJob = $store->job($onlyBlanks);
    jobWorkerExpect($blankJob['state'] === 'complete' && (int) $blankJob['processed'] === 2
        && (int) $blankJob['skipped'] === 2 && (int) $blankJob['added'] === 0 && (int) $blankJob['errors'] === 0,
        'An import with only blank email cells completes with every row skipped');
    $queueAfter = array_column(applicationQueueHealth($db)['queues'], null, 'key')['audience_jobs'];
    jobWorkerExpect($queueAfter['partial'] === $queueBefore['partial'] && $queueAfter['issues'] === $queueBefore['issues'],
        'An entirely skipped blank-email import leaves queue health clear');

    $invalidEmail = $store->createImport(audienceParseImport("Email,First Name\ninvalid-email,Invalid\n"), 'Invalid email fixture');
    $store->configureImport($invalidEmail, ['mapping' => ['email', 'first_name'], 'import_status' => 'non-subscribed'], true);
    processAudienceJobs($db, 2, 1, $audience);
    $invalidJob = $store->job($invalidEmail);
    $queueAfter = array_column(applicationQueueHealth($db)['queues'], null, 'key')['audience_jobs'];
    jobWorkerExpect($invalidJob['state'] === 'complete' && (int) $invalidJob['errors'] === 1
        && (int) $invalidJob['skipped'] === 0 && $queueAfter['partial'] === $queueBefore['partial'] + 1,
        'A nonempty malformed email remains a row error and raises a partial-import alert');

    $id = $queue('bounded', 5);
    jobWorkerExpect(processAudienceJobs($db, 2, 1, $audience) === 1, 'A worker claims a bounded batch');
    jobWorkerExpect((int) $store->job($id)['processed'] === 2, 'Only two rows commit');
    $store->cancelJob($id);
    jobWorkerExpect(processAudienceJobs($db, 2, 1, $audience) === 0 && (int) $store->job($id)['processed'] === 2, 'Cancellation preserves committed rows and stops pending rows');

    $first = $queue('locked', 1);
    $second = $queue('parallel', 1);
    $db->begin_transaction();
    $db->execute_query('SELECT id FROM marketing_jobs WHERE id=? FOR UPDATE', [$first]);
    jobWorkerExpect(processAudienceJobs($other, 2, 1, $audience) === 1, 'A second worker skips the locked claim');
    jobWorkerExpect((new AudienceStore($other, $audience, $actor, 'Worker fixture'))->job($second)['state'] === 'complete', 'Another job progresses while the first claim is held');
    $db->rollback();
    processAudienceJobs($db, 2, 1, $audience);
    jobWorkerExpect($store->job($first)['state'] === 'complete', 'Released claims are eligible again');

    $id = $queue('revoked');
    processAudienceJobs($db, 1, 1, $audience);
    $db->execute_query("UPDATE users SET account_status='inactive' WHERE id=?", [$actor]);
    processAudienceJobs($db, 2, 1, $audience);
    jobWorkerExpect($store->job($id)['state'] === 'failed' && (int) $store->job($id)['processed'] === 1, 'Revocation stops the next batch without undoing committed rows');
    $db->execute_query("UPDATE users SET account_status='active' WHERE id=?", [$actor]);
    $store->resumeJob($id);
    processAudienceJobs($db, 2, 1, $audience);
    jobWorkerExpect($store->job($id)['state'] === 'complete' && (int) $store->job($id)['processed'] === 3, 'Resume processes only remaining rows');

    $cleaned = [];
    foreach ([1,2] as $number) $cleaned[] = $store->savePerson(['email'=>"cleaned-worker-$number-$suffix@example.test", 'email_status'=>'cleaned']);
    $cleanedJob = $store->queueSelection('bulk', 'Restore cleaned fixture', ['c.audience_id=? AND c.id IN (?,?)', [$audience, ...$cleaned]], ['action'=>'subscribe', 'consent_note'=>'Permission reconfirmed; delivery issue corrected.']);
    processAudienceJobs($db, 1, 1, $audience);
    jobWorkerExpect($store->person($cleaned[0])['email_status'] === 'subscribed' && $store->person($cleaned[1])['email_status'] === 'cleaned', 'Editor restores cleaned addresses in bounded worker batches');
    $db->execute_query("UPDATE users SET role='reviewer' WHERE id=?", [$actor]);
    processAudienceJobs($db, 1, 1, $audience);
    jobWorkerExpect($store->job($cleanedJob)['state'] === 'failed' && $store->person($cleaned[1])['email_status'] === 'cleaned', 'Loss of editor permission stops remaining cleaned restorations');
    $db->execute_query("UPDATE users SET role='admin' WHERE id=?", [$actor]);
    $store->resumeJob($cleanedJob);
    processAudienceJobs($db, 1, 1, $audience);
    jobWorkerExpect($store->job($cleanedJob)['state'] === 'complete' && (int)$store->job($cleanedJob)['updated'] === 2 && $store->person($cleaned[1])['email_status'] === 'subscribed', 'Admin resumes the remaining cleaned restorations');
    $db->execute_query("UPDATE users SET role='editor' WHERE id=?", [$actor]);

    foreach (['reviewer','inactive','missing'] as $restriction) {
        $restrictedPerson = $store->savePerson(['email'=>"cleaned-$restriction-$suffix@example.test", 'email_status'=>'cleaned']);
        $restrictedJob = $store->queueSelection('bulk', 'Forged restoration fixture', ['c.audience_id=? AND c.id=?', [$audience, $restrictedPerson]], ['action'=>'subscribe', 'consent_note'=>'Recorded permission', 'allow_cleaned_resubscribe'=>true]);
        if ($restriction === 'reviewer') $db->execute_query("UPDATE users SET role='reviewer' WHERE id=?", [$actor]);
        if ($restriction === 'inactive') $db->execute_query("UPDATE users SET account_status='inactive' WHERE id=?", [$actor]);
        if ($restriction === 'missing') $store->write('UPDATE marketing_jobs SET actor_user_id=0 WHERE id=?', [$restrictedJob]);
        $restrictedResult = $store->processJob($restrictedJob);
        jobWorkerExpect((int)$restrictedResult['errors'] === 1 && $store->person($restrictedPerson)['email_status'] === 'cleaned', 'Forged parameters cannot restore cleaned addresses for '.$restriction.' actors');
        $db->execute_query("UPDATE users SET role='editor',account_status='active' WHERE id=?", [$actor]);
    }

    $person = $store->one('SELECT id,version FROM marketing_contacts WHERE audience_id=? ORDER BY id LIMIT 1', [$audience]);
    $id = $store->queueSelection('bulk', 'Delete fixture', ['c.audience_id=? AND c.id=?', [$audience, $person['id']]], ['action' => 'delete']);
    processAudienceJobs($db, 2, 1, $audience);
    jobWorkerExpect($store->job($id)['state'] === 'failed' && $store->person((int) $person['id'])['deleted_at'] === null, 'Editors cannot execute queued deletes');

    $id = $queue('crash', 3);
    // Hold an item so a real child worker claims the job, writes inside its
    // transaction, then blocks before it can commit. SIGKILL simulates a crash.
    $db->begin_transaction();
    $db->execute_query('SELECT id FROM marketing_job_items WHERE job_id=? ORDER BY id LIMIT 1 FOR UPDATE', [$id]);
    $code = 'require ' . var_export($source . '/bootstrap.php', true) . '; require ' . var_export($source . '/audience_job_worker.php', true)
        . '; processAudienceJobs(applicationDatabaseConnection(),40,1,' . $audience . ');';
    $child = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    jobWorkerExpect(is_resource($child), 'Start the isolated child worker');
    $claimed = false;
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        try { $other->execute_query('SELECT id FROM marketing_jobs WHERE id=? FOR UPDATE NOWAIT', [$id]); }
        catch (mysqli_sql_exception $error) { if ($error->getCode() !== 3572) throw $error; $claimed = true; break; }
        usleep(50000);
    }
    jobWorkerExpect($claimed, 'Child worker holds the transactional claim');
    proc_terminate($child, 9);
    proc_close($child); $child = null;
    $db->rollback();
    // Process exit can precede MySQL noticing the disconnected client and
    // rolling back its claim. Wait for that rollback before the two batches.
    $released = false;
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        try { $other->execute_query('SELECT id FROM marketing_jobs WHERE id=? FOR UPDATE NOWAIT', [$id]); $released = true; break; }
        catch (mysqli_sql_exception $error) { if ($error->getCode() !== 3572) throw $error; }
        usleep(50000);
    }
    jobWorkerExpect($released, 'Killed worker releases its database claim within five seconds');
    jobWorkerExpect((int) $store->job($id)['processed'] === 0, 'Killed batches leave no committed checkpoint');
    jobWorkerExpect((int) $store->one('SELECT COUNT(*) n FROM marketing_contacts WHERE audience_id=? AND email LIKE ?', [$audience, 'crash-%'])['n'] === 0, 'Killed batches leave no partial connection writes');
    processAudienceJobs($db, 2, 1, $audience);
    processAudienceJobs($db, 2, 1, $audience);
    jobWorkerExpect($store->job($id)['state'] === 'complete' && (int) $store->job($id)['added'] === 3, 'Replacement worker completes the interrupted job exactly once');
    jobWorkerExpect(processAudienceJobs($db, 2, 1, $audience) === 0, 'Terminal jobs are not replayed');
    echo "Audience worker blank-email skips, queue-health outcomes, batching, cancellation, concurrent claims, revocation, delete authorization, crash rollback and recovery passed.\n";
} finally {
    if (is_resource($child)) { proc_terminate($child, 9); proc_close($child); }
    $db->rollback();
    $other->close();
    // These isolated fixtures remain inside the disposable database, allowing
    // inspection on failure without requiring broader DELETE privileges.
}
