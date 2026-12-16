<?php
/** Date-relative MOED Media examples for the isolated Test Account baseline. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['apply', 'as-of:']);
$zone = new DateTimeZone('America/Chicago');
$anchor = $options['as-of'] ?? (new DateTimeImmutable('now', $zone))->format('Y-m-d');
$today = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor, $zone);
if (!$today || $today->format('Y-m-d') !== $anchor) throw new InvalidArgumentException('Invalid Chicago date.');

$series = [
    'A table of welcome', 'A season of gratitude', 'Walking through the Psalms',
    'Stories from our neighbors', 'The gift of hospitality', 'Conversations about hope',
    'A week of prayer', 'Learning to listen', 'Serving together', 'Lessons from Ruth',
    'Faith in everyday life', 'Building community', 'Behind the scenes',
];
$episodes = ['Where we began', 'A story from the community', 'Questions from listeners', 'What comes next'];
$platforms = ['YouTube', 'Podcast', 'Instagram', 'Facebook', 'Telegram', 'Vimeo'];
$referrers = ['www.youtube.com', '', 'l.instagram.com', 'www.facebook.com', 't.me', 'vimeo.com'];
$speakers = [22 => 'Elias Linden', 23 => 'Naomi Brooks', 24 => 'Micah Calder', 25 => 'Joanna Rivers'];
$posts = [];
foreach ($series as $index => $topic) {
    foreach ($episodes as $part => $episode) {
        $i = count($posts);
        // The first 48 posts cover the previous 72 days. Leave one undated.
        $days = $i < 48 ? -intdiv((48 - $i) * 3, 2) : ($i - 47) * 2;
        $at = $i === 51 ? null : $today->modify("$days days")->setTime(8 + ($i * 7) % 11, $part * 15);
        $posts[] = [
            'title' => "Demo · $topic • $episode", 'platform' => $platforms[$i % count($platforms)],
            'speaker_id' => array_keys($speakers)[($part + $index) % 4],
            'published_at' => $at?->format('Y-m-d\TH:i'),
            'post_url' => $days < 0 ? 'https://example.org/?media-demo=' . ($i + 1) : null,
            'archived' => $index < 6,
        ];
    }
}
if (!isset($options['apply'])) {
    echo json_encode(['anchor' => $anchor, 'posts' => $posts], JSON_THROW_ON_ERROR), "\n";
    exit;
}

if (getenv('DNR_TEST_ACCOUNT_SAMPLE_STAGE') !== '1' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('MYSQL_USER') !== 'root' || getenv('DNR_MAIL_TRANSPORT') !== 'log'
    || getenv('DNR_ACCOUNT_KEY') !== 'test-account') {
    throw new RuntimeException('Media samples require isolated Test Account staging.');
}
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/media_helpers.php';
if (!accountsEnabled() || accountIsPrimary() || currentAccountKey() !== 'test-account'
    || currentAccountProfile()['account_key'] !== 'test-account' || accountSecurityAccessAllowed()
    || $conn->query('SELECT 1 FROM media_posts LIMIT 1')->fetch_row()) {
    throw new RuntimeException('Empty Test Account Media baseline required.');
}
foreach ($speakers as $id => $name) {
    if (!$conn->execute_query("SELECT 1 FROM speakers WHERE id=? AND name=? AND email LIKE '%@example.invalid'",
        [$id, $name])->fetch_row()) throw new RuntimeException('Unexpected sample speaker.');
}
// The isolated app uses localhost. Use the approved presentation QR origin for the new codes.
$origins = $conn->query("SELECT DISTINCT SUBSTRING_INDEX(encoded_url, '/surls/', 1) FROM short_link_qr_images")->fetch_all();
if (count($origins) !== 1 || !preg_match('~\Ahttps://[a-z0-9.-]+/a/test-account\z~', $origins[0][0])) {
    throw new RuntimeException('Expected one Test Account QR origin.');
}
putenv('DNR_PUBLIC_BASE_URL=' . $origins[0][0]);

$locations = [
    ['Chrome', 'Android', 'US', 'Texas', 'Dallas'], ['Safari', 'iOS', 'CA', 'Ontario', 'Toronto'],
    ['Edge', 'Windows', 'US', 'Illinois', 'Chicago'], ['Chrome', 'macOS', 'GB', 'England', 'London'],
    ['Firefox', 'Windows', 'AU', 'Victoria', 'Melbourne'], ['Safari', 'iOS', 'US', 'California', 'San Diego'],
];
$stats = $conn->prepare('INSERT INTO short_link_stats
    (link_id,visit_hour,visit_minute,browser,os,country,region,city,referrer,visits) VALUES (?,?,?,?,?,?,?,?,?,?)');
$summary = ['active' => 0, 'archived' => 0, 'links' => 0, 'visit_rows' => 0, 'visits' => 0];
foreach ($posts as $i => $post) {
    $id = saveMediaPost($conn, $post, null);
    if ($post['archived']) {
        $saved = mediaPost($conn, $id);
        saveMediaPost($conn, $post + ['is_archived' => 1, 'version' => $saved['version']], $saved);
    }
    ++$summary[$post['archived'] ? 'archived' : 'active'];
    $links = mediaPostLinks($conn, $id);
    if (count($links) !== 8) throw new RuntimeException('Expected eight speaker links per sample.');
    $at = $post['published_at'] ? new DateTimeImmutable($post['published_at'], $zone) : null;
    foreach ($links as $j => $link) {
        if (parse_url($link['target_url'], PHP_URL_HOST) !== 'example.org'
            || $link['qr_url'] !== shortLinkUrl($link['code']) || !$link['qr_png']) {
            throw new RuntimeException('Invalid sample destination or QR code.');
        }
        ++$summary['links'];
        if (!$at || $at >= $today) continue;
        foreach ([5, 51, 128] as $k => $delay) {
            $stamp = $at->getTimestamp() + 60 * ($delay + ($i * 7 + $j * 13) % 30);
            $visits = 1 + (($i + 2) * ($j + 3) + $k * 5) % 11;
            $stats->execute([$link['id'], gmdate('Y-m-d H:00:00', $stamp), (int) gmdate('i', $stamp),
                ...$locations[($i + $j + $k) % count($locations)], $referrers[$i % count($platforms)], $visits]);
            ++$summary['visit_rows'];
            $summary['visits'] += $visits;
        }
    }
}
echo json_encode($summary, JSON_THROW_ON_ERROR), "\n";
