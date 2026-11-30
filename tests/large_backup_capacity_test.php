<?php
// This deliberately restores an entire synthetic database. Never enable on real data.
if (getenv('DNR_DESTRUCTIVE_BACKUP_TEST') !== 'isolated-restore' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable'
    || getenv('DNR_LARGE_BACKUP_TEST') !== '1') {
    echo "Large backup capacity test skipped (requires isolated restore fixture).\n"; exit(0);
}
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/config.php';
require_once $source . '/functions.php';
require_once $source . '/database_backup_helpers.php';
require_once $source . '/database_backup_stream.php';
ini_set('memory_limit', '512M');
$started = microtime(true);
$conn->query("INSERT INTO organizations (organization_name) VALUES ('Large backup synthetic organization')");
$organization = (int) $conn->insert_id;
$conn->query("INSERT INTO engagements (organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status)
    VALUES ($organization,'Large backup','2026-09-05','2026-09-05','conference','under_review')");
$engagement = (int) $conn->insert_id;
$backup = $encrypted = $decrypted = null;
$fileKeys = [];
$fileSource = tempnam(persistentFileRoot(), '.capacity-');
try {
    // Include real persistent attachments as well as legacy database BLOBs.
    $fileHandle = fopen($fileSource, 'wb');
    $chunk = random_bytes(1048576);
    for ($i = 0; $i < 128; $i++) databaseBackupWriteBytes($fileHandle, $chunk);
    fclose($fileHandle);
    unset($chunk);
    $fileChecksum = hash_file('sha256', $fileSource);
    for ($i = 0; $i < 12; $i++) {
        $fileKeys[] = storePersistentFileFromPath($conn, $fileSource, "capacity-$i.pdf",
            'application/pdf', 134217728, $fileChecksum);
    }
    unlink($fileSource);
    for ($i = 0; $i < 2; $i++) {
        $conn->query("INSERT INTO presentations (engagement_id,topic_title,speaker_id,
            speaker_notes_qr_image,speaker_website_qr_image,speaker_donation_qr_image)
            VALUES ($engagement,'Capacity fixture',(SELECT MIN(id) FROM speakers),REPEAT('q',5242880),REPEAT('r',5242880),REPEAT('s',5242880))");
        $presentation = (int) $conn->insert_id;
        $conn->query("INSERT INTO presentation_notes (presentation_id,speaker_id,pdf,size,sha256)
            VALUES ($presentation,(SELECT MIN(id) FROM speakers),REPEAT(CHAR(65+$i),104857600),104857600,
                UNHEX(SHA2(REPEAT(CHAR(65+$i),104857600),256)))");
    }
    $expected = $conn->query("SELECT p.id, HEX(n.sha256) AS hash FROM presentations p JOIN presentation_notes n ON n.presentation_id=p.id AND n.speaker_id=p.speaker_id WHERE engagement_id=$engagement ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $archive = persistentFileRoot() . '/.capacity-encrypted-' . bin2hex(random_bytes(8));
    $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    $key = databaseBackupDeriveEncryptionKey('Large synthetic backup password', $salt);
    $stream = new DatabaseBackupEncryptedStream($archive, $key, $salt, databaseBackupMaximumBytes());
    $backup = createDatabaseBackup($conn, 'capacity-test', null, $stream->write(...));
    $encrypted = $stream->finish(); $encrypted['path'] = $archive; unset($stream); sodium_memzero($key);
    if ($backup['path'] !== null || $backup['size'] <= 2147483648) throw new RuntimeException('Capacity fixture must exceed 2 GiB without a plaintext export file');
    fwrite(STDERR, 'Large streamed snapshot created: ' . $backup['size'] . " bytes.\n");
    $backup = null;
    $export_seconds = round(microtime(true)-$started, 1);
    fwrite(STDERR, "Direct encryption without plaintext staging passed.\n");
    $decrypted = decryptDatabaseBackup($encrypted['path'], 'Large synthetic backup password');
    unlink($encrypted['path']); $encrypted = null;
    $schema = databaseBackupSchemaDescriptor($conn);
    $inspection = inspectDatabaseBackup($decrypted['path'], $schema);
    fwrite(STDERR, "Decryption and archive integrity passed; restoring files and database rows.\n");
    foreach ($fileKeys as $key) unlink(persistentFilePath($key));
    $conn->query("UPDATE presentation_notes n JOIN presentations p ON p.id=n.presentation_id SET n.pdf=NULL WHERE engagement_id=$engagement");
    restoreDatabaseBackup($conn, $decrypted['path'], $schema, ['id'=>0,'username'=>'capacity-test']);
    $restored = $conn->query("SELECT p.id, SHA2(n.pdf,256) AS hash, OCTET_LENGTH(n.pdf) AS size FROM presentations p JOIN presentation_notes n ON n.presentation_id=p.id AND n.speaker_id=p.speaker_id WHERE engagement_id=$engagement ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    foreach ($restored as $i=>$row) {
        if (strtoupper($row['hash']) !== $expected[$i]['hash'] || (int)$row['size'] !== 104857600) throw new RuntimeException('Large BLOB restore mismatch');
    }
    foreach ($fileKeys as $key) {
        if (filesize(persistentFilePath($key)) !== 134217728
            || hash_file('sha256', persistentFilePath($key)) !== $fileChecksum) {
            throw new RuntimeException('Large persistent file restore mismatch');
        }
    }
    echo json_encode(['backup_bytes'=>$inspection['size'],'php_peak_bytes'=>memory_get_peak_usage(true),
        'restored_assets'=>count($restored),'restored_files'=>count($fileKeys),'peak_rss_kib'=>getrusage()['ru_maxrss'],
        'container_memory_peak_bytes'=>(int) @file_get_contents('/sys/fs/cgroup/memory.peak'),
        'export_seconds'=>$export_seconds,'elapsed_seconds'=>round(microtime(true)-$started, 1)]) . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Large backup failed: ' . $exception->getMessage() . "\n");
    throw $exception;
} finally {
    if (is_file($fileSource)) unlink($fileSource);
    foreach ($fileKeys as $key) {
        @unlink(persistentFilePath($key));
        $conn->execute_query('DELETE FROM stored_files WHERE storage_key = ?', [$key]);
    }
    foreach ([$backup,$encrypted,$decrypted] as $file) if (is_array($file) && is_file($file['path'])) unlink($file['path']);
    $conn->query("DELETE FROM engagements WHERE id=$engagement");
    $conn->query("DELETE FROM organizations WHERE id=$organization");
}
