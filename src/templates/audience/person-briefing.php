<dialog id="connection-briefing" class="person-briefing" aria-labelledby="briefing-title">
    <div class="dialog-heading">
        <h2 id="briefing-title"><?php audienceNavIcon('sparkles'); ?> AI Connection Briefing</h2>
        <button type="button" data-close-dialog aria-label="Close Briefing">×</button>
    </div>
    <p class="briefing-name"><?= $h($profileName ?: $contact['email']) ?></p>
    <div data-briefing-content></div>
    <p class="audience-help briefing-feedback" role="status">
        <?php include __DIR__.'/ai-thinking-dots.php'; ?>
        <span data-briefing-status></span>
    </p>
    <form method="post" action="<?= $h($url(['view'=>'contact','id'=>$id,'tab'=>'notes'])) ?>">
        <?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_note','id'=>$id]); ?>
        <input type="hidden" name="body" value="">
        <p class="audience-help" data-briefing-disclosure hidden>Review the AI summary before saving. Anyone with access to this connection’s notes can read the saved briefing.</p>
        <div class="dialog-actions">
            <button data-button="tertiary" type="button" data-close-dialog>Close</button>
            <button data-button="secondary" type="button" data-briefing-retry hidden>Try Again</button>
            <button data-button="secondary" type="button" data-briefing-copy disabled><?php audienceNavIcon('copy'); ?> Copy to Clipboard</button>
            <button type="submit" class="primary" disabled>Save as Note</button>
        </div>
    </form>
</dialog>
