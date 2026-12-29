<?php
$h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$visitCount = static function (array $row, bool $summary = false): string {
    $min = (int) $row['min_visits'];
    $max = (int) $row['max_visits'];
    if ($min === $max) return number_format($min);
    $possible = number_format($max - $min);
    if ($summary) return number_format($min) . ' confirmed<small>' . $possible . ' more may fall inside the window</small>';
    return $min ? number_format($min) . ' confirmed<small>' . $possible . ' more possible</small>' : $possible . ' possible';
};
$isMedia = isset($mediaContext);
if ($isMedia) {
    $presentationUrl = 'media.php?id=' . (int) $mediaContext['id'];
    $editUrl = $presentationUrl . '&action=edit';
} else {
    $engagementId = (int) $presentation['engagement_id'];
    $presentationUrl = 'view_engagement.php?id=' . $engagementId . '#presentation-' . (int) $presentation['id'];
    $editUrl = 'edit_engagement.php?' . http_build_query(['id' => $engagementId, 'return_to' => $presentationUrl]) . '#presentations-container';
}
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Giving Response'), [
    'styles' => ['assets/css/style.min.css', 'assets/css/modern.min.css', 'assets/css/pages/short_links.min.css'],
]); ?>
<body>
<?php include __DIR__ . '/header.php'; ?>
<main class="container short-links-page">
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <?php if ($isMedia): ?><a href="media.php">Media</a><?php else: ?><a href="engagements.php">Engagements</a><?php endif; ?><span aria-hidden="true">/</span>
        <a href="<?php echo $h($presentationUrl); ?>"><?php echo $h($isMedia ? $mediaContext['title'] : ($presentation['event_title'] ?: 'Presentation')); ?></a><span aria-hidden="true">/</span>
        <span aria-current="page">Giving Response</span>
    </nav>
    <div class="page-heading">
        <div>
            <h1>Giving Response</h1>
            <p class="page-intro"><?= $h($isMedia ? $mediaContext['platform'] . ' · ' . $mediaContext['title'] : ($presentation['topic_title'] ?: 'Untitled Presentation')) ?> · <?= $h(($mediaContext ?? $presentation)['speaker_name']) ?> · Donate QR Code</p>
        </div>
        <a class="button-secondary" href="<?= $h($presentationUrl) ?>"><?= $isMedia ? 'Back to Post' : 'Back to Presentation' ?></a>
    </div>
    <section class="short-link-report qr-giving" aria-labelledby="giving-window-title">
        <div class="qr-giving-header">
            <div>
                <h2 id="giving-window-title"><?= $isMedia ? 'Post Giving Window' : 'Presentation Attribution' ?></h2>
                <?php if ($giving): ?>
                    <p><?= $h($presentationStart->format('M j, Y, g:i A T')) ?> – <?= $h($giving['end']->format('M j, Y, g:i A T')) ?></p>
                <?php endif; ?>
            </div>
            <form method="get" class="qr-giving-window">
                <input type="hidden" name="id" value="<?= $linkId ?>">
                <?php if (!($giving['hide_repeats'] ?? true)): ?>
                    <input type="hidden" name="hide_repeats" value="0">
                <?php endif; ?>
                <label for="giving-hours">Attribution Window</label>
                <div class="qr-giving-controls">
                    <select id="giving-hours" name="giving_hours">
                        <?php for ($hour = 1; $hour <= 48; $hour++): ?>
                            <option value="<?= $hour ?>"<?= $hour === $givingHours ? ' selected' : '' ?>><?= $hour ?> <?= $hour === 1 ? 'Hour' : 'Hours' ?></option>
                        <?php endfor; ?>
                    </select>
                    <button data-button="secondary" type="submit" class="button-primary" data-pending-reminder="qr-giving">Apply</button>
                </div>
            </form>
        </div>
        <?php if (!$giving): ?>
            <p><?= $isMedia ? 'Add the publication time to see giving activity.' : 'This presentation needs a date and start time before we can show giving activity.' ?></p>
            <?php if ($isMedia || !$presentation['is_deleted']): ?>
                <a class="button-secondary" href="<?= $h($editUrl) ?>"><?= $isMedia ? 'Edit Post' : 'Edit Presentations' ?></a>
            <?php endif; ?>
        <?php elseif ($giving['status'] === 'upcoming'): ?>
            <p>Visits and account giving will appear <?= $isMedia ? 'at publication time.' : 'once the presentation starts.' ?></p>
        <?php else: ?>
            <?php if ($giving['status'] === 'in_progress'): ?>
                <p>The window is still open. Totals include activity through <?= $h($giving['as_of']->format('M j, Y, g:i A T')) ?>.</p>
            <?php endif; ?>
            <dl class="qr-giving-metrics">
                <div><dt>Donate Link Visits</dt><dd><?= $visitCount($giving, true) ?></dd></div>
                <div><dt>Account Donors</dt><dd><?= number_format($giving['donors']) ?></dd></div>
                <div><dt>Account Donations</dt><dd><?= number_format($giving['gifts']) ?></dd></div>
                <div><dt>Account Net Giving</dt><dd><?= givingUsd($giving['cents']) ?></dd></div>
            </dl>
            <?php if ($giving['min_visits'] !== $giving['max_visits']): ?>
                <p class="field-help">Older visits were counted by hour. When the window covers only part of an hour, those visits are marked as possible.</p>
            <?php endif; ?>
        <?php endif; ?>
        <p class="field-help">The window starts at the <?= $isMedia ? 'post publication' : 'scheduled presentation' ?> time. Visits are anonymous. Account-wide giving is shown for context only.</p>
        <?php if ($giving && $giving['status'] !== 'upcoming'): ?>
            <?php require __DIR__ . '/presentation_giving_details.php'; ?>
        <?php endif; ?>
    </section>
    <a class="button-secondary" href="short_links.php?id=<?= $linkId ?>">Donate QR Code Statistics</a>
</main>
<?php
$showGeoIpCredit = !empty($giving['has_ip_locations']);
include __DIR__ . '/footer.php';
?>
</body>
</html>
