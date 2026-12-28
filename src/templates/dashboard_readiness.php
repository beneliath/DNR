<?php if ($issues): ?>
<div class="dashboard-readiness-links">
    <span>Still needed:</span>
    <?php foreach ($issues as $issue):
        $action = dashboardReadinessAction((int) $engagement['id'], $issue, $can_manage, $readiness_return);
    ?>
        <a href="<?= htmlspecialchars($action['href'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($action['label']) ?><span class="visually-hidden"> for <?= htmlspecialchars(dashboardEngagementLabel($engagement)) ?></span></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>
