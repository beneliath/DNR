<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/file_storage_maintenance_helpers.php';
require_once '/var/www/html/presentation_chunk_helpers.php';
if (getenv('MYSQL_USER') === 'dnrfilemonitor' && in_array('--prune', $argv, true)) {
    fwrite(STDERR, "Pruning requires the maintenance job.\n");
    exit(1);
}
try {
    cleanupPresentationChunks();
    $result = in_array('--prune', $argv, true)
        ? prunePersistentFiles($conn, in_array('--apply', $argv, true))
        : checkPersistentStorageBatch($conn);
    if (getenv('MYSQL_USER') === 'dnrfilemonitor') {
        // Health details stay in the private status file. Do not persist file keys in Docker logs.
        $result = ['error_count'=>count($result['errors'] ?? []), 'free_bytes'=>$result['free_bytes'] ?? null];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $exception) {
    applicationLog('error', 'File storage maintenance failed');
    exit(1);
}
