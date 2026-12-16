<?php

declare(strict_types=1);

use Dnr\Http\RequestInput;

require_once __DIR__ . '/short_link_helpers.php';
require_once __DIR__ . '/list_ui_helpers.php';
require_once __DIR__ . '/pagination_helpers.php';

const MEDIA_PLATFORMS = ['YouTube', 'Instagram', 'Facebook', 'Telegram', 'TikTok', 'X', 'LinkedIn', 'Rumble', 'Vimeo', 'Podcast'];

function mediaPost(mysqli $conn, int $id): ?array
{
    return $conn->execute_query('SELECT m.*, s.name AS speaker_name FROM media_posts m
        JOIN speakers s ON s.id = m.speaker_id WHERE m.id = ?', [$id])->fetch_assoc();
}

function mediaPostValues(array $input): array
{
    $title = RequestInput::string($input, 'title');
    $platform = RequestInput::string($input, 'platform');
    if ($title === '' || mb_strlen($title) > 255 || $platform === '' || mb_strlen($platform) > 80
        || !mb_check_encoding($title . $platform, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $title . $platform)) {
        throw new InvalidArgumentException('Enter a post title of up to 255 characters and a platform of up to 80 characters.');
    }
    foreach (MEDIA_PLATFORMS as $name) {
        if (strcasecmp($platform, $name) === 0) $platform = $name;
    }
    $url = RequestInput::string($input, 'post_url');
    $time = RequestInput::string($input, 'published_at');
    $published = null;
    if ($time !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $time, applicationTimezone());
        if (!$date || $date->format('Y-m-d\TH:i') !== $time || (int) $date->format('Y') < 1000) {
            throw new InvalidArgumentException('Enter a valid publication date and time in ' . applicationTimezoneName() . '.');
        }
        $published = $date->format('Y-m-d H:i:s');
    }
    return [$title, $platform, $url !== '' ? shortLinkTarget($url) : null, $published];
}

/** Lock the speaker before the post, in the same order as custom link propagation. */
function saveMediaPost(mysqli $conn, array $input, ?array $post): int
{
    $speakerId = $post ? (int) $post['speaker_id'] : RequestInput::positiveInt($input, 'speaker_id');
    if (!$speakerId) throw new InvalidArgumentException('Select a speaker.');
    $values = mediaPostValues($input);
    $conn->begin_transaction();
    try {
        $speaker = $conn->execute_query('SELECT * FROM speakers WHERE id = ? FOR UPDATE', [$speakerId])->fetch_assoc();
        if (!$speaker) throw new InvalidArgumentException('Select an existing speaker.');
        if (!$post) {
            $conn->execute_query('INSERT INTO media_posts (title, platform, post_url, published_at, speaker_id)
                VALUES (?, ?, ?, ?, ?)', [...$values, $speakerId]);
            $id = (int) $conn->insert_id;
        } else {
            $id = (int) $post['id'];
            $conn->execute_query('UPDATE media_posts SET title=?, platform=?, post_url=?, published_at=?, is_archived=?,
                version=version+1 WHERE id=? AND speaker_id=? AND version=?',
                [...$values, (int) isset($input['is_archived']), $id, $speakerId, RequestInput::positiveInt($input, 'version')]);
            if ($conn->affected_rows !== 1) throw new InvalidArgumentException('This post changed. Reload it before saving.');
        }
        $generated = ensureMediaShortLinks($conn, $id, $speaker);
        if (!$post && !$generated) throw new InvalidArgumentException('Add at least one URL to this speaker’s profile before creating a post.');
        $conn->commit();
        return $id;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

/** The route requires Admin Unlock. Match the archived version atomically so a
 * concurrent restore or edit cannot be deleted from an old list. The link and
 * statistics foreign keys cascade only for the post being removed. */
function deleteArchivedMediaPost(mysqli $conn, int $id, int $version, int $actorId): bool
{
    $conn->begin_transaction();
    try {
        $conn->execute_query('DELETE FROM media_posts WHERE id=? AND version=? AND is_archived=1', [$id, $version]);
        if ($conn->affected_rows !== 1) {
            $conn->rollback();
            return false;
        }
        if (!recordAuditEvent($conn, [
            'event_category' => 'database_change', 'event_type' => 'media_post_deleted',
            'actor_user_id' => $actorId, 'entity_type' => 'media_posts', 'entity_id' => $id,
            'details' => 'Deleted archived media post, tracked links, QR images and visit history.',
        ])) throw new RuntimeException('Unable to audit the media post deletion.');
        $conn->commit();
        return true;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function mediaPostLinks(mysqli $conn, int $id): array
{
    return $conn->execute_query('SELECT l.*, q.encoded_url AS qr_url, q.png AS qr_png, m.published_at,
        (SELECT COALESCE(SUM(v.visits), 0) FROM short_link_report_stats v WHERE v.link_id=l.id) AS tracked_visits
        FROM short_links l JOIN media_posts m ON m.id=l.media_post_id
        LEFT JOIN short_link_qr_images q ON q.link_id=l.id WHERE l.media_post_id=? ORDER BY l.id', [$id])->fetch_all(MYSQLI_ASSOC);
}

// The SQL expressions and initial directions are fixed. Only the keys appear in URLs.
const MEDIA_COLUMNS = [
    'title' => ['Post Title', 'm.title', 'asc'],
    'platform' => ['Platform', 'm.platform', 'asc'],
    'speaker' => ['Speaker', 's.name', 'asc'],
    'published' => ['Published', 'm.published_at', 'desc'],
    'links' => ['Links', 'link_count', 'desc'],
    'visits' => ['Visits', 'visits', 'desc'],
];

function mediaListFilters(array $input, int $pageSize): array
{
    $sort = listSortSelection($input, ['newest' => ['direction', 'desc']] +
        array_map(static fn(array $column): array => ['direction', $column[2]], MEDIA_COLUMNS), 'newest');
    return [
        'status' => RequestInput::string($input, 'status') === 'archived' ? 'archived' : 'active',
        'speaker_id' => RequestInput::positiveInt($input, 'speaker_id'),
        'platform' => RequestInput::string($input, 'platform'),
        'q' => mb_substr(RequestInput::string($input, 'q'), 0, 255),
        'sort_by' => $sort['column'], 'direction' => $sort['direction'], 'per_page' => $pageSize,
    ];
}

function mediaPostList(mysqli $conn, array $filters, int $page): array
{
    $where = ' FROM media_posts m JOIN speakers s ON s.id=m.speaker_id WHERE 1=1';
    $params = [];
    if ($filters['speaker_id']) {
        $where .= ' AND m.speaker_id=?';
        $params[] = $filters['speaker_id'];
    }
    if ($filters['platform'] !== '') {
        $where .= ' AND m.platform=?';
        $params[] = $filters['platform'];
    }
    if ($filters['q'] !== '') {
        $where .= ' AND (LOCATE(?,m.title)>0 OR LOCATE(?,m.post_url)>0 OR LOCATE(?,s.name)>0)';
        array_push($params, $filters['q'], $filters['q'], $filters['q']);
    }
    $counts = listStatusCounts($conn, $where, $params, ['active' => 'm.is_archived=0', 'archived' => 'm.is_archived=1']);
    $count = $counts[$filters['status']];
    $where .= ' AND m.is_archived=?';
    $params[] = (int) ($filters['status'] === 'archived');
    $pagination = paginationState($count, $filters['per_page'], $page);
    $column = MEDIA_COLUMNS[$filters['sort_by']][1] ?? null;
    $order = $column ? $column . ($filters['direction'] === 'asc' ? ' ASC' : ' DESC') . ', ' : '';
    if ($column === 'm.published_at') $order = 'm.published_at IS NULL, ' . $order;
    $posts = $conn->execute_query('SELECT m.*, s.name AS speaker_name,
        (SELECT COUNT(*) FROM short_links l WHERE l.media_post_id=m.id) AS link_count,
        (SELECT COALESCE(SUM(v.visits),0) FROM short_links l JOIN short_link_report_stats v ON v.link_id=l.id
            WHERE l.media_post_id=m.id) AS visits' . $where . ' ORDER BY ' . $order . 'm.id DESC LIMIT ? OFFSET ?',
        [...$params, $filters['per_page'], $pagination['offset']])->fetch_all(MYSQLI_ASSOC);
    return compact('counts', 'pagination', 'posts');
}
