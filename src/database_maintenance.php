<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/two_factor_helpers.php';
require_once __DIR__ . '/database_backup_client.php';
startSecureSession();
requireAdmin();
if (accountIsPrimary() && !isSuperAdmin()) { http_response_code(403); exit('Forbidden.'); }
requireTwoFactorSchema($conn);
requireAuditLogSchema($conn);
header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
$actor = fetchAuthenticationUserById($conn, (int) $_SESSION['user_id']);
if (!$actor) { http_response_code(403); exit('Forbidden.'); }
$actor_request = ['user_id' => (int) $actor['id'], 'auth_version' => (int) $actor['auth_version'],
    'platform_identity' => platformIdentityPayload()];
$job_status = null;
$id = $_SESSION['database_backup_last_job'] ?? '';
$capability = $_SESSION['database_backup_jobs'][$id] ?? null;
$wants_json = ($_GET['backup_status'] ?? '') === '1' || ($_POST['response_format'] ?? '') === 'json';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireValidCsrfToken();
        if (($_POST['action'] ?? '') !== 'backup') throw new InvalidArgumentException('Select a valid database maintenance action.');
        $password = $_POST['backup_password'] ?? '';
        $confirmation = $_POST['backup_password_confirmation'] ?? '';
        if (!is_string($password) || strlen($password) < DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES
            || strlen($password) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            throw new InvalidArgumentException('The backup encryption password must contain 16–1024 characters without control characters.');
        }
        if (!is_string($confirmation) || !hash_equals($password, $confirmation)) throw new InvalidArgumentException('The backup encryption passwords do not match.');
        // Recover a lost acknowledgment without starting another job or consuming another code.
        if (is_array($capability)) {
            try { $job_status = requestDatabaseBackupJob($actor_request + ['operation' => 'status', 'id' => $id, 'token' => $capability['token']]); }
            catch (RuntimeException $exception) { if (!in_array($exception->getCode(), [404, 410], true)) throw $exception; }
        }
        if (!in_array($job_status['status'] ?? '', ['queued', 'running', 'verifying'], true)) {
            $id = bin2hex(random_bytes(16));
            $capability = ['token' => bin2hex(random_bytes(32)), 'created_at' => time()];
            foreach ($_SESSION['database_backup_jobs'] ?? [] as $previous_id => $previous) {
                if ($previous['created_at'] < time() - 172800) unset($_SESSION['database_backup_jobs'][$previous_id]);
            }
            $_SESSION['database_backup_jobs'][$id] = $capability;
            $_SESSION['database_backup_last_job'] = $id;
            // Save the capability before enqueueing so reload can recover a lost response.
            releaseApplicationSessionLock();
            ignore_user_abort(true);
            $job_status = requestDatabaseBackupJob($actor_request + ['operation' => 'start', 'id' => $id,
                'token' => $capability['token'], 'admin_password' => $_POST['admin_password'] ?? '',
                'admin_code' => $_POST['admin_code'] ?? '', 'backup_password' => $password]);
        }
        if (!$wants_json) { header('Location: database_maintenance.php', true, 303); exit; }
    } elseif (is_array($capability)) {
        releaseApplicationSessionLock();
        $job_status = requestDatabaseBackupJob($actor_request + ['operation' => 'status', 'id' => $id, 'token' => $capability['token']]);
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
    if ($wants_json) {
        http_response_code($exception instanceof InvalidArgumentException ? 400
            : (in_array($exception->getCode(), [403, 404, 409, 410, 413], true) ? $exception->getCode() : 503));
    }
}
if (($job_status['status'] ?? '') === 'ready') {
    $job_status['ready_label'] = formatUserTimestamp(gmdate('Y-m-d H:i:s', $job_status['updated_at']), 'M j, Y g:i:s A T');
}
if ($wants_json) {
    header('Content-Type: application/json');
    echo json_encode(isset($error) ? ['error' => $error] : ($job_status ?? ['status' => 'idle']), JSON_THROW_ON_ERROR);
    exit;
}
require_once __DIR__ . '/file_storage_maintenance_helpers.php';
$storage_capacity = persistentFileCapacity($conn);
$storage_health = persistentStorageHealth();
$maximum_backup_bytes = databaseBackupMaximumBytes();
$estimated_backup_bytes = null;
try {
    $estimated_backup_bytes = databaseBackupEstimatedBytes($conn);
} catch (Throwable $exception) {
    applicationLog('warning', 'Backup size estimate unavailable');
}
$last_backup_label = 'No successful backup recorded.';
try {
    $last_backup_result = $conn->query("SELECT created_at FROM security_audit_log
        WHERE event_type = 'database_backup_created'
        ORDER BY created_at DESC, id DESC LIMIT 1");
    if (!$last_backup_result) throw new RuntimeException('Unable to read backup history.');
    $last_backup = $last_backup_result->fetch_assoc();
    if ($last_backup) {
        $last_backup_label = formatUserTimestamp($last_backup['created_at'], 'M j, Y g:i:s A T');
    }
} catch (Throwable $exception) {
    applicationLog('warning', 'Backup history unavailable');
    $last_backup_label = 'Backup history is temporarily unavailable.';
}
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Database Backup'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/database_maintenance.min.css',
  ),
  'scripts' => ['assets/js/database-backup.min.js'],
)); ?>
<body class="database-maintenance-body">
<?php include 'templates/header.php'; ?>
<main class="container database-maintenance-page">
    <div class="page-heading database-maintenance-heading">
        <div>
            <h1>Database Backup</h1>
            <p class="page-intro">Download a password-encrypted snapshot of the database and uploaded files. Restore access is isolated from the web application.</p>
        </div>
    </div>

    <?php if (isset($error)): ?>
        <p class="error" id="database-backup-error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <p class="database-warning">
        Backups are encrypted with the password you choose, but should still be kept private. They
        contain user accounts, password hashes, encrypted authenticator secrets, recovery-code hashes,
        contacts, all engagement data, uploaded PDFs, portraits, and thumbnails. A lost backup password cannot be recovered.
        The separate DNR two-factor encryption key is not included and must also be backed up securely.
    </p>

    <div class="database-maintenance-grid">
        <section class="database-maintenance-card">
            <h2>Uploaded File Storage</h2>
            <p>Current files: <?php echo htmlspecialchars(databaseBackupMaximumSizeLabel($storage_capacity['live_bytes'])); ?>.
                Retained replacements: <?php echo htmlspecialchars(databaseBackupMaximumSizeLabel($storage_capacity['total_bytes'] - $storage_capacity['live_bytes'])); ?>.
                Total stored: <?php echo htmlspecialchars(databaseBackupMaximumSizeLabel($storage_capacity['total_bytes'])); ?>
                across <?php echo (int) $storage_capacity['total_count']; ?> registered files.</p>
            <p class="maintenance-note">Backups include retained replacements. Operators can remove unused files after a minimum 30-day grace period using the storage maintenance tool, following a verified backup.</p>
            <?php if (!empty($storage_health['errors']) || time() - (int) ($storage_health['checked_at'] ?? 0) > 180): ?>
                <p class="database-warning">Storage integrity checks need attention. Ask your administrator to check the storage monitor before relying on a new backup.</p>
            <?php else: ?>
                <p class="maintenance-note">Storage checks are running. Free disk space: <?php echo htmlspecialchars(databaseBackupMaximumSizeLabel((int) ($storage_health['free_bytes'] ?? 0))); ?>.</p>
            <?php endif; ?>
            <h2>Export Backup</h2>
            <p class="database-backup-history">Last backup created:<br>
                <strong id="database-backup-last-created"><?php echo htmlspecialchars($last_backup_label, ENT_QUOTES, 'UTF-8'); ?></strong>
            </p>
            <?php if ($estimated_backup_bytes !== null): ?>
                <p class="maintenance-note">
                    Estimated uncompressed backup data: <?php echo htmlspecialchars(databaseBackupMaximumSizeLabel($estimated_backup_bytes)); ?>.
                    Backups are compressed and encrypted as they are created. Available backup disk space determines capacity.
                    <?php if ($maximum_backup_bytes !== DNR_DATABASE_BACKUP_DEFAULT_MAX_BYTES): ?>
                        Configured uncompressed limit: <?php echo htmlspecialchars(databaseBackupMaximumSizeLabel($maximum_backup_bytes)); ?>.
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <p>
                Creates a consistent snapshot of the current account's database and persistent uploaded files, including MOED
                records and MessageMonkey audiences, campaigns, forms, automations, Inbox messages, and stored attachments.
                The complete archive is encrypted and authenticated with your password and downloaded as a <code>.dnrbackup</code> file.
            </p>
            <form method="post" action="database_maintenance.php" autocomplete="off" id="database-backup-form">
                <?php echo csrfInput(); ?>
                <input type="hidden" name="action" value="backup">

                <label for="backup_admin_password">Your Administrator Password</label>
                <input type="password" name="admin_password" id="backup_admin_password" autocomplete="current-password" maxlength="72" required>

                <?php if (empty($_SESSION['_demo_password_only_auth'])): ?>
                    <div id="database-backup-factor-fields">
                        <label for="backup_admin_code">Fresh Authenticator Code or Recovery Code</label>
                        <input type="text" name="admin_code" id="backup_admin_code" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" required>
                    </div>
                <?php endif; ?>

                <label for="backup_password">New Backup Encryption Password</label>
                <input type="password" name="backup_password" id="backup_password" autocomplete="new-password" minlength="<?php echo DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES; ?>" required>

                <label for="backup_password_confirmation">Confirm Backup Encryption Password</label>
                <input type="password" name="backup_password_confirmation" id="backup_password_confirmation" autocomplete="new-password" minlength="<?php echo DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES; ?>" required>

                <button type="submit" class="button-add">Create Encrypted Backup</button>
            </form>
            <?php if (empty($_SESSION['_demo_password_only_auth'])): ?>
                <dialog id="database-backup-factor-dialog" class="confirmation-dialog" aria-labelledby="database-backup-factor-title" aria-describedby="database-backup-factor-description">
                    <h2 id="database-backup-factor-title">Confirm Backup Creation</h2>
                    <p id="database-backup-factor-description" class="dialog-supporting-text">Enter a fresh code from your authenticator app or an unused recovery code to create your encrypted backup.</p>
                    <form method="dialog" id="database-backup-factor-form" autocomplete="off">
                        <div class="confirmation-dialog-actions">
                            <button data-button="tertiary" type="button" class="button-secondary" id="database-backup-factor-cancel">Cancel</button>
                            <button type="submit" class="button-primary">Verify and Create Backup</button>
                        </div>
                    </form>
                </dialog>
            <?php endif; ?>
            <div id="database-backup-status" class="database-backup-status"
                data-job="<?php echo htmlspecialchars(json_encode($job_status, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $job_status ? '' : ' hidden'; ?>>
                <div class="database-backup-progress-heading">
                    <strong id="database-backup-stage"><?php echo match ($job_status['status'] ?? '') {
                        'ready' => 'Backup Ready', 'failed' => 'Backup Failed', default => 'Creating Your Backup',
                    }; ?></strong>
                    <span id="database-backup-elapsed" class="database-backup-elapsed"></span>
                </div>
                <div id="database-backup-progress" class="database-backup-progress" role="progressbar"
                    aria-labelledby="database-backup-stage" aria-describedby="database-backup-message"
                    aria-valuemin="0" aria-valuemax="100"<?php echo in_array($job_status['status'] ?? '', ['queued', 'running', 'verifying'], true) ? '' : ' hidden'; ?>><span></span></div>
                <p id="database-backup-message" role="status" aria-live="polite" aria-atomic="true"><?php echo htmlspecialchars($job_status['message'] ?? ''); ?></p>
                <a id="database-backup-download" class="button-add"<?php echo ($job_status['status'] ?? '') === 'ready' ? '' : ' hidden'; ?>
                    href="database_backup_download.php?job=<?php echo htmlspecialchars($job_status['id'] ?? ''); ?>">Download Backup</a>
                <p id="database-backup-checksum" class="maintenance-note"></p>
                <noscript><p><a href="database_maintenance.php">Refresh Backup Progress</a></p></noscript>
            </div>
            <p class="maintenance-note">
                Backup creation continues if you close this page. Return in the same signed-in browser to download the verified archive.
                Downloads are available for 24 hours and can be retried or resumed. Check your browser’s Downloads to confirm the file finished saving.
            </p>
        </section>

        <section class="database-maintenance-card">
            <h2>Restore Procedure</h2>
            <p>Restore is intentionally unavailable to the web process. From the deployment host:</p>
            <ol>
                <li>Use the target Account's Compose project, environment, and enabled override files for every command. Confirm that the matching DNR release, original 2FA encryption key, database secret files, encrypted backup, and its exact password are available.</li>
                <li>Place the backup in <code>backups/</code> and put its exact password, without a trailing newline, in the configured backup password file. Keep both private and confirm that the maintenance container can read them and its database secrets; mode <code>600</code> alone does not grant the container access.</li>
                <li>Check available disk space for the complete decrypted archive in the private restore-work volume, the restored uploaded files, and the configured free-space reserve. Restore staging uses disk, not browser memory.</li>
                <li>Create a separate root-level SQL safety dump of the current database.</li>
                <li>Stop every application pool and worker, including <code>ingress</code>, <code>web</code>, <code>downloads</code>, <code>backup</code>, <code>audience-jobs</code>, geocoding, file/data maintenance, and any enabled mail, cache, AI, or document workers. Leave only the database running for the restore.</li>
                <li>The restore command validates checksums and restores uploaded files to the persistent volume before replacing the database. Keep the existing volume and its recovery control file for rollback.</li>
                <li>Run <code>docker compose --profile maintenance run --rm --no-deps maintenance /backups/FILE.dnrbackup RESTORE</code>.</li>
                <li>Only after the restore succeeds, run <code>migrator</code> and <code>file-migrator</code>, restart all previously enabled services and workers, and wait for their health checks to pass. If it fails, follow the runbook's failure procedure before continuing.</li>
                <li>Sign in with an account contained in the restored backup and verify records, uploaded files and the <code>database_restored</code> audit event. Existing sessions and calendar links are revoked. Pending mail is quarantined and email stays held until an operator reconciles provider receipts and later opt-outs using the documented recovery procedure.</li>
            </ol>
            <p class="maintenance-note">The authoritative copy-and-paste procedure—including prerequisites, a clean disaster-recovery database, verification, failure cleanup, and SQL safety-dump rollback—is in README.md under “Exact database restore runbook.” Follow every numbered step; do not skip the safety dump, service stop, or session invalidation.</p>
        </section>
    </div>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>
