<?php if (!followUpTaskNeedsFinancialCloseout($completion_task)): ?>
    <form method="post" action="tasks.php">
        <?= csrfInput() ?>
        <input type="hidden" name="action" value="set_status">
        <input type="hidden" name="status" value="completed">
        <input type="hidden" name="task_id" value="<?= (int) $completion_task['id'] ?>">
        <input type="hidden" name="task_version" value="<?= htmlspecialchars($completion_task['updated_at'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($completion_task_return_to, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" class="action-button action-icon-button complete-button" aria-label="Complete Task" title="Complete" data-tooltip="Complete"><?= actionIconSvg('complete') ?></button>
    </form>
<?php elseif (!empty($completion_task['engagement_id'])): ?>
    <a href="view_engagement.php?id=<?= (int) $completion_task['engagement_id'] ?>#financial-closeout"
       class="action-button action-icon-button view-button" aria-label="View Financial Closeout"
       title="View Financial Closeout" data-tooltip="View Financial Closeout"><?= actionIconSvg('view') ?></a>
<?php endif; ?>
