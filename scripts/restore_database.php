<?php

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This maintenance command is available only from the CLI.\n");
    exit(1);
}

$backup_path = $argv[1] ?? '';
$confirmation = $argv[2] ?? '';
if (in_array($backup_path, ['-h', '--help'], true)) {
    fwrite(STDOUT, "Usage: restore_database.php /backups/file.dnrbackup RESTORE\n");
    fwrite(STDOUT, "Create a safety dump and stop every application pool and worker, including downloads, backup and audience-jobs. Leave the database running and use the target Account's maintenance Compose profile.\n");
    exit(0);
}
if ($backup_path === '' || !is_file($backup_path) || !is_readable($backup_path)) {
    fwrite(STDERR, "Usage: restore_database.php /backups/file.dnrbackup RESTORE\n");
    exit(64);
}
if ($confirmation !== 'RESTORE') {
    fwrite(STDERR, "Restore not started. Pass the literal confirmation word RESTORE as the second argument.\n");
    exit(64);
}

$password_file = trim((string) (getenv('DNR_BACKUP_PASSWORD_FILE') ?: ''));
if ($password_file === '' || !is_file($password_file) || !is_readable($password_file)) {
    fwrite(STDERR, "DNR_BACKUP_PASSWORD_FILE must identify a readable file.\n");
    exit(64);
}
$backup_password = (string) file_get_contents($password_file);
if ($backup_password === '') {
    fwrite(STDERR, "The backup password file is empty.\n");
    exit(64);
}

require_once '/var/www/html/config.php';
require_once '/var/www/html/functions.php';
require_once '/var/www/html/database_backup_helpers.php';

$maximum_bytes = databaseBackupMaximumBytes();
$decrypted = null;
$restore_lock_acquired = false;
$exit_status = 0;
try {
    $lock_result = $conn->query("SELECT GET_LOCK('dnr_database_restore', 0) AS acquired");
    $restore_lock_acquired = $lock_result
        && (int) ($lock_result->fetch_assoc()['acquired'] ?? 0) === 1;
    if (!$restore_lock_acquired) {
        throw new RuntimeException('Another database maintenance operation is already running.');
    }
    // Only this account's CLI restore volume is mounted here. The database lock
    // prevents cleanup from racing another restore after an interrupted process.
    $work_directory = getenv('DNR_DATABASE_BACKUP_TEMP_PATH');
    if ($work_directory) {
        foreach (glob($work_directory . '/dnr-decrypted-backup-*') as $stale) {
            if (is_file($stale) && !is_link($stale) && !unlink($stale)) throw new RuntimeException('Unable to remove interrupted restore staging.');
        }
    }
    $decrypted = decryptDatabaseBackup($backup_path, $backup_password, $maximum_bytes);
    $schema = databaseBackupSchemaDescriptor($conn);
    inspectDatabaseBackup($decrypted['path'], $schema, $maximum_bytes);
    $inspection = restoreDatabaseBackup(
        $conn,
        $decrypted['path'],
        $schema,
        ['id' => 0, 'username' => 'maintenance-cli'],
        $maximum_bytes
    );
    fwrite(STDOUT, sprintf(
        "Database and file restore completed: %d rows across %d tables; %d persistent files. Sessions and calendar feeds revoked; pending mail quarantined. Outbound email remains HELD until operator reconciliation.\n",
        $inspection['row_count'],
        $inspection['table_count'],
        $inspection['file_count']
    ));
} catch (Throwable $exception) {
    if ($exception instanceof mysqli_sql_exception && in_array($exception->getCode(), [3, 1021, 1114], true)) {
        fwrite(STDERR, "MySQL could not write the restore. Check database disk space, the db container's /tmp limit (DNR_MYSQL_TMPFS_SIZE) and available memory.\n");
    }
    fwrite(STDERR, 'Database restore failed: request ' . applicationRequestId() . "\n");
    $exit_status = 1;
} finally {
    if (is_array($decrypted) && isset($decrypted['path'])) {
        @unlink($decrypted['path']);
    }
    if ($restore_lock_acquired) {
        $conn->query("SELECT RELEASE_LOCK('dnr_database_restore')");
    }
}
exit($exit_status);
