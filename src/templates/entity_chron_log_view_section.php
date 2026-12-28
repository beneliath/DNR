<section class="detail-group chron-log-section" id="chron-log"<?php if (!empty($chron_tab_id)): ?> role="tabpanel" aria-labelledby="<?php echo htmlspecialchars($chron_tab_id, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>>
    <div class="chron-log-heading">
        <div>
            <h2>Activity</h2>
            <p><?php echo htmlspecialchars(
                $chron_log_description
                    ?? "Communication history for this {$chron_entity_label} only. Entries are shown newest first.",
                ENT_QUOTES,
                'UTF-8'
            ); ?></p>
        </div>
        <?php if ($archived_chron_count > 0 && canArchiveEntries($user_role) && ($chron_can_restore ?? true)): ?>
            <a href="<?php echo htmlspecialchars($chron_restore_url, ENT_QUOTES, 'UTF-8'); ?>" class="restore-button">Restore Archived Entries (<?php echo $archived_chron_count; ?>)</a>
        <?php endif; ?>
    </div>

    <?php include __DIR__ . '/record_add_note.php'; ?>
    <?php renderPagination($chron_entry_count, $chron_page, $chron_page_size, ($chron_view_url) . '#chron-log', 'entries', 'Chron log pages', 'chron_page', 'chron_per_page'); ?>
    <div class="chron-entry-list">
        <?php foreach ($chron_entries as $chron_entry): ?>
            <?php
            $created_timestamp = chronLogTimestampDetails($chron_entry['created_at']);
            $updated_timestamp = chronLogTimestampDetails($chron_entry['updated_at']);
            $entry_author = $chron_entry['created_by_username'] ?: 'System';
            $was_edited = (string) $chron_entry['updated_at'] !== (string) $chron_entry['created_at'];
            ?>
            <article class="chron-entry-card" id="chron-log-entry-<?= (int) $chron_entry['id'] ?>">
                <div class="chron-entry-meta">
                    <div>
                        <time datetime="<?php echo htmlspecialchars($created_timestamp['iso'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($created_timestamp['display'], ENT_QUOTES, 'UTF-8'); ?></time>
                        <span>by <?php echo htmlspecialchars($entry_author, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <?php if ($was_edited): ?>
                        <small>Last updated <time datetime="<?php echo htmlspecialchars($updated_timestamp['iso'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($updated_timestamp['display'], ENT_QUOTES, 'UTF-8'); ?></time><?php if (!empty($chron_entry['updated_by_username'])): ?> by <?php echo htmlspecialchars($chron_entry['updated_by_username'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?></small>
                    <?php endif; ?>
                    <?php if (!empty($chron_entry['inbound_email_message_id']) && canArchiveEntries($user_role)): ?>
                        <small><a href="inbound_mail.php?status=all&amp;id=<?php echo (int) $chron_entry['inbound_email_message_id']; ?>">View Source Email</a></small>
                    <?php endif; ?>
                    <?php if (!empty($chron_entry['outbound_email_message_id'])): ?>
                        <small><a href="outbound_mail.php?id=<?php echo (int) $chron_entry['outbound_email_message_id']; ?>">View Outbound Message</a></small>
                    <?php endif; ?>
                </div>
                <div class="chron-entry-text"><?php echo renderChronLogEntryHtml($chron_entry['entry_text']); ?></div>
            </article>
        <?php endforeach; ?>
        <?php if (!$chron_entries): ?>
            <p class="chron-empty-state">No Chron Log Entries have been added for this <?php echo htmlspecialchars($chron_entity_label, ENT_QUOTES, 'UTF-8'); ?> yet.</p>
        <?php endif; ?>
    </div>

    <?php renderPagination($chron_entry_count, $chron_page, $chron_page_size, ($chron_view_url) . '#chron-log', 'entries', 'Chron log pages', 'chron_page', 'chron_per_page'); ?>
</section>
