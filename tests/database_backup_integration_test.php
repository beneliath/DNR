<?php

if (getenv('DNR_INTEGRATION_TEST') !== '1'
    || getenv('DNR_INTEGRATION_TARGET') !== 'disposable'
    || getenv('DNR_DESTRUCTIVE_BACKUP_TEST') !== 'isolated-restore'
) {
    echo "Database backup integration tests skipped (requires an explicitly isolated disposable restore database).\n";
    exit(0);
}

$source_directory = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source_directory . '/config.php';
require_once $source_directory . '/functions.php';
require_once $source_directory . '/database_backup_helpers.php';
require_once $source_directory . '/inbound_ingestion_helpers.php';

function expectDatabaseBackupIntegration($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "Database backup integration test failed: {$message}\n");
        exit(1);
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$suffix = bin2hex(random_bytes(4));
$username = 'backup_admin_' . $suffix;
$password_hash = password_hash('integration-password', PASSWORD_DEFAULT);

$user_stmt = $conn->prepare(
    "INSERT INTO users (username, password, role, auth_version)
     VALUES (?, ?, 'admin', 4)"
);
$user_stmt->bind_param('ss', $username, $password_hash);
$user_stmt->execute();
$user_id = (int) $conn->insert_id;
$user_stmt->close();

$organization_name = 'Backup Original ' . $suffix;
$organization_stmt = $conn->prepare(
    'INSERT INTO organizations (organization_name, notes) VALUES (?, ?)'
);
$organization_notes = "Binary-safe text \x00 remains data";
$organization_stmt->bind_param('ss', $organization_name, $organization_notes);
$organization_stmt->execute();
$organization_id = (int) $conn->insert_id;
$organization_stmt->close();

$engagement_title = 'Backup timestamp test ' . $suffix;
$engagement_stmt = $conn->prepare(
    "INSERT INTO engagements
        (organization_id, event_title, event_start_date, event_end_date,
         event_type, confirmation_status)
     VALUES (?, ?, '2026-09-10', '2026-09-11', 'conference', 'under_review')"
);
$engagement_stmt->bind_param('is', $organization_id, $engagement_title);
$engagement_stmt->execute();
$engagement_id = (int) $conn->insert_id;
$engagement_stmt->close();

// One link has a partially processed purge, another has none. Replaying
// short_links normally resets the former and enqueues a job for the latter.
$speaker = (int) $conn->query('SELECT id FROM speakers ORDER BY id LIMIT 1')->fetch_row()[0];
$codes = [bin2hex(random_bytes(8)), bin2hex(random_bytes(8))];
foreach ($codes as $code) {
    $conn->execute_query("INSERT INTO presentations (engagement_id, speaker_id, topic_title)
        VALUES (?, ?, 'Restore notes')", [$engagement_id, $speaker]);
    $conn->execute_query("INSERT INTO short_links (code, engagement_id, presentation_id, speaker_id, link_type)
        VALUES (?, ?, ?, ?, 'notes')", [$code, $engagement_id, $conn->insert_id, $speaker]);
}
$conn->execute_query("UPDATE notes_cache_purge_queue SET generation=9, pass=1, attempts=3,
    next_attempt_at='2026-12-22 12:34:56.123456', last_error='Retry later' WHERE code=?", [$codes[0]]);
$conn->execute_query('DELETE FROM notes_cache_purge_queue WHERE code=?', [$codes[1]]);
$purges = static fn() => $conn->query('SELECT * FROM notes_cache_purge_queue ORDER BY code')->fetch_all(MYSQLI_ASSOC);
$originalPurges = $purges();
expectDatabaseBackupIntegration(in_array($codes[0], array_column($originalPurges, 'code'), true),
    'the notes link trigger should queue the original job.');

$chron_created_at = '2025-03-04 12:34:56';
$chron_updated_at = '2025-03-05 13:45:01.123456';
$chron_text = 'Timestamp preservation ' . $suffix;
$chron_stmt = $conn->prepare(
    'INSERT INTO engagement_chron_entries
        (engagement_id, entry_text, created_by, created_by_username_snapshot,
         updated_by, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$chron_stmt->bind_param(
    'isisiss',
    $engagement_id,
    $chron_text,
    $user_id,
    $username,
    $user_id,
    $chron_created_at,
    $chron_updated_at
);
$chron_stmt->execute();
$chron_entry_id = (int) $conn->insert_id;
$chron_stmt->close();

// Include retained mail, an already-purged receipt and mailbox progress. The
// restore's DELETE/INSERT triggers must not invent or overwrite receipt history.
$backup_mail_raw = "From: sender@example.test\r\nTo: gateway@example.test\r\nSubject: Backup mail\r\n"
    . "Message-ID: <backup-{$suffix}@example.test>\r\n\r\nBackup fixture";
$backup_mail = parseInboundEmail($backup_mail_raw);
$backup_mail_id = storeInboundEmailMessage($conn, 'file', 'backup-' . $suffix, $backup_mail, 'gateway@example.test')['id'];
$purged_hash = hash('sha256', 'purged-backup-' . $suffix, true);
$conn->execute_query("INSERT INTO inbound_email_import_receipts (deduplication_hash, imported_at, purged_at)
    VALUES (?, '2026-09-01 01:02:03', '2026-09-02 03:04:05')", [$purged_hash]);
$mailbox_key = inboundMailboxKey('backup.example.test', 993, $suffix, 'INBOX');
$conn->execute_query("INSERT INTO inbound_mailbox_state (mailbox_key, mailbox_label, uid_validity, scanned_uid, reconcile_through_uid)
    VALUES (?, 'Backup fixture', 123, 8, 4)", [$mailbox_key]);
$receipts_before = $conn->query('SELECT HEX(deduplication_hash) AS fingerprint, imported_at, purged_at, ignored_at
    FROM inbound_email_import_receipts ORDER BY deduplication_hash')->fetch_all(MYSQLI_ASSOC);

$backup_conn = databaseBackupConnection();
$expected_table_count = (int) $conn->query(
    "SELECT COUNT(*) AS table_count
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
)->fetch_assoc()['table_count'];
$backup_table_count = (int) $backup_conn->query(
    "SELECT COUNT(*) AS table_count
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
)->fetch_assoc()['table_count'];
expectDatabaseBackupIntegration(
    $backup_table_count === $expected_table_count,
    'the read-only backup identity should see every database table.'
);
$backup_is_read_only = false;
try {
    $backup_conn->query('DELETE FROM organizations WHERE 1 = 0');
} catch (mysqli_sql_exception $exception) {
    $backup_is_read_only = true;
}
expectDatabaseBackupIntegration(
    $backup_is_read_only,
    'the backup identity should not be able to mutate database data.'
);

// Recovery must retire independent bearer credentials and never replay an older mail queue.
require_once $source_directory . '/calendar_helpers.php';
$calendar_token = bin2hex(random_bytes(32));
$conn->execute_query("INSERT INTO calendar_subscriptions(user_id,label,token_hash) VALUES (?,'Recovery regression',?)",
    [$user_id, calendarTokenHash($calendar_token)]);
$calendar_id = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,email_status,notes,custom_json)
    VALUES (1,?,'subscribed','',JSON_OBJECT())", ['restore-' . $suffix . '@example.test']);
$mail_contact = (int) $conn->insert_id;
$conn->query("INSERT INTO marketing_campaigns(audience_id,name,status,draft_json,actor_label)
    VALUES (1,'Recovery regression','scheduled',JSON_OBJECT(),'Recovery fixture')");
$mail_campaign = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO marketing_campaign_deliveries
    (audience_id,campaign_id,confirmed_version,state,due_at,timezone,snapshot_ciphertext,asset_key,recipient_count,actor_id,actor_label)
    VALUES (1,?,1,'scheduled',UTC_TIMESTAMP(),'UTC','non-sendable fixture',?,1,?,'Recovery fixture')",
    [$mail_campaign,bin2hex(random_bytes(32)),$user_id]);
$mail_delivery = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO marketing_campaign_recipients
    (audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,next_attempt_at)
    VALUES (1,?,?,?,'non-sendable fixture',?,?,UTC_TIMESTAMP())",
    [$mail_delivery,$mail_contact,hash('sha256','restore-'.$suffix.'@example.test'),bin2hex(random_bytes(32)),'<recovery-'.$suffix.'@example.test>']);
$mail_recipient = (int) $conn->insert_id;
$generation_before = accountRestoreGeneration();

$backup = createDatabaseBackup($backup_conn, 'integration-test', 16777216);
$backup_conn->close();
$backup_password = 'integration backup password';
$encrypted_backup = encryptDatabaseBackup($backup['path'], $backup_password, 16777216);
$decrypted_backup = decryptDatabaseBackup($encrypted_backup['path'], $backup_password, 16777216);
$schema = databaseBackupSchemaDescriptor($conn);
$inspection = inspectDatabaseBackup($decrypted_backup['path'], $schema, 16777216);
expectDatabaseBackupIntegration($inspection['row_count'] > 0, 'the test database should produce a non-empty backup.');

$conn->query("UPDATE organizations SET organization_name = 'Changed after backup' WHERE id = {$organization_id}");
$conn->query("INSERT INTO organizations (organization_name) VALUES ('Extra after backup {$suffix}')");
$conn->query(
    "UPDATE engagement_chron_entries
     SET entry_text = 'Changed after backup', updated_at = UTC_TIMESTAMP()
     WHERE id = {$chron_entry_id}"
);
$conn->execute_query('DELETE FROM inbound_email_messages WHERE id = ?', [$backup_mail_id]);
$extra_mail = parseInboundEmail(str_replace('backup-' . $suffix, 'extra-' . $suffix, $backup_mail_raw));
storeInboundEmailMessage($conn, 'file', 'extra-backup-' . $suffix, $extra_mail, 'gateway@example.test');
$conn->execute_query('UPDATE inbound_mailbox_state SET scanned_uid = 99 WHERE mailbox_key = ?', [$mailbox_key]);
$conn->execute_query('UPDATE users SET auth_version=5 WHERE id=?',[$user_id]);
$conn->execute_query('UPDATE short_links SET is_enabled=0 WHERE code=?', [$codes[1]]);
$conn->execute_query('UPDATE calendar_subscriptions SET revoked_at=UTC_TIMESTAMP() WHERE id=?',[$calendar_id]);
$conn->execute_query("UPDATE marketing_campaign_recipients SET state='accepted',delivery_started_at=UTC_TIMESTAMP(),accepted_at=UTC_TIMESTAMP() WHERE id=?",[$mail_recipient]);

$restored = restoreDatabaseBackup(
    $conn,
    $decrypted_backup['path'],
    $schema,
    ['id' => $user_id, 'username' => $username],
    16777216
);
expectDatabaseBackupIntegration(
    $restored['row_count'] === $inspection['row_count'],
    'restore should consume every backed-up row.'
);
expectDatabaseBackupIntegration($purges() === $originalPurges,
    'restore must recover the exact queued jobs and discard all delete and insert trigger side effects.');
$conn->execute_query('UPDATE short_links SET is_enabled=0 WHERE code=?', [$codes[1]]);
expectDatabaseBackupIntegration(in_array($codes[1], array_column($purges(), 'code'), true),
    'normal link changes should still enqueue purge jobs after restore.');
$receipts_after = $conn->query('SELECT HEX(deduplication_hash) AS fingerprint, imported_at, purged_at, ignored_at
    FROM inbound_email_import_receipts ORDER BY deduplication_hash')->fetch_all(MYSQLI_ASSOC);
expectDatabaseBackupIntegration($receipts_before === $receipts_after,
    'restore must preserve receipt timestamps and remove trigger side effects from post-backup mail.');
expectDatabaseBackupIntegration((int) inboundSyncRow($conn, 'SELECT scanned_uid FROM inbound_mailbox_state WHERE mailbox_key = ?', [$mailbox_key])['scanned_uid'] === 8,
    'restore must recover the mailbox checkpoint from the snapshot.');
expectDatabaseBackupIntegration(inboundSyncRow($conn, 'SELECT id FROM inbound_email_messages WHERE id = ?', [$backup_mail_id]) !== [],
    'retained mail must be restored with its original receipt.');

$restored_organization = $conn->query(
    "SELECT organization_name, notes FROM organizations WHERE id = {$organization_id}"
)->fetch_assoc();
expectDatabaseBackupIntegration(
    $restored_organization['organization_name'] === $organization_name
        && $restored_organization['notes'] === $organization_notes,
    'restore should replace changed data with the original row values.'
);
$restored_chron_entry = $conn->query(
    "SELECT entry_text, created_at, updated_at
     FROM engagement_chron_entries
     WHERE id = {$chron_entry_id}"
)->fetch_assoc();
expectDatabaseBackupIntegration(
    $restored_chron_entry['entry_text'] === $chron_text
        && $restored_chron_entry['created_at'] === $chron_created_at
        && $restored_chron_entry['updated_at'] === $chron_updated_at,
    'restore should preserve Chron creation and update timestamps exactly.'
);
$extra_count = (int) $conn->query(
    "SELECT COUNT(*) AS row_count FROM organizations
     WHERE organization_name = 'Extra after backup {$suffix}'"
)->fetch_assoc()['row_count'];
expectDatabaseBackupIntegration($extra_count === 0, 'restore should remove rows created after the backup.');

$restored_user = $conn->query(
    "SELECT auth_version FROM users WHERE id = {$user_id}"
)->fetch_assoc();
expectDatabaseBackupIntegration(
    (int) $restored_user['auth_version'] === 5,
    'restore should preserve its authentication-version update independently of the external generation.'
);
expectDatabaseBackupIntegration(accountRestoreGeneration() !== $generation_before && accountOutboundMailHeld(),
    'Restore must rotate a generation outside the snapshot and retain the outbound hold even when auth_version collides.');
expectDatabaseBackupIntegration($conn->execute_query('SELECT state FROM marketing_campaign_recipients WHERE id=?',[$mail_recipient])->fetch_row()[0] === 'cancelled',
    'A snapshot recipient must be quarantined rather than replayed.');
expectDatabaseBackupIntegration($conn->execute_query('SELECT state FROM marketing_campaign_deliveries WHERE id=?',[$mail_delivery])->fetch_row()[0] === 'paused',
    'Restored scheduled delivery must require explicit new review.');
$generation_after = accountRestoreGeneration();
releaseAccountRestoreMailHold($generation_after, 'RECONCILED');
expectDatabaseBackupIntegration(calendarSubscriptionForToken($conn,$calendar_token) === null,
    'A restored, previously revoked calendar token must remain invalid after the recovery hold is released.');
$restore_audit_count = (int) $conn->query(
    "SELECT COUNT(*) AS row_count FROM security_audit_log
     WHERE event_type = 'database_restored' AND actor_username = '"
    . $conn->real_escape_string($username) . "'"
)->fetch_assoc()['row_count'];
expectDatabaseBackupIntegration($restore_audit_count === 1, 'restore should append a durable audit event.');

$rollback_marker = 'Rollback marker ' . $suffix;
$marker_stmt = $conn->prepare('INSERT INTO organizations (organization_name) VALUES (?)');
$marker_stmt->bind_param('s', $rollback_marker);
$marker_stmt->execute();
$marker_stmt->close();

$tampered_path = tempnam(sys_get_temp_dir(), 'dnr-backup-tampered-');
$tampered_contents = file_get_contents($backup['path']);
$tampered_contents = preg_replace('/"sha256":"[0-9a-f]{64}"/', '"sha256":"' . str_repeat('0', 64) . '"', $tampered_contents, 1);
file_put_contents($tampered_path, $tampered_contents);

try {
    restoreDatabaseBackup(
        $conn,
        $tampered_path,
        $schema,
        ['id' => $user_id, 'username' => $username],
        16777216
    );
    expectDatabaseBackupIntegration(false, 'a tampered backup should not restore.');
} catch (RuntimeException $exception) {
    expectDatabaseBackupIntegration(
        str_contains($exception->getMessage(), 'integrity check failed'),
        'the failed restore should report an integrity failure.'
    );
}

$marker_count = (int) $conn->query(
    "SELECT COUNT(*) AS row_count FROM organizations WHERE organization_name = '"
    . $conn->real_escape_string($rollback_marker) . "'"
)->fetch_assoc()['row_count'];
expectDatabaseBackupIntegration(
    $marker_count === 1,
    'a failed restore should roll back all deletes and inserts.'
);
$foreign_key_checks = (int) $conn->query('SELECT @@SESSION.foreign_key_checks AS enabled')->fetch_assoc()['enabled'];
expectDatabaseBackupIntegration($foreign_key_checks === 1, 'foreign-key checks should be restored after failure.');
expectDatabaseBackupIntegration(accountRestoreGeneration() === $generation_after && !accountOutboundMailHeld(),
    'An invalid archive must not rotate or change recovery controls before validation.');

// A fully drained queue has no row records to invoke the restore callback.
// Deleting and reinserting the same notes links must leave it empty.
$conn->query('DELETE FROM notes_cache_purge_queue');
$reader = databaseBackupConnection();
$drained = createDatabaseBackup($reader, 'integration-test', 16777216);
$reader->close();
try {
    restoreDatabaseBackup($conn, $drained['path'], $schema, ['id' => 0], 16777216);
    expectDatabaseBackupIntegration($purges() === [], 'a drained purge queue must stay empty after restore.');
    releaseAccountRestoreMailHold(accountRestoreGeneration(), 'RECONCILED');
} finally {
    unlink($drained['path']);
}

unlink($backup['path']);
unlink($encrypted_backup['path']);
unlink($decrypted_backup['path']);
unlink($tampered_path);

echo "Database backup integration tests passed.\n";
