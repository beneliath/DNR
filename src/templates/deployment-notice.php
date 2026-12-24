<?php if (!empty($_SESSION['user_id'])): ?>
<section class="deployment-notice-banner" data-deployment-notice data-status-url="deployment_status.php" aria-label="Deployment Notice" hidden>
    <strong class="deployment-notice-heading">
        <span data-deployment-label role="status" aria-live="polite"><span data-deployment-title></span>:</span>
        <span data-deployment-countdown hidden><span data-deployment-timer role="timer" aria-live="off"></span> ...</span>
    </strong>
    <span data-deployment-detail></span>
</section>
<?php renderScript('assets/js/deployment-notice.min.js'); ?>
<?php endif; ?>
