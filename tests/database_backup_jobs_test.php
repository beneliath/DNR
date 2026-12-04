<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/database_backup_jobs.php';
require_once __DIR__ . '/../src/database_backup_health.php';
function backupJobExpect(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$root = sys_get_temp_dir() . '/dnr-backup-jobs-test-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
putenv('DNR_DATABASE_BACKUP_JOB_PATH=' . $root);
$password = 'Backup streaming fixture password';
$salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
$key = databaseBackupDeriveEncryptionKey($password, $salt);
try {
    foreach ([1, 65536, 65537, 200003] as $length) {
        $path = $root . '/stream-' . $length;
        $plain = random_bytes($length);
        $stream = new DatabaseBackupEncryptedStream($path, $key, $salt, 1048576);
        for ($offset = 0; $offset < $length; $offset += 997) $stream->write(substr($plain, $offset, 997));
        $result = $stream->finish(); unset($stream);
        $actual = '';
        $decrypted = decryptDatabaseBackup($path, $password, 1048576, static function ($bytes) use (&$actual) { $actual .= $bytes; });
        backupJobExpect($actual === $plain && $decrypted['path'] === null && $decrypted['size'] === $length, 'Streaming ENC-3 must round-trip across chunk boundaries without a plaintext file');
        backupJobExpect($result['plaintext_sha256'] === hash('sha256', $plain), 'Writer digest covers the complete plaintext');
        $contents = file_get_contents($path); $contents[strlen($contents)-1] = chr(ord($contents[strlen($contents)-1]) ^ 1); file_put_contents($path, $contents);
        try { decryptDatabaseBackup($path, $password, 1048576, static function ($bytes) {}); throw new LogicException('Corruption accepted'); }
        catch (RuntimeException $expected) {}
        unlink($path);
    }
    putenv('DNR_DATABASE_BACKUP_FREE_RESERVE_BYTES=' . (int) (disk_free_space($root) + 1048576));
    try { new DatabaseBackupEncryptedStream($root . '/low-disk', $key, $salt, 1048576); throw new LogicException('Low disk accepted'); }
    catch (DatabaseBackupStorageException $expected) {}
    backupJobExpect(!file_exists($root . '/low-disk'), 'Low disk fails before creating an archive');
    putenv('DNR_DATABASE_BACKUP_FREE_RESERVE_BYTES');
    $id = bin2hex(random_bytes(16));
    $state = ['id' => $id, 'status' => 'running', 'sealed_key' => 'sensitive-fixture', 'expires_at' => time()+3600];
    databaseBackupJobSave($state); file_put_contents(databaseBackupJobPath($id, '.partial'), 'interrupted');
    file_put_contents($root . '/' . bin2hex(random_bytes(16)) . '.json.tmp', 'sealed-key');
    maintainDatabaseBackupJobs();
    backupJobExpect(glob($root . '/*.json.tmp') === [], 'Restart removes abandoned state writes containing sealed keys');
    $failed = databaseBackupJobRead($id);
    backupJobExpect($failed['status'] === 'failed' && !isset($failed['sealed_key']) && !file_exists(databaseBackupJobPath($id, '.partial')), 'Restart must invalidate incomplete snapshot and remove its key');
    $state['status'] = 'ready'; $state['expires_at'] = time()-1; unset($state['sealed_key']);
    databaseBackupJobSave($state); file_put_contents(databaseBackupJobPath($id, '.dnrbackup'), 'download');
    $held = databaseBackupJobLock(databaseBackupJobPath($id, '.lock'), LOCK_SH);
    maintainDatabaseBackupJobs();
    backupJobExpect(file_exists(databaseBackupJobPath($id, '.dnrbackup')), 'Expiry cannot truncate an active download');
    fclose($held); maintainDatabaseBackupJobs();
    backupJobExpect(!file_exists(databaseBackupJobPath($id)) && !file_exists(databaseBackupJobPath($id, '.dnrbackup')), 'Expiry deletes state and artifact after transfer');
    foreach (['' => [0,99,200], 'bytes=20-' => [20,99,206], 'bytes=2-8' => [2,8,206], 'bytes=-7' => [93,99,206], 'bytes=2-500' => [2,99,206]] as $range => $expected) {
        backupJobExpect(databaseBackupDownloadRange(100, $range) === $expected, 'Single byte ranges preserve exact offsets');
    }
    foreach (['bytes=100-', 'bytes=-0', 'bytes=9-4', 'bytes=1-2,4-5', 'bytes=-', 'bytes=9999999999999999999999-', '../file'] as $range) {
        try { databaseBackupDownloadRange(100, $range); throw new LogicException('Invalid range accepted'); }
        catch (RuntimeException $expected) { backupJobExpect($expected->getCode() === 416, 'Invalid range must fail with 416'); }
    }
    try { databaseBackupJobPath('../outside'); throw new LogicException('Path traversal accepted'); } catch (InvalidArgumentException $expected) {}
    backupJobExpect(databaseBackupHealthIssues(['checked_at'=>1000, 'phase'=>'idle'], [], 1000) === [], 'Idle worker is healthy with a fresh heartbeat');
    backupJobExpect(databaseBackupHealthIssues(['checked_at'=>800, 'phase'=>'idle'], [], 1000) !== [], 'A live API cannot mask a stale idle worker');
    backupJobExpect(databaseBackupHealthIssues(['checked_at'=>1000, 'phase'=>'running'], [['status'=>'running','created_at'=>10,'updated_at'=>50]], 1000) !== [], 'Stalled jobs fail health even with a fresh process heartbeat');
    backupJobExpect(databaseBackupHealthIssues(['checked_at'=>1000, 'phase'=>'idle'], [['status'=>'queued','created_at'=>800]], 1000) !== [], 'Overdue queued backups fail health');
    $failedJob = ['status'=>'failed','updated_at'=>900];
    backupJobExpect(databaseBackupHealthIssues(['checked_at'=>1000, 'phase'=>'idle'], [$failedJob], 1000) !== [], 'A failed latest job is reported to container health and Gatus');
    backupJobExpect(databaseBackupHealthIssues(['checked_at'=>1000, 'phase'=>'idle'], [$failedJob, ['status'=>'ready','updated_at'=>950]], 1000) === [], 'A later successful backup resolves failure health');
    echo "Background backup stream, restart, disk reserve, retention and range tests passed.\n";
} finally {
    sodium_memzero($key);
    foreach (glob($root . '/*') as $file) unlink($file);
    rmdir($root);
}
