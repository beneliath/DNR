<?php
/** Add fictional cross-posts to the disposable guide fixture created by seed.php. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DNR_MANUAL_FIXTURE') !== 'disposable'
    || getenv('DNR_ACCOUNT_KEY') !== 'message-monkey-guide') exit(64);
require '/var/www/html/bootstrap.php';
require '/var/www/html/media_helpers.php';

$conn = applicationDatabaseConnection();
$speaker = $conn->query("SELECT id FROM speakers WHERE email='alex.morgan@example.org' AND name='Alex Morgan - Example Speaker'")->fetch_row();
if (!$speaker || $conn->query('SELECT 1 FROM media_posts LIMIT 1')->num_rows) {
    throw new RuntimeException('Expected the fictional guide speaker and an empty Media list.');
}
$posts = [
    ['YouTube', 'Building Lasting Connections', 2, 'www.youtube.com', [24, 8, 9, 14, 6, 5, 36]],
    ['Instagram', 'Building Lasting Connections', 4, 'l.instagram.com', [12, 5, 3, 11, 4, 3, 19]],
    ['Facebook', 'Questions from the Community', 7, 'www.facebook.com', [9, 2, 2, 7, 5, 1, 13]],
    ['Telegram', 'Weekend Reading Guide', 11, 't.me', [7, 2, 0, 3, 2, 4, 11]],
    ['Podcast', 'From the Resource Library', null, '', []],
];
$devices = [['Safari', 'iOS', 'US', 'Illinois', 'Chicago'], ['Chrome', 'Android', 'CA', 'Ontario', 'Toronto'],
    ['Firefox', 'Windows', 'GB', 'England', 'London']];
$ids = [];
foreach ($posts as [$platform, $title, $age, $referrer, $counts]) {
    $when = $age ? (new DateTimeImmutable("-$age days", applicationTimezone()))->setTime(11, 15) : null;
    $id = saveMediaPost($conn, [
        'title' => $title, 'platform' => $platform, 'speaker_id' => (int) $speaker[0],
        'post_url' => $when ? 'https://example.org/posts/' . strtolower($platform) : '',
        'published_at' => $when?->format('Y-m-d\TH:i') ?? '',
    ], null);
    $ids[$platform] = $id;
    if (!$when) continue;
    foreach (mediaPostLinks($conn, $id) as $i => $link) {
        for ($n = 0; $n < $counts[$i]; ++$n) {
            [$browser, $os, $country, $region, $city] = $devices[($n + $i) % count($devices)];
            $timestamp = $when->getTimestamp() + 60 * (5 + $n * 29 + $i * 7 + ($n % $age) * 1440);
            $conn->execute_query('INSERT INTO short_link_stats
                (link_id, visit_hour, browser, os, country, referrer, region, city, visit_minute)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE visits=visits+1',
                [$link['id'], gmdate('Y-m-d H:00:00', $timestamp), $browser, $os, $country,
                 $n % 4 ? $referrer : '', $region, $city, (int) gmdate('i', $timestamp)]);
        }
    }
}
$conn->execute_query('UPDATE media_posts SET is_archived=1 WHERE id=?', [$ids['Telegram']]);
echo json_encode($ids, JSON_THROW_ON_ERROR), PHP_EOL;
