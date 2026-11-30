<?php

declare(strict_types=1);
require_once __DIR__ . '/database_backup_service.php';
require_once __DIR__ . '/database_backup_stream.php';

const DNR_BACKUP_JOB_LIFETIME = 86400;

function databaseBackupJobRoot(): string {
    $root = rtrim((string) (getenv('DNR_DATABASE_BACKUP_JOB_PATH') ?: '/var/lib/dnr/backups'), '/');
    if ($root === '' || $root[0] !== '/' || !is_dir($root) || is_link($root)) throw new RuntimeException('Backup storage is unavailable.');
    return $root;
}

function databaseBackupJobPath(string $id, string $suffix = '.json'): string {
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) throw new InvalidArgumentException('Invalid backup job.');
    return databaseBackupJobRoot() . '/' . $id . $suffix;
}

function databaseBackupJobLock(string $path, int $mode) {
    $handle = fopen($path, 'c+b');
    if ($handle === false) throw new RuntimeException('Backup storage is unavailable.');
    chmod($path, 0600);
    if (!flock($handle, $mode)) { fclose($handle); return false; }
    return $handle;
}

function databaseBackupJobRead(string $id): array {
    $path = databaseBackupJobPath($id);
    if (!is_file($path)) throw new RuntimeException('This backup has expired or is unavailable. Create a new backup.', 404);
    $state = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($state) || ($state['id'] ?? null) !== $id) throw new RuntimeException('Invalid backup state.');
    return $state;
}

function databaseBackupJobSave(array $state): void {
    databaseBackupWriteState(databaseBackupJobPath($state['id']), $state);
}

function databaseBackupWriteState(string $path, array $state): void {
    $temp = $path . '.tmp';
    $handle = fopen($temp, 'wb');
    if ($handle === false) throw new RuntimeException('Unable to save backup progress.');
    try {
        chmod($temp, 0600);
        databaseBackupWriteBytes($handle, json_encode($state, JSON_THROW_ON_ERROR));
        if (!fflush($handle) || !fsync($handle)) throw new RuntimeException('Unable to save backup progress.');
    } finally { fclose($handle); }
    if (!rename($temp, $path)) throw new RuntimeException('Unable to publish backup progress.');
}

function databaseBackupWorkerHeartbeat(string $phase): void {
    databaseBackupWriteState(databaseBackupJobRoot() . '/worker-health', ['checked_at' => time(), 'phase' => $phase]);
}

function databaseBackupJobProgress(array &$state, ?int $plain = null, ?int $cipher = null): void {
    if (time() <= $state['updated_at']) return;
    if ($plain !== null) $state['plaintext_size'] = $plain;
    if ($cipher !== null) $state['size'] = $cipher;
    $state['updated_at'] = time();
    databaseBackupJobSave($state);
    databaseBackupWorkerHeartbeat($state['status']);
}

function databaseBackupJobPublic(array $state): array {
    return array_intersect_key($state, array_flip(['id', 'status', 'created_at', 'updated_at', 'expires_at',
        'filename', 'size', 'plaintext_size', 'sha256', 'message']));
}

function databaseBackupJobActor(mysqli $conn, array $request): array {
    if (accountsEnabled() && ($request['account_key'] ?? null) !== currentAccountKey()) throw new RuntimeException('Forbidden.', 403);
    $actor = fetchAuthenticationUserById($conn, (int) ($request['user_id'] ?? 0));
    if (!$actor || $actor['role'] !== 'admin' || $actor['account_status'] !== 'active'
        || (accountIsPrimary() && empty($actor['is_superadmin']))
        || (int) $actor['auth_version'] !== (int) ($request['auth_version'] ?? 0)
        || !empty($actor['must_change_password']) || !empty($actor['login_is_locked']) || !empty($actor['two_factor_is_locked'])
        || (empty($actor['two_factor_enabled']) && !demoPasswordOnlyAuthenticationAllowed($actor))) {
        throw new RuntimeException('Administrator access changed. Sign in again before creating a backup.', 403);
    }
    return $actor;
}

/** The capability is kept in the originating server-side session, never in a URL. */
function authorizeDatabaseBackupJob(mysqli $conn, array $request): array {
    $actor = databaseBackupJobActor($conn, $request);
    if (!empty($actor['platform_identity_id'])) {
        $identity = $request['platform_identity'] ?? [];
        if (!is_array($identity) || (int) ($identity['id'] ?? 0) !== (int) $actor['platform_identity_id']) throw new RuntimeException('Forbidden.', 403);
        platformCall('validate', $identity);
    }
    $state = databaseBackupJobRead((string) ($request['id'] ?? ''));
    if ($state['user_id'] !== (int) $actor['id'] || $state['auth_version'] !== (int) $actor['auth_version']
        || $state['account_key'] !== (string) ($request['account_key'] ?? '')
        || !is_string($request['token'] ?? null) || !hash_equals($state['token_hash'], hash('sha256', $request['token']))) {
        throw new RuntimeException('Forbidden.', 403);
    }
    if ($state['expires_at'] <= time()) throw new RuntimeException('This backup has expired. Create a new backup.', 410);
    return $state;
}

function databaseBackupJobWrappingKey(): string {
    return sodium_crypto_generichash('dnr-backup-job-key-v1', twoFactorEncryptionKey(), SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function enqueueDatabaseBackup(mysqli $conn, array $request, string $version): array {
    $id = (string) ($request['id'] ?? '');
    $path = databaseBackupJobPath($id);
    if (!is_string($request['token'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $request['token'])) throw new InvalidArgumentException('Invalid backup request.');
    $lock = databaseBackupJobLock(databaseBackupJobRoot() . '/queue.lock', LOCK_EX);
    $key = null;
    try {
        if (is_file($path)) return databaseBackupJobPublic(authorizeDatabaseBackupJob($conn, $request));
        foreach (glob(databaseBackupJobRoot() . '/*.json') as $file) {
            $job = databaseBackupJobRead(basename($file, '.json'));
            if (in_array($job['status'], ['queued', 'running', 'verifying'], true)) {
                throw new RuntimeException('Another database backup is already in progress. Try again after it finishes.', 409);
            }
        }
        databaseBackupCheckDiskSpace(databaseBackupJobRoot());
        $actor = authenticateDatabaseBackup($conn, $request);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = databaseBackupDeriveEncryptionKey($request['backup_password'], $salt);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        // Only the derived, short-lived key is sealed; no password or authentication code is queued.
        $sealed = base64_encode($nonce . sodium_crypto_secretbox($salt . $key, $nonce, databaseBackupJobWrappingKey()));
        $state = ['id' => $id, 'status' => 'queued', 'user_id' => (int) $actor['id'],
            'auth_version' => (int) $actor['auth_version'], 'account_key' => (string) ($request['account_key'] ?? ''),
            'token_hash' => hash('sha256', $request['token']), 'sealed_key' => $sealed,
            'application_version' => $version, 'created_at' => time(), 'updated_at' => time(),
            'expires_at' => time() + DNR_BACKUP_JOB_LIFETIME, 'size' => 0, 'plaintext_size' => 0,
            'filename' => 'dnr-database-' . gmdate('Ymd-His') . 'Z-' . substr($id, 0, 8) . '.dnrbackup',
            'message' => 'Waiting for the backup worker. You can leave this page and return later.'];
        databaseBackupJobSave($state);
        return databaseBackupJobPublic($state);
    } finally {
        if (is_string($key)) sodium_memzero($key);
        fclose($lock);
    }
}

/** Only the worker holding worker.lock may recover interrupted jobs or expire artifacts. */
function maintainDatabaseBackupJobs(): ?array {
    $queueLock = databaseBackupJobLock(databaseBackupJobRoot() . '/queue.lock', LOCK_EX);
    $next = null;
    try {
        foreach (glob(databaseBackupJobRoot() . '/*.json') as $file) {
            $state = databaseBackupJobRead(basename($file, '.json'));
            $lock = databaseBackupJobLock(databaseBackupJobPath($state['id'], '.lock'), LOCK_EX | LOCK_NB);
            if ($lock === false) continue; // A download holds the artifact until its transfer finishes.
            try {
                if (in_array($state['status'], ['running', 'verifying'], true)) {
                    $state['status'] = 'failed';
                    $state['message'] = 'The backup worker was interrupted. Create a new backup with a fresh authentication code.';
                    $state['updated_at'] = time();
                    unset($state['sealed_key']);
                    @unlink(databaseBackupJobPath($state['id'], '.partial'));
                    @unlink(databaseBackupJobPath($state['id'], '.dnrbackup'));
                    databaseBackupJobSave($state);
                }
                if ($state['expires_at'] <= time()) {
                    foreach (['.partial', '.dnrbackup', '.json.tmp', '.json'] as $suffix) @unlink(databaseBackupJobPath($state['id'], $suffix));
                } elseif ($state['status'] === 'queued' && $next === null) {
                    $next = $state;
                }
            } finally { fclose($lock); }
            if ($state['expires_at'] <= time()) @unlink(databaseBackupJobPath($state['id'], '.lock'));
        }
        // Atomic state writes can leave a temporary file after a crash. Both
        // queue.lock and worker.lock are held, so no writer can be using these.
        foreach (glob(databaseBackupJobRoot() . '/*.json.tmp') as $temporary) @unlink($temporary);
        foreach (array_merge(glob(databaseBackupJobRoot() . '/*.partial'), glob(databaseBackupJobRoot() . '/*.dnrbackup')) as $artifact) {
            $id = pathinfo($artifact, PATHINFO_FILENAME);
            if (preg_match('/\A[a-f0-9]{32}\z/D', $id) && !is_file(databaseBackupJobPath($id))) @unlink($artifact);
        }
        return $next;
    } finally { fclose($queueLock); }
}

function processDatabaseBackupJob(mysqli $conn, string $application_version): void {
    $workerLock = databaseBackupJobLock(databaseBackupJobRoot() . '/worker.lock', LOCK_EX | LOCK_NB);
    if ($workerLock === false) return;
    $databaseLock = false;
    $backupConnection = null;
    $stream = $key = $state = null;
    try {
        databaseBackupWorkerHeartbeat('idle');
        $state = maintainDatabaseBackupJobs();
        if ($state === null) return;
        $databaseLock = (int) $conn->query("SELECT GET_LOCK('dnr_database_backup_export', 0)")->fetch_row()[0] === 1;
        if (!$databaseLock) return;
        $actor = databaseBackupJobActor($conn, $state);
        if ($state['application_version'] !== $application_version) throw new RuntimeException('Release changed while the backup was queued.');
        $state['status'] = 'running';
        databaseBackupWorkerHeartbeat('running');
        $state['message'] = 'Creating and encrypting a consistent snapshot. You can leave this page and return later.';
        $state['updated_at'] = time();
        databaseBackupJobSave($state);
        $sealed = base64_decode($state['sealed_key'], true);
        if ($sealed === false || strlen($sealed) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) throw new RuntimeException('Invalid backup key.');
        $opened = sodium_crypto_secretbox_open(substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), databaseBackupJobWrappingKey());
        if ($opened === false || strlen($opened) !== SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) throw new RuntimeException('Invalid backup key.');
        $salt = substr($opened, 0, SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = substr($opened, SODIUM_CRYPTO_PWHASH_SALTBYTES);
        sodium_memzero($opened);
        // A restart fails this job rather than retrying a partial snapshot or retaining its key.
        unset($state['sealed_key']);
        databaseBackupJobSave($state);
        $partial = databaseBackupJobPath($state['id'], '.partial');
        $maximum = databaseBackupMaximumBytes();
        $stream = new DatabaseBackupEncryptedStream($partial, $key, $salt, $maximum,
            static function (int $plain, int $cipher) use (&$state): void {
                databaseBackupJobProgress($state, $plain, $cipher);
            });
        $backupConnection = databaseBackupConnection();
        createDatabaseBackup($backupConnection, $state['application_version'], $maximum, $stream->write(...));
        $backupConnection->close(); $backupConnection = null;
        $result = $stream->finish(); $stream = null;
        databaseBackupWorkerHeartbeat('verifying');
        $state['status'] = 'verifying'; $state['message'] = 'Verifying the encrypted archive before making it available.';
        $state['size'] = $result['size']; $state['plaintext_size'] = $result['plaintext_size']; $state['updated_at'] = time();
        databaseBackupJobSave($state);
        $hash = hash_init('sha256');
        decryptDatabaseBackup($partial, '', $maximum, static function (string $bytes) use ($hash, &$state): void { hash_update($hash, $bytes); databaseBackupJobProgress($state); }, $key);
        if (!hash_equals($result['plaintext_sha256'], hash_final($hash))) throw new RuntimeException('Backup verification failed.');
        databaseBackupJobActor($conn, $state);
        $cipherHash = hash_init('sha256');
        $cipherFile = fopen($partial, 'rb');
        if ($cipherFile === false) throw new RuntimeException('Unable to verify backup checksum.');
        try {
            while (!feof($cipherFile)) {
                $chunk = fread($cipherFile, 1048576);
                if ($chunk === false) throw new RuntimeException('Unable to verify backup checksum.');
                hash_update($cipherHash, $chunk);
                databaseBackupJobProgress($state);
            }
        } finally { fclose($cipherFile); }
        $state['sha256'] = hash_final($cipherHash);
        if (!recordAuditEvent($conn, ['event_category' => 'security', 'event_type' => 'database_backup_created',
            'actor_user_id' => (int) $actor['id'], 'target_user_id' => (int) $actor['id'], 'entity_type' => 'database',
            'entity_label' => 'DNR database', 'details' => sprintf('Verified encrypted backup: %d bytes; SHA-256 %s', $state['size'], $state['sha256'])])) {
            throw new RuntimeException('Unable to record the backup audit event.');
        }
        if (!rename($partial, databaseBackupJobPath($state['id'], '.dnrbackup'))) throw new RuntimeException('Unable to publish backup.');
        $state['status'] = 'ready'; $state['updated_at'] = time();
        $state['expires_at'] = time() + DNR_BACKUP_JOB_LIFETIME;
        $state['message'] = 'Your encrypted backup is verified and ready. Download it within 24 hours; you can retry the download during that time.';
        databaseBackupJobSave($state);
    } catch (Throwable $error) {
        $stream = null;
        if ($state !== null) {
            foreach (['.partial', '.dnrbackup'] as $suffix) @unlink(databaseBackupJobPath($state['id'], $suffix));
            unset($state['sealed_key']);
            $state['status'] = 'failed'; $state['updated_at'] = time();
            $state['message'] = $error instanceof DatabaseBackupCapacityException || $error instanceof DatabaseBackupStorageException
                ? $error->getMessage() : 'The backup could not be completed. Check backup service health and try again with a fresh authentication code.';
            databaseBackupJobSave($state);
        }
        applicationLog('error', 'Background database backup failed', ['exception' => get_class($error)]);
    } finally {
        if ($backupConnection instanceof mysqli) $backupConnection->close();
        if (is_string($key)) sodium_memzero($key);
        if ($databaseLock) $conn->query("DO RELEASE_LOCK('dnr_database_backup_export')");
        databaseBackupWorkerHeartbeat('idle');
        fclose($workerLock);
    }
}

function downloadDatabaseBackupJob(mysqli $conn, array $request): void {
    $id = (string) ($request['id'] ?? '');
    $lock = databaseBackupJobLock(databaseBackupJobPath($id, '.lock'), LOCK_SH);
    try {
        $state = authorizeDatabaseBackupJob($conn, $request);
        if ($state['status'] !== 'ready') throw new RuntimeException('Backup is not ready.', 409);
        $file = fopen(databaseBackupJobPath($id, '.dnrbackup'), 'rb');
        if ($file === false || fstat($file)['size'] !== $state['size']) throw new RuntimeException('Backup is unavailable.');
        try {
            $etag = '"' . $state['sha256'] . '"';
            $range = (string) ($request['range'] ?? '');
            if (!empty($request['if_range']) && $request['if_range'] !== $etag) $range = '';
            [$start, $end, $status] = databaseBackupDownloadRange($state['size'], $range);
            if (fseek($file, $start) !== 0) throw new RuntimeException('Unable to read backup.');
            http_response_code($status);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $state['filename'] . '"');
            header('Accept-Ranges: bytes'); header('ETag: ' . $etag);
            header('Content-Length: ' . ($end - $start + 1));
            if ($status === 206) header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $state['size']));
            if (!empty($request['head'])) return;
            set_time_limit(0);
            while ($start <= $end && !connection_aborted()) {
                $bytes = fread($file, min(1048576, $end - $start + 1));
                if ($bytes === false || $bytes === '') throw new RuntimeException('Unable to read backup.');
                echo $bytes; $start += strlen($bytes); flush();
            }
        } finally { fclose($file); }
    } finally { fclose($lock); }
}
