<?php

declare(strict_types=1);

require_once __DIR__ . '/persistent_file_helpers.php';

require_once __DIR__ . '/speaker_helpers.php';
require_once __DIR__ . '/presentation_asset_helpers.php';

const SHORT_LINK_TYPES = ['website' => 'Website', 'bio' => 'Bio', 'donation' => 'Donate',
    'connection' => 'Connection', 'blog' => 'Blog', 'books' => 'Books', 'notes' => 'Speaker Notes', 'slidedeck' => 'PPT Slidedeck', 'custom' => 'Custom Links'];
const SHORT_LINK_HOURLY_DIMENSION_LIMIT = 512;
const SHORT_LINK_GIVING_DEFAULT_HOURS = 2;

function shortLinkLabel(array $link): string
{
    return $link['link_type'] === 'custom' ? (string) $link['custom_label'] : SHORT_LINK_TYPES[$link['link_type']];
}

/** Called inside the speaker save transaction. */
function ensureSpeakerCustomShortLinks(mysqli $conn, int $speakerId): void
{
    $stmt = $conn->prepare('SELECT id FROM presentations WHERE speaker_id = ? ORDER BY id FOR UPDATE');
    $stmt->bind_param('i', $speakerId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $presentation) {
        ensurePresentationShortLinks($conn, (int) $presentation['id'], true);
    }
    $speaker = fetchSpeaker($conn, $speakerId);
    if (!$speaker) return;
    $posts = $conn->execute_query('SELECT id FROM media_posts WHERE speaker_id = ? AND is_archived = 0 ORDER BY id FOR UPDATE', [$speakerId]);
    foreach ($posts as $post) {
        ensureMediaShortLinks($conn, (int) $post['id'], $speaker, true);
    }
}

function shortLinkUrl(string $code): string
{
    if (!preg_match('/\A[a-f0-9]{16}\z/', $code)) throw new InvalidArgumentException('Invalid short link.');
    $base = rtrim(trim((string) (getenv('DNR_PUBLIC_BASE_URL') ?: '')), '/');
    if ($base === '' && !applicationRequiresHttps()) {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
        if (!preg_match('/\A[a-z0-9.\-\[\]:]+\z/i', $host)) $host = 'localhost:8080';
        $base = 'http://' . $host;
    }
    $parts = parse_url($base);
    if (!filter_var($base, FILTER_VALIDATE_URL) || !is_array($parts)
        || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        || (applicationRequiresHttps() && $parts['scheme'] !== 'https')
        || isset($parts['pass']) || isset($parts['user']) || isset($parts['query'])
        || isset($parts['fragment']) || (!empty($parts['path'])
            && (!function_exists('accountPublicPath') || $parts['path'] !== accountPublicPath()))) {
        throw new RuntimeException('Configure DNR_PUBLIC_BASE_URL as the public MOED origin before downloading QR codes.');
    }
    return $base . '/surls/' . $code;
}

function shortLinkTarget(string $value): string
{
    $value = trim($value);
    $parts = parse_url($value);
    if (strlen($value) > SPEAKER_URL_MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $value)
        || !filter_var($value, FILTER_VALIDATE_URL) || !is_array($parts)
        || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
        || isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('Enter a valid HTTP or HTTPS destination without embedded credentials.');
    }
    // Avoid cycles through our resolver, which would inflate counts and never reach a destination.
    $origin = parse_url((string) (getenv('DNR_PUBLIC_BASE_URL') ?: ''));
    if (is_array($origin) && strtolower($parts['host'] ?? '') === strtolower($origin['host'] ?? '')
        && preg_match('~\A(?:/a/[a-z][a-z0-9-]{2,63})?/(?:surls(?:/|\z)|short_link\.php(?:/|\z))~', $parts['path'] ?? '')) {
        throw new InvalidArgumentException('Choose the final destination, not another MOED short link.');
    }
    return $value;
}

/** Called inside the presentation transaction, with the presentation row locked. */
function ensurePresentationShortLinks(mysqli $conn, int $presentationId, bool $customOnly = false, ?int $copyFromId = null): bool
{
    // Allocate the code during save. The file resolver and QR cards still require a published file,
    // so a queued upload becomes available after approval without a second engagement save.
    $stmt = $conn->prepare("SELECT p.engagement_id, p.speaker_id, s.*,
        (EXISTS(SELECT 1 FROM presentation_notes n WHERE n.presentation_id = p.id
            AND n.speaker_id = p.speaker_id AND (n.storage_key IS NOT NULL OR n.pdf IS NOT NULL))
         OR EXISTS(SELECT 1 FROM document_scan_jobs j WHERE j.presentation_id=p.id AND j.speaker_id=p.speaker_id
            AND j.asset_kind='notes' AND j.state IN ('queued','scanning'))) AS needs_notes_link,
        (EXISTS(SELECT 1 FROM presentation_slidedecks d WHERE d.presentation_id = p.id
            AND d.speaker_id = p.speaker_id AND d.storage_key IS NOT NULL)
         OR EXISTS(SELECT 1 FROM document_scan_jobs j WHERE j.presentation_id=p.id AND j.speaker_id=p.speaker_id
            AND j.asset_kind='slidedeck' AND j.state IN ('queued','scanning'))) AS needs_slidedeck_link
        FROM presentations p JOIN speakers s ON s.id = p.speaker_id WHERE p.id = ?");
    $stmt->bind_param('i', $presentationId);
    $stmt->execute();
    $speaker = $stmt->get_result()->fetch_assoc();
    if (!$speaker) throw new RuntimeException('Presentation not found.');
    return ensureSourceShortLinks($conn, $speaker, $presentationId, null, $customOnly, $copyFromId);
}

/** Called with the speaker and post locked. Only profile destinations apply to media. */
function ensureMediaShortLinks(mysqli $conn, int $postId, array $speaker, bool $customOnly = false): bool
{
    $speaker['speaker_id'] = $speaker['id'];
    $speaker['engagement_id'] = null;
    $speaker['needs_notes_link'] = $speaker['needs_slidedeck_link'] = false;
    return ensureSourceShortLinks($conn, $speaker, null, $postId, $customOnly, null);
}

/** Preserve each published destination and its original label, including retired custom keys. */
function ensureSourceShortLinks(mysqli $conn, array $speaker, ?int $presentationId, ?int $postId, bool $customOnly, ?int $copyFromId): bool
{
    $owner = $postId === null ? 'presentation_id' : 'media_post_id';
    $ownerId = $postId ?? $presentationId;
    $existing = $conn->prepare("SELECT l.id, l.code, l.link_type, l.custom_link_key, q.link_id AS image_id FROM short_links l
        LEFT JOIN short_link_qr_images q ON q.link_id = l.id WHERE l.$owner = ? AND l.speaker_id = ?");
    $existing->bind_param('ii', $ownerId, $speaker['speaker_id']);
    $existing->execute();
    $types = [];
    foreach ($existing->get_result()->fetch_all(MYSQLI_ASSOC) as $link) {
        $types[$link['link_type'] . ':' . $link['custom_link_key']] = $link;
    }
    $definitions = [];
    if (!$customOnly) {
        foreach (SHORT_LINK_TYPES as $type => $label) {
            if ($type === 'custom' || ($type === 'notes' && !$speaker['needs_notes_link'])
                || ($type === 'slidedeck' && !$speaker['needs_slidedeck_link'])) continue;
            $definitions[$type . ':'] = ['type' => $type, 'key' => '', 'label' => null,
                'url' => in_array($type, ['notes', 'slidedeck'], true) ? null : trim((string) ($speaker[$type . '_url'] ?? ''))];
        }
    }
    foreach (speakerCustomLinks($speaker) as $link) {
        $definitions['custom:' . $link['key']] = ['type' => 'custom', 'key' => $link['key'], 'label' => $link['label'], 'url' => $link['url']];
    }
    if ($copyFromId !== null) {
        // Per-presentation destinations, labels, and disabled links can differ from today's speaker profile.
        $sourceLinks = $conn->execute_query('SELECT link_type, custom_link_key, custom_label, target_url, is_enabled
            FROM short_links WHERE engagement_id = ? AND presentation_id = ? AND speaker_id = ?',
            [$speaker['engagement_id'], $copyFromId, $speaker['speaker_id']]);
        foreach ($sourceLinks as $sourceLink) {
            $type = $sourceLink['link_type'];
            if (($type === 'notes' && !$speaker['needs_notes_link']) || ($type === 'slidedeck' && !$speaker['needs_slidedeck_link'])) continue;
            $key = $sourceLink['custom_link_key'];
            $definitions[$type . ':' . $key] = ['type' => $type, 'key' => $key, 'label' => $sourceLink['custom_label'],
                'url' => $sourceLink['target_url'], 'enabled' => (int) $sourceLink['is_enabled']];
        }
    }
    $changed = false;
    foreach ($definitions as $definition) {
        $type = $definition['type'];
        $identity = $type . ':' . $definition['key'];
        if (isset($types[$identity])) {
            // Also prepares a legacy notes link on its first PDF upload.
            if ($types[$identity]['image_id'] === null) {
                storeShortLinkQrImages($conn, (int) $types[$identity]['id'], $types[$identity]['code']);
                $changed = true;
            }
            continue;
        }
        $target = $definition['url'];
        if ($target === '') continue;
        // Existing profile validation already restricts URLs to HTTP(S).
        if ($target !== null) $target = shortLinkTarget($target);
        $insert = $conn->prepare('INSERT INTO short_links
            (code, engagement_id, presentation_id, media_post_id, speaker_id, link_type, target_url, custom_link_key, custom_label, is_enabled)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $enabled = $definition['enabled'] ?? 1;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = bin2hex(random_bytes(8));
            $insert->bind_param('siiiissssi', $code, $speaker['engagement_id'], $presentationId, $postId, $speaker['speaker_id'],
                $type, $target, $definition['key'], $definition['label'], $enabled);
            try { $insert->execute(); break; }
            catch (mysqli_sql_exception $exception) {
                if ($exception->getCode() !== 1062 || $attempt === 4) throw $exception;
            }
        }
        storeShortLinkQrImages($conn, (int) $insert->insert_id, $code);
        $changed = true;
    }
    return $changed;
}

function fetchPresentationShortLinks(mysqli $conn, int $presentationId): array
{
    $stmt = $conn->prepare('SELECT l.*, q.encoded_url AS qr_url, q.png AS qr_png,
        (SELECT COALESCE(SUM(v.visits), 0) FROM short_link_report_stats v WHERE v.link_id = l.id) AS tracked_visits,
        s.name AS speaker_name, p.speaker_id AS current_speaker_id, p.engagement_id AS current_engagement_id,
        p.presentation_date, p.presentation_time,
        EXISTS(SELECT 1 FROM presentation_notes n WHERE n.presentation_id = l.presentation_id
            AND n.speaker_id = l.speaker_id AND (n.storage_key IS NOT NULL OR n.pdf IS NOT NULL)) AS has_notes,
        EXISTS(SELECT 1 FROM presentation_slidedecks d WHERE d.presentation_id = l.presentation_id
            AND d.speaker_id = l.speaker_id AND d.storage_key IS NOT NULL) AS has_slidedeck
        FROM short_links l JOIN speakers s ON s.id = l.speaker_id
        JOIN presentations p ON p.id = l.presentation_id
        LEFT JOIN short_link_qr_images q ON q.link_id = l.id
        WHERE l.presentation_id = ? ORDER BY l.speaker_id, l.id');
    $stmt->bind_param('i', $presentationId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function updateShortLink(mysqli $conn, int $id, int $version, string $target, bool $enabled): void
{
    $stmt = $conn->prepare('SELECT link_type FROM short_links WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $link = $stmt->get_result()->fetch_assoc();
    if (!$link) throw new InvalidArgumentException('Link not found.');
    $targetUrl = in_array($link['link_type'], ['notes', 'slidedeck'], true) ? null : shortLinkTarget($target);
    $stmt = $conn->prepare('UPDATE short_links SET target_url = ?, is_enabled = ?, version = version + 1,
        updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND version = ?');
    $stmt->bind_param('siii', $targetUrl, $enabled, $id, $version);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) throw new InvalidArgumentException('This link changed in another session. Reload before saving.');
}

/** Reset all historical visit aggregates, keeping the presentation and its links intact. */
function resetPresentationShortLinkStats(mysqli $conn, int $presentationId, int $actorId, ?int $linkId = null): void
{
    if ($presentationId < 1 || $actorId < 1 || ($linkId !== null && $linkId < 1)) {
        throw new InvalidArgumentException('Select a valid presentation.');
    }
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT topic_title FROM presentations WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $presentationId);
        $stmt->execute();
        $presentation = $stmt->get_result()->fetch_assoc();
        if (!$presentation) {
            throw new InvalidArgumentException('Presentation not found.');
        }
        // Match the presentation-edit lock order and include disabled links and
        // links retained for previous speakers, not just the visible QR cards.
        $scope = $linkId === null ? '' : ' AND id = ?';
        $parameters = $linkId === null ? [$presentationId] : [$presentationId, $linkId];
        $links = $conn->prepare('SELECT id FROM short_links WHERE presentation_id = ?' . $scope . ' ORDER BY id FOR UPDATE');
        $links->bind_param($linkId === null ? 'i' : 'ii', ...$parameters);
        $links->execute();
        $linkCount = $links->get_result()->num_rows;
        if ($linkId !== null && $linkCount !== 1) {
            throw new InvalidArgumentException('Link not found in this presentation.');
        }
        $deleteScope = $linkId === null ? '' : ' AND l.id = ?';
        $delete = $conn->prepare('DELETE v FROM short_link_stats v
            JOIN short_links l ON l.id = v.link_id WHERE l.presentation_id = ?' . $deleteScope);
        $delete->bind_param($linkId === null ? 'i' : 'ii', ...$parameters);
        $delete->execute();
        $conn->execute_query('DELETE v FROM short_link_stats_archive v
            JOIN short_links l ON l.id = v.link_id WHERE l.presentation_id = ?' . $deleteScope, $parameters);
        if (!recordAuditEvent($conn, [
            'event_category' => 'database_change',
            'event_type' => $linkId === null ? 'presentation_statistics_reset' : 'link_statistics_reset',
            'actor_user_id' => $actorId,
            'entity_type' => 'presentations',
            'entity_id' => $presentationId,
            'entity_label' => mb_strcut((string) $presentation['topic_title'], 0, 255, 'UTF-8'),
            'details' => ($linkId === null ? 'Reset all visit statistics for ' : 'Reset link #' . $linkId . ' visit statistics for ') . $linkCount . ' links; removed '
                . $delete->affected_rows . ' hourly statistic groups.',
        ])) {
            throw new RuntimeException('Unable to audit the statistics reset.');
        }
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

function applyPresentationNotesChange(mysqli $conn, int $presentationId, int $engagementId, array $change, ?int $uploadedBy = null): void
{
    require_once __DIR__ . '/document_scanning_helpers.php';
    $stmt = $conn->prepare('SELECT speaker_id FROM presentations WHERE id = ? AND engagement_id = ? FOR UPDATE');
    $stmt->bind_param('ii', $presentationId, $engagementId);
    $stmt->execute();
    $speakerId = $stmt->get_result()->fetch_assoc()['speaker_id'] ?? null;
    if ($speakerId === null) throw new InvalidArgumentException('Presentation not found.');
    if (($change['action'] ?? '') === 'remove') {
        cancelDocumentScan($conn,$presentationId,(int)$speakerId,'notes');
        $stmt = $conn->prepare('UPDATE presentation_notes SET pdf = NULL, storage_key = NULL, filename = NULL, size = NULL,
            sha256 = NULL, updated_at = UTC_TIMESTAMP(6), uploaded_by = NULL, uploaded_by_username_snapshot = NULL
            WHERE presentation_id = ? AND speaker_id = ?');
        $stmt->bind_param('ii', $presentationId, $speakerId);
    } elseif (($change['action'] ?? '') === 'replace' && is_array($change['asset'] ?? null)) {
        $asset = $change['asset'];
        if (documentScanningEnabled()) { queueDocumentScan($conn,$presentationId,(int)$speakerId,'notes',$asset,$uploadedBy); return; }
        cancelDocumentScan($conn,$presentationId,(int)$speakerId,'notes');
        $key = isset($asset['path'])
            ? storePersistentFileFromPath($conn, $asset['path'], $asset['filename'], 'application/pdf', $asset['size'], bin2hex($asset['sha256']))
            : storePersistentFile($conn, $asset['data'], $asset['filename'], 'application/pdf');
        $stmt = $conn->prepare('INSERT INTO presentation_notes
            (presentation_id, speaker_id, storage_key, filename, size, sha256, updated_at, uploaded_by, uploaded_by_username_snapshot)
            VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), ?, (SELECT username FROM users WHERE id = ?))
            ON DUPLICATE KEY UPDATE pdf = NULL, storage_key = VALUES(storage_key), filename = VALUES(filename),
            size = VALUES(size), sha256 = VALUES(sha256), updated_at = UTC_TIMESTAMP(6),
            uploaded_by = VALUES(uploaded_by), uploaded_by_username_snapshot = VALUES(uploaded_by_username_snapshot)');
        $stmt->bind_param('iissisii', $presentationId, $speakerId, $key, $asset['filename'], $asset['size'], $asset['sha256'], $uploadedBy, $uploadedBy);
    } else throw new InvalidArgumentException('Invalid notes change.');
    $stmt->execute();
}

/** Country headers are accepted only from the configured Cloudflare path. */
function shortLinkEdgeCountry(array $server): ?string
{
    $country = strtoupper((string) ($server['HTTP_CF_IPCOUNTRY'] ?? ''));
    $remote = (string) ($server['REMOTE_ADDR'] ?? '');
    $cloudflare = isTrustedCloudflareProxyAddress($remote);
    if (!$cloudflare && isTrustedProxyAddress($remote)) {
        foreach (array_reverse(explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))) as $hop) {
            $hop = trim($hop);
            if (isTrustedCloudflareProxyAddress($hop)) { $cloudflare = true; break; }
            if (!isTrustedProxyAddress($hop)) break;
        }
    }
    if ($cloudflare && preg_match('/\A[0-9a-f]{16,32}(?:-[a-z]{3})?\z/i', (string) ($server['HTTP_CF_RAY'] ?? ''))
        && filter_var($server['HTTP_CF_CONNECTING_IP'] ?? '', FILTER_VALIDATE_IP)
        && preg_match('/\A[A-Z]{2}\z/', $country) && $country !== 'XX') return $country;
    return null;
}

/** All QR destinations share the same coarse estimate. Never persist the request IP. */
function shortLinkVisitLocation(array $server, ?callable $lookup = null): array
{
    $edge = shortLinkEdgeCountry($server);
    $place = ['country' => $edge ?? 'ZZ', 'region' => '', 'city' => ''];
    $ip = requestIpAddress($server);
    if ($ip === null) return $place;

    require_once __DIR__ . '/audience_interaction_location.php';
    $geo = audienceInteractionIpLookup($ip, $lookup);
    // Never attach an estimate to a conflicting trusted edge country.
    if (!$geo || ($edge !== null && $edge !== $geo['country_code'])) return $place;
    $place['country'] = $geo['country_code'];
    $place['region'] = $geo['region'] ?? '';
    $place['city'] = $geo['city'] ?? '';
    return $place;
}

function shortLinkCountry(array $server): string
{
    return shortLinkVisitLocation($server)['country'];
}

function shortLinkVisitDimensions(array $server): ?array
{
    if (($server['REQUEST_METHOD'] ?? 'GET') !== 'GET') return null;
    if (preg_match('/prefetch|prerender/i', (string) ($server['HTTP_SEC_PURPOSE'] ?? $server['HTTP_PURPOSE'] ?? ''))) return null;
    $detector = \Dnr\Analytics\ClientDetector::parse((string) ($server['HTTP_USER_AGENT'] ?? ''));
    if ($detector->isBot()) return null;
    $referrer = strtolower((string) parse_url(substr((string) ($server['HTTP_REFERER'] ?? ''), 0, 4096), PHP_URL_HOST));
    if (!preg_match('/\A[a-z0-9.\-]{1,253}\z/', $referrer)) $referrer = '';
    return ['browser' => mb_substr((string) ($detector->getClient('name') ?: 'Other'), 0, 64),
        'os' => mb_substr((string) ($detector->getOs('name') ?: 'Other'), 0, 64),
        'referrer' => $referrer] + shortLinkVisitLocation($server);
}

/** The caller holds a transaction unless a standalone public request explicitly owns it here. */
function recordShortLinkVisit(mysqli $conn, int $linkId, array $server, bool $standalone = false): void
{
    $ownsTransaction = false;
    try {
        $dimensions = shortLinkVisitDimensions($server);
        if ($dimensions === null) return;
        $now = time();
        $hour = gmdate('Y-m-d H:00:00', $now);
        $minute = (int) gmdate('i', $now);
        $params = [$linkId, $hour, $dimensions['browser'], $dimensions['os'],
            $dimensions['country'], $dimensions['referrer'], $dimensions['region'], $dimensions['city']];
        // START TRANSACTION would commit any transaction already held by the caller.
        if ($standalone) {
            $conn->begin_transaction();
            $ownsTransaction = true;
        }
        // Serialize new dimension rows for this link. Referer is supplied by the client.
        $link = $conn->execute_query('SELECT id FROM short_links WHERE id=? FOR UPDATE', [$linkId])->fetch_row();
        if ($link) {
            $match = 'link_id=? AND visit_hour=? AND browser=? AND os=? AND country=? AND referrer=? AND region=? AND city=?';
            $conn->execute_query("UPDATE short_link_stats SET visits=visits+1 WHERE $match AND visit_minute=?", [...$params, $minute]);
            if ($conn->affected_rows === 0) {
                // Repeated minutes of an existing dimension do not consume the hourly dimension budget.
                $atCapacity = $conn->execute_query('SELECT 1 FROM short_link_stats
                    WHERE link_id=? AND visit_hour=? GROUP BY browser, os, country, referrer, region, city LIMIT 1 OFFSET ?',
                    [$linkId, $hour, SHORT_LINK_HOURLY_DIMENSION_LIMIT - 1])->fetch_row();
                if ($atCapacity && !$conn->execute_query("SELECT 1 FROM short_link_stats WHERE $match LIMIT 1", $params)->fetch_row()) {
                    $params = [$linkId, $hour, 'Unclassified', 'Unclassified', 'ZZ', '', '', ''];
                }
                $conn->execute_query('INSERT INTO short_link_stats (link_id, visit_hour, browser, os, country, referrer, region, city, visit_minute)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE visits=visits+1', [...$params, $minute]);
            }
        }
        if ($ownsTransaction) $conn->commit();
    } catch (Throwable) {
        // A statistics outage must not break a distributed link.
        if ($ownsTransaction) {
            try { $conn->rollback(); } catch (mysqli_sql_exception) {}
        }
        applicationLog('error', 'Unable to record short-link visit', ['link_id' => $linkId]);
    }
}

function shortLinkQr(string $url, string $format): string
{
    if (!in_array($format, ['png', 'svg'], true)) throw new InvalidArgumentException('Choose PNG or SVG.');
    $writer = $format === 'png' ? new \Endroid\QrCode\Writer\PngWriter() : new \Endroid\QrCode\Writer\SvgWriter();
    return (new \Endroid\QrCode\Builder\Builder(writer: $writer, data: $url,
        errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::Medium, size: 800, margin: 40))->build()->getString();
}

/** Only called while creating a link or by the explicit deployment backfill. */
function storeShortLinkQrImages(mysqli $conn, int $linkId, string $code): void
{
    $url = shortLinkUrl($code);
    $png = shortLinkQr($url, 'png');
    $svg = shortLinkQr($url, 'svg');
    $pngHash = hash('sha256', $png, true);
    $svgHash = hash('sha256', $svg, true);
    $stmt = $conn->prepare('INSERT INTO short_link_qr_images
        (link_id, encoded_url, png, svg, png_sha256, svg_sha256) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('isssss', $linkId, $url, $png, $svg, $pngHash, $svgHash);
    $stmt->execute();
}

/** Re-runnable, bounded deployment backfill; never used by page/image requests. */
function backfillShortLinkQrImages(mysqli $conn, int $batchSize = 100): int
{
    $batchSize = max(1, min(500, $batchSize));
    $lastId = 0;
    $created = 0;
    do {
        $links = $conn->query("SELECT l.id, l.code FROM short_links l
            LEFT JOIN short_link_qr_images q ON q.link_id = l.id
            WHERE l.id > $lastId AND q.link_id IS NULL
                AND (l.link_type <> 'notes' OR EXISTS(SELECT 1 FROM presentation_notes n
                    WHERE n.presentation_id = l.presentation_id AND n.speaker_id = l.speaker_id AND (n.storage_key IS NOT NULL OR n.pdf IS NOT NULL)))
                AND (l.link_type <> 'slidedeck' OR EXISTS(SELECT 1 FROM presentation_slidedecks d
                    WHERE d.presentation_id = l.presentation_id AND d.speaker_id = l.speaker_id AND d.storage_key IS NOT NULL))
            ORDER BY l.id LIMIT $batchSize")->fetch_all(MYSQLI_ASSOC);
        foreach ($links as $link) {
            $lastId = (int) $link['id'];
            $conn->begin_transaction();
            try {
                // Serialize backfill workers and tolerate a concurrently deleted link.
                $locked = $conn->query("SELECT code FROM short_links WHERE id = $lastId FOR UPDATE")->fetch_assoc();
                $exists = $conn->query("SELECT link_id FROM short_link_qr_images WHERE link_id = $lastId")->fetch_assoc();
                if ($locked && !$exists) {
                    storeShortLinkQrImages($conn, $lastId, $locked['code']);
                    $created++;
                }
                $conn->commit();
            } catch (Throwable $exception) {
                $conn->rollback();
                throw $exception;
            }
        }
    } while (count($links) === $batchSize);
    return $created;
}

/** Public notes are scoped to the link's original presentation AND speaker. */
function deliverPresentationNotes(mysqli $conn, int $presentationId, int $speakerId, ?int $linkId = null, int $edgeTtl = 0): void
{
    header('Cache-Control: private, no-store');
    header('Cloudflare-CDN-Cache-Control: no-store');
    $conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    $stmt = $conn->prepare('SELECT storage_key, filename, size, HEX(sha256) AS sha FROM presentation_notes
        WHERE presentation_id = ? AND speaker_id = ? AND (storage_key IS NOT NULL OR pdf IS NOT NULL)');
    $stmt->bind_param('ii', $presentationId, $speakerId);
    $stmt->execute();
    $notes = $stmt->get_result()->fetch_assoc();
    if (!$notes) { $conn->commit(); http_response_code(404); echo 'Notes are not available yet.'; return; }
    $size = (int) $notes['size'];
    $etag = '"notes-' . strtolower((string) $notes['sha']) . '"';
    $rangeHeader = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if (isset($_SERVER['HTTP_IF_RANGE']) && trim((string) $_SERVER['HTTP_IF_RANGE']) !== $etag) $rangeHeader = '';
    try { $range = presentationAssetByteRange($rangeHeader, $size); }
    catch (OutOfRangeException $exception) {
        $conn->commit(); http_response_code(416); header('Content-Range: bytes */' . $size); return;
    }
    if (!empty($notes['storage_key'])) {
        try {
            $metadata = persistentFileMetadata($conn, $notes['storage_key']);
            if ($metadata['content_type'] !== 'application/pdf' || (int) $metadata['size'] !== $size
                || !hash_equals($metadata['checksum'], strtolower((string) $notes['sha']))) {
                throw new RuntimeException('PDF metadata is inconsistent.');
            }
            $file = openPersistentFile($metadata);
        } catch (Throwable $exception) {
            $conn->commit(); http_response_code(503); return;
        }
        $conn->commit();
        try {
            $remaining = $range['length'] ?? $size;
            sendPresentationPdfViewHeaders((string) $notes['filename']);
            header('Cache-Control: private, no-store');
            header('ETag: ' . $etag);
            if ($linkId !== null && $edgeTtl > 0) {
                header('Cloudflare-CDN-Cache-Control: public, max-age=' . min(300, $edgeTtl) . ', must-revalidate');
            }
            header('Accept-Ranges: bytes');
            header('Content-Length: ' . $remaining);
            if ($range !== null) {
                http_response_code(206);
                header('Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $size);
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') return;
            if (fseek($file, $range['start'] ?? 0) !== 0) throw new RuntimeException('Unable to seek PDF.');
            while ($remaining > 0 && !connection_aborted()) {
                $chunk = fread($file, min(1048576, $remaining));
                if ($chunk === false || $chunk === '') throw new RuntimeException('PDF read failed.');
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        } finally { fclose($file); }
        return;
    }
    $remaining = $range['length'] ?? $size;
    $position = ($range['start'] ?? 0) + 1;
    $length = min(1048576, $remaining);
    $data = $conn->prepare('SELECT SUBSTRING(pdf, ?, ?) AS chunk FROM presentation_notes
        WHERE presentation_id = ? AND speaker_id = ?');
    $data->bind_param('iiii', $position, $length, $presentationId, $speakerId);
    $data->execute();
    $chunk = $data->get_result()->fetch_assoc()['chunk'] ?? null;
    if (!is_string($chunk) || strlen($chunk) !== $length) { $conn->commit(); http_response_code(503); return; }
    sendPresentationPdfViewHeaders((string) $notes['filename']);
    header('Cache-Control: private, no-store');
    header('ETag: ' . $etag);
    if ($linkId !== null && $edgeTtl > 0) {
        header('Cloudflare-CDN-Cache-Control: public, max-age=' . min(300, $edgeTtl) . ', must-revalidate');
    }
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $remaining);
    if ($range !== null) { http_response_code(206); header('Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $size); }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') { $conn->commit(); return; }
    while (true) {
        echo $chunk;
        $remaining -= $length;
        if ($remaining === 0 || connection_aborted()) break;
        $position += $length;
        $length = min(1048576, $remaining);
        $data->execute();
        $chunk = $data->get_result()->fetch_assoc()['chunk'] ?? null;
        if (!is_string($chunk) || strlen($chunk) !== $length) break;
    }
    $conn->commit();
    // Direct PDF requests and cache fills never count as QR-link visits.
}

/** @return array{0: string, 1: string} */
function shortLinkStatsDates(string $from, string $to): array
{
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, applicationTimezone());
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, applicationTimezone());
    if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to
        || $start > $end || (int) $start->diff($end)->days > 365) {
        throw new InvalidArgumentException('Choose a valid date range of up to 366 days.');
    }
    return [applicationDateBoundaryUtc($from), applicationDateBoundaryUtc($to, true)];
}

/**
 * The schedule is in the account timezone. Add elapsed hours so DST changes
 * cannot shorten or extend the report. Only legacy hourly rows can straddle a
 * boundary. Both the summary and the location list use the same cutoff.
 */
function shortLinkGivingContext(mysqli $conn, int $linkId, DateTimeImmutable $start, int $hours, ?array $detail = null): array
{
    if ($hours < 1 || $hours > 48) throw new InvalidArgumentException('Choose 1 to 48 hours.');
    $end = $start->setTimestamp($start->getTimestamp() + $hours * 3600);
    $now = new DateTimeImmutable('now', $start->getTimezone());
    if ($start > $now) return ['end' => $end, 'status' => 'upcoming'];

    $fromUtc = gmdate('Y-m-d H:i:s', $start->getTimestamp());
    $untilUtc = gmdate('Y-m-d H:i:s', $end->getTimestamp());
    $hourUtc = gmdate('Y-m-d H:00:00', $start->getTimestamp());
    $nowUtc = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $visitTotals = 'COALESCE(SUM(visits), 0) AS max_visits,
        COALESCE(SUM(CASE WHEN visit_minute >= 0 OR (visit_hour >= ? AND DATE_ADD(visit_hour, INTERVAL 1 HOUR) <= ?)
            THEN visits ELSE 0 END), 0) AS min_visits';
    $visitsFrom = 'FROM short_link_report_stats WHERE link_id = ? AND visit_hour >= ? AND visit_hour < ?
        AND visit_hour <= ? AND (visit_minute = -1 OR (
            DATE_ADD(visit_hour, INTERVAL visit_minute MINUTE) >= ? AND
            DATE_ADD(visit_hour, INTERVAL visit_minute MINUTE) < ? AND
            DATE_ADD(visit_hour, INTERVAL visit_minute MINUTE) <= ?))';
    $visitParams = [$fromUtc, $untilUtc, $linkId, $hourUtc, $untilUtc, $nowUtc, $fromUtc, $untilUtc, $nowUtc];
    $giftsFrom = 'FROM marketing_donations d JOIN marketing_contacts c ON c.id = d.contact_id
        WHERE c.audience_id = 1 AND c.deleted_at IS NULL
            AND d.donated_at >= ? AND d.donated_at < ? AND d.donated_at <= ?';
    $giftParams = [$fromUtc, $untilUtc, $nowUtc];
    $hideRepeats = ($detail['hide_repeats'] ?? '1') !== '0';
    if ($hideRepeats) {
        // Compare each plan against its full history, even before the presentation.
        // Without a plan ID a later installment cannot be established.
        $giftsFrom .= " AND NOT EXISTS (
            SELECT 1 FROM marketing_donations earlier
            JOIN marketing_contacts owner ON owner.id = earlier.contact_id
            WHERE earlier.recurring_id = d.recurring_id AND earlier.frequency = 'recurring'
                AND d.frequency = 'recurring' AND owner.audience_id = c.audience_id AND owner.deleted_at IS NULL
                AND (earlier.donated_at < d.donated_at OR (earlier.donated_at = d.donated_at AND earlier.id < d.id))
        )";
    }
    // The presentation card needs totals only. Load names and places only on the authorized report.
    $placeCount = $detail === null ? '' : ", COUNT(DISTINCT country, region, city) AS places,
        MAX(country <> 'ZZ' AND browser <> 'Sample QR visit') AS has_ip_locations";
    $row = $conn->execute_query(
        "SELECT traffic.*, giving.* FROM (SELECT $visitTotals $placeCount $visitsFrom) traffic CROSS JOIN (
            SELECT COUNT(*) AS gifts, COUNT(DISTINCT d.contact_id) AS donors, COALESCE(SUM(d.amount), 0) * 100 AS cents
            $giftsFrom
        ) giving", [...$visitParams, ...$giftParams]
    )->fetch_assoc();
    $report = ['end' => $end, 'as_of' => $now, 'status' => $end > $now ? 'in_progress' : 'complete'] + array_map('intval', $row);
    if ($detail === null) return $report;
    $report['hide_repeats'] = $hideRepeats;

    require_once __DIR__ . '/pagination_helpers.php';
    foreach (['donations' => 'gifts', 'locations' => 'places'] as $list => $count) {
        $size = paginationPageSize($detail[$list . '_size'] ?? null);
        $report[$list . '_pager'] = paginationState($report[$count], $size, $detail[$list . '_page'] ?? null) + ['size' => $size];
    }
    $pager = $report['donations_pager'];
    $report['donations'] = !$report['gifts'] ? [] : $conn->execute_query(
        "SELECT d.donated_at, d.amount * 100 AS cents, c.id AS contact_id,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', c.first_name, c.last_name)), ''), c.email) AS donor
         $giftsFrom ORDER BY d.donated_at DESC, d.id DESC LIMIT ? OFFSET ?",
        [...$giftParams, $pager['size'], $pager['offset']]
    )->fetch_all(MYSQLI_ASSOC);
    $pager = $report['locations_pager'];
    $report['locations'] = !$report['places'] ? [] : $conn->execute_query(
        "SELECT country AS country_code, region, city, $visitTotals $visitsFrom
         GROUP BY country, region, city ORDER BY max_visits DESC, country, region, city LIMIT ? OFFSET ?",
        [...$visitParams, $pager['size'], $pager['offset']]
    )->fetch_all(MYSQLI_ASSOC);
    return $report;
}

function shortLinkStats(mysqli $conn, string $where, string $start, string $end): array
{
    $stats = [];
    // $where is assembled only from fixed columns and validated integer IDs below.
    foreach (['browser' => 'v.browser', 'os' => 'v.os',
        'country' => 'v.country', 'referrer' => 'v.referrer'] as $dimension => $column) {
        $order = 'total DESC, label';
        // Include every country so the map does not drop visits outside the top 20.
        $limit = $dimension === 'country' ? 676 : 20;
        $stmt = $conn->prepare("SELECT $column AS label, SUM(v.visits) AS total FROM short_link_report_stats v
            JOIN short_links l ON l.id = v.link_id WHERE $where AND v.visit_hour >= ? AND v.visit_hour < ?
            GROUP BY $column ORDER BY $order LIMIT $limit");
        $stmt->bind_param('ss', $start, $end);
        $stmt->execute();
        $stats[$dimension] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
    $period = 'v.visit_hour';
    $stmt = $conn->prepare("SELECT $period AS label, l.id AS link_id, l.link_type, l.custom_label,
        e.event_title, p.topic_title, l.engagement_id, l.presentation_id,
        l.media_post_id, m.platform, m.title AS media_title, SUM(v.visits) AS total
        FROM short_link_report_stats v JOIN short_links l ON l.id = v.link_id
        LEFT JOIN engagements e ON e.id = l.engagement_id LEFT JOIN presentations p ON p.id = l.presentation_id
        LEFT JOIN media_posts m ON m.id = l.media_post_id
        WHERE $where AND v.visit_hour >= ? AND v.visit_hour < ?
        GROUP BY $period, l.id, l.link_type, l.custom_label, e.event_title, p.topic_title,
            l.engagement_id, l.presentation_id, l.media_post_id, m.platform, m.title
        HAVING SUM(v.visits) > 0 ORDER BY label, e.event_title, p.topic_title, l.id");
    $stmt->bind_param('ss', $start, $end);
    $stmt->execute();
    $stats += shortLinkLocalVisitBuckets(\Dnr\Infrastructure\StatementRows::stream($stmt), $start, $end);
    $stmt->close();
    $stats['total'] = array_sum(array_column($stats['day'], 'total'));
    return $stats;
}

/** Aggregate stored UTC hours into local days and resources without MySQL timezone tables. */
function shortLinkLocalVisitBuckets(iterable $hours, string $start, string $end, int $detailLimit = 2000): array
{
    $first = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->setTimezone(applicationTimezone());
    $until = (new DateTimeImmutable($end, new DateTimeZone('UTC')))->setTimezone(applicationTimezone());
    $monthly = (int) $first->diff($until)->days > 90;
    $days = []; $resources = []; $other = [];
    $detailLimit = max(1, min(2000, $detailLimit));
    foreach ($hours as $row) {
        $day = applicationTimestampLabel($row['label'], 'Y-m-d');
        $days[$day] = ($days[$day] ?? 0) + (int) $row['total'];
        $label = $monthly ? substr($day, 0, 7) : $day;
        $key = $label . ':' . $row['link_id'];
        if (!isset($resources[$key]) && count($resources) >= $detailLimit) {
            $other[$label] = ($other[$label] ?? 0) + (int) $row['total'];
            continue;
        }
        if (!isset($resources[$key])) $resources[$key] = array_replace($row, ['label' => $label, 'total' => 0]);
        $resources[$key]['total'] += (int) $row['total'];
    }
    ksort($days);
    $daily = [];
    foreach ($days as $label => $total) $daily[] = ['label' => $label, 'total' => $total];
    foreach ($other as $label => $total) {
        $resources['other:' . $label] = ['label' => $label, 'total' => $total, 'summary_label' => 'Other Resources'];
    }
    return ['day' => $daily, 'resources' => array_values($resources), 'resources_truncated' => $other !== []];
}

/** Build chart buckets without losing quiet dates or traffic outside the leading categories. */
function shortLinkReportData(array $stats, string $start, string $end): array
{
    $zone = applicationTimezone();
    $first = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->setTimezone($zone);
    $until = (new DateTimeImmutable($end, new DateTimeZone('UTC')))->setTimezone($zone);
    $monthly = (int) $first->diff($until)->days > 90;
    $days = array_column($stats['day'], 'total', 'label');
    $buckets = [];
    for ($date = $first; $date < $until; $date = $date->modify('+1 day')) {
        $key = $date->format($monthly ? 'Y-m' : 'Y-m-d');
        $buckets[$key] = ($buckets[$key] ?? 0) + (int) ($days[$date->format('Y-m-d')] ?? 0);
    }
    $report = ['total' => (int) $stats['total'], 'period' => $monthly ? 'month' : 'day', 'timezone' => applicationTimezoneName(), 'timeline' => []];
    foreach ($buckets as $label => $total) $report['timeline'][] = ['label' => $label, 'total' => $total];
    $resources = [];
    foreach ($stats['resources'] ?? [] as $row) $resources[$row['label']][] = $row;
    $report['timeline_resources'] = [];
    foreach ($report['timeline'] as $bucket) {
        foreach ($resources[$bucket['label']] ?? [$bucket] as $row) {
            $report['timeline_resources'][] = $row;
        }
    }
    foreach (['referrer' => 6, 'browser' => 7, 'os' => 7, 'country' => 676] as $key => $limit) {
        $report[$key] = [];
        foreach (array_slice($stats[$key], 0, $limit) as $row) {
            $label = (string) $row['label'];
            if ($label === '') $label = $key === 'referrer' ? 'Direct / unknown' : 'Unknown';
            $report[$key][] = ['label' => $label, 'total' => (int) $row['total']];
        }
        $remaining = $report['total'] - array_sum(array_column($report[$key], 'total'));
        if ($remaining > 0 && $key !== 'country') {
            $label = ['referrer' => 'Other Referrers', 'browser' => 'Other Browsers', 'os' => 'Other Operating Systems'][$key];
            $report[$key][] = ['label' => $label, 'total' => $remaining];
        }
    }
    return $report;
}
