<?php
// Internal exporter only; the normal web pool has no full-schema credentials or job volume.
declare(strict_types=1);
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: '/var/www/html') . '/bootstrap.php';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: '/var/www/html') . '/database_backup_jobs.php';
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/export.php') {
        http_response_code(404); exit;
    }
    $body = file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($body) > 16384) throw new InvalidArgumentException('Backup request is too large.');
    $request = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($request)) throw new InvalidArgumentException('Invalid backup request.');
    if (($request['operation'] ?? '') === 'download') {
        downloadDatabaseBackupJob($conn, $request);
    } else {
        ignore_user_abort(true); // Complete enqueue even if its short acknowledgment is lost.
        set_time_limit(30);
        $result = match ($request['operation'] ?? '') {
            'start' => enqueueDatabaseBackup($conn, $request, APP_VERSION),
            'status' => databaseBackupJobPublic(authorizeDatabaseBackupJob($conn, $request)),
            default => throw new InvalidArgumentException('Invalid backup operation.'),
        };
        header('Content-Type: application/json');
        echo json_encode($result, JSON_THROW_ON_ERROR);
    }
} catch (Throwable $exception) {
    $status = in_array($exception->getCode(), [403, 404, 409, 410, 413, 416], true) ? $exception->getCode() : 503;
    if ($exception instanceof InvalidArgumentException || $exception instanceof JsonException) $status = 400;
    applicationLog('error', 'Isolated database backup request failed', ['status' => $status]);
    // A truncated transfer stays truncated; never append a JSON error to an archive.
    if (headers_sent()) exit;
    header_remove('Content-Length'); header_remove('Content-Disposition'); header_remove('Content-Range');
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => match ($status) {
        403 => 'Administrator access or authentication was not accepted. Sign in again or use a fresh authentication code.',
        404, 410 => 'This backup has expired or is unavailable. Create a new backup.',
        409 => 'Another database backup is already in progress, or the requested backup is not ready.',
        413 => $exception->getMessage(),
        416 => 'The requested download range is unavailable.',
        default => $exception instanceof DatabaseBackupStorageException ? $exception->getMessage()
            : 'The backup service is unavailable. Check its health and try again.',
    }]);
}
