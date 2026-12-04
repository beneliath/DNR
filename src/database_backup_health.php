<?php

declare(strict_types=1);

/** Operational metadata only; never expose account data, capabilities or keys. */
function databaseBackupHealthIssues(array $heartbeat, array $jobs, int $now): array {
    $age = $now - (int) ($heartbeat['checked_at'] ?? 0);
    $active = in_array($heartbeat['phase'] ?? '', ['running', 'verifying'], true);
    if ($age < -30 || $age > ($active ? 900 : 180)) return ['Backup worker heartbeat is missing or stale'];
    $issues = []; $latest = null;
    foreach ($jobs as $job) {
        if (($job['status'] ?? '') === 'queued' && $now - (int) $job['created_at'] > 180) $issues[] = 'Backup job has waited more than three minutes';
        if (in_array($job['status'] ?? '', ['running', 'verifying'], true)
            && ($now - (int) $job['updated_at'] > 900 || $now - (int) $job['created_at'] > 21660)) $issues[] = 'Backup job progress is stalled';
        if (in_array($job['status'] ?? '', ['ready', 'failed'], true)
            && ($latest === null || $job['updated_at'] > $latest['updated_at'])) $latest = $job;
    }
    if ($latest !== null && $latest['status'] === 'failed' && $now - (int) $latest['updated_at'] < 86400) {
        $issues[] = 'The latest backup job failed; inspect Database Backup and retry after resolving the cause';
    }
    return array_values(array_unique($issues));
}
