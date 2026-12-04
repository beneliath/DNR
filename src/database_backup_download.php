<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/two_factor_helpers.php';
require_once __DIR__ . '/database_backup_client.php';
startSecureSession();
requireAdmin();
if (accountIsPrimary() && !isSuperAdmin()) { http_response_code(403); exit('Forbidden.'); }
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) { http_response_code(405); exit; }
$id = is_string($_GET['job'] ?? null) ? $_GET['job'] : '';
$job = $_SESSION['database_backup_jobs'][$id] ?? null;
$actor = fetchAuthenticationUserById($conn, (int) $_SESSION['user_id']);
if (!is_array($job) || !$actor) { http_response_code(404); exit('This backup is unavailable. Return to Database Backup to create a new one.'); }
$request = ['operation' => 'download', 'id' => $id, 'token' => $job['token'],
    'user_id' => (int) $actor['id'], 'auth_version' => (int) $actor['auth_version'],
    'platform_identity' => platformIdentityPayload(), 'range' => $_SERVER['HTTP_RANGE'] ?? '',
    'if_range' => $_SERVER['HTTP_IF_RANGE'] ?? '', 'head' => $_SERVER['REQUEST_METHOD'] === 'HEAD'];
releaseApplicationSessionLock();
set_time_limit(0);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
        $job = requestDatabaseBackupJob(array_replace($request, ['operation' => 'status']));
        if ($job['status'] !== 'ready') throw new RuntimeException('Backup is not ready.', 409);
        $etag = '"' . $job['sha256'] . '"';
        $range = $request['if_range'] !== '' && $request['if_range'] !== $etag ? '' : $request['range'];
        [$start, $end, $status] = databaseBackupDownloadRange($job['size'], $range);
        $headers = ['content-type' => 'application/octet-stream', 'content-disposition' => 'attachment; filename="' . $job['filename'] . '"',
            'content-length' => (string) ($end - $start + 1), 'accept-ranges' => 'bytes', 'etag' => $etag];
        if ($status === 206) $headers['content-range'] = sprintf('bytes %d-%d/%d', $start, $end, $job['size']);
        databaseBackupForwardDownloadHeaders($status, $headers);
    } else {
        requestDatabaseBackupJob($request, true);
    }
} catch (Throwable $error) {
    applicationLog('warning', 'Encrypted backup download interrupted');
    if (!headers_sent()) {
        http_response_code(in_array($error->getCode(), [403, 404, 409, 410, 416], true) ? $error->getCode() : 503);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'The backup download is unavailable or interrupted. Return to Database Backup to check progress and retry.';
    }
}
