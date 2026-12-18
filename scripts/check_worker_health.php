<?php
if (PHP_SAPI !== 'cli') exit(1);
$worker = $argv[1] ?? '';
if (!in_array($worker, ['geocoder', 'mail-ingest', 'correspondence-ingest', 'mail-dispatch', 'notes-cache', 'audience-jobs', 'data-maintenance', 'document-scans', 'receipt-previews'], true)) exit(64);
$path = sys_get_temp_dir() . '/dnr-' . $worker . '-heartbeat.json';
$state = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
$maximumAge = max(60, min(3600, (int) (getenv('DNR_WORKER_HEALTH_MAX_AGE') ?: 600)));
$smtpWaiting = $worker === 'mail-dispatch' && is_array($state)
    && (int) ($state['checked_at'] ?? 0) >= time() - 30
    && (int) ($state['smtp_waiting_until'] ?? 0) > time()
    && (int) ($state['smtp_waiting_until'] ?? 0) <= time() + 30;
if (!is_array($state) || (!$smtpWaiting && (int) ($state['successful_at'] ?? 0) < time() - $maximumAge)) {
    fwrite(STDERR, "Worker has not completed a successful pass recently.\n");
    exit(1);
}
if ($worker === 'document-scans') {
    try {
        require '/var/www/html/config.php';
        require_once '/var/www/html/document_scanning_helpers.php';
        requireDocumentScannerReady($conn);
    } catch (Throwable) {
        fwrite(STDERR, "Document scanner, signatures or queue need attention.\n");
        exit(1);
    }
}
if($worker==='audience-jobs'){
    try{
        require '/var/www/html/config.php';
        require_once '/var/www/html/audience_export_jobs.php';
        requireHealthyAudienceExports($conn);
    }catch(Throwable){fwrite(STDERR,"Audience export storage or queue needs attention.\n");exit(1);}
}
echo "Worker progress is current.\n";
