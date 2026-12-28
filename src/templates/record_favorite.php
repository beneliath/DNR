<?php if ($record_ref !== null && !empty($_SESSION['user_id'])): ?>
<button type="button" disabled class="record-favorite" data-record-ref="<?= htmlspecialchars($record_ref) ?>"
        data-record-user="<?= htmlspecialchars(currentAccountKey() . ':' . (int) $_SESSION['user_id']) ?>"
        aria-pressed="false" aria-label="Favorite Record">☆ Favorite</button>
<?php renderScript('assets/js/record-shortcuts.min.js'); ?>
<?php endif; ?>
