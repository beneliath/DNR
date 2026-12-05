<?php
/**
 * Prepare the complete workspace before sending the next document. Queries in
 * shared tools or view partials must not replace the previous page with an
 * unfinished shell while normal navigation is still waiting for its data.
 * API responses, exports, and redirects return before this rendering step.
 */
$workspaceOutputLevel = ob_get_level();
ob_start();
try {
    include __DIR__ . '/' . match ($workspaceBodyTemplate) {
        'workspace' => 'workspace.php',
        'inbox' => 'inbox.php',
        'designer' => 'designer.php',
    };
    $workspaceBodyHtml = ob_get_clean();
} catch (Throwable $workspaceRenderError) {
    while (ob_get_level() > $workspaceOutputLevel) ob_end_clean();
    throw $workspaceRenderError;
}
?>
<!doctype html><html lang="en">
<?php renderPageHead($workspacePageTitle, $workspaceHeadOptions); ?>
<?= $workspaceBodyHtml ?>
</html>
