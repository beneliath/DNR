<?php

declare(strict_types=1);

require_once __DIR__ . '/deployment_notice_helpers.php';

http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('Retry-After: 30');
header('X-Content-Type-Options: nosniff');

$status = deploymentNoticeStatus();
$notice = $status['notice'];
$now = $status['server_now'];
$deploying = ($notice['phase'] ?? null) === 'deploying';
$failed = ($notice['phase'] ?? null) === 'failed';
$expected = $deploying && isset($notice['expected_back_at']) ? (float) $notice['expected_back_at'] : null;
$remaining = $expected === null ? null : max(0, (int) ceil($expected - $now));
$timeLabel = $expected === null ? null : (new DateTimeImmutable('@' . (int) $expected))
    ->setTimezone(new DateTimeZone('America/Chicago'))->format('g:i A T');
$forwardedPrefix = $_SERVER['HTTP_X_FORWARDED_PREFIX'] ?? '';
$assetPrefix = is_string($forwardedPrefix) && preg_match('/\A\/a\/[a-z][a-z0-9-]{2,63}\z/', $forwardedPrefix) === 1
    ? $forwardedPrefix : '';
$timerVersion = substr(hash_file('sha256', __DIR__ . '/assets/js/maintenance-timer.js'), 0, 12);
// Ingress and the maintenance guard have only the static asset bundle. Inline
// the scene and controls so they never need a request to the offline app.
$assets = is_file(__DIR__ . '/assets/js/page-loading.min.js') ? __DIR__ . '/assets' : '/opt/dnr/account-assets';
$maintenanceNonce ??= function_exists('contentSecurityPolicyNonce') ? contentSecurityPolicyNonce() : null;
$nonceAttribute = isset($maintenanceNonce) ? ' nonce="' . htmlspecialchars($maintenanceNonce, ENT_QUOTES, 'UTF-8') . '"' : '';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Temporarily Unavailable</title>
    <script<?= $nonceAttribute ?>>
        <?php readfile($assets . '/js/page-loading.min.js'); ?>
        <?php readfile($assets . '/js/account-context.min.js'); ?>
        <?php readfile($assets . '/js/theme-init.min.js'); ?>
    </script>
    <style>
        <?php readfile($assets . '/css/page-loading.min.css'); ?>
        <?php readfile($assets . '/css/pages/maintenance.min.css'); ?>
    </style>
</head>
<body>
<div class="auth-scene maintenance-art"><?php readfile($assets . '/landscape.svg'); ?></div>
<button type="button" class="auth-theme-toggle" data-theme-toggle aria-label="Switch to Dark Theme">
  <svg class="theme-icon-light" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.66 6.34l1.41-1.41"/></svg>
  <svg class="theme-icon-dark" aria-hidden="true" viewBox="0 0 24 24"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/></svg>
</button>
<main aria-labelledby="heading" data-maintenance-page
      data-status-url="<?= htmlspecialchars($assetPrefix . '/deployment_status.php', ENT_QUOTES, 'UTF-8') ?>"
      data-ready-url="<?= htmlspecialchars($assetPrefix . '/ready.php', ENT_QUOTES, 'UTF-8') ?>"
      data-wait-for-deployment="<?= $deploying || $failed ? 'true' : 'false' ?>">
    <div class="maintenance-banner" role="img" aria-label="Clock and Workspace Illustration">
        <?php readfile($assets . '/maintenance-illustration.svg'); ?>
    </div>
    <h1 id="heading"><?= $failed ? 'Maintenance Is Taking Longer Than Expected' : 'Temporarily Unavailable' ?></h1>
    <?php if ($deploying): ?>
        <p>We’re updating your workspace.</p>
        <?php if ($remaining !== null): ?>
            <div class="estimate">
                <div class="timer<?= $remaining === 0 ? ' timer-expired' : '' ?>" role="timer"
                     aria-label="<?= $remaining === 0 ? 'Estimated Return Time Has Passed' : 'Estimated Time Until Service Returns' ?>"
                     data-maintenance-timer data-remaining-seconds="<?= $remaining ?>"><?= sprintf('%d:%02d:%02d', intdiv($remaining, 3600), intdiv($remaining % 3600, 60), $remaining % 60) ?></div>
                <p role="status" data-maintenance-estimate><?= $remaining === 0 ? 'The estimate has passed. Please check back soon.' : 'Estimated Return: ' . htmlspecialchars($timeLabel, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        <?php endif; ?>
    <?php elseif ($failed): ?>
        <p>We’re working to restore service.</p>
    <?php else: ?>
        <p>We can’t connect to the service right now.</p>
    <?php endif; ?>
    <p class="recovery">
        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M20 5v5h-5M4 19v-5h5M20 10a8.25 8.25 0 0 0-15-3M4 14a8.25 8.25 0 0 0 15 3"/>
        </svg>
        This page will reopen automatically.
    </p>
    <noscript><p>Refresh this page to check whether service has returned.</p></noscript>
</main>
<script<?= $nonceAttribute ?>>
    <?php readfile($assets . '/js/landscape.min.js'); ?>
    <?php readfile($assets . '/js/theme.min.js'); ?>
</script>
<script defer src="<?= htmlspecialchars($assetPrefix . '/assets/js/maintenance-timer.js?v=' . $timerVersion, ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
