<?php
// Shared clipboard, download and report actions for presentation and media links.
?>
    <div class="presentation-view-qr-grid">
        <?php foreach ($short_links as $short_link): ?>
            <?php $qr_url = 'short_link_qr.php?id=' . (int) $short_link['id']; $label = shortLinkLabel($short_link); ?>
            <div class="presentation-qr-display">
                <div class="presentation-view-asset-label"><?php echo htmlspecialchars($label); ?><?php echo $short_link['is_enabled'] ? '' : ' (Disabled)'; ?></div>
                <?php if (!empty($short_link['qr_png'])): ?>
                <button type="button" class="presentation-view-qr-button" data-copy-qr-url="<?php echo $qr_url; ?>" aria-label="Copy <?php echo htmlspecialchars($label); ?> QR Code">
                    <img src="data:image/png;base64,<?php echo base64_encode($short_link['qr_png']); ?>" alt="<?php echo htmlspecialchars($label); ?> QR code" width="160" height="160">
                    <span>Click to Copy</span>
                </button>
                <span class="presentation-qr-status" data-copy-status role="status" aria-live="polite"></span>
                <?php if (!empty($short_link['qr_url'])): ?>
                <button type="button" class="button-secondary presentation-copy-link" data-copy-qr-link="<?php echo htmlspecialchars($short_link['qr_url'], ENT_QUOTES, 'UTF-8'); ?>" aria-label="Copy <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?> QR Link" title="Copy Link">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2"/></svg>
                    <span>Copy Link</span>
                </button>
                <?php endif; ?>
                <div><a href="<?php echo $qr_url; ?>&amp;format=png&amp;download=1">PNG</a> · <a href="<?php echo $qr_url; ?>&amp;format=svg&amp;download=1">SVG</a></div>
                <?php else: ?><p>QR images awaiting setup</p><?php endif; ?>
                <div class="presentation-qr-visits" title="All-Time Tracked Visits">Tracked visits: <strong><?php echo number_format((int) $short_link['tracked_visits']); ?></strong></div>
                <a class="button-secondary" href="short_links.php?id=<?php echo (int) $short_link['id']; ?>" aria-label="<?php echo htmlspecialchars($label); ?> QR Code Statistics">Statistics</a>
                <?php if ($short_link['link_type'] === 'donation' && hasRole(['admin', 'editor'])
                    && ($short_link['media_post_id'] !== null || (int) $short_link['engagement_id'] === (int) $short_link['current_engagement_id'])):
                    $isMedia = $short_link['media_post_id'] !== null;
                    require_once dirname(__DIR__) . '/calendar_helpers.php';
                    require_once dirname(__DIR__) . '/audience_giving.php';
                    $donateStart = $isMedia
                        ? ($short_link['published_at'] ? new DateTimeImmutable($short_link['published_at'], applicationTimezone()) : null)
                        : calendarPresentationStart($short_link);
                    $donateSummary = $donateStart
                        ? shortLinkGivingContext($conn, (int) $short_link['id'], $donateStart, SHORT_LINK_GIVING_DEFAULT_HOURS)
                        : null;
                ?>
                <div class="presentation-qr-giving">
                    <span>Account net giving · <?= SHORT_LINK_GIVING_DEFAULT_HOURS ?> hours</span>
                    <?php if (!$donateSummary): ?>
                        <span><?= $isMedia ? 'Set the publication time to see totals.' : 'Set the presentation date and time to see totals.' ?></span>
                    <?php elseif ($donateSummary['status'] === 'upcoming'): ?>
                        <span><?= $isMedia ? 'Publication time hasn’t arrived.' : 'Presentation hasn’t started.' ?></span>
                    <?php else: ?>
                        <strong><?= number_format($donateSummary['gifts']) ?> <?= $donateSummary['gifts'] === 1 ? 'donation' : 'donations' ?> · <?= givingUsd($donateSummary['cents']) ?></strong>
                        <?php if ($donateSummary['status'] === 'in_progress'): ?><span>Window still open</span><?php endif; ?>
                    <?php endif; ?>
                </div>
                <a class="button-secondary" href="short_links.php?id=<?= (int) $short_link['id'] ?>&amp;giving_hours=<?= SHORT_LINK_GIVING_DEFAULT_HOURS ?>">Giving Response</a>
                <?php endif; ?>
                <?php if (($short_link_show_link_reset_action ?? false) && hasRole(['admin'])): ?>
                <a class="button-secondary presentation-stats-reset" data-admin-unlock-required href="reset_presentation_stats.php?presentation_id=<?php echo (int) $short_link_presentation_id; ?>&amp;link_id=<?php echo (int) $short_link['id']; ?>&amp;return_to=<?php echo rawurlencode($short_link_reset_return); ?>" aria-label="Reset <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?> Link Statistics">Reset Link Statistics</a>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
