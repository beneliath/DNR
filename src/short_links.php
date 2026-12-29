<?php

declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/media_helpers.php';
startSecureSession();
requireLogin();
if (!hasRole(['admin', 'editor', 'reviewer'])) { http_response_code(403); exit; }
$conn = applicationDatabaseConnection();
$canEdit = hasRole(['admin', 'editor']);
if (isset($_GET['giving_hours'])) {
    if (!$canEdit) { http_response_code(403); exit('Forbidden.'); }
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) { http_response_code(405); exit; }
    $linkId = \Dnr\Http\RequestInput::positiveInt($_GET, 'id');
    $givingHours = \Dnr\Http\RequestInput::positiveInt($_GET, 'giving_hours');
    if (!$linkId || !$givingHours || $givingHours > 48) {
        http_response_code(400);
        exit('Select a Donate link and an attribution window of 1 to 48 hours.');
    }
    header('Cache-Control: no-store');
    generateCsrfToken();
    releaseApplicationSessionLock();
    require_once __DIR__ . '/audience_giving.php';
    require_once __DIR__ . '/calendar_helpers.php';
    $presentation = $conn->execute_query("SELECT p.id, p.topic_title, p.presentation_date, p.presentation_time,
        e.id AS engagement_id, e.event_title, e.is_deleted, s.name AS speaker_name
        FROM short_links l JOIN presentations p ON p.id=l.presentation_id
            AND p.speaker_id=l.speaker_id AND p.engagement_id=l.engagement_id
        JOIN engagements e ON e.id=p.engagement_id JOIN speakers s ON s.id=p.speaker_id
        WHERE l.id=? AND l.link_type='donation'", [$linkId])->fetch_assoc();
    if (!$presentation) {
        $mediaContext = $conn->execute_query("SELECT m.*, s.name AS speaker_name
            FROM short_links l JOIN media_posts m ON m.id=l.media_post_id
            JOIN speakers s ON s.id=m.speaker_id WHERE l.id=? AND l.link_type='donation'", [$linkId])->fetch_assoc();
        if (!$mediaContext) { http_response_code(404); exit('Donate link not found.'); }
        $presentationStart = $mediaContext['published_at'] ? new DateTimeImmutable($mediaContext['published_at'], applicationTimezone()) : null;
    } else {
        $presentationStart = calendarPresentationStart($presentation);
    }
    $giving = null;
    if ($presentationStart) {
        // Keep totals and both lists on the same snapshot during a sync.
        $conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        try {
            $giving = shortLinkGivingContext($conn, $linkId, $presentationStart, $givingHours, $_GET);
        } finally {
            $conn->commit();
        }
    }
    require __DIR__ . '/templates/presentation_giving.php';
    return;
}
$error = '';
$message = '';
$filters = [];
$where = ['1 = 1'];
foreach (['engagement_id', 'presentation_id', 'media_post_id', 'speaker_id', 'id'] as $column) {
    $id = \Dnr\Http\RequestInput::positiveInt($_GET, $column);
    if ($id !== null) { $filters[$column] = $id; $where[] = 'l.' . $column . ' = ' . $id; }
    elseif (isset($_GET[$column]) && $_GET[$column] !== '') { http_response_code(400); exit('Invalid filter.'); }
}
$showSourceFilter = !array_intersect_key($filters, array_flip(['engagement_id', 'presentation_id', 'media_post_id', 'id']));
$source = $_GET['source'] ?? 'both';
if (!in_array($source, ['both', 'presentations', 'media'], true)
    || (isset($filters['media_post_id']) && (isset($filters['presentation_id']) || isset($filters['engagement_id'])))) {
    http_response_code(400);
    exit('Invalid statistics source.');
}
if ($showSourceFilter && $source !== 'both') {
    $where[] = $source === 'media' ? 'l.media_post_id IS NOT NULL' : 'l.presentation_id IS NOT NULL';
    $filters['source'] = $source;
}
$mediaContext = null;
if (isset($filters['media_post_id'])) {
    $mediaContext = mediaPost($conn, $filters['media_post_id']);
    if (!$mediaContext) { http_response_code(404); exit('Media post not found.'); }
}
$type = \Dnr\Http\RequestInput::string($_GET, 'type');
if ($type !== '') {
    if (!isset(SHORT_LINK_TYPES[$type])) { http_response_code(400); exit('Invalid link type.'); }
    $where[] = "l.link_type = '" . $type . "'";
    $filters['type'] = $type;
}
$from = \Dnr\Http\RequestInput::string($_GET, 'from', applicationBusinessDateOffset(-29));
$to = \Dnr\Http\RequestInput::string($_GET, 'to', applicationBusinessDate());
try { [$start, $end] = shortLinkStatsDates($from, $to); }
catch (InvalidArgumentException $exception) { http_response_code(400); exit(htmlspecialchars($exception->getMessage())); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) { http_response_code(403); exit('Forbidden.'); }
    requireValidCsrfToken();
    try {
        if (isset($_POST['generate']) && isset($filters['presentation_id'])) {
            $conn->begin_transaction();
            $stmt = $conn->prepare('SELECT id FROM presentations WHERE id = ? FOR UPDATE');
            $stmt->bind_param('i', $filters['presentation_id']);
            $stmt->execute();
            if (!$stmt->get_result()->fetch_assoc()) throw new InvalidArgumentException('Presentation not found.');
            ensurePresentationShortLinks($conn, $filters['presentation_id']);
            $conn->commit();
        } else {
            $id = \Dnr\Http\RequestInput::positiveInt($_POST, 'link_id');
            $version = \Dnr\Http\RequestInput::positiveInt($_POST, 'version');
            if ($id === null || $version === null) throw new InvalidArgumentException('Invalid link.');
            updateShortLink($conn, $id, $version, \Dnr\Http\RequestInput::string($_POST, 'target_url'), isset($_POST['is_enabled']));
        }
        header('Location: short_links.php?' . http_build_query($filters + ['from' => $from, 'to' => $to, 'saved' => 1]));
        exit;
    } catch (Throwable $exception) {
        $conn->rollback();
        $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to save this link. Try again.';
        if (!$exception instanceof InvalidArgumentException) applicationLog('error', 'Short link update failed', ['error' => $exception->getMessage()]);
    }
}
if (isset($_GET['saved'])) $message = 'Links saved. Existing QR codes remain valid.';
if (isset($filters['presentation_id']) && ($_SESSION['_presentation_stats_reset'] ?? null) === $filters['presentation_id']) {
    $message = 'Presentation statistics reset to zero. New visits will be counted from now on.';
    unset($_SESSION['_presentation_stats_reset']);
}
if (isset($filters['id']) && ($_SESSION['_link_stats_reset'] ?? null) === $filters['id']) {
    $message = 'Link statistics reset to zero. New visits will be counted from now on.';
    unset($_SESSION['_link_stats_reset']);
}
// Persist flash changes and CSRF before slow reads release this user's session.
generateCsrfToken();
releaseApplicationSessionLock();

$whereSql = implode(' AND ', $where);
$stats = shortLinkStats($conn, $whereSql, $start, $end);
$report = shortLinkReportData($stats, $start, $end);
$isSingleLink = isset($filters['id']);
$isSpeakerReport = $showSourceFilter && isset($filters['speaker_id']);
$reportTitle = match (true) {
    $isSingleLink => 'QR Code Statistics',
    $mediaContext !== null => 'Post Statistics',
    isset($filters['presentation_id']) => 'Presentation Statistics',
    isset($filters['engagement_id']) => 'Event Statistics',
    $isSpeakerReport => 'Speaker Statistics',
    default => 'QR Codes & Statistics',
};
$showLinkCards = !$isSpeakerReport;
$page = $isSingleLink ? 1 : max(1, min(1000000, (int) (\Dnr\Http\RequestInput::positiveInt($_GET, 'page') ?? 1)));
$offset = ($page - 1) * 50;
$linkCount = (int) $conn->query("SELECT COUNT(*) AS total FROM short_links l WHERE $whereSql")->fetch_assoc()['total'];
$links = [];
if ($showLinkCards) {
    $stmt = $conn->prepare("SELECT l.*, q.encoded_url AS qr_url, q.png AS qr_png,
    s.name AS speaker_name, p.topic_title, p.speaker_id AS current_speaker_id, p.engagement_id AS current_engagement_id,
    m.platform, m.title AS media_title,
    e.event_title, (SELECT COALESCE(SUM(v.visits), 0) FROM short_link_report_stats v
        WHERE v.link_id = l.id AND v.visit_hour >= ? AND v.visit_hour < ?) AS visits,
    EXISTS(SELECT 1 FROM presentation_notes n WHERE n.presentation_id = l.presentation_id AND n.speaker_id = l.speaker_id AND (n.storage_key IS NOT NULL OR n.pdf IS NOT NULL)) AS has_notes,
    EXISTS(SELECT 1 FROM presentation_slidedecks d WHERE d.presentation_id = l.presentation_id AND d.speaker_id = l.speaker_id AND d.storage_key IS NOT NULL) AS has_slidedeck
    FROM short_links l JOIN speakers s ON s.id = l.speaker_id LEFT JOIN presentations p ON p.id = l.presentation_id
    LEFT JOIN engagements e ON e.id = l.engagement_id LEFT JOIN media_posts m ON m.id=l.media_post_id
    LEFT JOIN short_link_qr_images q ON q.link_id = l.id
    WHERE $whereSql ORDER BY l.engagement_id DESC, l.presentation_id DESC, l.id LIMIT 50 OFFSET $offset");
    $stmt->bind_param('ss', $start, $end);
    $stmt->execute();
    $links = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
$speakers = fetchSpeakerOptions($conn);
$selectedSpeaker = isset($filters['speaker_id']) ? fetchSpeaker($conn, $filters['speaker_id']) : null;
$h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$activeLink = $isSingleLink ? ($links[0] ?? null) : null;
$clearFiltersUrl = 'short_links.php' . ($isSingleLink ? '?id=' . $filters['id']
    : (isset($filters['presentation_id']) ? '?presentation_id=' . $filters['presentation_id'] : ''));
if ($activeLink && $activeLink['media_post_id']) $mediaContext = mediaPost($conn, (int) $activeLink['media_post_id']);
if (!$isSingleLink && $mediaContext) $clearFiltersUrl = 'short_links.php?media_post_id=' . $mediaContext['id'];
if ($isSpeakerReport) $clearFiltersUrl = 'short_links.php?speaker_id=' . $filters['speaker_id'];
$presentationContext = null;
$context = '';
if ($activeLink) $reportTitle = shortLinkLabel($activeLink) . ' QR Code Statistics';
if ($mediaContext) {
    $context = $mediaContext['title'] . ' · ' . $mediaContext['platform'] . ' · ' . $mediaContext['speaker_name'];
} elseif ($activeLink) {
    $context = ($activeLink['topic_title'] ?: 'Untitled Presentation') . ' · ' . $activeLink['speaker_name'];
} elseif (isset($filters['presentation_id'])) {
    $stmt = $conn->prepare('SELECT p.id, p.topic_title, p.engagement_id, e.event_title, s.name AS speaker_name
        FROM presentations p JOIN engagements e ON e.id = p.engagement_id
        JOIN speakers s ON s.id = p.speaker_id WHERE p.id = ?');
    $stmt->bind_param('i', $filters['presentation_id']); $stmt->execute();
    $presentationContext = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$presentationContext) { http_response_code(404); exit('Presentation not found.'); }
    $context = ($presentationContext['topic_title'] ?: 'Untitled Presentation') . ' · ' . $presentationContext['speaker_name'];
} elseif (isset($filters['engagement_id'])) {
    $stmt = $conn->prepare('SELECT event_title FROM engagements WHERE id = ?');
    $stmt->bind_param('i', $filters['engagement_id']); $stmt->execute();
    $context = (string) ($stmt->get_result()->fetch_assoc()['event_title'] ?? '');
} elseif (isset($filters['speaker_id'])) {
    $context = (string) ($speakers[$filters['speaker_id']]['name'] ?? '');
}
$mediaOnly = $mediaContext || ($showSourceFilter && $source === 'media');
$intro = match (true) {
    $presentationContext !== null => 'Combined activity across this presentation’s QR codes.',
    $mediaContext !== null => $isSingleLink ? 'Visits to this post’s link and QR code.' : 'Combined activity across this post’s links and QR codes.',
    $showSourceFilter => 'Track visits to speaker links and QR codes.',
    default => 'Track presentation links and share speaker resources.',
};
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle($reportTitle), [
    'styles' => ['assets/css/style.min.css', 'assets/css/modern.min.css', 'assets/css/pages/short_links.min.css'],
    'scripts' => ['assets/js/short-link-stats.min.js'],
]); ?>
<body>
<?php include 'templates/header.php'; ?>
<main class="container short-links-page">
    <?php if ($isSpeakerReport): ?>
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="speakers.php">Speakers</a><span aria-hidden="true">/</span>
            <?php if ($context !== ''): ?>
                <a href="view_speaker.php?id=<?php echo (int) $filters['speaker_id']; ?>"><?php echo $h($context); ?></a><span aria-hidden="true">/</span>
            <?php endif; ?>
            <span aria-current="page"><?php echo $h($reportTitle); ?></span>
        </nav>
    <?php elseif ($mediaContext): ?>
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="media.php">Media</a><span aria-hidden="true">/</span>
            <a href="media.php?id=<?php echo (int) $mediaContext['id']; ?>"><?php echo $h($mediaContext['title']); ?></a><span aria-hidden="true">/</span>
            <span aria-current="page"><?php echo $h($reportTitle); ?></span>
        </nav>
    <?php elseif ($activeLink !== null): ?>
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="engagements.php">Engagements</a><span aria-hidden="true">/</span>
            <a href="view_engagement.php?id=<?php echo (int) $activeLink['engagement_id']; ?>"><?php echo $h($activeLink['event_title']); ?></a><span aria-hidden="true">/</span>
            <a href="view_engagement.php?id=<?php echo (int) $activeLink['engagement_id']; ?>#engagement-presentations"><?php echo $h($activeLink['topic_title'] ?: 'Untitled Presentation'); ?></a><span aria-hidden="true">/</span>
            <span aria-current="page"><?php echo $h($reportTitle); ?></span>
        </nav>
    <?php elseif ($presentationContext !== null): ?>
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="engagements.php">Engagements</a><span aria-hidden="true">/</span>
            <a href="view_engagement.php?id=<?php echo (int) $presentationContext['engagement_id']; ?>"><?php echo $h($presentationContext['event_title']); ?></a><span aria-hidden="true">/</span>
            <a href="view_engagement.php?id=<?php echo (int) $presentationContext['engagement_id']; ?>#presentation-<?php echo (int) $presentationContext['id']; ?>"><?php echo $h($presentationContext['topic_title'] ?: 'Untitled Presentation'); ?></a><span aria-hidden="true">/</span>
            <span aria-current="page">Presentation Statistics</span>
        </nav>
    <?php endif; ?>
    <div class="page-heading">
        <div><h1><?php echo $h($reportTitle); ?></h1><p class="page-intro"><?php echo $context !== '' ? $h($context) . ' · ' : ''; ?><?= $h($intro) ?></p></div>
        <?php if ($presentationContext !== null): ?>
            <a class="button-secondary" href="view_engagement.php?id=<?php echo (int) $presentationContext['engagement_id']; ?>#presentation-<?php echo (int) $presentationContext['id']; ?>">Back to Presentation</a>
        <?php elseif ($mediaContext): ?>
            <?php if ($canEdit && $activeLink && $activeLink['link_type'] === 'donation'): ?>
                <a class="button-secondary" href="short_links.php?id=<?= (int) $activeLink['id'] ?>&amp;giving_hours=<?= SHORT_LINK_GIVING_DEFAULT_HOURS ?>">Giving Response</a>
            <?php endif; ?>
            <?php if ($isSingleLink): ?>
                <a class="button-secondary" href="short_links.php?<?= $h(http_build_query(['media_post_id' => $mediaContext['id'], 'from' => $from, 'to' => $to])) ?>">Post Statistics</a>
            <?php else: ?>
                <a class="button-secondary" href="media.php?id=<?= (int) $mediaContext['id'] ?>">Back to Post</a>
            <?php endif; ?>
        <?php elseif ($activeLink !== null): ?>
            <?php if ($canEdit && $activeLink['link_type'] === 'donation'
                && (int) $activeLink['speaker_id'] === (int) $activeLink['current_speaker_id']
                && (int) $activeLink['engagement_id'] === (int) $activeLink['current_engagement_id']): ?>
                <a class="button-secondary" id="giving-response" href="short_links.php?id=<?= (int) $activeLink['id'] ?>&amp;giving_hours=<?= SHORT_LINK_GIVING_DEFAULT_HOURS ?>">Giving Response</a>
            <?php endif; ?>
            <a class="button-secondary" href="short_links.php?<?php echo $h(http_build_query(['presentation_id' => (int) $activeLink['presentation_id'], 'from' => $from, 'to' => $to])); ?>">Combined Presentation Statistics</a>
        <?php endif; ?>
    </div>
    <?php if ($error): ?><p class="error" role="alert"><?php echo $h($error); ?></p><?php endif; ?>
    <?php if ($message): ?><p class="success" role="status"><?php echo $h($message); ?></p><?php endif; ?>
    <form method="get" class="short-link-filters" id="short-link-filters">
        <?php foreach (['engagement_id', 'presentation_id', 'media_post_id', 'id'] as $key): ?>
            <?php if (isset($filters[$key])): ?><input type="hidden" name="<?php echo $key; ?>" value="<?php echo (int) $filters[$key]; ?>"><?php endif; ?>
        <?php endforeach; ?>
        <?php if (!$isSingleLink): ?>
        <?php if (!$mediaContext): ?>
        <div><label for="speaker_filter">Speaker</label><select name="speaker_id" id="speaker_filter"><option value="">All Speakers</option>
            <?php foreach ($speakers as $speaker): ?><option value="<?php echo (int) $speaker['id']; ?>" <?php echo ($filters['speaker_id'] ?? null) === (int) $speaker['id'] ? 'selected' : ''; ?>><?php echo $h($speaker['name']); ?></option><?php endforeach; ?>
        </select></div>
        <?php endif; ?>
        <?php if ($showSourceFilter): ?>
        <div><label for="source_filter">Source</label><select name="source" id="source_filter">
            <?php foreach (['both' => 'Presentations and Media', 'presentations' => 'Presentations Only', 'media' => 'Media Only'] as $value => $label): ?>
                <option value="<?= $value ?>" <?= $source === $value ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select></div>
        <?php endif; ?>
        <div><label for="type_filter">Link Type</label><select name="type" id="type_filter"><option value="">All Types</option><?php foreach (SHORT_LINK_TYPES as $key => $label): if ($mediaContext && in_array($key, ['notes', 'slidedeck'], true)) continue; ?><option value="<?php echo $key; ?>" <?php echo $type === $key ? 'selected' : ''; ?>><?php echo $h($label); ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div><label for="from_filter">From (<?php echo $h(applicationTimezoneName()); ?>)</label><input type="text" data-date-picker="date" placeholder="YYYY-MM-DD" id="from_filter" name="from" value="<?php echo $h($from); ?>" required></div>
        <div><label for="to_filter">Through (<?php echo $h(applicationTimezoneName()); ?>)</label><input type="text" data-date-picker="date" placeholder="YYYY-MM-DD" id="to_filter" name="to" value="<?php echo $h($to); ?>" required></div>
        <div class="short-link-filter-actions"><button data-button="secondary" type="submit" class="button-primary" data-pending-reminder="link-filters">Apply Filters</button><a data-button="tertiary" class="button-secondary" href="<?php echo $h($clearFiltersUrl); ?>">Clear Filters</a></div>
    </form>
    <?php if (!$mediaOnly): ?><p class="field-help">Speaker Notes counts link visits before the PDF opens, including cached delivery. Direct PDF links do not add visits. Earlier totals retain their original counting method.</p><?php endif; ?>
    <?php if ($presentationContext !== null): ?><p class="field-help">Totals combine visits to all matching QR codes for this presentation, including disabled codes and codes for previous speakers. A person opening multiple codes contributes multiple visits.</p><?php endif; ?>
    <?php if (!empty($stats['resources_truncated'])): ?><p class="field-help">Detailed rows are limited to 2,000 resource-period groups. Other resources are combined; all visits remain in the totals. Select a speaker, event, or individual link to see more detail.</p><?php endif; ?>
    <p class="field-help">Historical visits older than the configured detail-retention period retain their times and link totals; browser, device, country, and referrer details may be summarized.</p>
    <section class="short-link-report" aria-label="Traffic Statistics">
        <div class="stats-overview">
            <div class="stats-summary">
                <?php if ($selectedSpeaker !== null): ?>
                    <img class="stats-speaker-avatar" src="speaker_photo.php?id=<?php echo (int) $selectedSpeaker['id']; ?>&amp;v=<?php echo (int) $selectedSpeaker['version']; ?>" alt="Photo or initials for <?php echo $h($selectedSpeaker['name']); ?>" width="64" height="64">
                <?php endif; ?>
                <div class="stats-summary-copy">
                    <h2 class="stats-headline"><strong><?php echo number_format($stats['total']); ?></strong> Tracked Visits in the Selected Period</h2>
                    <p class="stats-meta"><?php echo $h($from); ?> – <?php echo $h($to); ?> · <?php echo number_format($linkCount); ?> <?php echo $linkCount === 1 ? 'link' : 'links'; ?> · Updated at <?php echo $h(formatUserTimestamp(gmdate('Y-m-d H:i:s'), 'H:i T')); ?></p>
                </div>
            </div>
            <nav class="stats-periods" aria-label="Statistics Date Range">
                <?php foreach ([7 => '7 Days', 30 => '30 Days', 90 => '90 Days', 365 => '1 Year'] as $days => $label): ?>
                    <?php $rangeFrom = applicationBusinessDateOffset(-($days - 1)); $rangeTo = applicationBusinessDate(); ?>
                    <a href="short_links.php?<?php echo $h(http_build_query($filters + ['from' => $rangeFrom, 'to' => $rangeTo])); ?>" <?php echo $from === $rangeFrom && $to === $rangeTo ? 'aria-current="true"' : ''; ?>><?php echo $label; ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
        <p id="stats-chart-help" class="stats-screen-reader">Hover or tap to inspect visits. On a focused chart use arrow keys to explore values. Exact values are also available in each data table.</p>
        <p id="stats-chart-error" class="field-help" hidden>Charts could not load. Visit counts are available in the data tables below.</p>
        <noscript><p class="field-help">Enable JavaScript for interactive charts, or open the data tables below.</p></noscript>
        <section class="stats-timeline" aria-label="Visits Over Time">
            <p class="stats-chart-caption"><?php echo $report['period'] === 'month' ? 'Monthly' : 'Daily'; ?> visits · <?php echo $h(applicationTimezoneName()); ?><?php echo $report['period'] === 'month' ? ' · First and last months include only the selected dates' : ''; ?></p>
            <div class="stats-canvas stats-canvas-timeline" id="stats-timeline-wrap" hidden><canvas id="stats-timeline" role="img" tabindex="0" aria-label="Tracked Visits Over Time" aria-describedby="stats-chart-help"></canvas></div>
            <?php if (!$stats['total']): ?><p class="stats-empty">No tracked visits in this period</p><?php endif; ?>
            <?php $dimension = 'timeline'; $dimensionTitle = $report['period'] === 'month' ? 'Monthly visits' : 'Daily visits'; include 'templates/short_link_stats_table.php'; ?>
        </section>
        <div class="stats-grid">
            <section class="stats-panel" aria-labelledby="stats-referrers-heading">
                <h2 id="stats-referrers-heading">Referrers</h2>
                <div class="stats-referrers" id="stats-referrer-wrap" hidden>
                    <ul class="stats-legend" id="stats-referrer-legend" aria-label="Referrer Breakdown"></ul>
                    <div class="stats-canvas stats-canvas-doughnut"><canvas id="stats-referrer" role="img" tabindex="0" aria-label="Visits by Referrer" aria-describedby="stats-chart-help"></canvas><div class="stats-doughnut-total" aria-hidden="true"><strong><?php echo number_format($stats['total']); ?></strong><span>visits</span></div></div>
                </div>
                <?php if (!$stats['total']): ?><p class="stats-empty">No referrer data in this period</p><?php endif; ?>
                <p class="stats-chart-caption">Leading sources · Remaining sources grouped together</p>
                <?php $dimension = 'referrer'; $dimensionTitle = 'Referrers'; include 'templates/short_link_stats_table.php'; ?>
            </section>
            <section class="stats-panel" aria-labelledby="stats-browsers-heading">
                <h2 id="stats-browsers-heading">Browsers</h2>
                <div class="stats-canvas stats-canvas-bars" id="stats-browser-wrap" hidden><canvas id="stats-browser" role="img" tabindex="0" aria-label="Visits by Browser" aria-describedby="stats-chart-help"></canvas></div>
                <?php if (!$stats['total']): ?><p class="stats-empty">No browser data in this period</p><?php endif; ?>
                <?php $dimension = 'browser'; $dimensionTitle = 'Browsers'; include 'templates/short_link_stats_table.php'; ?>
            </section>
            <section class="stats-panel" aria-labelledby="stats-countries-heading">
                <h2 id="stats-countries-heading">Countries</h2>
                <div class="stats-map" id="stats-map" hidden>
                    <svg id="stats-world" viewBox="0 0 800 420" role="group" aria-label="World Map of Tracked Visits" aria-describedby="stats-map-help"></svg>
                    <div class="stats-map-tooltip" id="stats-map-tooltip" role="status" hidden></div>
                    <div class="stats-map-scale" aria-label="Map Colour Intensity"><span>Fewer visits</span><span class="stats-map-scale-gradient"></span><span>More visits</span></div>
                </div>
                <p class="stats-chart-caption" id="stats-map-help">Hover, tap or focus a country for visit counts</p>
                <p class="stats-chart-caption" id="stats-unmapped"></p>
                <?php if (!$stats['total']): ?><p class="stats-empty">No country data in this period</p><?php endif; ?>
                <?php $dimension = 'country'; $dimensionTitle = 'Countries'; include 'templates/short_link_stats_table.php'; ?>
            </section>
            <section class="stats-panel" aria-labelledby="stats-os-heading">
                <h2 id="stats-os-heading">Operating Systems</h2>
                <div class="stats-canvas stats-canvas-bars" id="stats-os-wrap" hidden><canvas id="stats-os" role="img" tabindex="0" aria-label="Visits by Operating System" aria-describedby="stats-chart-help"></canvas></div>
                <?php if (!$stats['total']): ?><p class="stats-empty">No operating system data in this period</p><?php endif; ?>
                <?php $dimension = 'os'; $dimensionTitle = 'Operating Systems'; include 'templates/short_link_stats_table.php'; ?>
            </section>
        </div>
        <p class="stats-footnote">Visits are not unique people or verified QR scans. Known bots, prefetches and HEAD requests are excluded. Referrers may be unavailable for camera scans. Countries are approximate; unknown locations appear separately.</p>
    </section>
    <script nonce="<?php echo $h(contentSecurityPolicyNonce()); ?>" type="application/json" id="short-link-stats-data"><?php echo json_encode($report, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
    <?php if ($showLinkCards): ?>
    <h2><?php echo $isSingleLink ? 'QR Code Details' : ($mediaOnly ? 'Media Links' : ($showSourceFilter && $source === 'both' ? 'Speaker Links' : 'Presentation Links')); ?></h2>
    <?php if (!$isSingleLink && $canEdit && isset($filters['presentation_id'])): ?>
        <form method="post"><?php echo csrfInput(); ?><button type="submit" class="button-primary" name="generate" value="1">Generate Missing Links</button><p class="field-help">Add links for newly populated speaker URLs. Existing destinations stay unchanged.</p></form>
    <?php endif; ?>
    <?php if (!$links): ?><p>No links match these filters.</p><?php endif; ?>
    <div class="short-link-cards">
    <?php foreach ($links as $link): ?>
        <?php if (($link['link_type'] === 'notes' && !$link['has_notes'])
            || ($link['link_type'] === 'slidedeck' && !$link['has_slidedeck'])) continue; ?>
        <?php $id = (int) $link['id']; $label = shortLinkLabel($link); $qr = 'short_link_qr.php?id=' . $id;
        if ($error !== '' && (int) ($_POST['link_id'] ?? 0) === $id) {
            $link['target_url'] = \Dnr\Http\RequestInput::string($_POST, 'target_url');
            $link['is_enabled'] = isset($_POST['is_enabled']);
        }
        $url = (string) ($link['qr_url'] ?? ''); ?>
        <article class="short-link-card">
            <div class="short-link-card-heading"><h3><?php echo $h($label); ?></h3><span><?php echo number_format((int) $link['visits']); ?> visits</span></div>
            <?php if ($link['media_post_id']): ?>
                <p><a href="media.php?id=<?= (int) $link['media_post_id'] ?>"><?= $h($link['media_title']) ?></a><br><?= $h($link['platform']) ?> · <?= $h($link['speaker_name']) ?></p>
            <?php else: ?>
            <p><a href="view_engagement.php?id=<?php echo (int) $link['engagement_id']; ?>"><?php echo $h($link['event_title']); ?></a><br><?php echo $h($link['topic_title'] ?: 'Untitled Presentation'); ?> · <?php echo $h($link['speaker_name']); ?></p>
            <?php if ((int) $link['speaker_id'] !== (int) $link['current_speaker_id']): ?><p class="field-help">Previous speaker · original attribution retained</p><?php endif; ?>
            <?php endif; ?>
            <?php if ($url !== ''): ?>
                <img class="short-link-qr" src="data:image/png;base64,<?php echo base64_encode($link['qr_png']); ?>" alt="<?php echo $h($label); ?> QR code" width="180" height="180">
                <label for="short_url_<?php echo $id; ?>">Short URL</label><input id="short_url_<?php echo $id; ?>" type="text" readonly value="<?php echo $h($url); ?>">
                <p><a href="<?php echo $qr; ?>&amp;format=png&amp;download=1">Download PNG</a> · <a href="<?php echo $qr; ?>&amp;format=svg&amp;download=1">Download SVG</a></p>
            <?php else: ?><p class="error">QR images awaiting setup</p><?php endif; ?>
            <?php if (!$isSingleLink): ?><p><a href="short_links.php?<?php echo $h(http_build_query(['id' => $id, 'from' => $from, 'to' => $to])); ?>">Link Statistics</a> ·
                <?php if ($link['media_post_id']): ?>
                    <a href="short_links.php?media_post_id=<?= (int) $link['media_post_id'] ?>">Post Statistics</a>
                <?php else: ?>
                <a href="short_links.php?presentation_id=<?php echo (int) $link['presentation_id']; ?>">Presentation Statistics</a> · <a href="short_links.php?engagement_id=<?php echo (int) $link['engagement_id']; ?>">Event Statistics</a><?php endif; ?></p><?php endif; ?>
            <?php if ($link['link_type'] === 'notes'): ?><p>Notes PDF ready</p><?php endif; ?>
            <?php if ($link['link_type'] === 'slidedeck'): ?><p>PPT Slidedeck ready</p><?php endif; ?>
            <?php if ($canEdit): ?>
            <form method="post" class="short-link-edit">
                <?php echo csrfInput(); ?><input type="hidden" name="link_id" value="<?php echo $id; ?>"><input type="hidden" name="version" value="<?php echo (int) $link['version']; ?>">
                <?php if (!in_array($link['link_type'], ['notes', 'slidedeck'], true)): ?><label for="target_<?php echo $id; ?>">Destination</label><input id="target_<?php echo $id; ?>" type="url" name="target_url" value="<?php echo $h($link['target_url']); ?>" maxlength="2048" required><?php endif; ?>
                <label class="short-link-enabled"><input type="checkbox" name="is_enabled" value="1" <?php echo $link['is_enabled'] ? 'checked' : ''; ?>> Link Enabled</label>
                <button type="submit" class="button-primary" data-pending-reminder="link-<?php echo $id; ?>">Save Link</button>
            </form>
            <?php else: ?><p><?php echo $h($link['target_url'] ?? (shortLinkLabel($link) . ' download')); ?></p><p><?php echo $link['is_enabled'] ? 'Enabled' : 'Disabled'; ?></p><?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
    <nav class="short-link-pagination" aria-label="Link Pages">
        <?php if ($page > 1): ?><a href="short_links.php?<?php echo $h(http_build_query($filters + ['from' => $from, 'to' => $to, 'page' => $page - 1])); ?>">Previous</a><?php endif; ?>
        <span>Page <?php echo $page; ?> of <?php echo max(1, (int) ceil($linkCount / 50)); ?></span>
        <?php if ($offset + 50 < $linkCount): ?><a href="short_links.php?<?php echo $h(http_build_query($filters + ['from' => $from, 'to' => $to, 'page' => $page + 1])); ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>
