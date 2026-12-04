<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$source = getenv('DNR_TEST_SOURCE_DIR') ?: '/var/www/html';
require_once $source . '/database_backup_health.php';
try {
    $pid = trim((string) @file_get_contents('/var/run/apache2/backup-worker.pid'));
    if (!ctype_digit($pid) || !is_dir('/proc/' . $pid)) throw new RuntimeException('Backup worker process is unavailable');
    $root = (string) (getenv('DNR_DATABASE_BACKUP_JOB_PATH') ?: '/var/lib/dnr/backups');
    $heartbeat = json_decode((string) @file_get_contents($root . '/worker-health'), true);
    $jobs = [];
    foreach (glob($root . '/*.json') as $path) {
        $job = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($job)) throw new RuntimeException('Backup job status is unreadable');
        $jobs[] = $job;
    }
    $issues = databaseBackupHealthIssues(is_array($heartbeat) ? $heartbeat : [], $jobs, time());
    if ($issues) throw new RuntimeException(implode('; ', $issues));
    @file_get_contents('http://127.0.0.1/export.php', false, stream_context_create(['http' => ['timeout' => 2]]));
    if (!str_contains($http_response_header[0] ?? '', '404')) throw new RuntimeException('Backup API is unavailable');
    echo "Backup API and worker are healthy; no overdue, stalled, or failed latest job.\n";
} catch (Throwable $error) {
    // All messages below describe operational state only.
    fwrite(STDERR, $error instanceof JsonException ? "Backup status is unreadable\n" : $error->getMessage() . "\n");
    exit(1);
}
