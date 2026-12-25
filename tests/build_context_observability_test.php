<?php

declare(strict_types=1);

function expectBuildContextObservability(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Build-context/observability test failed: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$dockerignore = file_get_contents($root . '/.dockerignore');
$apache = file_get_contents($root . '/docker/apache-security.conf');
$ingress = file_get_contents($root . '/docker/apache-ingress.conf');
$dockerfile = file_get_contents($root . '/Dockerfile');

expectBuildContextObservability(
    is_string($dockerignore),
    '.dockerignore should be readable.'
);

expectBuildContextObservability(
    is_string($ingress)
        && str_contains(
            $ingress,
            'database_backup_download\.php'
        )
        && str_contains($ingress, 'ProxyPass "/" "http://web:80/" connectiontimeout=5 timeout=60'),
    'only database-backup requests should receive the extended reverse-proxy timeout.'
);

foreach (['var/', '.worktrees/', '.env.*', 'mattermost-plugin', 'output', 'operations-view-colon.png', 'tests'] as $excludedPath) {
    expectBuildContextObservability(
        preg_match('/^' . preg_quote($excludedPath, '/') . '$/m', $dockerignore) === 1,
        "{$excludedPath} should not be sent to application-image builds."
    );
}

expectBuildContextObservability(
    preg_match('/^migrations$/m', $dockerignore) !== 1
        && preg_match('/^\*\.sql$/m', $dockerignore) !== 1,
    'database migrations must remain available to the runtime image build.'
);

expectBuildContextObservability(
    is_string($apache)
        && str_contains($apache, 'duration_us=%D')
        && str_contains($apache, 'request_id=\"%{X-Request-ID}o\"')
        && str_contains($apache, '%m %H') && !str_contains($apache, '%U') && !str_contains($apache, 'User-Agent}i')
        && !str_contains($apache, '%q'),
    'access logs should include latency and correlation without logging query strings.'
);

expectBuildContextObservability(
    is_string($dockerfile)
        && str_contains($dockerfile, "find /usr/local/lib/php/extensions")
        && str_contains($dockerfile, 'apt-get purge -y --auto-remove'),
    'the production image should purge extension build dependencies after retaining runtime libraries.'
);

require_once $root . '/src/application_runtime.php';
$path = tempnam(sys_get_temp_dir(), 'moed-log-');
$old = ini_set('error_log', $path);
try {
    $sentinel = 'sentinel-token-1245@example.invalid';
    $_SERVER['REQUEST_URI'] = '/private/' . $sentinel . '?token=' . $sentinel;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    applicationLog('error', $sentinel, ['request_id'=>$sentinel, 'error'=>$sentinel, 'status'=>503]);
    applicationLog('warning', 'SMTP final acknowledgement', ['outcome'=>'accepted','smtp_message_id'=>$sentinel]);
    applicationLog('error', 'SES connection verification failed', ['operation'=>$sentinel, 'aws_request_id'=>$sentinel,
        'region'=>$sentinel, 'http_status'=>503, 'exception'=>$sentinel]);
    applicationLog('error', 'SES email request failed', ['operation'=>'SendEmail','lane'=>$sentinel,
        'outcome'=>$sentinel,'attempt_fingerprint'=>$sentinel,'recipient_id'=>$sentinel,'service_mail_id'=>$sentinel,
        'aws_code'=>'SensitiveProviderText','transport_exception'=>$sentinel,'transport_error'=>$sentinel,
        'endpoint_host'=>$sentinel,'connection_error'=>$sentinel,'curl_errno'=>$sentinel,'ssl_verify_result'=>-1,
        'namelookup_time'=>INF,'connect_time'=>NAN,'appconnect_time'=>-0.5,'total_time'=>$sentinel,
        'starttransfer_time'=>[$sentinel],'size_upload'=>$sentinel,'size_download'=>-1]);
    $lines = file_get_contents($path);
    expectBuildContextObservability(!str_contains($lines, $sentinel)
        && !str_contains($lines, 'SensitiveProviderText') && !str_contains($lines, 'ssl_verify_result')
        && !str_contains($lines, 'appconnect_time') && !str_contains($lines, 'size_download')
        && substr_count($lines, applicationRequestId()) === 4
        && str_contains($lines, 'ses.failed')
        && str_contains($lines, 'smtp.final_ack') && str_contains($lines, '"status":503'),
        'Application and worker logs retain correlation and suppress raw diagnostics.');
    expectBuildContextObservability(str_contains(file_get_contents($root.'/docker-compose.yaml'),
        'max-size: "10m", max-file: "5"'), 'Bound container logs.');
} finally {
    ini_set('error_log', $old);
    unlink($path);
}
echo "Build-context and observability tests passed.\n";
