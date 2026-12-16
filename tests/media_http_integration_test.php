<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    echo "Media HTTP tests skipped (disposable server required).\n"; exit;
}
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/bootstrap.php';
require_once __DIR__ . '/integration_auth_helpers.php';
require_once $source . '/presentation_helpers.php';
require_once $source . '/media_helpers.php';
$base = rtrim(getenv('DNR_TEST_BASE_URL') ?: 'http://127.0.0.1:8080', '/');
if (!in_array(parse_url($base, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) throw new RuntimeException('Loopback server required.');
function expectMedia(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, $message . PHP_EOL); throw new RuntimeException($message); } }
$request = static function (string $path, ?array $post = null, string $cookie = '', bool $head = false) use ($base): array {
    $c = curl_init($base . '/' . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36']);
    if ($cookie !== '') curl_setopt($c, CURLOPT_COOKIE, $cookie);
    if ($post !== null) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    if ($head) curl_setopt($c, CURLOPT_NOBODY, true);
    $response = curl_exec($c);
    expectMedia(is_string($response), 'HTTP request failed: ' . curl_error($c));
    $size = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['status' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'headers' => substr($response, 0, $size), 'body' => substr($response, $size)];
};

function mediaReportTotal(array $response): int
{
    expectMedia($response['status'] === 200 && preg_match('~id="short-link-stats-data"[^>]*>(.*?)</script>~s', $response['body'], $match) === 1,
        'Expected the short link report, received ' . $response['status']);
    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['total'];
}
expectMedia($request('media.php')['status'] === 302, 'Anonymous visitors cannot see posts.');
$input = ['name' => 'Media Fixture', 'email' => 'media-http@example.com', 'phone' => '+19495550110',
    'custom_links' => [['label' => 'Read & Study', 'url' => 'https://example.org/guide']]];
foreach (SPEAKER_URL_FIELDS as $field => $label) $input[$field] = 'https://example.org/' . $field;
$speaker = saveSpeaker($conn, $input);
$conn->query("INSERT INTO organizations (organization_name) VALUES ('Media Fixture')"); $org = (int) $conn->insert_id;
$conn->query("INSERT INTO engagements (organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status)
    VALUES ($org,'Media Fixture','2026-10-01','2026-10-02','conference','under_review')"); $event = (int) $conn->insert_id;
$conn->begin_transaction();
syncEngagementPresentations($conn, $event, normalizeEngagementPresentations([
    ['speaker_id' => $speaker, 'topic_title' => 'Custom HTTP Presentation'],
], '2026-10-01', '2026-10-02', $speaker));
$conn->commit();
$pids = array_map('intval', array_column($conn->query("SELECT id FROM presentations WHERE engagement_id=$event ORDER BY id")->fetch_all(MYSQLI_ASSOC), 'id'));
$ids = []; $users = []; $sessions = [];
try {
    foreach (['editor', 'reviewer', 'admin'] as $role) {
        $name = 'media-http-' . bin2hex(random_bytes(5));
        $conn->execute_query('INSERT INTO users (username,password,role) VALUES (?,?,?)', [$name, password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT), $role]);
        $uid = (int) $conn->insert_id; $users[] = $uid;
        session_id('');
        startSecureSession();
        $_SESSION = ['user_id' => $uid, 'username' => $name, 'role' => $role, 'authenticated_role' => $role,
            'auth_version' => 1, 'auth_complete' => true, '_csrf_token' => bin2hex(random_bytes(32))];
        completeIntegrationTestMfaSession();
        $csrf = $_SESSION['_csrf_token']; $sessions[] = session_id(); $cookie = session_name() . '=' . session_id(); session_write_close();
        $archivedUrl = "media.php?status=archived&speaker_id=$speaker";
        if ($role === 'admin') {
            $archived = $request($archivedUrl, null, $cookie)['body'];
            $active = $request("media.php?speaker_id=$speaker", null, $cookie)['body'];
            expectMedia(str_contains($archived, 'name="operation" value="restore"')
                && str_contains($archived, 'name="operation" value="delete"')
                && str_contains($archived, 'data-delete-confirmation="Permanently delete')
                && str_contains($archived, 'data-admin-unlock-required')
                && !str_contains($active, 'name="operation" value="delete"'), 'Admin only sees delete on archived rows.');
            $delete = ['csrf_token' => $csrf, 'operation' => 'delete', 'post_id' => $id, 'version' => 4];
            $locked = $request($archivedUrl, $delete, $cookie);
            expectMedia($locked['status'] === 302 && str_contains($locked['headers'], 'Location: admin_elevation.php?')
                && mediaPost($conn, $id), 'A locked admin must unlock before deletion.');
            startSecureSession();
            $_SESSION['_admin_elevated_at'] = time();
            session_write_close();
            expectMedia($request($archivedUrl, array_replace($delete, ['csrf_token' => 'bad']), $cookie)['status'] === 400, 'Deletion requires CSRF.');
            expectMedia($request($archivedUrl, array_replace($delete, ['post_id' => $otherId, 'version' => 1]), $cookie)['status'] === 409
                && $request($archivedUrl, array_replace($delete, ['version' => 2]), $cookie)['status'] === 409, 'Reject active rows and stale archive versions.');
            expectMedia($request($archivedUrl, $delete, $cookie)['status'] === 302 && !mediaPost($conn, $id)
                && $request('surls/' . $custom['code'])['status'] === 404 && $request('short_link_qr.php?id=' . $custom['id'], null, $cookie)['status'] === 404,
                'Deleting the archived post removes its tracking codes and QR images.');
            expectMedia(mediaReportTotal($request("short_links.php?speaker_id=$speaker", null, $cookie)) === 2
                && mediaPost($conn, $otherId), 'Only the deleted post loses its visit history.');
            expectMedia((bool) $conn->execute_query("SELECT 1 FROM security_audit_log WHERE event_type='media_post_deleted'
                AND actor_user_id=? AND entity_id=?", [$uid, $id])->fetch_row(), 'Permanent deletion is audited.');
            foreach (['active', 'archived'] as $status) {
                for ($i = 1; $i <= 21; ++$i) {
                    $conn->execute_query('INSERT INTO media_posts (speaker_id, platform, title, is_archived) VALUES (?, ?, ?, ?)',
                        [$speaker, 'Podcast', sprintf('Episode %02d', $i), (int) ($status === 'archived')]);
                }
                $url = "media.php?status=$status&speaker_id=$speaker&platform=Podcast&q=Episode&sort_by=title&direction=asc";
                $first = $request($url . '&per_page=20', null, $cookie)['body'];
                expectMedia(substr_count($first, 'Showing 1–20 of 21 posts') === 2
                    && preg_match('~class="page-control page-next" href="([^"]+)"~', $first, $next) === 1,
                    "Standard pagination above and below the $status list.");
                $last = $request(html_entity_decode($next[1]), null, $cookie)['body'];
                expectMedia(str_contains($last, 'Showing 21–21 of 21 posts') && str_contains($last, '>Episode 21</a>')
                    && str_contains($last, "name=\"status\" value=\"$status\""), "Next page keeps $status filters and sort.");
                $expanded = $request($url . '&per_page=50', null, $cookie)['body'];
                expectMedia(substr_count($expanded, 'Showing 1–21 of 21 posts') === 2, "Page size applies to $status posts.");
            }
            continue;
        }
        $create = 'media.php?action=new';
        $data = ['csrf_token' => $csrf, 'speaker_id' => $speaker, 'title' => 'Study <One>', 'platform' => 'youtube',
            'published_at' => '2026-09-01T15:30', 'post_url' => 'https://example.org/video'];
        if ($role === 'editor') {
            expectMedia($request($create, array_replace($data, ['csrf_token' => 'bad']), $cookie)['status'] === 400, 'CSRF is required.');
            foreach (['post_url' => 'javascript:alert(1)', 'published_at' => '2026-02-31T13:00', 'platform' => ''] as $field => $invalid) {
                $rejected = $request($create, array_replace($data, [$field => $invalid]), $cookie);
                expectMedia($rejected['status'] === 200 && str_contains($rejected['body'], 'role="alert"'), 'Reject invalid ' . $field);
            }
            foreach ([$data, array_replace($data, ['platform' => 'My Channel', 'post_url' => '', 'published_at' => ''])] as $values) {
                $created = $request($create, $values, $cookie);
                expectMedia($created['status'] === 302 && preg_match('~Location: media.php\?id=(\d+)~i', $created['headers'], $match), 'Editor creates a post.');
                $ids[] = (int) $match[1];
            }
            [$id, $otherId] = $ids;
            $view = 'media.php?id=' . $id;
            $edit = $view . '&action=edit';
            $links = mediaPostLinks($conn, $id);
            $second = mediaPostLinks($conn, $otherId);
            $presentation = fetchPresentationShortLinks($conn, $pids[0]);
            expectMedia(count($links) === 7 && count($second) === 7 && count($presentation) === 7
                && count(array_unique(array_column([...$links, ...$second, ...$presentation], 'code'))) === 21, 'Each source gets independent codes.');
            $custom = array_column($links, null, 'link_type')['custom'];
            $giving = 'short_links.php?id=' . array_column($links, null, 'link_type')['donation']['id'] . '&giving_hours=2';
            $one = 'short_links.php?id=' . $custom['id'];
            $redirect = $request('surls/' . $custom['code']);
            expectMedia($redirect['status'] === 302 && str_contains($redirect['headers'], 'Location: https://example.org/guide'), 'Post link resolves.');
            foreach ([$presentation[0], $second[1]] as $link) expectMedia($request('surls/' . $link['code'])['status'] === 302, 'Other links resolve.');
            $profile = array_replace($input, ['custom_links_present' => 1, 'version' => 1, 'csrf_token' => $csrf,
                'custom_links' => [['label' => 'Next study', 'url' => 'https://example.org/next']]]);
            expectMedia($request('edit_speaker.php?id=' . $speaker, $profile, $cookie)['status'] === 302
                && count(mediaPostLinks($conn, $id)) === 8 && count(mediaPostLinks($conn, $otherId)) === 8, 'New profile links propagate to both posts.');
            $update = $data + ['version' => 1, 'is_archived' => 1];
            $update['speaker_id'] = 0;
            expectMedia($request($edit, $update, $cookie)['status'] === 302, 'Archive the post.');
            $stale = $request($edit, $update, $cookie);
            expectMedia(str_contains($stale['body'], 'This post changed.'), 'Stale edits fail.');
            expectMedia(array_column(mediaPostLinks($conn, $id), 'code')[0] === $links[0]['code']
                && (int) mediaPost($conn, $id)['speaker_id'] === $speaker, 'Published codes stay with their speaker.');
        } else {
            expectMedia($request($create, $data, $cookie)['status'] === 403 && $request($edit, null, $cookie)['status'] === 403, 'Reviewers cannot write.');
        }
        $page = $request($view, null, $cookie);
        expectMedia($page['status'] === 200 && str_contains($page['body'], 'Study &lt;One&gt;')
            && str_contains($page['body'], 'Read &amp; Study') && str_contains($page['body'], $custom['qr_url']), 'Post shows preserved custom label, URL and QR.');
        $profile = $request("view_speaker.php?id=$speaker", null, $cookie);
        expectMedia(str_contains($profile['body'], "short_links.php?speaker_id=$speaker\">Statistics</a>")
            && str_contains($page['body'], "short_links.php?speaker_id=$speaker&amp;source=media\">Speaker Statistics</a>"),
            'The speaker profile and post link to the speaker statistics report.');
        expectMedia(str_contains($page['body'], 'Giving Response') === ($role === 'editor')
            && $request($giving, null, $cookie)['status'] === ($role === 'editor' ? 200 : 403), 'Giving permissions match presentations.');
        $list = $request("media.php?status=archived&speaker_id=$speaker&platform=YouTube&q=Study", null, $cookie);
        expectMedia(str_contains($list['body'], $view) && !str_contains($list['body'], 'media.php?id=' . $otherId), 'Search, speaker, platform and status filters work.');
        foreach (['png' => "\x89PNG", 'svg' => '<svg'] as $format => $marker) {
            $qr = $request('short_link_qr.php?id=' . $custom['id'] . '&download=1&format=' . $format, null, $cookie);
            expectMedia($qr['status'] === 200 && str_contains($qr['body'], $marker) && str_contains($qr['headers'], "media-$id-"), 'Download ' . $format);
        }
        expectMedia(str_contains($list['body'], 'aria-label="Media Status"')
            && str_contains($list['body'], 'aria-current="page" data-width-label="Archived"')
            && str_contains($list['body'], '<span>Active</span> <span class="list-count-badge">0</span>')
            && str_contains($list['body'], '<span>Archived</span> <span class="list-count-badge">1</span>')
            && str_contains($list['body'], "status=active&amp;speaker_id=$speaker&amp;platform=YouTube&amp;q=Study"), 'Tabs count both filtered sets, preserving search.');
        expectMedia(str_contains($list['body'], 'data-table mobile-record-table sortable-table')
            && str_contains($list['body'], 'data-field="Visits"')
            && str_contains($list['body'], 'name="operation" value="restore"') === ($role === 'editor'),
            'Media results use the responsive table with role-appropriate actions.');
        $restore = ['csrf_token' => $csrf, 'operation' => 'restore', 'post_id' => $id, 'version' => 2];
        if ($role === 'editor') {
            expectMedia($request('media.php?status=archived', $restore, $cookie)['status'] === 302, 'Restore from the archived table.');
            $sorted = $request("media.php?sort_by=platform&direction=asc&speaker_id=$speaker", null, $cookie);
            expectMedia(str_contains($sorted['body'], 'aria-sort="ascending"')
                && strpos($sorted['body'], 'media.php?id=' . $otherId) < strpos($sorted['body'], $view), 'Sort filtered posts by platform.');
            $archive = array_replace($restore, ['operation' => 'archive', 'version' => 3]);
            expectMedia($request('media.php', $archive, $cookie)['status'] === 302, 'Archive from the active table.');
            expectMedia(str_contains($request('media.php', $restore, $cookie)['body'], 'This post changed.'), 'A stale restore cannot override the current archive.');
        } else {
            expectMedia($request('media.php', $restore, $cookie)['status'] === 403, 'Reviewers cannot restore a post.');
        }
        expectMedia(!str_contains($list['body'], 'name="operation" value="delete"')
            && $request($archivedUrl, ['csrf_token' => $csrf, 'operation' => 'delete', 'post_id' => $id, 'version' => 4], $cookie)['status'] === 403,
            'Editors and reviewers cannot delete archived posts.');
        $postStats = $request('short_links.php?media_post_id=' . $id, null, $cookie);
        expectMedia(mediaReportTotal($postStats) === 1 && mediaReportTotal($request($one, null, $cookie)) === 1, 'Post and link reports are isolated.');
        expectMedia($request("short_links.php?media_post_id=$id&engagement_id=$event", null, $cookie)['status'] === 400, 'Reject conflicting report contexts.');
        foreach (['presentations' => 1, 'media' => 2, 'both' => 3] as $filter => $total) {
            $report = $request("short_links.php?speaker_id=$speaker&source=$filter", null, $cookie);
            expectMedia(str_contains($report['body'], '<h1>Speaker Statistics</h1>')
                && str_contains($report['body'], '<span aria-current="page">Speaker Statistics</span>'), 'Speaker report title and breadcrumb.');
            expectMedia(mediaReportTotal($report) === $total && str_contains($report['body'], 'id="source_filter"')
                && str_contains($report['body'], 'Study &lt;One&gt;') === ($filter !== 'presentations'), 'Correct speaker totals for ' . $filter);
        }
        $disable = ['csrf_token' => $csrf, 'link_id' => $custom['id'], 'version' => $custom['version'], 'target_url' => 'https://example.org/revised'];
        expectMedia($request($one, $disable, $cookie)['status'] === ($role === 'editor' ? 302 : 403)
            && $request('surls/' . $custom['code'])['status'] === 410, 'Only editors can change destinations or disable a link.');
    }
    echo "Media HTTP integration tests passed.\n";
} finally {
    foreach ($users as $uid) $conn->query('DELETE FROM users WHERE id=' . $uid);
    foreach ($sessions as $session) @unlink(session_save_path() . '/sess_' . $session);
    $conn->execute_query('DELETE FROM media_posts WHERE speaker_id=?', [$speaker]);
    $conn->query('DELETE FROM engagements WHERE id=' . $event);
    $conn->query('DELETE FROM organizations WHERE id=' . $org);
    $conn->execute_query('DELETE FROM speakers WHERE id=?', [$speaker]);
}
