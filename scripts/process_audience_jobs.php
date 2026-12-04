<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once '/var/www/html/config.php';
require_once '/var/www/html/audience_job_worker.php';
require_once '/var/www/html/worker_health_helpers.php';
require_once '/var/www/html/audience_export_jobs.php';
require_once '/var/www/html/audience_subsplash_worker.php';

$loop = in_array('--loop', $argv, true);
$lastCleanup=0;
do {
    try {
        $batches = processAudienceJobs($conn);
        $batches += processAudienceExportArchives($conn);
        $batches += processSubsplashSync($conn);
        if(time()-$lastCleanup>=60){pruneAudienceExportArchives($conn);$lastCleanup=time();}
        recordWorkerHeartbeat('audience-jobs', true);
    } catch (Throwable $error) {
        applicationLog('error', 'Audience job worker failed', ['error' => $error->getMessage()]);
        recordWorkerHeartbeat('audience-jobs', false);
        exit(1); // The supervisor supplies a fresh database connection.
    }
    if ($loop) usleep($batches > 0 ? 100000 : 2000000);
} while ($loop);
